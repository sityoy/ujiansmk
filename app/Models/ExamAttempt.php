<?php

namespace App\Models;

use App\Enums\AttemptStatus;
use App\Enums\GradingStatus;
use App\Services\Exams\ExamSecuritySettings;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'exam_assignment_id', 'daily_checkin_id', 'status', 'started_at', 'submitted_at',
    'last_seen_at', 'score', 'manual_score', 'uses_point_sum', 'correct_answers', 'incorrect_answers', 'violation_count',
    'device_session_hash', 'ip_address', 'user_agent',
    'security_enabled', 'security_locked_at', 'security_lock_version', 'violation_limit', 'grading_status', 'graded_at',
])]
#[Hidden(['device_session_hash'])]
class ExamAttempt extends Model
{
    protected $attributes = ['grading_status' => 'automatic', 'violation_limit' => ExamSecuritySettings::DEFAULT_LIMIT];

    protected function casts(): array
    {
        return [
            'status' => AttemptStatus::class,
            'grading_status' => GradingStatus::class,
            'graded_at' => 'datetime',
            'security_enabled' => 'boolean',
            'security_locked_at' => 'datetime',
            'security_lock_version' => 'integer',
            'violation_limit' => 'integer',
            'started_at' => 'datetime',
            'submitted_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'score' => 'decimal:2',
            'manual_score' => 'decimal:2',
            'uses_point_sum' => 'boolean',
        ];
    }

    public function reportableScore(): ?string
    {
        return in_array($this->status, [AttemptStatus::Submitted, AttemptStatus::Terminated], true)
            && $this->grading_status !== GradingStatus::Pending ? $this->score : null;
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(ExamAssignment::class, 'exam_assignment_id');
    }

    public function dailyCheckin(): BelongsTo
    {
        return $this->belongsTo(DailyCheckin::class);
    }

    public function securityIncidents(): HasMany
    {
        return $this->hasMany(SecurityIncident::class);
    }

    public function answers(): HasMany
    {
        return $this->hasMany(ExamAnswer::class);
    }
}
