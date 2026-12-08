<?php

namespace App\Services\Exams;

use App\Enums\AssignmentStatus;
use App\Enums\MakeupMode;
use App\Enums\SessionKind;
use App\Enums\SessionStatus;
use App\Models\AssessmentPeriod;
use App\Models\Campus;
use App\Models\ExamAssignment;
use App\Models\ExamAttemptReset;
use App\Models\ExamSession;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PeriodMakeupScheduler
{
    public function __construct(private readonly ExamAttemptResetService $resets) {}

    /** @return array{sessions: int, participants: int, remaining: int, subjects: array<int, array{sessions: int, participants: int, remaining: int, ended: bool, already_scheduled: int}>} */
    public function schedule(AssessmentPeriod $period, array $settings, User $actor): array
    {
        return DB::transaction(function () use ($period, $settings, $actor): array {
            $campus = Campus::query()->where('is_active', true)->lockForUpdate()->findOrFail($settings['campus_id']);
            $period = AssessmentPeriod::query()->lockForUpdate()->findOrFail($period->id);
            $now = CarbonImmutable::now();
            $subjectIds = $settings['makeup_subject_ids'] ?? [];
            $mode = MakeupMode::from($settings['makeup_mode']);
            $retake = $mode === MakeupMode::Subject;
            $eligibleAssignments = fn (Builder $assignments) => $assignments->forActiveStudents($period->id)
                ->matchesSessionComponent()
                ->when($retake, fn (Builder $eligible) => $eligible->where('status', '!=', AssignmentStatus::Cancelled),
                    fn (Builder $eligible) => $eligible->awaitingRequiredMakeup());
            $endedSources = fn (Builder $sessions) => $sessions
                ->unless($retake, fn (Builder $sessions) => $sessions
                    ->where(fn (Builder $kinds) => $kinds->where('kind', SessionKind::Regular)
                        ->orWhere(fn (Builder $makeup) => $makeup
                            ->where('kind', SessionKind::Makeup)->whereNotNull('source_session_id'))))
                ->where('status', '!=', SessionStatus::Draft)
                ->where('starts_at', '<=', $now)
                ->where(fn (Builder $ended) => $ended->where('status', SessionStatus::Closed)->orWhere('ends_at', '<=', $now));
            $pendingAssignments = fn (Builder $assignments) => $assignments->forActiveStudents($period->id)
                ->matchesSessionComponent()->awaitingMakeup();
            $pendingSources = fn (Builder $sessions) => $sessions
                ->where('kind', SessionKind::Makeup)
                ->where('starts_at', '>', $now)
                ->where('status', '!=', SessionStatus::Closed)
                ->where(fn (Builder $mode) => $mode->whereNull('makeup_mode')->orWhere('makeup_mode', MakeupMode::Required))
                ->where(fn (Builder $source) => $source->whereHas('sourceSession', $endedSources)
                    ->orWhere(fn (Builder $unlinked) => $unlinked->whereNull('source_session_id')
                        ->whereHas('assessmentSubject.examSessions', $endedSources)));
            $eligibleSources = fn (Builder $sessions) => $sessions
                ->where(fn (Builder $sources) => $sources
                    ->where(fn (Builder $ended) => $ended->tap($endedSources)
                        ->where(fn (Builder $withRoster) => $withRoster->where('kind', SessionKind::Regular)
                            ->orWhereHas('assignments', $eligibleAssignments)))
                    ->when($retake, fn (Builder $sources) => $sources
                        ->orWhere(fn (Builder $pending) => $pending->tap($pendingSources)->whereHas('assignments', $pendingAssignments))));
            $selectedComponents = $period->assessmentSubjects()
                ->when($subjectIds, fn (Builder $components) => $components->whereIn('subject_id', $subjectIds));
            $emptySummary = ['sessions' => 0, 'participants' => 0, 'remaining' => 0, 'ended' => false, 'already_scheduled' => 0];
            $subjects = array_fill_keys($subjectIds, $emptySummary);
            if ($retake) {
                foreach ((clone $selectedComponents)->whereHas('examSessions', $endedSources)->distinct()->pluck('subject_id') as $subjectId) {
                    $subjects[$subjectId]['ended'] = true;
                }
                foreach ($this->alreadyScheduled($period, $subjectIds, $now) as $subjectId => $count) {
                    $subjects[$subjectId]['already_scheduled'] = (int) $count;
                }
            }

            $components = $selectedComponents->whereHas('examSessions', $eligibleSources)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($components->isEmpty()) {
                return ['sessions' => 0, 'participants' => 0, 'remaining' => 0, 'subjects' => $subjects];
            }
            SchoolClass::query()->whereKey($components->pluck('school_class_id'))->orderBy('id')->lockForUpdate()->get();

            $sources = ExamSession::query()->whereIn('assessment_subject_id', $components->keys())->tap($eligibleSources)
                ->orderBy('id')->lockForUpdate()->get()->sortBy('starts_at');
            // Older makeup sessions can lack a regular-session link. Keep them scoped to their component.
            $regularId = fn (ExamSession $session): ?int => $session->kind === SessionKind::Regular
                ? $session->id : $session->source_session_id;
            $sourceKey = fn (ExamSession $session): int|string => $regularId($session) ?? 'component-'.$session->assessment_subject_id;
            $pending = $sources->filter(fn (ExamSession $session) => $session->starts_at->gt($now));
            $pendingRequired = $pending->where('makeup_mode', MakeupMode::Required)
                ->loadMissing('sourceSession:id,duration_minutes')->keyBy('id');
            $duration = fn (ExamSession $source): int => (int) ($pendingRequired->get($source->id)?->sourceSession?->duration_minutes
                ?? $source->duration_minutes);
            $pendingIds = $pending->modelKeys();
            $rosters = ExamAssignment::query()->whereIn('exam_session_id', $sources->modelKeys())
                ->tap($eligibleAssignments)
                ->when($pendingIds !== [], fn (Builder $query) => $query
                    ->where(fn (Builder $roster) => $roster->whereNotIn('exam_session_id', $pendingIds)
                        ->orWhere(fn (Builder $pending) => $pending->whereIn('exam_session_id', $pendingIds)->tap($pendingAssignments))))
                ->when($retake, fn (Builder $query) => $query->with('attempt:id,exam_assignment_id'))
                ->orderBy('id')->lockForUpdate()->get()->groupBy('exam_session_id');
            foreach ($this->missingAssignments($period, $components, $sources, $retake) as $sourceId => $missing) {
                $rosters->put($sourceId, $rosters->get($sourceId, collect())->concat($missing));
            }

            $subjectOf = fn (ExamSession $session): int => $components[$session->assessment_subject_id]->subject_id;
            foreach ($sources as $source) {
                $subjectId = $subjectOf($source);
                $subjects[$subjectId] ??= $emptySummary;
                $subjects[$subjectId]['remaining'] += $rosters->get($source->id)?->count() ?? 0;
            }

            $place = function (ExamSession $source, ExamSession $target, Collection $roster, bool $created) use ($actor, $retake, $subjectOf, &$subjects): void {
                $moved = $source->is($target) ? $roster->count() : $this->place($source, $target, $roster, $actor, $retake);
                $subjectId = $subjectOf($source);
                $subjects[$subjectId]['participants'] += $moved;
                $subjects[$subjectId]['sessions'] += (int) $created;
                $subjects[$subjectId]['remaining'] -= $moved;
            };

            // Special retakes can use a closed session or replace a makeup that has not started.
            $sourceEnd = fn (ExamSession $source) => $retake ? $now : $source->ends_at->toImmutable();

            $firstStart = CarbonImmutable::parse($settings['makeup_starts_on'].' '.$settings['makeup_start_time']);
            $lastEnd = CarbonImmutable::parse($settings['makeup_ends_on'].' '.$settings['makeup_end_time']);
            $regularIds = $sources->map($regularId)->filter()->unique();
            $unlinkedComponents = $sources->filter(fn (ExamSession $source) => $regularId($source) === null)
                ->pluck('assessment_subject_id')->unique();
            $existing = ExamSession::query()
                ->where(fn (Builder $sessions) => $sessions->whereIn('source_session_id', $regularIds)
                    ->when($unlinkedComponents->isNotEmpty(), fn (Builder $sessions) => $sessions
                        ->orWhere(fn (Builder $unlinked) => $unlinked->whereNull('source_session_id')
                            ->whereIn('assessment_subject_id', $unlinkedComponents))))
                ->where('kind', SessionKind::Makeup)
                ->where(fn (Builder $sessions) => $sessions->whereNull('makeup_mode')->orWhere('makeup_mode', $mode))
                ->where('status', $settings['makeup_status'])
                ->where('campus_id', $campus->id)
                ->where('starts_at', '>=', $firstStart)
                ->where('starts_at', '>', $now)
                ->where('ends_at', '<=', $lastEnd)
                ->orderBy('id')->lockForUpdate()->get()
                ->filter(fn (ExamSession $session) => $session->starts_at->isSameDay($session->ends_at)
                    && $session->starts_at->toTimeString() >= $firstStart->toTimeString()
                    && $session->ends_at->toTimeString() <= $lastEnd->toTimeString())
                ->sortBy('starts_at')->groupBy($sourceKey);
            $reuse = function (ExamSession $source) use (&$existing, $sourceKey, &$rosters, $duration, $sourceEnd, $retake, $mode, $place): void {
                $targets = $existing->get($sourceKey($source), collect())
                    ->sortBy(fn (ExamSession $target) => $target->id !== $source->id);
                foreach ($targets as $target) {
                    $roster = $rosters->get($source->id, collect());
                    if ($roster->isEmpty()) {
                        break;
                    }
                    if ($target->assessment_subject_id !== $source->assessment_subject_id
                        || (int) $target->duration_minutes !== $duration($source)
                        || $target->starts_at->lt($sourceEnd($source))) {
                        continue;
                    }

                    if ($retake && $this->overlappingSessions(
                        $target->starts_at->toImmutable(), $target->ends_at->toImmutable(),
                        $roster->pluck('student_id'), [$source->id, $target->id],
                    )->orderBy('id')->lockForUpdate()->first(['id'])) {
                        continue;
                    }

                    if ($target->makeup_mode === null) {
                        $target->update(['makeup_mode' => $mode]);
                    }
                    $place($source, $target, $roster, false);
                    $rosters->put($source->id, collect());
                }
            };
            $sources->each($reuse);

            $groups = $sources->filter(fn (ExamSession $source) => $rosters->get($source->id)?->isNotEmpty())
                ->groupBy(fn (ExamSession $source) => ($source->schedule_group_id ?? 'session-'.$source->id).':'.$duration($source));
            foreach ($groups as $group) {
                $group->each($reuse);
                $group = $group->filter(fn (ExamSession $source) => $rosters->get($source->id)?->isNotEmpty());
                if ($group->isEmpty()) {
                    continue;
                }

                $studentIds = $group->flatMap(fn (ExamSession $source) => $rosters[$source->id]->pluck('student_id'))->unique();
                $minutes = $duration($group->first());
                $availableFrom = max($now, $group->map($sourceEnd)->max())->ceilMinute();
                $startsAt = $this->findStart(
                    $firstStart, $lastEnd, $availableFrom, $minutes, $studentIds, $group->modelKeys(), allowOverlap: ! $retake,
                );
                if ($startsAt === null) {
                    continue;
                }

                $groupId = (string) Str::uuid();
                foreach ($group as $source) {
                    $target = ExamSession::create([
                        'assessment_subject_id' => $source->assessment_subject_id,
                        'campus_id' => $campus->id,
                        'source_session_id' => $regularId($source),
                        'schedule_group_id' => $groupId,
                        'kind' => SessionKind::Makeup,
                        'makeup_mode' => $mode,
                        'status' => $settings['makeup_status'],
                        'starts_at' => $startsAt,
                        'ends_at' => $startsAt->addMinutes($minutes),
                        'duration_minutes' => $minutes,
                    ]);
                    $place($source, $target, $rosters[$source->id], true);
                    $key = $sourceKey($source);
                    if (! $existing->has($key)) {
                        $existing->put($key, collect());
                    }
                    $existing->get($key)->push($target);
                }
            }

            return [
                'sessions' => array_sum(array_column($subjects, 'sessions')),
                'participants' => array_sum(array_column($subjects, 'participants')),
                'remaining' => array_sum(array_column($subjects, 'remaining')),
                'subjects' => $retake ? $subjects : [],
            ];
        }, 3);
    }

    /** @return array{participants: int, sessions: int, unchanged: int} */
    public function rescheduleRequired(AssessmentPeriod $period, array $settings, User $actor): array
    {
        return DB::transaction(function () use ($period, $settings, $actor): array {
            $campus = Campus::query()->where('is_active', true)->lockForUpdate()->findOrFail($settings['campus_id']);
            $period = AssessmentPeriod::query()->lockForUpdate()->findOrFail($period->id);
            $components = $period->assessmentSubjects()->with('subject:id,name')
                ->when($settings['makeup_subject_id'] ?? null, fn (Builder $query, int $subject) => $query->where('subject_id', $subject))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            SchoolClass::query()->whereKey($components->pluck('school_class_id'))
                ->orderBy('id')->lockForUpdate()->get();

            $sources = ExamSession::query()->whereIn('assessment_subject_id', $components->keys())
                ->where('kind', SessionKind::Makeup)->where('makeup_mode', MakeupMode::Required)
                ->with('sourceSession:id,ends_at')->withCount('assignments')
                ->orderBy('id')->lockForUpdate()->get()->sortBy('starts_at');
            $pending = ExamAssignment::query()->whereIn('exam_session_id', $sources->modelKeys())
                ->matchesSessionComponent()->forActiveStudents($period->id)->awaitingRequiredMakeup()
                ->orderBy('id')->lockForUpdate()->get();
            $rosters = $pending->groupBy('exam_session_id');

            $groups = $sources->whereIn('id', $rosters->keys())->groupBy(
                fn (ExamSession $source) => ($source->schedule_group_id ?? 'session-'.$source->id).':'.$source->duration_minutes
            );
            $now = CarbonImmutable::now();
            $first = CarbonImmutable::parse($settings['makeup_starts_on'].' '.$settings['makeup_start_time']);
            $last = CarbonImmutable::parse($settings['makeup_ends_on'].' '.$settings['makeup_end_time']);
            $status = SessionStatus::from($settings['makeup_status']);
            $unplaced = array_fill_keys($pending->modelKeys(), true);
            $result = ['participants' => 0, 'sessions' => 0, 'unchanged' => 0];

            foreach ($groups as $group) {
                $firstSession = $group->first();
                $minutes = (int) $firstSession->duration_minutes;
                $studentIds = $group->flatMap(fn (ExamSession $source) => $rosters[$source->id]->pluck('student_id'))->unique();
                $availableFrom = max($now, $group->max(fn (ExamSession $source) => $source->sourceSession?->ends_at->toImmutable()))->ceilMinute();
                $startsAt = $this->findStart(
                    $first, $last, $availableFrom, $minutes, $studentIds, [], allowOverlap: false,
                    ignoredAssignments: array_keys($unplaced),
                );
                if ($startsAt === null) {
                    $subject = $components[$firstSession->assessment_subject_id]->subject->name;
                    throw ValidationException::withMessages([
                        'makeup_end_time' => "Tidak ada slot yang cukup untuk {$subject} ({$minutes} menit). Perluas rentang tanggal atau jam. Jadwal belum diubah.",
                    ])->errorBag('requiredMakeupReschedule');
                }

                $endsAt = $startsAt->addMinutes($minutes);
                $editInPlace = $group->every(fn (ExamSession $source) => $source->status !== SessionStatus::Closed
                    && (int) $source->assignments_count === $rosters[$source->id]->count())
                    && $firstSession->scheduleGroup()->count() === $group->count();
                $newGroupId = (string) Str::uuid();
                foreach ($group as $source) {
                    $roster = $rosters[$source->id];
                    foreach ($roster->modelKeys() as $id) {
                        unset($unplaced[$id]);
                    }
                    $sameSchedule = $source->starts_at->eq($startsAt) && $source->ends_at->eq($endsAt)
                        && $source->campus_id === $campus->id && $source->status === $status;
                    if ($sameSchedule && $roster->every(fn (ExamAssignment $assignment) => $assignment->status === AssignmentStatus::Scheduled)) {
                        $result['unchanged'] += $roster->count();

                        continue;
                    }

                    $attributes = ['starts_at' => $startsAt, 'ends_at' => $endsAt, 'campus_id' => $campus->id, 'status' => $status];
                    $target = $source;
                    if (! $sameSchedule && ! $editInPlace) {
                        $target = ExamSession::create($attributes + [
                            'assessment_subject_id' => $source->assessment_subject_id,
                            'source_session_id' => $source->source_session_id,
                            'schedule_group_id' => $newGroupId,
                            'kind' => SessionKind::Makeup,
                            'makeup_mode' => MakeupMode::Required,
                            'room_name' => $source->room_name,
                            'duration_minutes' => $minutes,
                        ]);
                    } elseif (! $sameSchedule) {
                        $source->update($attributes);
                    }

                    $moved = $this->place($source, $target, $roster, $actor, false);
                    if ($moved !== $roster->count()) {
                        throw ValidationException::withMessages([
                            'makeup_end_time' => 'Daftar peserta berubah saat jadwal diproses. Muat ulang, lalu simpan kembali.',
                        ])->errorBag('requiredMakeupReschedule');
                    }
                    $result['participants'] += $moved;
                    $result['sessions']++;
                }
            }

            return $result;
        }, 3);
    }

    private function missingAssignments(
        AssessmentPeriod $period,
        Collection $components,
        Collection $sources,
        bool $retake,
    ): Collection {
        $regular = $sources->where('kind', SessionKind::Regular)->sortByDesc('starts_at')->unique('assessment_subject_id');
        if ($regular->isEmpty()) {
            return collect();
        }

        $componentIds = $regular->pluck('assessment_subject_id');
        $classIds = $components->only($componentIds->all())->pluck('school_class_id')->unique();
        $students = Student::query()->where('is_active', true)->participantsInPeriod($period)
            ->whereIn('school_class_id', $classIds)
            ->with(['examAssignments' => fn ($assignments) => $assignments
                ->whereIn('assessment_subject_id', $componentIds)
                ->select(['id', 'student_id', 'assessment_subject_id'])])
            ->orderBy('id')->lockForUpdate()->get()->groupBy('school_class_id');

        $detached = $retake ? collect() : ExamAttemptReset::query()->whereNull('exam_assignment_id')
            ->whereIn('snapshot->deleted_schedule->assessment_subject_id', $componentIds)
            ->withCasts(['deleted_schedule' => 'array'])->get(['snapshot->deleted_schedule as deleted_schedule'])
            ->toBase()
            ->mapToGroups(fn (ExamAttemptReset $reset) => [
                $reset->deleted_schedule['assessment_subject_id'] => (int) ($reset->deleted_schedule['student_id'] ?? 0),
            ]);

        return $regular->mapWithKeys(function (ExamSession $source) use ($components, $students, $detached): array {
            $componentId = $source->assessment_subject_id;
            $classId = $components[$componentId]->school_class_id;
            $previousStudents = $detached->get($componentId, collect());
            $missing = $students->get($classId, collect())
                ->reject(fn (Student $student) => $previousStudents->contains($student->id)
                    || $student->examAssignments->contains('assessment_subject_id', $componentId))
                ->map(fn (Student $student) => new ExamAssignment([
                    'student_id' => $student->id,
                    'assessment_subject_id' => $componentId,
                ]));

            return [$source->id => $missing];
        })->filter(fn (Collection $missing) => $missing->isNotEmpty());
    }

    private function alreadyScheduled(AssessmentPeriod $period, array $subjectIds, CarbonImmutable $now): Collection
    {
        return ExamAssignment::query()->forActiveStudents($period->id)->matchesSessionComponent()
            ->join('assessment_subjects', 'assessment_subjects.id', '=', 'exam_assignments.assessment_subject_id')
            ->where('assessment_subjects.assessment_period_id', $period->id)
            ->whereIn('assessment_subjects.subject_id', $subjectIds)
            ->where('exam_assignments.status', AssignmentStatus::Scheduled)
            ->whereHas('examSession', fn (Builder $session) => $session->where('kind', SessionKind::Makeup)
                ->where('makeup_mode', MakeupMode::Subject)->where('starts_at', '>', $now)
                ->where('status', '!=', SessionStatus::Closed))
            ->groupBy('assessment_subjects.subject_id')
            ->selectRaw('assessment_subjects.subject_id, COUNT(*) as participants')
            ->pluck('participants', 'subject_id');
    }

    private function findStart(
        CarbonImmutable $firstStart,
        CarbonImmutable $lastEnd,
        CarbonImmutable $availableFrom,
        int $minutes,
        Collection $studentIds,
        array $sourceIds,
        bool $allowOverlap,
        array $ignoredAssignments = [],
    ): ?CarbonImmutable {
        $opens = $firstStart->toTimeString();
        $closes = $lastEnd->toTimeString();
        $earliest = max($availableFrom, $firstStart);

        if ($minutes < ExamSession::MIN_DURATION_MINUTES || $minutes > ExamSession::MAX_DURATION_MINUTES
            || $firstStart->addMinutes($minutes)->gt($firstStart->setTimeFromTimeString($closes))
            || $earliest->addMinutes($minutes)->gt($lastEnd)) {
            return null;
        }

        $busy = $this->overlappingSessions($earliest, $lastEnd, $studentIds, $sourceIds, $ignoredAssignments)
            ->orderBy('id')->lockForUpdate()->get(['starts_at', 'ends_at'])->sortBy('starts_at');

        // Prefer separate windows for the same student when the selected range has room.
        $fallback = null;
        for ($day = $earliest->startOfDay(); $day->lte($lastEnd); $day = $day->addDay()) {
            $start = max($earliest, $day->setTimeFromTimeString($opens));
            $end = $day->setTimeFromTimeString($closes);
            if ($allowOverlap && $fallback === null && $start->addMinutes($minutes)->lte($end)) {
                $fallback = $start;
            }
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

        return $fallback;
    }

    private function overlappingSessions(
        CarbonImmutable $start,
        CarbonImmutable $end,
        Collection $studentIds,
        array $ignoredSessions,
        array $ignoredAssignments = [],
    ): Builder {
        return ExamSession::query()->whereNotIn('id', $ignoredSessions)
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)
            ->where('status', '!=', SessionStatus::Closed)
            ->whereHas('assignments', fn (Builder $assignments) => $assignments
                ->whereIntegerNotInRaw('exam_assignments.id', $ignoredAssignments)
                ->whereIn('student_id', $studentIds)->whereIn('status', [AssignmentStatus::Scheduled, AssignmentStatus::Started]));
    }

    private function place(ExamSession $source, ExamSession $target, Collection $roster, User $actor, bool $retake): int
    {
        $existing = $roster->filter(fn (ExamAssignment $assignment) => $assignment->exists);
        if ($retake) {
            foreach ($existing->filter(fn (ExamAssignment $assignment) => $assignment->attempt !== null) as $assignment) {
                $this->resets->archiveForSubjectMakeup($assignment, $source, $target, $actor);
            }
        }

        $moved = ExamAssignment::query()->whereKey($existing->pluck('id')->all())
            ->where('exam_session_id', $source->id)
            ->where('assessment_subject_id', $target->assessment_subject_id)
            ->when($retake, fn (Builder $roster) => $roster->where('status', '!=', AssignmentStatus::Cancelled)->whereDoesntHave('attempt'),
                fn (Builder $roster) => $roster->awaitingRequiredMakeup())->update([
                'exam_session_id' => $target->id,
                'status' => AssignmentStatus::Scheduled,
                'assigned_at' => now(),
            ]);

        // Place students without an original assignment directly in the new session.
        foreach ($roster->reject(fn (ExamAssignment $assignment) => $assignment->exists) as $missing) {
            $assignment = ExamAssignment::query()->firstOrCreate([
                'student_id' => $missing->student_id,
                'assessment_subject_id' => $target->assessment_subject_id,
            ], [
                'exam_session_id' => $target->id,
                'status' => AssignmentStatus::Scheduled,
                'assigned_at' => now(),
            ]);
            $moved += (int) $assignment->wasRecentlyCreated;
        }

        return $moved;
    }
}
