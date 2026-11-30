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
use App\Services\Exams\ExamGradingService;
use App\Services\Exams\ExamScoreCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ExamGradingController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'assessment_period_id' => ['nullable', 'integer', 'exists:assessment_periods,id'],
            'type' => ['nullable', Rule::enum(AssessmentType::class)],
            'school_class_id' => ['nullable', 'integer', 'exists:school_classes,id'],
            'grading_status' => ['nullable', Rule::in(array_map(fn (GradingStatus $status): string => $status->value, GradingStatus::cases()))],
        ]);

        $attempts = ExamAttempt::query()
            ->with([
                'assignment.student',
                'assignment.assessmentSubject.subject',
                'assignment.assessmentSubject.schoolClass',
                'assignment.assessmentSubject.teacher',
                'assignment.assessmentSubject.assessmentPeriod.academicYear',
            ])
            ->where('status', AttemptStatus::Submitted)
            ->when($filters['academic_year_id'] ?? null, fn ($query, $year) => $query
                ->whereHas('assignment.assessmentSubject.assessmentPeriod', fn ($period) => $period->where('academic_year_id', $year)))
            ->when($filters['assessment_period_id'] ?? null, fn ($query, $period) => $query
                ->whereHas('assignment.assessmentSubject', fn ($component) => $component->where('assessment_period_id', $period)))
            ->when($filters['type'] ?? null, fn ($query, $type) => $query
                ->whereHas('assignment.assessmentSubject.assessmentPeriod', fn ($period) => $period->where('type', $type)))
            ->when($filters['school_class_id'] ?? null, fn ($query, $class) => $query
                ->whereHas('assignment.assessmentSubject', fn ($component) => $component->where('school_class_id', $class)))
            ->when($filters['grading_status'] ?? null, fn ($query, $status) => $query->where('grading_status', $status));

        if ($request->user()->role === UserRole::Teacher) {
            $attempts->whereHas('assignment.assessmentSubject', fn ($query) => $query
                ->where('teacher_user_id', $request->user()->id));
        }

        $periodOptions = AssessmentPeriod::query()
            ->with('academicYear')
            ->when($request->user()->role === UserRole::Teacher, fn ($query) => $query
                ->whereHas('assessmentSubjects', fn ($component) => $component->where('teacher_user_id', $request->user()->id)))
            ->orderByDesc('starts_on')
            ->get();

        return view('grading.index', [
            'attempts' => $attempts->latest('submitted_at')->paginateForDisplay()->withQueryString(),
            'academicYears' => AcademicYear::query()->orderByDesc('starts_on')->get(),
            'periodOptions' => $periodOptions,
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
        ]);
    }

    public function update(
        Request $request,
        ExamAttempt $attempt,
        ExamGradingService $grading,
        ExamScoreCalculator $calculator,
    ): RedirectResponse|JsonResponse {
        $this->authorizeGrader($request, $attempt);
        $validated = $request->validate([
            'scores' => ['nullable', 'array'],
            'scores.*' => ['nullable', 'numeric', 'min:0'],
            'manual_score' => ['nullable', 'numeric', 'between:0,100', 'required_without:scores'],
        ]);
        $graded = $grading->grade(
            $attempt,
            $request->user(),
            array_filter($validated['scores'] ?? [], fn ($value): bool => $value !== null && $value !== ''),
            isset($validated['manual_score']) ? (float) $validated['manual_score'] : null,
        );

        $message = $graded->score === null
            ? 'Koreksi disimpan. Nilai akhir dihitung setelah seluruh bagian yang dinilai guru lengkap.'
            : 'Koreksi disimpan dan nilai akhir tersedia di Hasil Ujian.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'score' => $graded->score,
                'components' => $this->componentScores($graded, $calculator),
            ]);
        }

        return redirect()->route('grading.index')->with('status', $message);
    }

    private function componentScores(ExamAttempt $attempt, ExamScoreCalculator $calculator): array
    {
        return $calculator->componentScores(
            $attempt->assignment->assessmentSubject->questions,
            $attempt->answers->keyBy('exam_question_id'),
            $attempt->manual_score === null ? null : (float) $attempt->manual_score,
            $attempt->score === null ? null : (float) $attempt->score,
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
