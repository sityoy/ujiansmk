<?php

namespace App\Services\Reports;

use App\Enums\AssessmentType;
use App\Enums\AttemptStatus;
use App\Enums\GradingStatus;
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
                $original = $exam?->reportableScore();
                $final = $grade?->score ?? $original;
                $pending = $exam?->status === AttemptStatus::Submitted
                    && ($exam->grading_status === GradingStatus::Pending || $original === null);

                return [$subject->id => [
                    'original' => $original,
                    'final' => $final,
                    'adjusted' => $manual !== null,
                    'pending' => $pending,
                    'source' => match (true) {
                        $manual !== null => 'Penyesuaian rapor',
                        $grade !== null => 'Entri rapor ATS',
                        $original !== null && $exam->grading_status === GradingStatus::Graded => 'Hasil koreksi CBT',
                        $original !== null => 'Nilai otomatis CBT',
                        $pending => 'Menunggu koreksi',
                        default => 'Belum ada nilai',
                    },
                    'optimal_objectives' => json_decode($manual?->optimal_objectives ?? '[]', true),
                    'support_objectives' => json_decode($manual?->support_objectives ?? '[]', true),
                    'competency_description' => $grade?->description,
                    'description' => $grade?->description ?: ($final !== null
                        ? 'Nilai tersedia'
                        : ($pending ? 'Menunggu koreksi' : 'Belum ada nilai ujian')),
                ]];
            });
            $finalGrades = $grades->pluck('final')->filter(fn ($value) => $value !== null);
            $examGrades = $grades->pluck('original')->filter(fn ($value) => $value !== null);

            return [
                'student' => $student,
                'grades' => $grades,
                'exam_average' => $examGrades->isEmpty() ? null : round($examGrades->avg(), 2),
                'average' => $finalGrades->isEmpty() ? null : round($finalGrades->avg(), 2),
                'scored_subjects' => $finalGrades->count(),
                'subject_count' => $subjects->count(),
                'complete' => $finalGrades->count() === $subjects->count(),
            ];
        });

        return ['period' => $period, 'schoolClass' => $class, 'subjects' => $subjects, 'rows' => $rows];
    }

    public function canAdjust(User $user, AssessmentSubject $subject): bool
    {
        return $this->canConfigure($user) || app(MidtermReportAccess::class)->canManageLearningObjective($user, $subject);
    }

    public function adjust(AssessmentSubject $subject, Student $student, User $user, array $input): void
    {
        DB::transaction(function () use ($subject, $student, $user, $input): void {
            $locked = $this->lockForEntry($subject, $user);
            $this->applyAdjustments($locked, $user, [$student->id => $input]);
        }, 3);
    }

    /**
     * @param  array<int, array{score: float|int, previous: float|int|null, adjusted: bool}>  $entries
     */
    public function adjustBatch(AssessmentSubject $subject, User $user, array $entries, string $reason): int
    {
        return DB::transaction(function () use ($subject, $user, $entries, $reason): int {
            $locked = $this->lockForEntry($subject, $user);
            $input = array_map(fn (array $entry) => [...$entry, 'action' => 'adjust', 'reason' => $reason], $entries);

            return $this->applyAdjustments($locked, $user, $input);
        }, 3);
    }

    private function lockForEntry(AssessmentSubject $subject, User $user): AssessmentSubject
    {
        $period = AssessmentPeriod::query()->lockForUpdate()->findOrFail($subject->assessment_period_id);
        $locked = AssessmentSubject::query()->where('assessment_period_id', $period->id)->lockForUpdate()->findOrFail($subject->id);
        $locked->setRelation('assessmentPeriod', $period)->load('schoolClass');
        abort_unless($locked->schoolClass->academic_year_id === $period->academic_year_id, 404);
        abort_unless($this->canAdjust($user, $locked), 403);
        $this->assertEntryEnabled($period->type);

        return $locked;
    }

    private function applyAdjustments(AssessmentSubject $subject, User $user, array $inputs): int
    {
        $students = Student::query()->where('school_class_id', $subject->school_class_id)->where('is_active', true)
            ->whereKey(array_keys($inputs))->orderBy('id')->lockForUpdate()->get();
        abort_unless($students->count() === count($inputs), 404);

        $studentIds = $students->modelKeys();
        $exams = $this->originalAttempts([$subject->id], $studentIds)->lockForUpdate()->get()->keyBy(fn ($attempt) => $attempt->assignment->student_id);
        $manual = DB::table('exam_report_grades')->where('assessment_subject_id', $subject->id)
            ->whereIn('student_id', $studentIds)->get()->keyBy('student_id');
        $ats = $subject->assessmentPeriod->type === AssessmentType::ATS
            ? DB::table('midterm_subject_results')->where('assessment_subject_id', $subject->id)
                ->whereIn('student_id', $studentIds)->lockForUpdate()->get()->keyBy('student_id')
            : collect();

        $changed = 0;
        foreach ($students as $student) {
            $input = $inputs[$student->id];
            $current = $manual->get($student->id);
            $midterm = $ats->get($student->id);
            $original = $exams->get($student->id)?->reportableScore();
            $priorScore = $current?->score ?? $midterm?->score ?? $original;
            if (array_key_exists('previous', $input)) {
                $expected = $input['previous'] === null ? null : (float) $input['previous'];
                $actual = $priorScore === null ? null : (float) $priorScore;
                if ($expected !== $actual || $input['adjusted'] !== ($current !== null)) {
                    throw ValidationException::withMessages(['file' => 'Nilai berubah setelah pratinjau dibuat. Tinjau ulang file sebelum menyimpan.']);
                }
            }

            $changed += (int) $this->writeAdjustment($subject, $student, $user, $input, $current, $midterm, $original, $priorScore);
        }

        return $changed;
    }

    private function writeAdjustment(
        AssessmentSubject $subject,
        Student $student,
        User $user,
        array $input,
        ?object $current,
        ?object $midterm,
        ?string $original,
        mixed $priorScore,
    ): bool {
        $restore = $input['action'] === 'restore';
        $priorDescription = $current ? $current->description : $midterm?->description;
        $savedOptimal = json_decode($current?->optimal_objectives ?? '[]', true);
        $savedSupport = json_decode($current?->support_objectives ?? '[]', true);
        [$optimal, $support] = [$savedOptimal, $savedSupport];
        if (! $restore && ($input['competencies_present'] ?? false)) {
            [$optimal, $support] = $this->objectives->evaluate($subject, $input, $savedOptimal, $savedSupport);
        }
        $score = $restore ? ($midterm?->score ?? $original) : round((float) $input['score'], 2);
        $description = $restore ? $midterm?->description : $this->objectives->description($optimal, $support);
        if (! $restore && $description === null && (! ($input['competencies_present'] ?? false) || ($savedOptimal === [] && $savedSupport === []))) {
            $description = $input['description'] ?? $priorDescription;
        }
        if ($restore && ! $current) {
            return false;
        }
        if (! $restore && $current && (float) $current->score === (float) $score && $current->description === $description && $optimal === $savedOptimal && $support === $savedSupport) {
            return false;
        }

        $key = ['assessment_subject_id' => $subject->id, 'student_id' => $student->id];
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
        $this->recordChange($subject, $student->id, $user, $priorScore, $score, $original, $priorDescription, $description, $input['reason']);

        return true;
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
