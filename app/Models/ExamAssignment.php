<?php

namespace App\Models;

use App\Enums\AssignmentStatus;
use App\Enums\SessionStatus;
use App\Support\ExamParticipantStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['assessment_subject_id', 'student_id', 'exam_session_id', 'status', 'assigned_at'])]
class ExamAssignment extends Model
{
    protected function casts(): array
    {
        return [
            'status' => AssignmentStatus::class,
            'assigned_at' => 'datetime',
            'security_reset_count' => 'integer',
        ];
    }

    public function monitorStatus(): string
    {
        if (array_key_exists('session_kind', $this->getAttributes())) {
            return ExamParticipantStatus::key($this->status, $this->attempt_status, (bool) $this->security_locked_at,
                $this->session_kind, $this->session_status, $this->session_starts_at, $this->session_ends_at);
        }

        $session = $this->examSession;

        return ExamParticipantStatus::key($this->status, $this->attempt?->status, (bool) $this->attempt?->security_locked_at,
            $session->kind, $session->status, $session->starts_at, $session->ends_at);
    }

    public function assessmentSubject(): BelongsTo
    {
        return $this->belongsTo(AssessmentSubject::class);
    }

    public function scopeForActiveStudents(Builder $query, ?int $periodId = null): Builder
    {
        return $query->whereHas('student', fn (Builder $students) => $students->where('is_active', true)
            ->when($periodId !== null, fn (Builder $students) => $students->allowedInExamPeriod($periodId)));
    }

    public function scopeMatchesSessionComponent(Builder $query): Builder
    {
        return $query->whereHas('examSession', fn (Builder $sessions) => $sessions
            ->whereColumn('exam_sessions.assessment_subject_id', 'exam_assignments.assessment_subject_id'));
    }

    public function scopeAwaitingMakeup(Builder $query): Builder
    {
        return $query->whereIn('exam_assignments.status', [AssignmentStatus::Scheduled, AssignmentStatus::Absent])
            ->whereDoesntHave('attempt');
    }

    public function scopeAwaitingRequiredMakeup(Builder $query): Builder
    {
        return $query->awaitingMakeup()->withoutArchivedAttempts();
    }

    public function scopeWithoutArchivedAttempts(Builder $query): Builder
    {
        return $query->whereDoesntHave('attemptResets')->whereNotExists(fn ($history) => $history
            ->selectRaw('1')->from('exam_attempt_resets')->whereNull('exam_attempt_resets.exam_assignment_id')
            ->whereColumn('exam_attempt_resets.snapshot->deleted_schedule->student_id', 'exam_assignments.student_id')
            ->whereColumn('exam_attempt_resets.snapshot->deleted_schedule->assessment_subject_id', 'exam_assignments.assessment_subject_id'));
    }

    public function scopeVisibleInRoster(Builder $query): Builder
    {
        return $query->where(fn (Builder $roster) => $roster->forActiveStudents()
            ->orWhereHas('examSession', fn (Builder $sessions) => $sessions
                ->where('status', SessionStatus::Closed)->orWhere('ends_at', '<=', now())));
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function examSession(): BelongsTo
    {
        return $this->belongsTo(ExamSession::class);
    }

    public function attempt(): HasOne
    {
        return $this->hasOne(ExamAttempt::class);
    }

    public function attemptResets(): HasMany
    {
        return $this->hasMany(ExamAttemptReset::class);
    }
}
