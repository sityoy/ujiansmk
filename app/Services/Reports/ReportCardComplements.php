<?php

namespace App\Services\Reports;

use App\Models\AssessmentPeriod;
use App\Models\Extracurricular;
use App\Models\MidtermAttendanceSummary;
use Illuminate\Support\Collection;

class ReportCardComplements
{
    public function forStudents(AssessmentPeriod $period, Collection $studentIds): Collection
    {
        $attendance = MidtermAttendanceSummary::query()->where('assessment_period_id', $period->id)
            ->whereIn('student_id', $studentIds)->get()->keyBy('student_id');
        $participants = fn ($query) => $query->whereIn('students.id', $studentIds);
        $activities = Extracurricular::query()->where('academic_year_id', $period->academic_year_id)
            ->where('is_active', true)->whereHas('participants', $participants)
            ->with([
                'participants' => fn ($query) => $participants($query)->select('students.id'),
                'grades' => fn ($query) => $query->where('assessment_period_id', $period->id)->whereIn('student_id', $studentIds),
            ])->orderBy('name')->get();
        $byStudent = [];
        foreach ($activities as $activity) {
            $grades = $activity->grades->keyBy('student_id');
            foreach ($activity->participants as $participant) {
                $grade = $grades->get($participant->id);
                $byStudent[$participant->id][] = [
                    'name' => $activity->name,
                    'rating' => $grade?->rating?->label(),
                    'description' => $grade?->description,
                ];
            }
        }

        return $studentIds->mapWithKeys(fn (int $id) => [$id => [
            'attendance' => $attendance->get($id)?->only(['sick_days', 'excused_days', 'unexcused_days', 'notes']),
            'activities' => $byStudent[$id] ?? [],
            'co_curricular' => $attendance->get($id)?->co_curricular,
            'promotion_note' => $attendance->get($id)?->promotion_note,
            'parent_feedback' => $attendance->get($id)?->parent_feedback,
        ]]);
    }
}
