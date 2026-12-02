<?php

namespace App\Http\Controllers\Reports;

use App\Enums\AssessmentType;
use App\Enums\ExtracurricularRating;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AssessmentPeriod;
use App\Models\AssessmentSubject;
use App\Models\Extracurricular;
use App\Models\ExtracurricularGrade;
use App\Models\MidtermAttendanceSummary;
use App\Models\MidtermSubjectResult;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentReportPublication;
use App\Models\User;
use App\Services\Reports\MidtermReportAccess;
use App\Services\Reports\MidtermReportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MidtermReportEntryController extends Controller
{
    public function edit(
        Request $request,
        AssessmentPeriod $assessmentPeriod,
        SchoolClass $schoolClass,
        MidtermReportService $reports,
        MidtermReportAccess $access,
    ): View {
        $this->assertContext($assessmentPeriod, $schoolClass);

        return $this->entryView($request, $assessmentPeriod, $schoolClass, $reports, $access);
    }

    public function editComplements(
        Request $request,
        AssessmentPeriod $assessmentPeriod,
        SchoolClass $schoolClass,
        MidtermReportService $reports,
        MidtermReportAccess $access,
    ): Response {
        $this->assertSameYear($assessmentPeriod, $schoolClass);

        return response($this->entryView($request, $assessmentPeriod, $schoolClass, $reports, $access, complementsOnly: true))
            ->header('Cache-Control', 'private, no-store');
    }

    private function entryView(
        Request $request,
        AssessmentPeriod $assessmentPeriod,
        SchoolClass $schoolClass,
        MidtermReportService $reports,
        MidtermReportAccess $access,
        bool $complementsOnly = false,
    ): View {
        abort_unless($access->canView($request->user(), $assessmentPeriod, $schoolClass), 403);
        $canConfigure = $access->canConfigure($request->user());
        $canPrint = $access->canPrint($request->user(), $schoolClass);
        $report = $complementsOnly
            ? $this->complementRows($assessmentPeriod, $schoolClass, $canPrint)
            : $reports->build($assessmentPeriod, $schoolClass);
        $subjects = $report['subjects'];
        if (! $canConfigure && ! $canPrint) {
            $subjects = $subjects
                ->filter(fn (AssessmentSubject $subject) => $access->canManageSubject($request->user(), $subject))
                ->values();
        }

        $extracurriculars = Extracurricular::query()
            ->where('academic_year_id', $assessmentPeriod->academic_year_id)
            ->when($complementsOnly && ! $canPrint, fn ($query) => $query
                ->where('coach_user_id', $request->user()->id)
                ->whereHas('participants', fn ($students) => $students->where('school_class_id', $schoolClass->id)))
            ->with([
                'coach',
                'participants' => fn ($query) => $query->where('school_class_id', $schoolClass->id),
                'grades' => fn ($query) => $query->where('assessment_period_id', $assessmentPeriod->id)
                    ->whereHas('student', fn ($student) => $student->where('school_class_id', $schoolClass->id)),
            ])
            ->orderBy('name')
            ->get();
        if (! $canConfigure && ! $canPrint) {
            $extracurriculars = $extracurriculars
                ->filter(fn (Extracurricular $activity) => $access->canManageExtracurricular($request->user(), $activity))
                ->values();
        }

        abort_if($complementsOnly && ! $canPrint && $extracurriculars->isEmpty(), 403);

        return view('reports.midterm.edit', [
            ...$report,
            'complementsOnly' => $complementsOnly,
            'subjects' => $subjects,
            'teachers' => $canConfigure
                ? User::query()->where('role', UserRole::Teacher)->where('is_active', true)->orderBy('name')->get()
                : collect(),
            'extracurriculars' => $extracurriculars,
            'ratings' => ExtracurricularRating::cases(),
            'canConfigure' => $canConfigure,
            'canPrint' => $canPrint,
            'canRecordAttendance' => $access->canRecordAttendance($request->user(), $schoolClass),
            'subjectPermissions' => $subjects->mapWithKeys(
                fn (AssessmentSubject $subject) => [$subject->id => $access->canManageSubject($request->user(), $subject)],
            ),
            'learningObjectivePermissions' => $subjects->mapWithKeys(
                fn (AssessmentSubject $subject) => [$subject->id => $access->canManageLearningObjective($request->user(), $subject)],
            ),
            'objectiveOptions' => $subjects->mapWithKeys(
                fn (AssessmentSubject $subject) => [$subject->id => $reports->objectives($subject->learning_objective)],
            ),
            'extracurricularPermissions' => $extracurriculars->mapWithKeys(
                fn (Extracurricular $activity) => [$activity->id => $access->canManageExtracurricular($request->user(), $activity)],
            ),
        ]);
    }

    private function complementRows(AssessmentPeriod $period, SchoolClass $class, bool $canPrint): array
    {
        if (! $canPrint) {
            return ['period' => $period, 'schoolClass' => $class, 'subjects' => collect(), 'rows' => collect()];
        }

        $students = $class->students()->where('is_active', true)->orderBy('full_name')->orderBy('id')->get();
        $attendance = MidtermAttendanceSummary::query()->where('assessment_period_id', $period->id)
            ->whereIn('student_id', $students->modelKeys())->get()->keyBy('student_id');
        $publications = StudentReportPublication::query()->where('assessment_period_id', $period->id)
            ->where('school_class_id', $class->id)->whereIn('student_id', $students->modelKeys())
            ->pluck('published_at', 'student_id');

        return [
            'period' => $period,
            'schoolClass' => $class->loadMissing('homeroomTeacher'),
            'subjects' => collect(),
            'rows' => $students->map(fn (Student $student) => [
                'student' => $student,
                'attendance' => $attendance->get($student->id) ?? new MidtermAttendanceSummary([
                    'sick_days' => 0, 'excused_days' => 0, 'unexcused_days' => 0,
                ]),
                'published_at' => $publications->get($student->id),
            ]),
        ];
    }

    public function updateSubjectResults(
        Request $request,
        AssessmentSubject $assessmentSubject,
        MidtermReportAccess $access,
        MidtermReportService $reports,
    ): RedirectResponse {
        $assessmentSubject->loadMissing(['assessmentPeriod', 'schoolClass', 'subject']);
        $this->assertContext($assessmentSubject->assessmentPeriod, $assessmentSubject->schoolClass);
        abort_unless($access->canManageSubject($request->user(), $assessmentSubject), 403);

        $validated = $request->validate([
            'results' => ['required', 'array'],
            'results.*.score' => ['nullable', 'numeric', 'between:0,100'],
            'results.*.achieved_objectives' => ['nullable', 'array'],
            'results.*.achieved_objectives.*' => ['string', 'max:2000'],
            'results.*.improvement_objectives' => ['nullable', 'array'],
            'results.*.improvement_objectives.*' => ['string', 'max:2000'],
        ]);
        $objective = trim((string) $assessmentSubject->learning_objective);

        if ($objective === '') {
            return back()->withErrors([
                'learning_objective' => 'Tujuan pembelajaran belum diatur. Isi dan simpan TP mata pelajaran terlebih dahulu.',
            ]);
        }

        $studentIds = Student::query()
            ->where('school_class_id', $assessmentSubject->school_class_id)
            ->where('is_active', true)
            ->pluck('id')
            ->all();

        DB::transaction(function () use ($validated, $studentIds, $assessmentSubject, $request, $reports, $objective): void {
            $lockedSubject = AssessmentSubject::query()->lockForUpdate()->findOrFail($assessmentSubject->id);
            abort_unless(app(MidtermReportAccess::class)->canManageSubject($request->user(), $lockedSubject), 403);
            $reportGrades = app(\App\Services\Reports\ExamReportGrades::class);
            $reportGrades->assertEntryEnabled($assessmentSubject->assessmentPeriod->type);
            $priorResults = $assessmentSubject->midtermResults()->whereIn('student_id', $studentIds)->get()->keyBy('student_id');
            foreach ($studentIds as $studentId) {
                $data = $validated['results'][$studentId] ?? null;
                if (! $data || $data['score'] === null || $data['score'] === '') {
                    continue;
                }

                $score = (float) $data['score'];
                $outcome = $reports->learningOutcome(
                    $score,
                    $objective,
                    $data['achieved_objectives'] ?? [],
                    $data['improvement_objectives'] ?? [],
                );
                $result = MidtermSubjectResult::query()->updateOrCreate(
                    ['assessment_subject_id' => $assessmentSubject->id, 'student_id' => $studentId],
                    [
                        'score' => $score,
                        'description' => $outcome['description'],
                        'achieved_objectives' => $outcome['achieved'],
                        'improvement_objectives' => $outcome['improvement'],
                        'recorded_by_user_id' => $request->user()->id,
                    ],
                );
                $prior = $priorResults->get($studentId);
                if ($prior === null || (float) $prior->score !== (float) $result->score || $prior->description !== $result->description) {
                    $reportGrades->recordChange($assessmentSubject, $studentId, $request->user(),
                        $prior?->score, $result->score, null, $prior?->description, $result->description, 'Entri Rapor ATS');
                }
            }
        });

        return back()->with('status', 'Nilai dan capaian kompetensi otomatis '.$assessmentSubject->subject->name.' berhasil disimpan.');
    }

    public function updateLearningObjective(
        Request $request,
        AssessmentSubject $assessmentSubject,
        MidtermReportAccess $access,
        MidtermReportService $reports,
    ): RedirectResponse {
        $assessmentSubject->loadMissing(['assessmentPeriod', 'schoolClass', 'subject']);
        $this->assertContext($assessmentSubject->assessmentPeriod, $assessmentSubject->schoolClass);
        abort_unless($access->canManageLearningObjective($request->user(), $assessmentSubject), 403);

        $validated = $request->validate([
            'learning_objective' => ['required', 'string', 'max:4000'],
        ]);
        $objective = collect(preg_split('/\R/u', trim($validated['learning_objective'])) ?: [])
            ->map(fn (string $line) => trim($line))
            ->filter()
            ->implode(PHP_EOL);

        DB::transaction(function () use ($assessmentSubject, $objective, $reports): void {
            $assessmentSubject->update(['learning_objective' => $objective]);
            $assessmentSubject->midtermResults()->get()->each(function (MidtermSubjectResult $result) use ($reports, $objective): void {
                $outcome = $reports->learningOutcome(
                    (float) $result->score,
                    $objective,
                    $result->achieved_objectives ?? [],
                    $result->improvement_objectives ?? [],
                );
                $result->update([
                    'description' => $outcome['description'],
                    'achieved_objectives' => $outcome['achieved'],
                    'improvement_objectives' => $outcome['improvement'],
                ]);
            });
        });

        return back()->with('status', 'Tujuan pembelajaran '.$assessmentSubject->subject->name.' berhasil diperbarui.');
    }

    public function updateReportSettings(
        Request $request,
        AssessmentPeriod $assessmentPeriod,
        SchoolClass $schoolClass,
        MidtermReportAccess $access,
    ): RedirectResponse {
        $this->assertContext($assessmentPeriod, $schoolClass);
        abort_unless($access->canConfigure($request->user()), 403);
        $validated = $request->validate([
            'report_place' => ['required', 'string', 'max:120'],
            'report_date' => ['required', 'date'],
            'report_paper_size' => ['required', Rule::in(['a4', 'f4'])],
            'report_margin_top_mm' => ['required', 'integer', 'between:5,25'],
            'report_margin_right_mm' => ['required', 'integer', 'between:5,25'],
            'report_margin_bottom_mm' => ['required', 'integer', 'between:5,25'],
            'report_margin_left_mm' => ['required', 'integer', 'between:5,25'],
            'report_scale_percent' => ['required', 'integer', 'between:70,100'],
        ]);

        $assessmentPeriod->update([
            'report_place' => trim($validated['report_place']),
            'report_date' => $validated['report_date'],
            'report_paper_size' => $validated['report_paper_size'],
            'report_margin_top_mm' => $validated['report_margin_top_mm'],
            'report_margin_right_mm' => $validated['report_margin_right_mm'],
            'report_margin_bottom_mm' => $validated['report_margin_bottom_mm'],
            'report_margin_left_mm' => $validated['report_margin_left_mm'],
            'report_scale_percent' => $validated['report_scale_percent'],
        ]);

        return back()->with('status', 'Tempat, tanggal, ukuran kertas, margin, dan skala rapor ATS berhasil disimpan.');
    }

    public function updateAttendance(
        Request $request,
        AssessmentPeriod $assessmentPeriod,
        SchoolClass $schoolClass,
        MidtermReportAccess $access,
    ): RedirectResponse {
        $this->assertSameYear($assessmentPeriod, $schoolClass);
        abort_unless($access->canRecordAttendance($request->user(), $schoolClass), 403);
        $validated = $request->validate([
            'attendance' => ['required', 'array'],
            'attendance.*.sick_days' => ['required', 'integer', 'between:0,366'],
            'attendance.*.excused_days' => ['required', 'integer', 'between:0,366'],
            'attendance.*.unexcused_days' => ['required', 'integer', 'between:0,366'],
            'attendance.*.notes' => ['nullable', 'string', 'max:1000'],
            'attendance.*.co_curricular' => ['nullable', 'string', 'max:1000'],
            'attendance.*.promotion_note' => ['nullable', 'string', 'max:255'],
            'attendance.*.parent_feedback' => ['nullable', 'string', 'max:1000'],
        ]);
        $studentIds = Student::query()->where('school_class_id', $schoolClass->id)->where('is_active', true)->pluck('id');

        DB::transaction(function () use ($validated, $studentIds, $assessmentPeriod, $request): void {
            foreach ($studentIds as $studentId) {
                $data = $validated['attendance'][$studentId] ?? null;
                if (! $data) {
                    continue;
                }

                MidtermAttendanceSummary::query()->updateOrCreate(
                    ['assessment_period_id' => $assessmentPeriod->id, 'student_id' => $studentId],
                    [
                        'sick_days' => $data['sick_days'],
                        'excused_days' => $data['excused_days'],
                        'unexcused_days' => $data['unexcused_days'],
                        'notes' => $data['notes'] ?? null,
                        ...array_intersect_key($data, array_flip(['co_curricular', 'promotion_note', 'parent_feedback'])),
                        'recorded_by_user_id' => $request->user()->id,
                    ],
                );
            }
        });

        return back()->with('status', 'Rekap ketidakhadiran kelas berhasil disimpan.');
    }

    public function storeExtracurricular(
        Request $request,
        AssessmentPeriod $assessmentPeriod,
        SchoolClass $schoolClass,
        MidtermReportAccess $access,
    ): RedirectResponse {
        $this->assertSameYear($assessmentPeriod, $schoolClass);
        abort_unless($access->canConfigure($request->user()), 403);
        $validated = $request->validate([
            'name' => [
                'required', 'string', 'max:120',
                Rule::unique('extracurriculars')->where('academic_year_id', $assessmentPeriod->academic_year_id),
            ],
            'coach_user_id' => [
                'required',
                Rule::exists('users', 'id')->where(fn ($query) => $query
                    ->where('role', UserRole::Teacher->value)->where('is_active', true)),
            ],
        ]);

        Extracurricular::create([
            'academic_year_id' => $assessmentPeriod->academic_year_id,
            'name' => trim($validated['name']),
            'coach_user_id' => $validated['coach_user_id'],
            'is_active' => true,
        ]);

        return back()->with('status', 'Ekstrakurikuler dan guru pembina berhasil ditambahkan.');
    }

    public function syncExtracurricularParticipants(
        Request $request,
        AssessmentPeriod $assessmentPeriod,
        SchoolClass $schoolClass,
        Extracurricular $extracurricular,
        MidtermReportAccess $access,
    ): RedirectResponse {
        $this->assertExtracurricularContext($assessmentPeriod, $schoolClass, $extracurricular);
        abort_unless($access->canConfigure($request->user()), 403);
        $validated = $request->validate([
            'participant_ids' => ['nullable', 'array'],
            'participant_ids.*' => ['integer', Rule::exists('students', 'id')->where('school_class_id', $schoolClass->id)],
        ]);
        $selectedIds = collect($validated['participant_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values();
        $classParticipantIds = $extracurricular->participants()->where('school_class_id', $schoolClass->id)->pluck('students.id');

        DB::transaction(function () use ($extracurricular, $classParticipantIds, $selectedIds): void {
            $extracurricular->participants()->detach($classParticipantIds->diff($selectedIds));
            $extracurricular->participants()->syncWithoutDetaching($selectedIds->all());
        });

        return back()->with('status', 'Peserta ekstrakurikuler kelas berhasil diperbarui.');
    }

    public function updateExtracurricular(
        Request $request,
        AssessmentPeriod $assessmentPeriod,
        SchoolClass $schoolClass,
        Extracurricular $extracurricular,
        MidtermReportAccess $access,
    ): RedirectResponse {
        $this->assertExtracurricularContext($assessmentPeriod, $schoolClass, $extracurricular);
        abort_unless($access->canConfigure($request->user()), 403);
        $validated = $request->validate([
            'coach_user_id' => [
                'required',
                Rule::exists('users', 'id')->where(fn ($query) => $query
                    ->where('role', UserRole::Teacher->value)->where('is_active', true)),
            ],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $extracurricular->update([
            'coach_user_id' => $validated['coach_user_id'],
            'is_active' => $request->boolean('is_active'),
        ]);

        return back()->with('status', 'Guru pembina dan status ekstrakurikuler berhasil diperbarui.');
    }

    public function updateExtracurricularGrades(
        Request $request,
        AssessmentPeriod $assessmentPeriod,
        SchoolClass $schoolClass,
        Extracurricular $extracurricular,
        MidtermReportAccess $access,
    ): RedirectResponse {
        $this->assertExtracurricularContext($assessmentPeriod, $schoolClass, $extracurricular);
        abort_unless($access->canManageExtracurricular($request->user(), $extracurricular), 403);
        $validated = $request->validate([
            'ratings' => ['required', 'array'],
            'ratings.*' => ['required', Rule::enum(ExtracurricularRating::class)],
        ]);
        $participantIds = $extracurricular->participants()->where('school_class_id', $schoolClass->id)->pluck('students.id');

        DB::transaction(function () use ($validated, $participantIds, $assessmentPeriod, $extracurricular, $request): void {
            foreach ($participantIds as $studentId) {
                $ratingValue = $validated['ratings'][$studentId] ?? null;
                if (! $ratingValue) {
                    continue;
                }

                $rating = ExtracurricularRating::from($ratingValue);
                ExtracurricularGrade::query()->updateOrCreate(
                    [
                        'assessment_period_id' => $assessmentPeriod->id,
                        'extracurricular_id' => $extracurricular->id,
                        'student_id' => $studentId,
                    ],
                    [
                        'rating' => $rating,
                        'description' => $rating->defaultDescription($extracurricular->name),
                        'graded_by_user_id' => $request->user()->id,
                    ],
                );
            }
        });

        return back()->with('status', 'Nilai ekstrakurikuler '.$extracurricular->name.' berhasil disimpan.');
    }

    private function assertContext(AssessmentPeriod $period, SchoolClass $schoolClass): void
    {
        abort_unless($period->type === AssessmentType::ATS, 404);
        $this->assertSameYear($period, $schoolClass);
    }

    private function assertSameYear(AssessmentPeriod $period, SchoolClass $schoolClass): void
    {
        abort_unless($period->academic_year_id === $schoolClass->academic_year_id, 404);
    }

    private function assertExtracurricularContext(
        AssessmentPeriod $period,
        SchoolClass $schoolClass,
        Extracurricular $extracurricular,
    ): void {
        $this->assertSameYear($period, $schoolClass);
        abort_unless($extracurricular->academic_year_id === $period->academic_year_id, 404);
    }
}
