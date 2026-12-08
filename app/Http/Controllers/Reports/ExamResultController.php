<?php

namespace App\Http\Controllers\Reports;

use App\Enums\AssessmentType;
use App\Enums\AssignmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\ExamQuestionType;
use App\Enums\PeriodStatus;
use App\Enums\SessionStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\AssessmentPeriod;
use App\Models\AssessmentSubject;
use App\Models\ExamAttempt;
use App\Models\SchoolClass;
use App\Models\SchoolProfile;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\Reports\ExamResultFiles;
use App\Services\Exams\ExamScoreCalculator;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ExamResultController extends Controller
{
    private const CLASS_SCOPED_ROLES = [UserRole::Teacher, UserRole::Proctor];

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'type' => ['nullable', Rule::enum(AssessmentType::class)],
            'status' => ['nullable', Rule::enum(PeriodStatus::class)],
            'subject_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $user = $request->user();
        $subjectId = isset($filters['subject_id']) ? (int) $filters['subject_id'] : null;
        $components = fn (Builder $query) => $this->visibleComponents($query, $user)
            ->when($subjectId, fn (Builder $query, $id) => $query->where('subject_id', $id));

        $periods = AssessmentPeriod::query()
            ->when($filters['academic_year_id'] ?? null, fn ($query, $year) => $query->where('academic_year_id', $year))
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->whereHas('assessmentSubjects', $components)
            ->with(['academicYear', 'assessmentSubjects' => $components, 'assessmentSubjects.schoolClass'])
            ->latest('ends_on')
            ->paginateForDisplay()
            ->withQueryString();

        $periods->getCollection()->each(function (AssessmentPeriod $period): void {
            $classes = $period->assessmentSubjects
                ->pluck('schoolClass')
                ->filter(fn (?SchoolClass $class) => $class?->academic_year_id === $period->academic_year_id)
                ->unique('id')
                ->sortBy('name');
            $period->setRelation('accessibleClasses', $classes->values());
        });

        return view('reports.exam-results.index', [
            'periods' => $periods,
            'academicYears' => AcademicYear::query()->orderByDesc('starts_on')->get(),
            'subjectOptions' => Subject::query()
                ->whereHas('assessmentSubjects', fn (Builder $query) => $this->visibleComponents($query, $user))
                ->orderBy('name')->get(['id', 'name']),
            'assessmentTypes' => AssessmentType::cases(),
            'periodStatuses' => PeriodStatus::cases(),
            'filters' => $filters,
            'canExportAll' => $user->role !== UserRole::Proctor,
        ]);
    }

    public function print(Request $request, AssessmentPeriod $assessmentPeriod, SchoolClass $schoolClass): View|RedirectResponse
    {
        $subjectId = $this->selectedSubjectId($request);
        $filters = $request->validate(['class_id' => ['nullable', 'integer', 'min:1']]);
        $user = $request->user();

        if (isset($filters['class_id']) && (int) $filters['class_id'] !== $schoolClass->id) {
            $classId = (int) $filters['class_id'];
            $class = $this->classesForPeriod($assessmentPeriod, $user, null)->firstWhere('id', $classId);
            abort_if($class === null, in_array($user->role, self::CLASS_SCOPED_ROLES, true) ? 403 : 404);

            if ($subjectId !== null && ! $this->visibleComponents($assessmentPeriod->assessmentSubjects()->getQuery(), $user)
                ->where('school_class_id', $classId)->where('subject_id', $subjectId)->exists()) {
                $subjectId = null;
            }

            return redirect()->route('reports.exam-results.print', [$assessmentPeriod, $class, 'subject_id' => $subjectId]);
        }

        $data = $this->classReport($user, $assessmentPeriod, $schoolClass, $subjectId, includeDetails: true);
        $data['classOptions'] = $this->classesForPeriod($assessmentPeriod, $user, null);

        return view('reports.exam-results.print', $data + $this->printContext());
    }

    public function printAll(Request $request, AssessmentPeriod $assessmentPeriod): View
    {
        $subjectId = $this->selectedSubjectId($request);
        $user = $request->user();
        $reports = $this->classesForPeriod($assessmentPeriod, $user, $subjectId)
            ->map(fn (SchoolClass $class) => $this->classReport($user, $assessmentPeriod, $class, $subjectId, includeDetails: true));

        return view('reports.exam-results.print-all', [
            'period' => $assessmentPeriod->loadMissing('academicYear'),
            'reports' => $reports,
        ] + $this->printContext());
    }

    public function download(Request $request, AssessmentPeriod $assessmentPeriod, ExamResultFiles $files): BinaryFileResponse
    {
        $subjectId = $this->selectedSubjectId($request);
        $user = $request->user();
        $classes = $this->classesForPeriod($assessmentPeriod, $user, $subjectId);
        $reports = $classes->lazy()
            ->map(fn (SchoolClass $class) => $this->classReport($user, $assessmentPeriod, $class, $subjectId));

        return $files->download($assessmentPeriod, $reports);
    }

    private function selectedSubjectId(Request $request): ?int
    {
        $filters = $request->validate(['subject_id' => ['nullable', 'integer', 'min:1']]);

        return isset($filters['subject_id']) ? (int) $filters['subject_id'] : null;
    }

    private function classesForPeriod(AssessmentPeriod $period, User $user, ?int $subjectId): Collection
    {
        $classes = $this->visibleComponents($period->assessmentSubjects()->getQuery(), $user)
            ->when($subjectId, fn (Builder $query, $id) => $query->where('subject_id', $id))
            ->whereHas('schoolClass', fn (Builder $query) => $query->where('academic_year_id', $period->academic_year_id))
            ->with('schoolClass')
            ->get()
            ->pluck('schoolClass')
            ->unique('id')
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
        abort_if($classes->isEmpty(), in_array($user->role, self::CLASS_SCOPED_ROLES, true) ? 403 : 404);

        return $classes;
    }

    private function classReport(User $user, AssessmentPeriod $assessmentPeriod, SchoolClass $schoolClass, ?int $subjectId, bool $includeDetails = false): array
    {
        abort_unless($schoolClass->academic_year_id === $assessmentPeriod->academic_year_id, 404);

        $options = $this->visibleComponents(AssessmentSubject::query(), $user)
            ->with('subject')
            ->where('assessment_period_id', $assessmentPeriod->id)
            ->where('school_class_id', $schoolClass->id)
            ->get()
            ->sortBy(fn (AssessmentSubject $component) => $component->subject->name)
            ->values();
        $subjects = $subjectId === null ? $options : $options->where('subject_id', $subjectId)->values();

        abort_if($subjects->isEmpty(), in_array($user->role, self::CLASS_SCOPED_ROLES, true) ? 403 : 404);

        if ($includeDetails) {
            $subjects->load('questions:id,assessment_subject_id,question_type,points');
            $calculator = app(ExamScoreCalculator::class);
        }

        $students = Student::query()
            ->where('school_class_id', $schoolClass->id)
            ->participantsInPeriod($assessmentPeriod)
            ->where('is_active', true)
            ->orderBy('full_name')
            ->get();

        $subjectsById = $subjects->keyBy('id');
        $attempts = ExamAttempt::query()
            ->with('assignment')
            ->when($includeDetails, fn ($query) => $query->with('answers:id,exam_attempt_id,exam_question_id,is_correct,points_awarded'))
            ->where(fn ($query) => $query->where('status', AttemptStatus::Submitted)
                ->orWhere(fn ($terminated) => $terminated->where('status', AttemptStatus::Terminated)->whereNotNull('score')))
            ->whereHas('assignment', fn ($query) => $query->whereIn('assessment_subject_id', $subjectsById->keys())
                ->whereIn('student_id', $students->modelKeys())
                ->where('status', '!=', AssignmentStatus::Cancelled)
                ->matchesSessionComponent())
            ->orderBy('id')
            ->get();

        $componentsBySubject = [];
        $results = [];
        foreach ($attempts as $attempt) {
            $subject = $subjectsById->get($attempt->assignment->assessment_subject_id);
            $final = $attempt->reportableScore();
            $components = [];
            if ($includeDetails) {
                $components = $calculator->componentScores(
                    $subject->questions,
                    $attempt->answers->keyBy('exam_question_id'),
                    $attempt->manual_score === null ? null : (float) $attempt->manual_score,
                    $final === null ? null : (float) $final,
                    legacy: ! $attempt->uses_point_sum && $final !== null,
                );
                $componentsBySubject[$subject->id] = ($componentsBySubject[$subject->id] ?? []) + $components;
            }
            $results[$attempt->assignment->student_id][$subject->id] = [
                'components' => $components,
                'final' => $final === null ? null : (float) $final,
            ];
        }

        $rows = $students->map(function (Student $student) use ($subjects, $results): array {
            $studentResults = $results[$student->id] ?? [];
            $scores = $subjects->mapWithKeys(fn (AssessmentSubject $subject) => [$subject->id => $studentResults[$subject->id]['final'] ?? null]);
            $availableScores = $scores->filter(fn ($score) => $score !== null);

            return [
                'student' => $student,
                'results' => $studentResults,
                'scores' => $scores,
                'average' => $availableScores->isEmpty() ? null : round($availableScores->avg(), 2),
                'scored_subjects' => $availableScores->count(),
                'subject_count' => $subjects->count(),
                'complete' => $availableScores->count() === $subjects->count(),
                'rank' => null,
            ];
        });

        $ranked = $rows->filter(fn (array $row): bool => $row['complete'])
            ->sortByDesc('average')
            ->values();
        $previousAverage = null;
        $previousRank = 0;
        $rankByStudent = [];
        foreach ($ranked as $index => $row) {
            $rank = $previousAverage !== null && $row['average'] === $previousAverage
                ? $previousRank
                : $index + 1;
            $rankByStudent[$row['student']->id] = $rank;
            $previousAverage = $row['average'];
            $previousRank = $rank;
        }
        $rows = $rows->map(function (array $row) use ($rankByStudent): array {
            $row['rank'] = $rankByStudent[$row['student']->id] ?? null;

            return $row;
        });

        $subjectGroups = $includeDetails ? $this->subjectGroups($subjects, $componentsBySubject) : [];

        return [
            'period' => $assessmentPeriod->loadMissing('academicYear'),
            'filename' => 'hasil-ujian-'.Str::slug($assessmentPeriod->code).'-'.Str::slug($schoolClass->name).'-'.$schoolClass->id
                .($subjectId === null ? '' : '-mapel-'.$subjectId),
            'schoolClass' => $schoolClass->loadMissing('homeroomTeacher'),
            'subjectGroups' => $subjectGroups,
            'subjects' => $subjects,
            'subjectOptions' => $options->pluck('subject'),
            'selectedSubject' => $subjectId === null ? null : $subjects->first()->subject,
            'isTeacher' => $user->role === UserRole::Teacher,
            'printColumns' => array_intersect_key($this->scoreColumnLabels(), array_replace([], ...array_column($subjectGroups, 'columns'))),
            'rows' => $rows,
        ];
    }

    private function printContext(): array
    {
        $school = SchoolProfile::query()->first();

        return [
            'school' => $school,
            'letterheadData' => SchoolProfile::letterheadData($school),
            'scoreNote' => 'Rata-rata memakai nilai akhir yang tersedia pada rekap ini. Peringkat muncul setelah nilai akhir semua mapel yang ditampilkan lengkap.',
        ];
    }

    private function subjectGroups(Collection $subjects, array $componentsBySubject): array
    {
        $labels = $this->scoreColumnLabels();

        return $subjects->map(function (AssessmentSubject $subject) use ($labels, $componentsBySubject): array {
            $types = $subject->questions->map(fn ($question) => $question->question_type->value)->all();
            $columns = array_intersect_key($labels, array_fill_keys($types, true) + ($componentsBySubject[$subject->id] ?? []));
            $columns['final'] = 'Nilai Akhir';

            return ['subject' => $subject, 'columns' => $columns];
        })->all();
    }

    private function scoreColumnLabels(): array
    {
        return [
            ExamQuestionType::MultipleChoice->value => 'PG',
            ExamQuestionType::ShortAnswer->value => 'Isian Singkat',
            ExamQuestionType::Essay->value => 'Esai',
            ExamScoreCalculator::COMBINED_WRITTEN => 'Nilai Tertulis Gabungan',
        ];
    }

    private function visibleComponents(Builder $query, User $user): Builder
    {
        return $query
            ->when($user->role === UserRole::Teacher, fn (Builder $components) => $components->where('teacher_user_id', $user->id))
            ->when($user->role === UserRole::Proctor, fn (Builder $components) => $components->whereHas('examSessions',
                fn (Builder $sessions) => $sessions->where('status', '!=', SessionStatus::Draft)));
    }
}
