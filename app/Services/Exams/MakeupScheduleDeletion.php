<?php

namespace App\Services\Exams;

use App\Enums\AssignmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\SessionKind;
use App\Enums\SessionStatus;
use App\Models\ExamAssignment;
use App\Models\ExamAttempt;
use App\Models\ExamSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MakeupScheduleDeletion
{
    public function __construct(
        private readonly ExamAttemptResetService $resets,
        private readonly ExamAttemptService $attempts,
    ) {}

    public function forceDelete(ExamSession $session, User $actor, string $reason): void
    {
        DB::transaction(function () use ($session, $actor, $reason): void {
            $group = $session->scheduleGroup()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($group->has($session->id), 404);
            if ($group->contains(fn (ExamSession $member) => $member->kind !== SessionKind::Makeup)) {
                throw ValidationException::withMessages(['session' => 'Hapus paksa hanya tersedia untuk jadwal Susulan.']);
            }
            if (ExamSession::query()->whereIn('source_session_id', $group->keys())->exists()) {
                throw ValidationException::withMessages(['session' => 'Sesi ini masih dirujuk jadwal lain. Pindahkan atau hapus jadwal terkait lebih dahulu.']);
            }

            $now = now();
            $sources = ExamSession::query()
                ->whereIn('assessment_subject_id', $group->pluck('assessment_subject_id'))
                ->where('kind', SessionKind::Regular)
                ->where('status', '!=', SessionStatus::Draft)
                ->where('starts_at', '<=', $now)
                ->where(fn ($ended) => $ended->where('status', SessionStatus::Closed)->orWhere('ends_at', '<=', $now))
                ->orderBy('id')->lockForUpdate()->get()->sortByDesc('starts_at')->groupBy('assessment_subject_id');
            $assignments = ExamAssignment::query()->whereIn('exam_session_id', $group->keys())
                ->withExists('attemptResets')->orderBy('id')->lockForUpdate()->get();
            $activeAttempts = ExamAttempt::query()->whereIn('exam_assignment_id', $assignments->modelKeys())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('exam_assignment_id');

            foreach ($assignments as $assignment) {
                $attempt = $activeAttempts->get($assignment->id);
                if ($attempt?->status === AttemptStatus::InProgress) {
                    $assignment->setRelation('examSession', $group[$assignment->exam_session_id]);
                    $attempt->setRelation('assignment', $assignment);
                    if (! $this->attempts->isExpired($attempt)) {
                        throw ValidationException::withMessages([
                            'session' => 'Masih ada peserta mengerjakan. Tutup sesi melalui Pelaksanaan Ujian atau tunggu sampai waktu pengerjaan berakhir.',
                        ]);
                    }
                }
            }

            $detached = [];
            foreach ($assignments as $assignment) {
                $member = $group[$assignment->exam_session_id];
                $attempt = $activeAttempts->get($assignment->id);
                if ($attempt) {
                    $this->resets->archiveForForcedMakeupDeletion($assignment, $attempt, $member, $actor, $reason);
                }

                $regular = $sources->get($assignment->assessment_subject_id, collect());
                $source = $regular->firstWhere('id', $member->source_session_id) ?? $regular->first();
                if (! $source) {
                    $detached[] = $assignment->id;
                    continue;
                }

                $assignment->update([
                    'exam_session_id' => $source->id,
                    'status' => $assignment->status === AssignmentStatus::Cancelled
                        ? AssignmentStatus::Cancelled
                        : ($attempt || $assignment->attempt_resets_exists ? AssignmentStatus::Scheduled : AssignmentStatus::Absent),
                ]);
            }

            if ($detached !== []) {
                $this->resets->archiveForDeletedSchedule($detached);
                ExamAssignment::query()->whereKey($detached)->delete();
            }
            ExamSession::query()->whereKey($group->modelKeys())->delete();
        }, 3);
    }
}
