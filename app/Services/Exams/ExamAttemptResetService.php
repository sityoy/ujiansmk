<?php

namespace App\Services\Exams;

use App\Enums\AssignmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\SessionStatus;
use App\Models\ExamAssignment;
use App\Models\ExamAttempt;
use App\Models\ExamAttemptReset;
use App\Models\ExamSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExamAttemptResetService
{
    public function archiveForDeletedSchedule(array $assignmentIds): void
    {
        ExamAttemptReset::query()->whereIn('exam_assignment_id', $assignmentIds)
            ->with('assignment.examSession')
            ->eachById(function (ExamAttemptReset $reset): void {
                $assignment = $reset->assignment;
                $session = $assignment->examSession;

                $reset->update([
                    'exam_assignment_id' => null,
                    'snapshot' => [...$reset->snapshot, 'deleted_schedule' => [
                        'assignment_id' => $assignment->id,
                        'student_id' => $assignment->student_id,
                        'assessment_subject_id' => $assignment->assessment_subject_id,
                        'session_id' => $session->id,
                        'starts_at' => $session->starts_at->toIso8601String(),
                        'ends_at' => $session->ends_at->toIso8601String(),
                    ]],
                ]);
            });
    }

    public function reset(ExamAssignment $assignment, User $actor, string $reason, ?int $expectedAttemptId = null): void
    {
        DB::transaction(function () use ($assignment, $actor, $reason, $expectedAttemptId): void {
            $assignment = ExamAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            $assignment->load('examSession');
            $attempt = ExamAttempt::query()->where('exam_assignment_id', $assignment->id)
                ->lockForUpdate()->first();
            if (! $attempt) {
                throw ValidationException::withMessages(['attempt' => 'Peserta belum pernah memulai ujian ini.']);
            }
            if ($expectedAttemptId !== null && $attempt->id !== $expectedAttemptId) {
                throw ValidationException::withMessages(['attempt' => 'Percobaan peserta sudah berubah. Muat ulang riwayat sebelum mereset.']);
            }
            if ($assignment->examSession->status === SessionStatus::Closed || now()->gte($assignment->examSession->ends_at)) {
                throw ValidationException::withMessages([
                    'attempt' => 'Sesi sudah ditutup atau berakhir. Pindahkan peserta ke sesi susulan sebelum mengulang ujian.',
                ]);
            }

            $resetNumber = app(ExamResetAllowance::class)->consume($assignment, $actor);
            $this->archive($assignment, $attempt, $actor, $reason, ['reset_number' => $resetNumber]);
            $assignment->update(['status' => AssignmentStatus::Scheduled, 'assigned_at' => now()]);
        });
    }

    // The scheduler holds the assignment and session locks in its transaction.
    public function archiveForSubjectMakeup(ExamAssignment $assignment, ExamSession $source, ExamSession $target, User $actor): void
    {
        $attempt = $assignment->attempt()->lockForUpdate()->firstOrFail();
        if ($attempt->status === AttemptStatus::InProgress
            && $source->status !== SessionStatus::Closed && now()->lt($source->ends_at)) {
            throw ValidationException::withMessages(['makeup_subject_ids' => 'Sesi asal masih berjalan. Tunggu hingga sesi berakhir sebelum menjadwalkan ulang peserta ini.'])
                ->errorBag('periodMakeup');
        }

        $this->archive($assignment, $attempt, $actor, 'Dijadwalkan ulang dalam susulan khusus mata pelajaran.', [
            'source_session_id' => $source->id,
            'makeup_session_id' => $target->id,
        ]);
        $assignment->update(['status' => AssignmentStatus::Scheduled]);
    }

    public function archiveForForcedMakeupDeletion(
        ExamAssignment $assignment,
        ExamAttempt $attempt,
        ExamSession $session,
        User $actor,
        string $reason,
    ): void {
        $this->archive($assignment, $attempt, $actor, 'Jadwal susulan dihapus paksa. '.$reason, [
            'deleted_schedule' => [
                'assignment_id' => $assignment->id,
                'student_id' => $assignment->student_id,
                'assessment_subject_id' => $assignment->assessment_subject_id,
                'session_id' => $session->id,
                'starts_at' => $session->starts_at->toIso8601String(),
                'ends_at' => $session->ends_at->toIso8601String(),
            ],
        ]);
    }

    private function archive(ExamAssignment $assignment, ExamAttempt $attempt, User $actor, string $reason, array $context): void
    {
        $attempt->load(['answers', 'securityIncidents']);
        ExamAttemptReset::create([
            'exam_assignment_id' => $assignment->id,
            'original_attempt_id' => $attempt->id,
            'performed_by_user_id' => $actor->id,
            'reason' => $reason,
            'snapshot' => [
                ...$context,
                'status' => $attempt->status->value,
                'started_at' => $attempt->started_at?->toIso8601String(),
                'submitted_at' => $attempt->submitted_at?->toIso8601String(),
                'score' => $attempt->score,
                'manual_score' => $attempt->manual_score,
                'grading_status' => $attempt->grading_status->value,
                'graded_at' => $attempt->graded_at?->toIso8601String(),
                'uses_point_sum' => $attempt->uses_point_sum,
                'violation_count' => (int) $attempt->violation_count,
                'violation_limit' => $attempt->violation_limit,
                'answers' => $attempt->answers->map(fn ($answer) => [
                    'question_id' => $answer->exam_question_id,
                    'answer' => $answer->answer,
                    'points_awarded' => $answer->points_awarded,
                    'is_correct' => $answer->is_correct,
                    'graded_by_user_id' => $answer->graded_by_user_id,
                    'graded_at' => $answer->graded_at?->toIso8601String(),
                    'answered_at' => $answer->answered_at?->toIso8601String(),
                ])->values()->all(),
                'security_incidents' => $attempt->securityIncidents->map(fn ($incident) => [
                    'category' => $incident->category,
                    'occurred_at' => $incident->occurred_at?->toIso8601String(),
                    'details' => $incident->details,
                ])->values()->all(),
            ],
        ]);

        $attempt->delete();
    }
}
