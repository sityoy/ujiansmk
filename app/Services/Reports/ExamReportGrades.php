<?php

namespace App\Services\Reports;

use App\Enums\AssessmentType;
use App\Enums\AttemptStatus;
use App\Enums\UserRole;
use App\Models\AssessmentPeriod;
use App\Models\AssessmentSubject;
use App\Models\ExamAttempt;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExamReportGrades
{
    public function __construct(private readonly ExamReportObjectives $objectives) {}

    public function controls(): Collection
    {
        return DB::table('exam_report_controls')->pluck('grade_entry_enabled', 'assessment_type');
    }

    public function assertEntryEnabled(AssessmentType $type): void
    {
        $enabled = DB::table('exam_report_controls')->where('assessment_type', $type->value)
            ->lockForUpdate()->value('grade_entry_enabled');
        if (! $enabled) {
            throw ValidationException::withMessages(['score' => 'Pengisian dan perubahan nilai rapor '.$type->label().' dinonaktifkan oleh Super Admin.']);
        }
    }

    public function build(AssessmentPeriod $period, SchoolClass $class, ?int $teacherId = null, ?int $subjectId = null, ?int $studentId = null, bool $includeInactive = false): array
    {
        abort_unless($period->academic_year_id === $class->academic_year_id, 404);
        $subjects = $period->assessmentSubjects()->where('school_class_id', $class->id)
            ->when($teacherId, fn (Builder $query) => $query->where('teacher_user_id', $teacherId))
            ->when($subjectId, fn (Builder $query) => $query->whereKey($subjectId))
            ->with(['subject', 'teacher'])
            ->get()
            ->sortBy(fn (AssessmentSubject $item) => [strtolower($item->report_group ?? 'Umum'), strtolower($item->subject->name)])
            ->values();
        abort_if($subjects->isEmpty(), 404);

        $students = Student::query()->where('school_class_id', $class->id)
            ->when(! $includeInactive, fn (Builder $query) => $query->where('is_active', true))
            ->when($studentId, fn (Builder $query) => $query->whereKey($studentId))
            ->orderBy('full_name')->orderBy('id')->get();
        abort_if($studentId && $students->isEmpty(), 404);

        $subjectIds = $subjects->modelKeys();
        $studentIds = $students->modelKeys();
        $exams = $this->originalAttempts($subjectIds, $studentIds)->get()
            ->keyBy(fn (ExamAttempt $attempt) => $this->key($attempt->assignment->assessment_subject_id, $attempt->assignment->student_id));
        $adjusted = DB::table('exam_report_grades')->whereIn('assessment_subject_id', $subjectIds)
            ->whereIn('student_id', $studentIds)->get()
            ->keyBy(fn ($grade) => $this->key($grade->assessment_subject_id, $grade->student_id));
        $ats = $period->type === AssessmentType::ATS
            ? DB::table('midterm_subject_results')->whereIn('assessment_subject_id', $subjectIds)
                ->whereIn('student_id', $studentIds)->get()
                ->keyBy(fn ($grade) => $this->key($grade->assessment_subject_id, $grade->student_id))
            : collect();

        $rows = $students->map(function (Student $student) use ($subjects, $exams, $adjusted, $ats): array {
            $grades = $subjects->mapWithKeys(function (AssessmentSubject $subject) use ($student, $exams, $adjusted, $ats): array {
                $key = $this->key($subject->id, $student->id);
                $exam = $exams->get($key);
                $manual = $adjusted->get($key);
                $grade = $manual ?? $ats->get($key);
                $original = $exam?->score;
                $final = $grade?->score ?? $original;

                return [$subject->id => [
                    'original' => $original,
                    'final' => $final,
                    'adjusted' => $manual !== null,
                    'optimal_objectives' => json_decode($manual?->optimal_objectives ?? '[]', true),
                    'support_objectives' => json_decode($manual?->support_objectives ?? '[]', true),
                    'competency_description' => $grade?->description,
                    'description' => $grade?->description ?: ($final !== null
                        ? 'Nilai tersedia'
                        : ($exam ? 'Menunggu koreksi' : 'Belum ada nilai ujian')),
                ]];
            });
            $finalGrades = $grades->pluck('final')->filter(fn ($value) => $value !== null);
            $examGrades = $grades->pluck('original')->filter(fn ($value) => $value !== null);

            return [
                'student' => $student,
                'grades' => $grades,
                'exam_average' => $examGrades->isEmpty() ? null : round($examGrades->avg(), 2),
                'average' => $finalGrades->isEmpty() ? null : round($finalGrades->avg(), 2),
                'complete' => $finalGrades->count() === $subjects->count(),
            ];
        });

        return ['period' => $period, 'schoolClass' => $class, 'subjects' => $subjects, 'rows' => $rows];
    }

    public function adjust(AssessmentSubject $subject, Student $student, User $user, array $input): void
    {
        DB::transaction(function () use ($subject, $student, $user, $input): void {
            $period = AssessmentPeriod::query()->lockForUpdate()->findOrFail($subject->assessment_period_id);
            $locked = AssessmentSubject::query()->where('assessment_period_id', $period->id)->lockForUpdate()->findOrFail($subject->id);
            $locked->load('assessmentPeriod', 'schoolClass');
            abort_unless($locked->schoolClass->academic_year_id === $locked->assessmentPeriod->academic_year_id, 404);
            abort_unless(app(MidtermReportAccess::class)->canManageLearningObjective($user, $locked)
                || $this->canConfigure($user), 403);
            $student = Student::query()->where('school_class_id', $locked->school_class_id)
                ->where('is_active', true)->lockForUpdate()->findOrFail($student->id);
            $this->assertEntryEnabled($locked->assessmentPeriod->type);

            $key = ['assessment_subject_id' => $locked->id, 'student_id' => $student->id];
            $current = DB::table('exam_report_grades')->where($key)->first();
            $restore = $input['action'] === 'restore';
            $exam = $this->originalAttempts([$locked->id], [$student->id])->first();
            $ats = $locked->assessmentPeriod->type === AssessmentType::ATS
                ? DB::table('midterm_subject_results')->where($key)->first() : null;
            $original = $exam?->score;
            $priorScore = $current?->score ?? $ats?->score ?? $original;
            $priorDescription = $current ? $current->description : $ats?->description;
            $savedOptimal = json_decode($current?->optimal_objectives ?? '[]', true);
            $savedSupport = json_decode($current?->support_objectives ?? '[]', true);
            [$optimal, $support] = [$savedOptimal, $savedSupport];
            if (! $restore && ($input['competencies_present'] ?? false)) {
                [$optimal, $support] = $this->objectives->evaluate($locked, $input, $savedOptimal, $savedSupport);
            }
            $score = $restore ? ($ats?->score ?? $original) : round((float) $input['score'], 2);
            $description = $restore ? $ats?->description : $this->objectives->description($optimal, $support);
            if (! $restore && $description === null && $savedOptimal === [] && $savedSupport === []) {
                $description = $input['description'] ?? $priorDescription;
            }
            if ($restore && ! $current) {
                return;
            }
            if (! $restore && $current && (float) $current->score === (float) $score && $current->description === $description && $optimal === $savedOptimal && $support === $savedSupport) {
                return;
            }

            if ($restore) {
                DB::table('exam_report_grades')->where($key)->delete();
            } else {
                DB::table('exam_report_grades')->updateOrInsert($key, [
                    'score' => $score, 'description' => $description,
                    'optimal_objectives' => json_encode($optimal, JSON_THROW_ON_ERROR),
                    'support_objectives' => json_encode($support, JSON_THROW_ON_ERROR),
                    'created_at' => $current?->created_at ?? now(), 'updated_at' => now(),
                ]);
            }
            $this->recordChange($locked, $student->id, $user, $priorScore, $score, $original, $priorDescription, $description, $input['reason']);
        }, 3);
    }

    public function recordChange(AssessmentSubject $subject, int $studentId, User $user, mixed $previous, mixed $next, mixed $original, ?string $before, ?string $after, string $reason): void
    {
        DB::table('exam_report_grade_changes')->insert([
            'assessment_subject_id' => $subject->id, 'student_id' => $studentId,
            'user_id' => $user->id, 'actor_name' => $user->name,
            'previous_score' => $previous, 'new_score' => $next, 'exam_score' => $original,
            'previous_description' => $before, 'new_description' => $after,
            'reason' => $reason, 'created_at' => now(),
        ]);
    }

    public function canConfigure(User $user): bool
    {
        return in_array($user->role, [UserRole::SuperAdmin, UserRole::Committee, UserRole::Principal], true);
    }

    private function originalAttempts(array $subjectIds, array $studentIds): Builder
    {
        return ExamAttempt::query()
            ->whereHas('assignment', fn (Builder $query) => $query
                ->whereIn('assessment_subject_id', $subjectIds)->whereIn('student_id', $studentIds))
            ->whereIn('status', [AttemptStatus::Submitted, AttemptStatus::Terminated])
            ->with('assignment:id,assessment_subject_id,student_id');
    }

    private function key(int $subjectId, int $studentId): string
    {
        return $subjectId.':'.$studentId;
    }
}
