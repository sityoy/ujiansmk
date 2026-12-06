<?php

namespace App\Models;

use App\Enums\AssignmentStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Hash;

#[Fillable(['user_id', 'school_class_id', 'student_number', 'nisn', 'card_uid_hash', 'full_name', 'is_active', 'inactive_reason'])]
#[Hidden(['card_uid_hash', 'inactive_reason'])]
class Student extends Model
{
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'exam_period_restricted' => 'boolean'];
    }

    public const INACTIVE_NOTICE = 'Status siswa Anda nonaktif. Hubungi panitia atau tata usaha sekolah.';

    public function inactiveNotice(): string
    {
        return $this->inactive_reason
            ? 'Status siswa Anda nonaktif. Alasan: '.$this->inactive_reason.' Hubungi panitia atau tata usaha sekolah.'
            : self::INACTIVE_NOTICE;
    }

    public function printablePassword(): ?string
    {
        $user = $this->user;
        if (! $user) {
            return null;
        }

        $credentials = $user->student_card_credentials;
        if ($credentials && hash_equals($user->password, $credentials['hash'])) {
            return $credentials['password'];
        }

        // Older accounts may have used NISN or NIS without retaining printable credentials.
        foreach (array_unique([$user->username, $this->student_number, $this->nisn]) as $candidate) {
            if (filled($candidate) && Hash::check($candidate, $user->password)) {
                return $candidate;
            }
        }

        return null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function examPeriods(): BelongsToMany
    {
        return $this->belongsToMany(AssessmentPeriod::class, 'exam_period_students');
    }

    public function allowsExamPeriod(int $periodId): bool
    {
        return ! $this->exam_period_restricted || $this->examPeriods->contains('id', $periodId);
    }

    public function scopeAllowedInExamPeriod(Builder $query, int $periodId): Builder
    {
        return $query->where(fn (Builder $students) => $students->where('exam_period_restricted', false)
            ->orWhereHas('examPeriods', fn (Builder $periods) => $periods->whereKey($periodId)));
    }

    public function scopeParticipantsInPeriod(Builder $query, AssessmentPeriod $period): Builder
    {
        return $query->whereHas('schoolClass', fn (Builder $classes) => $classes
            ->where('academic_year_id', $period->academic_year_id))
            ->where(fn (Builder $students) => $students
                ->whereHas('examPeriods', fn (Builder $periods) => $periods->whereKey($period->id))
                ->orWhere(fn (Builder $legacy) => $legacy
                    ->where('exam_period_restricted', false)
                    ->whereHas('examAssignments', fn (Builder $assignments) => $assignments
                        ->where('status', '!=', AssignmentStatus::Cancelled)
                        ->whereHas('assessmentSubject', fn (Builder $subjects) => $subjects->where('assessment_period_id', $period->id))
                        ->matchesSessionComponent())));
    }

    public function examAssignments(): HasMany
    {
        return $this->hasMany(ExamAssignment::class);
    }

    public function examRooms(): HasMany
    {
        return $this->hasMany(StudentExamRoom::class);
    }

    public function dailyCheckins(): HasMany
    {
        return $this->hasMany(DailyCheckin::class);
    }

    public function midtermSubjectResults(): HasMany
    {
        return $this->hasMany(MidtermSubjectResult::class);
    }

    public function extracurriculars(): BelongsToMany
    {
        return $this->belongsToMany(Extracurricular::class, 'extracurricular_participants')->withTimestamps();
    }

    public function extracurricularGrades(): HasMany
    {
        return $this->hasMany(ExtracurricularGrade::class);
    }

    public function reportProfile(): HasOne
    {
        return $this->hasOne(StudentReportProfile::class);
    }

    public function midtermAttendanceSummaries(): HasMany
    {
        return $this->hasMany(MidtermAttendanceSummary::class);
    }
}
