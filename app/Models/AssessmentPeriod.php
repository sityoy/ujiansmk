<?php

namespace App\Models;

use App\Enums\AssessmentType;
use App\Enums\PeriodStatus;
use App\Enums\Semester;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'academic_year_id', 'code', 'name', 'type', 'semester', 'sequence_no',
    'starts_on', 'ends_on', 'report_place', 'report_date', 'report_paper_size',
    'report_margin_top_mm', 'report_margin_right_mm', 'report_margin_bottom_mm',
    'report_margin_left_mm', 'report_scale_percent', 'status',
])]
class AssessmentPeriod extends Model
{
    public const CORE_QUESTION_TIMEZONE = 'Asia/Jakarta';

    protected function casts(): array
    {
        return [
            'type' => AssessmentType::class,
            'semester' => Semester::class,
            'status' => PeriodStatus::class,
            'starts_on' => 'date',
            'ends_on' => 'date',
            'core_question_deadline_at' => 'immutable_datetime',
            'report_date' => 'date',
            'report_margin_top_mm' => 'integer',
            'report_margin_right_mm' => 'integer',
            'report_margin_bottom_mm' => 'integer',
            'report_margin_left_mm' => 'integer',
            'report_scale_percent' => 'integer',
        ];
    }

    public function coreQuestionDeadline(?CarbonInterface $scheduledStart = null): ?CarbonInterface
    {
        $configured = $this->core_question_deadline_at;

        return $configured && (! $scheduledStart || $configured->lte($scheduledStart)) ? $configured : $scheduledStart;
    }

    public function coreQuestionDeadlinePassed(?CarbonInterface $scheduledStart = null): bool
    {
        return $this->coreQuestionDeadline($scheduledStart)?->lte(now()) ?? false;
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function assessmentSubjects(): HasMany
    {
        return $this->hasMany(AssessmentSubject::class);
    }

    public function extracurricularGrades(): HasMany
    {
        return $this->hasMany(ExtracurricularGrade::class);
    }

    public function attendanceSummaries(): HasMany
    {
        return $this->hasMany(MidtermAttendanceSummary::class);
    }
}
