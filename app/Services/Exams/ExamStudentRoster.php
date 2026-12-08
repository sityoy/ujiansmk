<?php

namespace App\Services\Exams;

use App\Enums\AssignmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\SessionStatus;
use App\Models\AssessmentPeriod;
use App\Models\ExamAssignment;
use App\Models\ExamAttempt;
use App\Models\ExamSession;
use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExamStudentRoster
{
    public function __construct(private readonly ExamAssignmentService $assignments) {}

    public function replacePeriods(Student $student, array $periodIds): void
    {
        DB::transaction(function () use ($student, $periodIds): void {
            $student = Student::query()->with('schoolClass')->lockForUpdate()->findOrFail($student->id);
            $periods = AssessmentPeriod::query()->whereKey($periodIds)
                ->where('academic_year_id', $student->schoolClass->academic_year_id)->orderBy('id')->lockForUpdate()->get(['id']);
            if ($periods->count() !== count($periodIds)) {
                throw ValidationException::withMessages([
                    'assessment_period_ids' => 'Pilih periode ujian dari tahun ajaran kelas siswa.',
                ]);
            }

            $removed = $student->examAssignments()
                ->whereHas('assessmentSubject', fn (Builder $subject) => $subject->whereNotIn('assessment_period_id', $periodIds));
            $removedIds = (clone $removed)->orderBy('id')->lockForUpdate()->pluck('id');
            if (ExamAttempt::query()->whereIn('exam_assignment_id', $removedIds)->where('status', AttemptStatus::InProgress)
                ->whereHas('assignment.examSession', fn (Builder $session) => $session
                    ->where('status', '!=', SessionStatus::Closed)->where('ends_at', '>', now()))
                ->exists()) {
                throw ValidationException::withMessages([
                    'assessment_period_ids' => 'Siswa masih mengerjakan ujian pada periode yang akan dilepas. Tunggu hingga pengerjaan berakhir.',
                ]);
            }

            $student->examPeriods()->sync($periods->modelKeys());
            $student->forceFill(['exam_period_restricted' => true])->save();
            $removed->awaitingRequiredMakeup()->delete();
            $this->sync(collect([$student]));
        }, 3);
    }

    /** @param Collection<int, Student> $students The caller holds the student rows in a transaction. */
    public function sync(Collection $students, ?AssessmentPeriod $period = null): void
    {
        if ($period && $students->isNotEmpty()) {
            $this->register($students, $period);
        }
        (new EloquentCollection($students->all()))->load('examPeriods:id');

        foreach ($students->groupBy('school_class_id') as $classId => $peers) {
            $active = $peers->where('is_active', true);
            ExamAssignment::query()->whereIn('student_id', $peers->pluck('id'))
                ->whereHas('examSession', fn (Builder $sessions) => $sessions->acceptsRegularRoster())
                ->where('status', AssignmentStatus::Scheduled)
                ->whereDoesntHave('attempt')
                ->whereDoesntHave('attemptResets')
                ->where(fn (Builder $query) => $query
                    ->whereIn('student_id', $peers->where('is_active', false)->pluck('id'))
                    ->orWhereHas('assessmentSubject', fn (Builder $components) => $components->where('school_class_id', '!=', $classId)))
                ->delete();

            if ($active->isEmpty()) {
                continue;
            }

            $sessions = ExamSession::query()->acceptsRegularRoster()
                ->whereHas('assessmentSubject', fn (Builder $components) => $components->where('school_class_id', $classId))
                ->with('assessmentSubject')
                ->orderBy('starts_at')->orderBy('id')->lockForUpdate()->get()
                ->unique('assessment_subject_id');
            if ($sessions->isEmpty()) {
                continue;
            }

            $placed = ExamAssignment::query()->whereIn('student_id', $active->pluck('id'))
                ->whereIn('assessment_subject_id', $sessions->pluck('assessment_subject_id'))
                ->get(['student_id', 'assessment_subject_id'])->groupBy('student_id');
            foreach ($active as $student) {
                $assignedSubjects = $placed->get($student->id)?->pluck('assessment_subject_id') ?? collect();
                foreach ($sessions->whereNotIn('assessment_subject_id', $assignedSubjects) as $session) {
                    if (! $student->allowsExamPeriod($session->assessmentSubject->assessment_period_id)) {
                        continue;
                    }

                    try {
                        $this->assignments->assign($student, $session->assessmentSubject, $session);
                    } catch (ValidationException $exception) {
                        // Keep an existing conflicting placement, such as a manually scheduled susulan.
                        if (! array_key_exists('student', $exception->errors())) {
                            throw $exception;
                        }
                    }
                }
            }
        }
    }

    /** @param Collection<int, Student> $students */
    private function register(Collection $students, AssessmentPeriod $period): void
    {
        $studentIds = $students->pluck('id');
        $matchingYear = Student::query()->whereKey($studentIds->all())
            ->whereHas('schoolClass', fn (Builder $classes) => $classes->where('academic_year_id', $period->academic_year_id))
            ->count();
        if ($matchingYear !== $students->count()) {
            throw ValidationException::withMessages([
                'assessment_period_id' => 'Tahun ajaran kelas siswa harus sesuai dengan periode ujian yang dipilih.',
            ]);
        }

        $registrations = $studentIds->map(fn (int $id): array => [
            'student_id' => $id, 'assessment_period_id' => $period->id,
        ]);
        $initial = $students->filter(fn (Student $student): bool => ! $student->exam_period_restricted);
        if ($initial->isNotEmpty()) {
            // Keep completed and pending placements made before the first explicit registration.
            $previous = ExamAssignment::query()
                ->whereIn('exam_assignments.student_id', $initial->pluck('id'))
                ->where('exam_assignments.status', '!=', AssignmentStatus::Cancelled)
                ->join('assessment_subjects', 'assessment_subjects.id', '=', 'exam_assignments.assessment_subject_id')
                ->join('exam_sessions', fn ($join) => $join->on('exam_sessions.id', '=', 'exam_assignments.exam_session_id')
                    ->on('exam_sessions.assessment_subject_id', '=', 'assessment_subjects.id'))
                ->distinct()->get(['exam_assignments.student_id', 'assessment_subjects.assessment_period_id'])
                ->map(fn (ExamAssignment $assignment): array => [
                    'student_id' => $assignment->student_id, 'assessment_period_id' => $assignment->assessment_period_id,
                ]);
            $registrations = $registrations->concat($previous);
        }

        foreach ($registrations->chunk(400) as $rows) {
            DB::table('exam_period_students')->insertOrIgnore($rows->values()->all());
        }
        if ($initial->isNotEmpty()) {
            Student::query()->whereKey($initial->pluck('id')->all())->update(['exam_period_restricted' => true]);
            foreach ($initial as $student) {
                $student->exam_period_restricted = true;
            }
        }
    }
}
