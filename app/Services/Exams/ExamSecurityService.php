<?php

namespace App\Services\Exams;

use App\Enums\AttemptStatus;
use App\Models\ExamAssignment;
use App\Models\ExamAttempt;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExamSecurityService
{
    // Previously locked attempts still need a supervisor to release the lock.
    public const PREVIOUS_LOCK_LIMIT = 2;
    public const GESTURE_WARNING = 'gesture_warning';

    public static function canResetCount(int $count, bool $locked, int $limit): bool
    {
        return $count >= $limit || ($locked && $count >= self::PREVIOUS_LOCK_LIMIT);
    }

    public const CLIENT_CATEGORIES = [
        'tab_hidden',
        'fullscreen_exit',
        'window_blur',
        'system_gesture',
        'viewport_change',
        'restricted_action',
        'navigation_attempt',
        self::GESTURE_WARNING,
    ];

    public static function recordGestureWarning(HasMany $incidents, string $eventId): void
    {
        $recent = $incidents->where('category', self::GESTURE_WARNING)
            ->where('occurred_at', '>=', now()->subSeconds(4))->exists();
        if (! $recent) {
            $incidents->create([
                'event_id' => $eventId, 'category' => self::GESTURE_WARNING,
                'severity' => 0, 'occurred_at' => now(),
            ]);
        }
    }

    public function state(ExamAttempt $attempt): array
    {
        return [
            'status' => $attempt->status->value,
            'enabled' => $attempt->security_enabled,
            'locked' => $attempt->status === AttemptStatus::InProgress && $attempt->security_locked_at !== null,
            'violations' => (int) $attempt->violation_count,
            'limit' => $attempt->violation_limit,
            'deadline' => app(ExamAttemptService::class)->deadline($attempt)->toIso8601String(),
            'server_time' => now()->toIso8601String(),
        ];
    }

    /** @param array<string, mixed> $context */
    public function record(ExamAttempt $attempt, string $category, string $eventId, array $context = []): array
    {
        return DB::transaction(function () use ($attempt, $category, $eventId, $context): array {
            ExamAssignment::query()->lockForUpdate()->findOrFail($attempt->exam_assignment_id);
            $attempt = ExamAttempt::query()->lockForUpdate()->findOrFail($attempt->id);
            $attempts = app(ExamAttemptService::class);
            if ($attempt->status !== AttemptStatus::InProgress) {
                return $this->state($attempt);
            }
            if ($attempts->isExpired($attempt)) {
                return $this->state($attempts->submit($attempt));
            }
            if ($attempt->security_locked_at || $attempt->securityIncidents()->where('event_id', $eventId)->exists()) {
                return $this->state($attempt);
            }
            if ($category === self::GESTURE_WARNING) {
                self::recordGestureWarning($attempt->securityIncidents(), $eventId);

                return $this->state($attempt);
            }

            // A tab switch may also exit fullscreen. Group signals received within 3 seconds.
            $lastReview = $attempt->securityIncidents()->whereIn('category', ['supervisor_reset', 'supervisor_resume'])->max('id') ?? 0;
            $duplicateSignal = $attempt->securityIncidents()->where('severity', 1)
                ->where('id', '>', $lastReview)
                ->where('occurred_at', '>=', now()->subSeconds(3))->exists();
            $attempt->securityIncidents()->create([
                'event_id' => $eventId, 'category' => $category,
                'severity' => $duplicateSignal ? 0 : 1,
                'details' => ['counted' => ! $duplicateSignal, 'context' => $context], 'occurred_at' => now(),
            ]);

            if (! $duplicateSignal) {
                $count = $attempt->security_enabled
                    ? min($attempt->violation_limit, $attempt->violation_count + 1)
                    : $attempt->violation_count + 1;
                $attempt->violation_count = $count;
                if ($attempt->security_enabled && $count >= $attempt->violation_limit) {
                    $attempt->security_locked_at = now();
                    $attempt->security_lock_version++;
                }
                $attempt->save();
            }

            return $this->state($attempt);
        });
    }

    public function review(ExamAttempt $attempt, User $reviewer, string $action, string $reason, int $version): void
    {
        DB::transaction(function () use ($attempt, $reviewer, $action, $reason, $version): void {
            $assignment = ExamAssignment::query()->lockForUpdate()->findOrFail($attempt->exam_assignment_id);
            $attempt = ExamAttempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if ($attempt->status !== AttemptStatus::InProgress || ! $attempt->security_locked_at
                || $attempt->security_lock_version !== $version) {
                throw ValidationException::withMessages(['security' => 'Status kunci sudah berubah. Muat ulang halaman sebelum memeriksa.']);
            }
            $attempts = app(ExamAttemptService::class);
            if ($action === 'resume' && $attempts->isExpired($attempt)) {
                throw ValidationException::withMessages(['security' => 'Waktu ujian sudah habis. Pilih kumpulkan jawaban; ujian tidak dapat dibuka ulang.']);
            }
            $resetNumber = $action === 'resume' ? app(ExamResetAllowance::class)->consume($assignment, $reviewer, true) : null;

            $attempt->securityIncidents()->create([
                'category' => 'supervisor_'.$action, 'severity' => 0, 'occurred_at' => now(),
                'details' => ['reviewer_id' => $reviewer->id, 'reviewer_name' => $reviewer->name,
                    'reason' => $reason, 'lock_version' => $version, 'reset_number' => $resetNumber],
            ]);
            if ($action === 'submit') {
                $attempts->submit($attempt);
            } else {
                // Keep the counter, answers and original deadline. Another incident locks again.
                $attempt->update(['security_locked_at' => null]);
            }
        });
    }

    public function resetViolations(ExamAttempt $attempt, User $reviewer, string $reason, ?int $lockVersion = null): void
    {
        DB::transaction(function () use ($attempt, $reviewer, $reason, $lockVersion): void {
            $assignment = ExamAssignment::query()->lockForUpdate()->findOrFail($attempt->exam_assignment_id);
            $attempt = ExamAttempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if ($attempt->status !== AttemptStatus::InProgress) {
                throw ValidationException::withMessages([
                    'security' => 'Pelanggaran hanya dapat direset ketika ujian masih berlangsung.',
                ]);
            }
            if (! $attempt->security_enabled) {
                throw ValidationException::withMessages([
                    'security' => 'Penguncian keamanan tidak aktif pada ujian ini.',
                ]);
            }
            if ($lockVersion !== null && (! $attempt->security_locked_at || $attempt->security_lock_version !== $lockVersion)) {
                throw ValidationException::withMessages([
                    'security' => 'Status kunci peserta sudah berubah.',
                ]);
            }
            if (app(ExamAttemptService::class)->isExpired($attempt)) {
                throw ValidationException::withMessages([
                    'security' => 'Waktu ujian sudah habis. Pelanggaran tidak dapat direset.',
                ]);
            }
            if (! self::canResetCount($attempt->violation_count, $attempt->security_locked_at !== null, $attempt->violation_limit)) {
                throw ValidationException::withMessages([
                    'security' => 'Reset pelanggaran tersedia setelah peserta mencapai '.$attempt->violation_limit.' pelanggaran.',
                ]);
            }

            $resetNumber = app(ExamResetAllowance::class)->consume($assignment, $reviewer);
            $previousCount = (int) $attempt->violation_count;
            $previousVersion = (int) $attempt->security_lock_version;
            $attempt->forceFill([
                'violation_count' => 0,
                'security_locked_at' => null,
                // Invalidate a review form that was opened before this reset.
                'security_lock_version' => $previousVersion + 1,
            ])->save();
            $attempt->securityIncidents()->create([
                'category' => 'supervisor_reset',
                'severity' => 0,
                'occurred_at' => now(),
                'details' => [
                    'reviewer_id' => $reviewer->id,
                    'reviewer_name' => $reviewer->name,
                    'reason' => $reason,
                    'previous_count' => $previousCount,
                    'reset_number' => $resetNumber,
                    'previous_lock_version' => $previousVersion,
                    'new_lock_version' => $previousVersion + 1,
                ],
            ]);
        });
    }
}
