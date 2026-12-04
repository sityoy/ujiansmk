<?php

namespace App\Models;

use App\Enums\MakeupMode;
use App\Enums\SessionKind;
use App\Enums\SessionStatus;
use App\Support\ExamSchedule;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'assessment_subject_id', 'campus_id', 'source_session_id', 'room_name', 'kind', 'makeup_mode', 'status',
    'starts_at', 'ends_at', 'duration_minutes', 'access_token_hash', 'schedule_group_id',
])]
#[Hidden(['access_token_hash'])]
class ExamSession extends Model
{
    public const MIN_DURATION_MINUTES = 10;

    public const MAX_DURATION_MINUTES = 600;

    public function scheduleDate(): string
    {
        return $this->starts_at->copy()->timezone(ExamSchedule::TIMEZONE)->toDateString();
    }

    public function formattedWindow(): string
    {
        return ExamSchedule::window($this->starts_at, $this->ends_at);
    }

    protected function casts(): array
    {
        return [
            'kind' => SessionKind::class,
            'makeup_mode' => MakeupMode::class,
            'status' => SessionStatus::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    public function scheduleGroup(): Builder
    {
        return $this->schedule_group_id
            ? self::query()->where('schedule_group_id', $this->schedule_group_id)
            : self::query()->whereKey($this->id);
    }

    public function scopeAcceptsRegularRoster(Builder $query): Builder
    {
        return $query->where('kind', SessionKind::Regular)
            ->where('status', '!=', SessionStatus::Closed)
            ->where('ends_at', '>', now());
    }

    public function scopeSetsQuestionDeadline(Builder $query): Builder
    {
        return $query->whereIn('status', [SessionStatus::Published, SessionStatus::Active, SessionStatus::Closed]);
    }

    public function assessmentSubject(): BelongsTo
    {
        return $this->belongsTo(AssessmentSubject::class);
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function sourceSession(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_session_id');
    }

    public function makeupSessions(): HasMany
    {
        return $this->hasMany(self::class, 'source_session_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(ExamAssignment::class);
    }
}
