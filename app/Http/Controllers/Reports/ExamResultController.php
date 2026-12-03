<?php

namespace App\Http\Controllers\Reports;

use App\Enums\AssessmentType;
use App\Enums\AttemptStatus;
use App\Enums\ExamQuestionType;
use App\Enums\PeriodStatus;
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
use App\Services\Exams\ExamScoreCalculator;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ExamResultController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'type' => ['nullable', Rule::enum(AssessmentType::class)],
            'status' => ['nullable', Rule::enum(PeriodStatus::class)],
            'subject_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $user = $request->user();
        $subjectId = $filters['subject_id'] ?? null;
        $components = fn (Builder $query) => $this->visibleComponents($query, $user)
            ->when($subjectId, fn (Builder $query, $id) => $query->where('subject_id', $id));

        $periods = AssessmentPeriod::query()
            ->when($filters['academic_year_id'] ?? null, fn ($query, $year) => $query->where('academic_year_id', $year))
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($user->role === UserRole::Teacher || $subjectId !== null,
                fn (Builder $query) => $query->whereHas('assessmentSubjects', $components))
            ->with(['academicYear', 'assessmentSubjects' => $components, 'assessmentSubjects.schoolClass'])
            ->latest('ends_on')
            ->paginateForDisplay()
            ->withQueryString();

        $periods->getCollection()->each(function (AssessmentPeriod $period): void {
            $classes = $period->assessmentSubjects
                ->pluck('schoolClass')
                ->filter()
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
        ]);
    }

    public function print(
        Request $request,
        AssessmentPeriod $assessmentPeriod,
        SchoolClass $schoolClass,
        ExamScoreCalculator $calculator,
    ): View {
        $filters = $request->validate(['subject_id' => ['nullable', 'integer', 'min:1']]);
        $subjectId = isset($filters['subject_id']) ? (int) $filters['subject_id'] : null;
        $user = $request->user();

        $options = $this->visibleComponents(AssessmentSubject::query(), $user)
            ->with('subject')
            ->where('assessment_period_id', $assessmentPeriod->id)
            ->where('school_class_id', $schoolClass->id)
            ->get()
            ->sortBy(fn (AssessmentSubject $component) => $component->subject->name)
            ->values();
        $subjects = $subjectId === null ? $options : $options->where('subject_id', $subjectId)->values();

        abort_if($subjects->isEmpty(), $user->role === UserRole::Teacher ? 403 : 404);
        $subjects->load('questions:id,assessment_subject_id,question_type,points');

        $students = Student::query()
            ->where('school_class_id', $schoolClass->id)
            ->where('is_active', true)
            ->orderBy('full_name')
            ->get();

        $subjectsById = $subjects->keyBy('id');
        $attempts = ExamAttempt::query()
            ->with(['assignment', 'answers:id,exam_attempt_id,exam_question_id,is_correct,points_awarded'])
            ->where(fn ($query) => $query->where('status', AttemptStatus::Submitted)
                ->orWhere(fn ($terminated) => $terminated->where('status', AttemptStatus::Terminated)->whereNotNull('score')))
            ->whereHas('assignment', fn ($query) => $query->whereIn('assessment_subject_id', $subjectsById->keys())
                ->whereIn('student_id', $students->modelKeys()))
            ->get();

        $componentsBySubject = [];
        $results = [];
        foreach ($attempts as $attempt) {
            $subject = $subjectsById->get($attempt->assignment->assessment_subject_id);
            $answers = $attempt->answers->keyBy('exam_question_id');
            $final = $attempt->reportableScore();
            $components = $calculator->componentScores(
                $subject->questions,
                $answers,
                $attempt->manual_score === null ? null : (float) $attempt->manual_score,
                $final === null ? null : (float) $final,
                legacy: ! $attempt->uses_point_sum && $final !== null,
            );
            $componentsBySubject[$subject->id] = ($componentsBySubject[$subject->id] ?? []) + $components;
            $results[$attempt->assignment->student_id][$subject->id] = [
                'components' => $components,
                'final' => $final === null ? null : (float) $final,
            ];
        }

        $rows = $students->map(function (Student $student) use ($subjects, $results): array {
            $studentResults = $results[$student->id] ?? [];
            $availableScores = $subjects->map(fn (AssessmentSubject $subject) => $studentResults[$subject->id]['final'] ?? null)
                ->filter(fn ($score) => $score !== null);

            return [
                'student' => $student,
                'results' => $studentResults,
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

        $subjectGroups = $this->subjectGroups($subjects, $componentsBySubject);

        $school = SchoolProfile::query()->first();

        return view('reports.exam-results.print', [
            'period' => $assessmentPeriod->loadMissing('academicYear'),
            'schoolClass' => $schoolClass->loadMissing('homeroomTeacher'),
            'subjectGroups' => $subjectGroups,
            'subjectOptions' => $options->pluck('subject'),
            'selectedSubject' => $subjectId === null ? null : $subjects->first()->subject,
            'isTeacher' => $user->role === UserRole::Teacher,
            'printColumns' => array_intersect_key($this->scoreColumnLabels(), array_replace(...array_column($subjectGroups, 'columns'))),
            'rows' => $rows,
            'school' => $school,
            'letterheadData' => SchoolProfile::letterheadData($school),
        ]);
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
        return $query->when($user->role === UserRole::Teacher,
            fn (Builder $query) => $query->where('teacher_user_id', $user->id));
    }
}
