<?php

namespace App\Http\Controllers;

use App\Enums\AssessmentType;
use App\Enums\AttemptStatus;
use App\Enums\GradingStatus;
use App\Enums\UserRole;
use App\Models\AcademicYear;
use App\Models\AssessmentPeriod;
use App\Models\ExamAttempt;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Services\Exams\ExamGradingService;
use App\Services\Exams\ExamScoreCalculator;
use App\Support\TablePagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ExamGradingController extends Controller
{
    private function filterRules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'assessment_period_id' => ['nullable', 'integer', 'exists:assessment_periods,id'],
            'type' => ['nullable', Rule::enum(AssessmentType::class)],
            'school_class_id' => ['nullable', 'integer', 'exists:school_classes,id'],
            'subject_id' => ['nullable', 'integer', 'exists:subjects,id'],
            'grading_status' => ['nullable', Rule::in(array_map(fn (GradingStatus $status): string => $status->value, GradingStatus::cases()))],
        ];
    }

    public function index(Request $request): View|RedirectResponse
    {
        $filters = $request->validate($this->filterRules());
        $teacherId = $request->user()->role === UserRole::Teacher ? $request->user()->id : null;

        $attempts = ExamAttempt::query()
            ->with([
                'assignment.student',
                'assignment.assessmentSubject.subject',
                'assignment.assessmentSubject.schoolClass',
                'assignment.assessmentSubject.teacher',
                'assignment.assessmentSubject.assessmentPeriod.academicYear',
            ])
            ->where('status', AttemptStatus::Submitted)
            ->when(filled($filters['q'] ?? null), function ($query) use ($filters): void {
                $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']).'%';
                $query->where(function ($match) use ($pattern): void {
                    $match->whereHas('assignment.student', fn ($student) => $student
                        ->whereRaw("full_name LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("student_number LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("nisn LIKE ? ESCAPE '!'", [$pattern]))
                        ->orWhereHas('assignment.assessmentSubject.subject', fn ($subject) => $subject
                            ->whereRaw("name LIKE ? ESCAPE '!'", [$pattern]));
                });
            })
            ->when($filters['academic_year_id'] ?? null, fn ($query, $year) => $query
                ->whereHas('assignment.assessmentSubject.assessmentPeriod', fn ($period) => $period->where('academic_year_id', $year)))
            ->when($filters['assessment_period_id'] ?? null, fn ($query, $period) => $query
                ->whereHas('assignment.assessmentSubject', fn ($component) => $component->where('assessment_period_id', $period)))
            ->when($filters['type'] ?? null, fn ($query, $type) => $query
                ->whereHas('assignment.assessmentSubject.assessmentPeriod', fn ($period) => $period->where('type', $type)))
            ->when($filters['school_class_id'] ?? null, fn ($query, $class) => $query
                ->whereHas('assignment.assessmentSubject', fn ($component) => $component->where('school_class_id', $class)))
            ->when($filters['subject_id'] ?? null, fn ($query, $subject) => $query
                ->whereHas('assignment.assessmentSubject', fn ($component) => $component->where('subject_id', $subject)))
            ->when($filters['grading_status'] ?? null, fn ($query, $status) => $query->where('grading_status', $status));

        if ($teacherId !== null) {
            $attempts->whereHas('assignment.assessmentSubject', fn ($query) => $query
                ->where('teacher_user_id', $teacherId));
        }

        $attempts = $attempts->latest('submitted_at')->orderByDesc('id')->paginateForDisplay();
        if ($attempts->currentPage() > $attempts->lastPage()) {
            return redirect(route('grading.index', $filters + [
                'page' => $attempts->lastPage(),
                'per_page' => TablePagination::selected(),
            ]).'#daftar-koreksi');
        }

        $periodOptions = AssessmentPeriod::query()
            ->with('academicYear')
            ->when($request->user()->role === UserRole::Teacher, fn ($query) => $query
                ->whereHas('assessmentSubjects', fn ($component) => $component->where('teacher_user_id', $request->user()->id)))
            ->orderByDesc('starts_on')
            ->get();

        return view('grading.index', [
            'attempts' => $attempts,
            'academicYears' => AcademicYear::query()->orderByDesc('starts_on')->get(),
            'periodOptions' => $periodOptions,
            'subjectOptions' => Subject::query()->whereHas('assessmentSubjects', fn ($component) => $component
                ->when($teacherId !== null, fn ($query) => $query->where('teacher_user_id', $teacherId)))
                ->orderBy('name')->get(['id', 'code', 'name']),
            'classOptions' => SchoolClass::query()
                ->with('academicYear')
                ->when($request->user()->role === UserRole::Teacher, fn ($query) => $query
                    ->whereHas('assessmentSubjects', fn ($component) => $component->where('teacher_user_id', $request->user()->id)))
                ->orderBy('name')
                ->get(),
            'assessmentTypes' => AssessmentType::cases(),
            'filters' => $filters,
        ]);
    }

    public function show(Request $request, ExamAttempt $attempt, ExamScoreCalculator $calculator): View
    {
        $this->authorizeGrader($request, $attempt);
        $attempt->load(['assignment.student', 'assignment.assessmentSubject.subject',
            'assignment.assessmentSubject.schoolClass', 'assignment.assessmentSubject.questions.context', 'answers']);

        $questions = $attempt->assignment->assessmentSubject->questions;
        $answers = $attempt->answers->keyBy('exam_question_id');

        return view('grading.show', [
            'attempt' => $attempt,
            'questions' => $questions->filter(fn ($question) => $question->question_type->requiresManualGrading()),
            'answers' => $answers,
            'componentScores' => $this->componentScores($attempt, $calculator),
            'manualLimit' => $calculator->manualLimit($questions),
            'returnFilters' => $this->returnFilters($request, $attempt),
            'returnAfterSaving' => $request->user()->role !== UserRole::Teacher,
        ]);
    }

    public function update(
        Request $request,
        ExamAttempt $attempt,
        ExamGradingService $grading,
        ExamScoreCalculator $calculator,
    ): RedirectResponse|JsonResponse {
        $this->authorizeGrader($request, $attempt);
        $returnFilters = $this->returnFilters($request, $attempt);
        $validated = $request->validate([
            'scores' => ['nullable', 'array'],
            'scores.*' => ['nullable', 'numeric', 'decimal:0,2', 'min:0'],
            'manual_score' => ['nullable', 'numeric', 'decimal:0,2', 'between:0,100', 'required_without:scores'],
        ]);
        $graded = $grading->grade(
            $attempt,
            $request->user(),
            array_filter($validated['scores'] ?? [], fn ($value): bool => $value !== null && $value !== ''),
            isset($validated['manual_score']) ? (float) $validated['manual_score'] : null,
        );

        $final = $graded->reportableScore();
        $message = $final === null
            ? 'Koreksi disimpan. Nilai akhir dihitung setelah seluruh bagian yang dinilai guru lengkap.'
            : 'Koreksi disimpan dan nilai akhir tersedia di Hasil Ujian.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'score' => $final,
                'grading_status' => $graded->grading_status->label(),
                'components' => $this->componentScores($graded, $calculator),
            ]);
        }

        return redirect(route('grading.index', $returnFilters).($returnFilters === [] ? '' : '#daftar-koreksi'))
            ->with('status', $message);
    }

    private function returnFilters(Request $request, ExamAttempt $attempt): array
    {
        $filters = $request->validate($this->filterRules() + [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', Rule::in(array_keys(TablePagination::OPTIONS))],
        ]);
        if ($request->user()->role !== UserRole::Teacher) {
            $filters['subject_id'] = $attempt->assignment->assessmentSubject->subject_id;
        }

        return array_filter($filters, fn ($value) => $value !== null && $value !== '');
    }

    private function componentScores(ExamAttempt $attempt, ExamScoreCalculator $calculator): array
    {
        $final = $attempt->reportableScore();

        return $calculator->componentScores(
            $attempt->assignment->assessmentSubject->questions,
            $attempt->answers->keyBy('exam_question_id'),
            $attempt->manual_score === null ? null : (float) $attempt->manual_score,
            $final === null ? null : (float) $final,
            legacy: ! $attempt->uses_point_sum && $final !== null,
        );
    }

    private function authorizeGrader(Request $request, ExamAttempt $attempt): void
    {
        abort_unless($attempt->status === AttemptStatus::Submitted, 404);
        if ($request->user()->role === UserRole::Teacher) {
            $attempt->loadMissing('assignment.assessmentSubject');
            abort_unless($attempt->assignment->assessmentSubject->teacher_user_id === $request->user()->id, 403);
        }
    }
}
