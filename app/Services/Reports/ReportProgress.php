<?php

namespace App\Services\Reports;

use App\Models\AssessmentPeriod;
use App\Models\SchoolClass;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ReportProgress
{
    public function __construct(private ExamReportGrades $grades) {}

    public function periods(SchoolClass $class, ?int $teacherId, ?int $studentId, ?int $subjectId): Collection
    {
        $components = fn (Builder $query) => $query->where('school_class_id', $class->id)
            ->when($teacherId, fn (Builder $query) => $query->where('teacher_user_id', $teacherId))
            ->when($subjectId, fn (Builder $query) => $query->where('subject_id', $subjectId));

        return AssessmentPeriod::query()->where('academic_year_id', $class->academic_year_id)
            ->whereHas('assessmentSubjects', $components)
            ->with(['assessmentSubjects' => fn ($query) => $components($query->getQuery()), 'academicYear'])
            ->orderBy('starts_on')->orderBy('id')->get()
            ->map(function (AssessmentPeriod $period) use ($class, $teacherId, $studentId, $subjectId): array {
                $componentId = $subjectId ? $period->assessmentSubjects->first()->id : null;
                $report = $this->grades->build($period, $class, $teacherId, $componentId, $studentId);
                $rows = $report['rows'];
                $completed = $rows->where('complete', true);
                $row = $studentId ? $rows->first() : null;

                return [
                    'period' => $period,
                    'average' => $row ? $row['average'] : ($completed->isEmpty() ? null : round($completed->avg('average'), 2)),
                    'scored' => $row ? $row['scored_subjects'] : $completed->count(),
                    'total' => $row ? $row['subject_count'] : $rows->count(),
                    'complete' => $rows->isNotEmpty() && $completed->count() === $rows->count(),
                ];
            });
    }
}
