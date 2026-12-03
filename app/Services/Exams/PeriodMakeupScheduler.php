<?php

namespace App\Services\Exams;

use App\Enums\AssignmentStatus;
use App\Enums\SessionKind;
use App\Enums\SessionStatus;
use App\Models\AssessmentPeriod;
use App\Models\Campus;
use App\Models\ExamAssignment;
use App\Models\ExamSession;
use App\Models\SchoolClass;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PeriodMakeupScheduler
{
    /** @return array{sessions: int, participants: int, remaining: int} */
    public function schedule(AssessmentPeriod $period, array $settings): array
    {
        return DB::transaction(function () use ($period, $settings): array {
            $campus = Campus::query()->where('is_active', true)->lockForUpdate()->findOrFail($settings['campus_id']);
            $period = AssessmentPeriod::query()->lockForUpdate()->findOrFail($period->id);
            $now = CarbonImmutable::now();
            $eligibleSources = fn (Builder $sessions) => $sessions
                ->where('kind', SessionKind::Regular)
                ->where('status', '!=', SessionStatus::Draft)
                ->where('starts_at', '<=', $now)
                ->where(fn (Builder $ended) => $ended->where('status', SessionStatus::Closed)->orWhere('ends_at', '<=', $now))
                ->whereHas('assignments', fn (Builder $assignments) => $assignments->forActiveStudents()->awaitingMakeup());
            $components = $period->assessmentSubjects()->whereHas('examSessions', $eligibleSources)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($components->isEmpty()) {
                return ['sessions' => 0, 'participants' => 0, 'remaining' => 0];
            }
            SchoolClass::query()->whereKey($components->pluck('school_class_id'))->orderBy('id')->lockForUpdate()->get();

            $sources = ExamSession::query()->whereIn('assessment_subject_id', $components->keys())->tap($eligibleSources)
                ->orderBy('id')->lockForUpdate()->get()->sortBy('starts_at');
            $rosters = ExamAssignment::query()->whereIn('exam_session_id', $sources->modelKeys())
                ->forActiveStudents()->awaitingMakeup()->orderBy('id')->lockForUpdate()->get()->groupBy('exam_session_id');
            $total = $rosters->sum(fn (Collection $roster) => $roster->count());
            $moved = 0;
            $created = 0;

            $firstStart = CarbonImmutable::parse($settings['makeup_starts_on'].' '.$settings['makeup_start_time']);
            $lastEnd = CarbonImmutable::parse($settings['makeup_ends_on'].' '.$settings['makeup_end_time']);
            $existing = ExamSession::query()->whereIn('source_session_id', $sources->modelKeys())
                ->where('kind', SessionKind::Makeup)
                ->where('status', $settings['makeup_status'])
                ->where('campus_id', $campus->id)
                ->where('starts_at', '>=', $firstStart)
                ->where('starts_at', '>', $now)
                ->where('ends_at', '<=', $lastEnd)
                ->orderBy('id')->lockForUpdate()->get()
                ->filter(fn (ExamSession $session) => $session->starts_at->isSameDay($session->ends_at)
                    && $session->starts_at->toTimeString() >= $firstStart->toTimeString()
                    && $session->ends_at->toTimeString() <= $lastEnd->toTimeString())
                ->sortBy('starts_at')->groupBy('source_session_id');
            foreach ($sources as $source) {
                foreach ($existing->get($source->id, collect()) as $target) {
                    $roster = $rosters->get($source->id, collect());
                    if ($roster->isEmpty()) {
                        break;
                    }
                    if ($target->assessment_subject_id !== $source->assessment_subject_id
                        || (int) $target->duration_minutes !== (int) $source->duration_minutes
                        || $target->starts_at->lt($source->ends_at)) {
                        continue;
                    }

                    $conflictingStudents = ExamAssignment::query()->whereIn('student_id', $roster->pluck('student_id'))
                        ->where('assessment_subject_id', '!=', $source->assessment_subject_id)
                        ->whereIn('status', [AssignmentStatus::Scheduled, AssignmentStatus::Started])
                        ->whereHas('examSession', fn (Builder $session) => $session
                            ->where('starts_at', '<', $target->ends_at)->where('ends_at', '>', $target->starts_at))
                        ->pluck('student_id');
                    $eligible = $roster->whereNotIn('student_id', $conflictingStudents);
                    $moved += $this->place($target, $eligible);
                    $rosters->put($source->id, $roster->diff($eligible));
                }
            }

            $groups = $sources->filter(fn (ExamSession $source) => $rosters->get($source->id)?->isNotEmpty())
                ->groupBy(fn (ExamSession $source) => ($source->schedule_group_id ?? 'session-'.$source->id).':'.$source->duration_minutes);
            foreach ($groups as $group) {
                $classIds = $group->map(fn (ExamSession $source) => $components[$source->assessment_subject_id]->school_class_id);
                $studentIds = $group->flatMap(fn (ExamSession $source) => $rosters[$source->id]->pluck('student_id'))->unique();
                $minutes = (int) $group->first()->duration_minutes;
                $availableFrom = max($now, $group->max('ends_at')->toImmutable())->ceilMinute();
                $startsAt = $this->findStart($firstStart, $lastEnd, $availableFrom, $minutes, $classIds, $studentIds);
                if ($startsAt === null) {
                    continue;
                }

                $groupId = (string) Str::uuid();
                foreach ($group as $source) {
                    $target = ExamSession::create([
                        'assessment_subject_id' => $source->assessment_subject_id,
                        'campus_id' => $campus->id,
                        'source_session_id' => $source->id,
                        'schedule_group_id' => $groupId,
                        'kind' => SessionKind::Makeup,
                        'status' => $settings['makeup_status'],
                        'starts_at' => $startsAt,
                        'ends_at' => $startsAt->addMinutes($minutes),
                        'duration_minutes' => $minutes,
                    ]);
                    $created++;
                    $moved += $this->place($target, $rosters[$source->id]);
                }
            }

            return ['sessions' => $created, 'participants' => $moved, 'remaining' => $total - $moved];
        }, 3);
    }

    private function findStart(
        CarbonImmutable $firstStart,
        CarbonImmutable $lastEnd,
        CarbonImmutable $availableFrom,
        int $minutes,
        Collection $classIds,
        Collection $studentIds,
    ): ?CarbonImmutable {
        $opens = $firstStart->toTimeString();
        $closes = $lastEnd->toTimeString();
        $earliest = max($availableFrom, $firstStart);

        if ($minutes < ExamSession::MIN_DURATION_MINUTES || $minutes > ExamSession::MAX_DURATION_MINUTES
            || $firstStart->addMinutes($minutes)->gt($firstStart->setTimeFromTimeString($closes))
            || $earliest->addMinutes($minutes)->gt($lastEnd)) {
            return null;
        }

        $busy = ExamSession::query()->where('starts_at', '<', $lastEnd)->where('ends_at', '>', $earliest)
            ->where(fn (Builder $sessions) => $sessions
                ->whereHas('assessmentSubject', fn (Builder $subject) => $subject->whereIn('school_class_id', $classIds))
                ->orWhereHas('assignments', fn (Builder $assignments) => $assignments
                    ->whereIn('student_id', $studentIds)->whereIn('status', [AssignmentStatus::Scheduled, AssignmentStatus::Started])))
            ->orderBy('id')->lockForUpdate()->get(['starts_at', 'ends_at'])->sortBy('starts_at');

        for ($day = $earliest->startOfDay(); $day->lte($lastEnd); $day = $day->addDay()) {
            $start = max($earliest, $day->setTimeFromTimeString($opens));
            $end = $day->setTimeFromTimeString($closes);
            foreach ($busy as $session) {
                if ($session->ends_at->lte($start)) {
                    continue;
                }
                if ($session->starts_at->gte($start->addMinutes($minutes))) {
                    break;
                }
                $start = $session->ends_at->toImmutable()->ceilMinute();
            }
            if ($start->addMinutes($minutes)->lte($end)) {
                return $start;
            }
        }

        return null;
    }

    private function place(ExamSession $target, Collection $roster): int
    {
        return ExamAssignment::query()->whereKey($roster->pluck('id'))
            ->where('exam_session_id', $target->source_session_id)
            ->where('assessment_subject_id', $target->assessment_subject_id)
            ->awaitingMakeup()->update([
                'exam_session_id' => $target->id,
                'status' => AssignmentStatus::Scheduled,
                'assigned_at' => now(),
            ]);
    }
}
