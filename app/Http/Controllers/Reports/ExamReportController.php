<?php

namespace App\Http\Controllers\Reports;

use App\Enums\AssessmentType;
use App\Enums\Semester;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AssessmentPeriod;
use App\Models\AssessmentSubject;
use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\Reports\ExamReportGrades;
use App\Services\Reports\ExamReportObjectives;
use App\Services\Reports\MidtermReportAccess;
use App\Services\Reports\MidtermReportService;
use App\Services\Reports\ReportProgress;
use App\Services\Students\StudentSpreadsheetService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class ExamReportController extends Controller
{
    public function __construct(
        private ExamReportGrades $grades,
        private MidtermReportAccess $access,
        private ExamReportObjectives $objectives,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $teacher = $user->role === UserRole::Teacher;
        $subjects = ! $teacher || AssessmentSubject::query()->where('teacher_user_id', $user->id)->exists();
        $homeroom = ! $teacher || $user->homeroomClasses()->exists();
        $coach = $teacher && $user->coachedExtracurriculars()->exists();
        $sections = array_filter([
            'overview' => 'Ringkasan',
            'objectives' => $subjects ? 'Tujuan Pembelajaran' : null,
            'entry' => $subjects ? 'Input Nilai' : null,
            'saved' => $subjects || $homeroom ? 'Nilai Tersimpan' : null,
            'descriptions' => $subjects || $homeroom ? 'Cek Deskripsi' : null,
            'status' => $subjects || $homeroom ? 'Cek Penilaian' : null,
            'statistics' => $subjects || $homeroom ? 'Statistik Nilai' : null,
            'progress' => $subjects || $homeroom ? 'Perkembangan Nilai' : null,
            'mapping' => $this->grades->canConfigure($user) ? 'Pemetaan Mapel' : null,
            'activities' => $coach || $homeroom ? ($homeroom ? 'Kelengkapan & Ekskul' : 'Nilai Ekskul') : null,
            'print' => $homeroom ? 'Cetak Nilai' : null,
            'ledger' => $homeroom ? 'Leger Rapor' : null,
            'complement' => $homeroom ? 'Pelengkap Rapor' : null,
            'profiles' => $homeroom ? 'Data Siswa' : null,
        ]);

        $filters = $request->validate([
            'type' => ['nullable', Rule::enum(AssessmentType::class)],
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'semester' => ['nullable', Rule::enum(Semester::class)],
            'section' => ['nullable', Rule::in(array_keys($sections))],
        ]);
        $section = $filters['section'] ?? 'overview';
        $type = $filters['type'] ?? AssessmentType::ASAS->value;
        $year = (int) ($filters['academic_year_id'] ?? 0);
        $semester = $filters['semester'] ?? '';
        $ownClass = fn (Builder $class) => $class->where('homeroom_teacher_user_id', $user->id);
        $activities = fn (Builder $activity) => $activity->where('coach_user_id', $user->id)
            ->whereColumn('extracurriculars.academic_year_id', 'school_classes.academic_year_id');
        $classForCoach = fn (Builder $students) => $students->whereHas('extracurriculars', $activities);
        $withCoachFlag = fn ($class) => $class->withExists(['students as has_coached_students' => $classForCoach]);
        $useYearClasses = in_array($section, ['profiles', 'complement', 'activities'], true);

        $query = AssessmentPeriod::query()->where('type', $type)
            ->when($year, fn (Builder $periods) => $periods->where('academic_year_id', $year))
            ->when($semester !== '', fn (Builder $periods) => $periods->where('semester', $semester));

        if ($useYearClasses) {
            $scope = fn (Builder $classes) => $classes->when($teacher, fn (Builder $classes) => $classes->where(
                fn (Builder $allowed) => $ownClass($allowed)->when($section === 'activities', fn (Builder $allowed) =>
                    $allowed->orWhereHas('students', $classForCoach)),
            ));
            $query->whereHas('academicYear.classes', $scope)->with(['academicYear.classes' => fn ($classes) => $scope($classes->getQuery())]);
        } else {
            $scope = fn (Builder $components) => $components->when($teacher, fn (Builder $components) => match ($section) {
                'objectives', 'entry' => $components->where('teacher_user_id', $user->id),
                'print', 'ledger' => $components->whereHas('schoolClass', $ownClass),
                default => $components->where(fn (Builder $allowed) => $allowed->where('teacher_user_id', $user->id)
                    ->orWhereHas('schoolClass', $ownClass)
                    ->when($section === 'overview', fn (Builder $allowed) => $allowed->orWhereHas('schoolClass.students', $classForCoach))),
            });
            $query->whereHas('assessmentSubjects', $scope)->with([
                'academicYear',
                'assessmentSubjects' => fn ($components) => $scope($components->getQuery())->with(['schoolClass' => $withCoachFlag]),
            ]);
        }

        $periods = $query->orderByDesc('starts_on')->orderByDesc('id')->paginateForDisplay()->withQueryString();

        return response()->view('reports.exam-report.index', [
            'periods' => $periods, 'type' => $type, 'types' => AssessmentType::cases(), 'controls' => $this->grades->controls(),
            'years' => AcademicYear::query()->orderByDesc('name')->get(['id', 'name']), 'year' => $year, 'semester' => $semester,
            'section' => $section, 'sections' => $sections, 'useYearClasses' => $useYearClasses,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, AssessmentPeriod $assessmentPeriod, SchoolClass $schoolClass, ReportProgress $history): Response
    {
        $user = $request->user();
        $input = $request->validate([
            'component' => 'nullable|integer|min:1',
            'section' => 'nullable|in:overview,entry,objectives,saved,descriptions,status,statistics,progress,mapping',
            'student_id' => 'nullable|integer|min:1',
            'q' => 'nullable|string|max:100',
        ]);
        $section = $input['section'] ?? 'overview';
        $canConfigure = $this->grades->canConfigure($user);
        abort_if($section === 'mapping' && ! $canConfigure, 403);
        $canPrint = $this->access->canPrint($user, $schoolClass);
        $teacherId = (! $canPrint || ($user->role === UserRole::Teacher && in_array($section, ['entry', 'objectives'], true)))
            ? $user->id : null;
        $subjectOptions = $assessmentPeriod->assessmentSubjects()->where('school_class_id', $schoolClass->id)
            ->when($teacherId, fn ($subjects) => $subjects->where('teacher_user_id', $teacherId))
            ->with('subject')->get()->sortBy('subject.name');
        $subjectId = isset($input['component']) ? (int) $input['component'] : null;
        if (in_array($section, ['entry', 'objectives', 'descriptions'], true)) {
            $subjectId ??= $subjectOptions->first()?->id;
        }

        $report = $this->grades->build($assessmentPeriod, $schoolClass, $teacherId, $subjectId);
        $search = $input['q'] ?? '';
        if ($search !== '') {
            $report['rows'] = $report['rows']->filter(fn (array $row) => collect(
                $row['student']->only(['full_name', 'student_number', 'nisn']),
            )->contains(fn ($value) => str_contains(mb_strtolower((string) $value), mb_strtolower($search))));
        }

        $studentId = $section === 'progress' && isset($input['student_id']) ? (int) $input['student_id'] : null;
        $students = $section === 'progress' ? $report['rows']->pluck('student') : collect();
        abort_if($studentId && ! $students->contains('id', $studentId), 404);
        $progress = $section === 'progress'
            ? $history->periods($schoolClass, $teacherId, $studentId, $subjectOptions->firstWhere('id', $subjectId)?->subject_id)
            : collect();

        return response()->view('reports.exam-report.show', [
            ...$report, 'subjectOptions' => $subjectOptions, 'subjectId' => $subjectId, 'section' => $section, 'search' => $search,
            'learningObjectives' => $subjectId && in_array($section, ['overview', 'entry', 'objectives'], true)
                ? $this->objectives->catalog($report['subjects']->first()) : [],
            'canPrint' => $canPrint, 'canConfigure' => $canConfigure,
            'students' => $students, 'studentId' => $studentId, 'progress' => $progress,
            'entryEnabled' => (bool) $this->grades->controls()->get($assessmentPeriod->type->value),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function updateControls(Request $request): RedirectResponse
    {
        abort_unless($request->user()->role === UserRole::SuperAdmin, 403);
        $types = $request->validate([
            'types' => ['required', 'array:ats,aas,aat,uub,other'],
            'types.*' => 'boolean',
        ])['types'];
        DB::transaction(function () use ($types): void {
            foreach (AssessmentType::cases() as $type) {
                if (array_key_exists($type->value, $types)) {
                    DB::table('exam_report_controls')->where('assessment_type', $type->value)
                        ->update(['grade_entry_enabled' => $types[$type->value]]);
                }
            }
        }, 3);

        return back()->with('status', 'Akses pengisian nilai rapor diperbarui.');
    }

    public function updateMapping(Request $request, AssessmentPeriod $assessmentPeriod, SchoolClass $schoolClass): RedirectResponse
    {
        abort_unless($this->grades->canConfigure($request->user()), 403);
        abort_unless($assessmentPeriod->academic_year_id === $schoolClass->academic_year_id, 404);
        $data = $request->validate(['groups' => 'required|array', 'groups.*' => 'nullable|string|max:100'])['groups'];

        DB::transaction(function () use ($assessmentPeriod, $schoolClass, $data): void {
            $period = AssessmentPeriod::query()->lockForUpdate()->findOrFail($assessmentPeriod->id);
            $components = $period->assessmentSubjects()->where('school_class_id', $schoolClass->id)
                ->whereIn('id', array_keys($data))->lockForUpdate()->get();
            abort_unless($components->count() === count($data) && $components->every(fn ($component) => array_key_exists($component->id, $data)), 404);
            foreach ($components as $component) {
                $component->forceFill(['report_group' => $data[$component->id]])->save();
            }
        }, 3);

        return back()->with('status', 'Pemetaan mapel rapor kelas disimpan.');
    }

    public function updateGroup(Request $request, AssessmentSubject $assessmentSubject): RedirectResponse
    {
        abort_unless($this->grades->canConfigure($request->user()), 403);
        $data = $request->validate(['report_group' => 'nullable|string|max:100']);
        AssessmentSubject::query()->where('assessment_period_id', $assessmentSubject->assessment_period_id)
            ->where('subject_id', $assessmentSubject->subject_id)
            ->update(['report_group' => $data['report_group'] ?? null]);

        return back()->with('status', 'Kelompok mata pelajaran disimpan untuk semua kelas pada periode ini.');
    }

    public function updateObjective(
        Request $request,
        AssessmentSubject $assessmentSubject,
        MidtermReportEntryController $ats,
        MidtermReportService $reports,
        StudentSpreadsheetService $spreadsheets,
    ): RedirectResponse {
        abort_unless($this->access->canManageLearningObjective($request->user(), $assessmentSubject), 403);
        $isAts = $assessmentSubject->assessmentPeriod->type === AssessmentType::ATS;
        $limit = $isAts ? 4000 : 12000;
        $data = $request->validate([
            'learning_objective' => ['required_without:tp_file', 'nullable', 'string', 'max:'.$limit],
            'tp_file' => ['nullable', 'file', 'mimes:xlsx,csv', 'extensions:xlsx,csv', 'max:512'],
            'import_mode' => ['nullable', Rule::in(['append', 'replace'])],
        ]);
        $objective = isset($data['tp_file'])
            ? $this->importObjectives($request, $spreadsheets, $limit)
            : $data['learning_objective'];

        $append = isset($data['tp_file']) && ($data['import_mode'] ?? 'replace') === 'append';
        if ($isAts) {
            if ($append) {
                $objective = implode("\n", $reports->objectives($assessmentSubject->learning_objective."\n".$objective));
            }
            $request->merge(['learning_objective' => $objective]);

            return $ats->updateLearningObjective($request, $assessmentSubject, $this->access, $reports);
        }

        DB::transaction(function () use ($request, $assessmentSubject, $objective, $append, $reports, $limit): void {
            $period = AssessmentPeriod::query()->lockForUpdate()->findOrFail($assessmentSubject->assessment_period_id);
            $locked = AssessmentSubject::query()->where('assessment_period_id', $period->id)->lockForUpdate()->findOrFail($assessmentSubject->id);
            abort_unless($this->access->canManageLearningObjective($request->user(), $locked), 403);
            $locked->setRelation('assessmentPeriod', $period);
            if ($append) {
                $combined = implode("\n", $this->objectives->catalog($locked))."\n".$objective;
                $objective = implode("\n", $reports->objectives($combined));
            }
            if (mb_strlen($objective) > $limit) {
                throw ValidationException::withMessages(['tp_file' => 'Daftar TP gabungan melebihi batas '.$limit.' karakter.']);
            }
            $this->objectives->save($locked, $objective);
        }, 3);

        return back()->with('status', 'Tujuan pembelajaran disimpan.');
    }

    public function objectiveTemplate(Request $request, AssessmentSubject $assessmentSubject, StudentSpreadsheetService $spreadsheets): BinaryFileResponse
    {
        abort_unless($this->access->canManageLearningObjective($request->user(), $assessmentSubject), 403);
        $path = $spreadsheets->createMultiSheetWorkbook([[
            'name' => 'Tujuan Pembelajaran', 'headers' => ['Tujuan Pembelajaran'], 'rows' => [], 'widths' => [75],
        ]]);

        return response()->download($path, 'template-tujuan-pembelajaran.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    private function importObjectives(Request $request, StudentSpreadsheetService $spreadsheets, int $limit): string
    {
        $file = $request->file('tp_file');
        $invalid = fn () => ValidationException::withMessages([
            'tp_file' => 'File belum bisa dibaca. Gunakan template dengan kolom Tujuan Pembelajaran dan satu TP per baris.',
        ]);
        try {
            $rows = $spreadsheets->readTable($file, columnLimit: 12, expandedByteLimit: 4 * 1024 * 1024);
        } catch (Throwable) {
            throw $invalid();
        }
        $objective = collect($rows)->pluck('tujuan_pembelajaran')->filter(fn ($value) => filled($value))
            ->uniqueStrict()->implode("\n");
        if ($objective === '' || mb_strlen($objective) > $limit) {
            throw ValidationException::withMessages(['tp_file' => 'Isi daftar TP pada template dengan panjang total maksimal '.$limit.' karakter.']);
        }

        return $objective;
    }

    public function updateGrade(Request $request, AssessmentSubject $assessmentSubject, Student $student): RedirectResponse
    {
        $data = $request->validate([
            'action' => 'required|in:adjust,restore',
            'score' => 'exclude_if:action,restore|required|numeric|between:0,100',
            'description' => 'exclude_if:action,restore|nullable|string|max:1500',
            'competencies_present' => 'exclude_if:action,restore|sometimes|boolean',
            'optimal_objectives' => 'exclude_if:action,restore|sometimes|list|max:30',
            'optimal_objectives.*' => ['string', 'distinct', 'regex:/^[a-f0-9]{64}$/'],
            'support_objectives' => 'exclude_if:action,restore|sometimes|list|max:30',
            'support_objectives.*' => ['string', 'distinct', 'regex:/^[a-f0-9]{64}$/'],
            'reason' => 'required|string|max:500',
        ]);
        $this->grades->adjust($assessmentSubject, $student, $request->user(), $data);

        return back()->with('status', 'Nilai rapor disimpan.');
    }

    public function history(Request $request, AssessmentSubject $assessmentSubject, Student $student): Response
    {
        $assessmentSubject->loadMissing(['schoolClass', 'subject']);
        abort_unless($student->school_class_id === $assessmentSubject->school_class_id, 404);
        abort_unless($this->access->canPrint($request->user(), $assessmentSubject->schoolClass)
            || $this->access->canManageLearningObjective($request->user(), $assessmentSubject), 403);
        $changes = DB::table('exam_report_grade_changes')
            ->where('assessment_subject_id', $assessmentSubject->id)->where('student_id', $student->id)
            ->orderByDesc('id')->paginate(20);

        return response()->view('reports.exam-report.history', compact('assessmentSubject', 'student', 'changes'))
            ->header('Cache-Control', 'private, no-store');
    }
}
