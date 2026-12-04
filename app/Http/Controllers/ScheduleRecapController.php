<?php

namespace App\Http\Controllers;

use App\Enums\AssignmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\SessionKind;
use App\Enums\SessionStatus;
use App\Models\AssessmentPeriod;
use App\Models\ExamAssignment;
use App\Models\ExamSession;
use App\Models\SchoolClass;
use App\Models\SchoolProfile;
use App\Support\ExamSessionFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class ScheduleRecapController extends Controller
{
    private const TIMEZONE = 'Asia/Jakarta';

    private const WEEKDAYS = [
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
        7 => 'Minggu',
    ];

    private const KINDS = ['regular' => 'Reguler', 'makeup' => 'Susulan'];

    private const PARTICIPANT_LABELS = [
        'pending' => 'Belum mulai',
        'working' => 'Mengerjakan',
        'locked' => 'Terkunci',
        'completed' => 'Selesai',
        'absent' => 'Tidak hadir',
        'stopped' => 'Dihentikan',
    ];

    private const STATUSES = [
        'published' => 'Terbit',
        'active' => 'Aktif',
        'draft' => 'Draf',
        'closed' => 'Selesai',
    ];

    public function __invoke(Request $request): Response
    {
        $filters = $request->validate([
            ...Arr::only(ExamSessionFilters::rules(), ['academic_year_id', 'session_subject_id', 'session_id', 'month', 'year', 'schedule_section']),
            'detail' => ['nullable', 'boolean'],
            'rombel_id' => ['nullable', 'integer', 'min:1'],
            'session_period_id' => ['nullable', 'integer', 'min:1'],
            'session_class_id' => ['nullable', 'integer', 'min:1'],
            'session_grade_level' => ['nullable', 'integer', 'min:1'],
            'session_date' => ['nullable', 'date_format:Y-m-d'],
            'session_weekday' => ['nullable', 'integer', 'between:1,7'],
            'session_search' => ['nullable', 'string', 'max:255'],
            'session_kind' => ['nullable', Rule::enum(SessionKind::class)],
            'session_status' => ['nullable', Rule::in(['ready', ...array_keys(self::STATUSES)])],
        ]);
        $detailed = $request->boolean('detail');
        $periodId = $filters['session_period_id'] ?? null;
        $rombelId = $detailed ? ($filters['rombel_id'] ?? null) : null;
        $classId = $filters['session_class_id'] ?? null;
        $gradeLevel = $filters['session_grade_level']
            ?? ($classId ? SchoolClass::whereKey($classId)->value('grade_level') : null);
        $gradeLevel = $gradeLevel === null ? null : (int) $gradeLevel;
        $weekday = isset($filters['session_weekday']) ? (int) $filters['session_weekday'] : null;
        $weekdayLabel = $weekday === null ? null : self::WEEKDAYS[$weekday];
        $date = $filters['session_date'] ?? null;
        $search = trim($filters['session_search'] ?? '');
        $section = $filters['schedule_section'] ?? null;
        $kind = $filters['session_kind'] ?? null;
        $status = $filters['session_status'] ?? null;

        $sessions = ExamSessionFilters::sessions(
            ExamSession::query(), Arr::only($filters, ['academic_year_id', 'session_subject_id', 'session_id', 'schedule_section', 'session_kind'])
                + ($date === null ? Arr::only($filters, ['month', 'year']) : []),
        )
            ->whereHas('assessmentSubject', function (Builder $query) use ($periodId, $classId, $gradeLevel, $search, $rombelId): void {
                $query->when($periodId, fn (Builder $subjects) => $subjects->where('assessment_period_id', $periodId))
                    ->when($gradeLevel !== null, fn (Builder $subjects) => $subjects
                        ->whereHas('schoolClass', fn (Builder $classes) => $classes->where('grade_level', $gradeLevel)))
                    ->when($rombelId, fn (Builder $subjects) => $subjects->where('school_class_id', $rombelId))
                    ->when($classId && $gradeLevel === null, fn (Builder $subjects) => $subjects->where('school_class_id', $classId));

                if ($search !== '') {
                    $query->whereHas('subject', fn (Builder $subject) => $subject
                        ->where(fn (Builder $matches) => $matches->where('name', 'like', '%'.$search.'%')
                            ->orWhere('code', 'like', '%'.$search.'%')));
                }
            })
            ->when($status, fn (Builder $query) => $status === 'ready'
                ? $query->whereIn('status', [SessionStatus::Published, SessionStatus::Active])
                : $query->where('status', $status))
            ->with(['assessmentSubject.assessmentPeriod.academicYear', 'assessmentSubject.schoolClass', 'assessmentSubject.subject', 'campus'])
            ->when($detailed, fn (Builder $query) => $query->with('sourceSession'),
                fn (Builder $query) => $query->withCount(['assignments as participant_count' => fn (Builder $roster) => $roster
                    ->visibleInRoster()->where('status', '!=', AssignmentStatus::Cancelled)]))
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();

        $dates = $sessions->mapWithKeys(function (ExamSession $session): array {
            $start = $session->starts_at->copy()->timezone(self::TIMEZONE)->locale('id');

            return [$start->toDateString() => $start->isoFormat('dddd, D MMMM YYYY')];
        });
        $dateLabel = $date === null ? null : Carbon::parse($date, self::TIMEZONE)
            ->locale('id')->isoFormat('dddd, D MMMM YYYY');
        $sessions = $sessions->filter(function (ExamSession $session) use ($date, $weekday): bool {
            $start = $session->starts_at->copy()->timezone(self::TIMEZONE);

            return $date !== null ? $start->toDateString() === $date : ($weekday === null || $start->isoWeekday() === $weekday);
        });

        $participantCounts = $detailed ? $this->participantCounts($sessions) : collect();
        $periods = AssessmentPeriod::with('academicYear')->when($filters['academic_year_id'] ?? null, fn ($query, $year) => $query
            ->where('academic_year_id', $year))->orderByDesc('starts_on')->get();
        $period = $periods->find($periodId);
        $gradeOptions = SchoolClass::query()->distinct()->orderBy('grade_level')->pluck('grade_level')
            ->mapWithKeys(fn (int $level) => [$level => $this->gradeLabel($level)]);
        $rombels = $detailed
            ? SchoolClass::query()->when($filters['academic_year_id'] ?? null, fn (Builder $classes, $year) => $classes->where('academic_year_id', $year))
                ->with('academicYear:id,name')->orderBy('grade_level')->orderBy('name')->get(['id', 'name', 'academic_year_id'])
            : collect();
        $school = SchoolProfile::query()->first();
        $schoolName = $school?->name ?? config('app.name');
        $statuses = ['ready' => 'Terbit atau aktif', ...self::STATUSES];
        $filterLabel = collect([
            $dateLabel ?? ($weekdayLabel ? 'Hari '.$weekdayLabel : null),
            isset($filters['month']) ? Carbon::create(2026, (int) $filters['month'], 1)->locale('id')->translatedFormat('F') : null,
            $filters['year'] ?? null,
            $section ? ExamSessionFilters::SECTIONS[$section] : ($kind ? self::KINDS[$kind] : null),
            $status ? $statuses[$status] : null,
            $search !== '' ? 'Pencarian “'.$search.'”' : null,
        ])->filter()->implode(' · ');
        $hasDraft = $sessions->contains('status', SessionStatus::Draft);
        $groups = $sessions->groupBy('assessmentSubject.assessment_period_id')
            ->map(fn (Collection $group) => [
                'period' => $this->periodLabel($group->first()->assessmentSubject->assessmentPeriod),
                'rows' => $group->groupBy($this->scheduleKey(...))->map(fn (Collection $schedules) => $this->row($schedules, $participantCounts, $detailed)),
            ]);
        $rows = $groups->flatMap(fn (array $group) => $group['rows']->values());

        $shareLines = ['*Jadwal Ujian*', $schoolName];
        if ($hasDraft) {
            $shareLines[] = 'Rekap memuat draf. Jadwal draf masih dapat berubah dan menunggu penerbitan panitia.';
        }
        foreach ($groups as $group) {
            $shareLines[] = "\n*".$group['period'].'*';
            foreach ($group['rows']->groupBy('date') as $scheduleDay => $dateRows) {
                $shareLines[] = "*{$scheduleDay}*";
                foreach ($dateRows as $row) {
                    $shareLines[] = "• {$row['time']} WIB · {$row['subject']} · {$row['grade']} · {$row['kind']} ({$row['status']}) · {$row['duration']} menit";
                    foreach ($row['locations'] as $location) {
                        $shareLines[] = "  {$location}";
                    }
                }
            }
        }

        $scope = ($period ? $this->periodLabel($period) : 'Semua periode').' · '
            .($rombels->firstWhere('id', $rombelId)?->name ?? ($gradeLevel === null ? 'Semua kelas' : $this->gradeLabel($gradeLevel)));
        $filename = ($detailed ? 'rekap-detail-ujian' : 'rekap-jadwal-ujian').($section ? '-'.$section : '')
            .($date ? '-'.$date : ($weekdayLabel ? '-'.strtolower($weekdayLabel) : ''));

        return response()->view('scheduling.recap', [
            'school' => $school,
            'periods' => $periods,
            'gradeOptions' => $gradeOptions,
            'gradeLevel' => $gradeLevel,
            'dates' => $dates,
            'date' => $date,
            'filename' => $filename,
            'detailed' => $detailed,
            'rombels' => $rombels,
            'participantLabels' => self::PARTICIPANT_LABELS,
            'sectionSummary' => $detailed ? $rows->groupBy('section')->map(fn (Collection $type) => [
                'schedules' => $type->count(),
                'classes' => $type->sum(fn (array $row) => $row['classSessions']->count()),
                'stats' => $this->totals($type->flatMap(fn (array $row) => $row['classSessions'])),
            ]) : collect(),
            'participantTotals' => $detailed ? $this->totals($rows->flatMap(fn (array $row) => $row['classSessions'])) : [],
            'statuses' => $statuses,
            'filters' => $filters,
            'filterLabel' => $filterLabel,
            'backUrl' => route('scheduling.index', Arr::only($filters, ['session_period_id', 'session_search', 'session_kind', 'academic_year_id', 'session_subject_id', 'session_id', 'month', 'year', 'schedule_section'])
                + array_filter(['date' => $date, 'weekday' => $weekday, 'status' => $status === 'ready' ? null : $status, 'session_class_id' => $rombelId ?? $classId])).'#sesi-ujian',
            'groups' => $groups,
            'scope' => $scope,
            'hasDraft' => $hasDraft,
            'sessionCount' => $rows->count(),
            'makeupCount' => $rows->where('makeup', true)->count(),
            'shareText' => implode("\n", $shareLines),
            'generatedAt' => now()->timezone(self::TIMEZONE)->format('d/m/Y H:i').' WIB',
        ])->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    private function periodLabel(AssessmentPeriod $period): string
    {
        return $period->name.' · '.$period->academicYear->name;
    }

    private function gradeLabel(int $level): string
    {
        return 'Kelas '.match ($level) {
            10 => 'X / 10',
            11 => 'XI / 11',
            12 => 'XII / 12',
            default => (string) $level,
        };
    }

    private function scheduleKey(ExamSession $session): string
    {
        return implode('|', [
            $session->assessmentSubject->subject_id,
            $session->assessmentSubject->schoolClass->grade_level,
            $session->starts_at->getTimestamp(),
            $session->ends_at->getTimestamp(),
            $session->duration_minutes,
            $session->kind->value,
            $session->makeup_mode?->value,
            $session->status->value,
        ]);
    }

    private function participantCounts(Collection $sessions): Collection
    {
        if ($sessions->isEmpty()) {
            return collect();
        }

        $status = 'COALESCE(exam_attempts.status, exam_assignments.status)';
        $inProgress = [AttemptStatus::InProgress->value, AssignmentStatus::Started->value];
        return ExamAssignment::query()->visibleInRoster()
            ->whereIntegerInRaw('exam_assignments.exam_session_id', $sessions->modelKeys())
            ->where('exam_assignments.status', '!=', AssignmentStatus::Cancelled)
            ->leftJoin('exam_attempts', 'exam_attempts.exam_assignment_id', '=', 'exam_assignments.id')
            ->select('exam_assignments.exam_session_id')
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw("COUNT(CASE WHEN $status = ? THEN 1 END) AS pending", [AssignmentStatus::Scheduled->value])
            ->selectRaw("COUNT(CASE WHEN $status IN (?, ?) AND exam_attempts.security_locked_at IS NULL THEN 1 END) AS working", $inProgress)
            ->selectRaw("COUNT(CASE WHEN $status IN (?, ?) AND exam_attempts.security_locked_at IS NOT NULL THEN 1 END) AS locked", $inProgress)
            ->selectRaw("COUNT(CASE WHEN $status IN (?, ?) THEN 1 END) AS completed", [AttemptStatus::Submitted->value, AssignmentStatus::Completed->value])
            ->selectRaw("COUNT(CASE WHEN $status = ? THEN 1 END) AS absent", [AssignmentStatus::Absent->value])
            ->selectRaw("COUNT(CASE WHEN $status = ? THEN 1 END) AS stopped", [AttemptStatus::Terminated->value])
            ->groupBy('exam_assignments.exam_session_id')
            ->toBase()->get()->keyBy('exam_session_id')
            ->map(fn ($counts) => array_map('intval', Arr::only((array) $counts, ['total', ...array_keys(self::PARTICIPANT_LABELS)])));
    }

    private function totals(Collection $classSessions): array
    {
        $counts = ['total', ...array_keys(self::PARTICIPANT_LABELS)];

        return array_combine($counts, array_map(fn ($key) => $classSessions->sum('counts.'.$key), $counts));
    }

    private function row(Collection $sessions, Collection $participantCounts, bool $detailed): array
    {
        $session = $sessions->first();
        $start = $session->starts_at->copy()->timezone(self::TIMEZONE);
        $end = $session->ends_at->copy()->timezone(self::TIMEZONE);
        $endFormat = $start->isSameDay($end) ? 'H:i' : 'd/m/Y H:i';

        $section = $session->kind === SessionKind::Regular ? 'regular' : ($session->makeup_mode?->value ?? 'unclassified');
        $classSessions = $detailed ? $sessions->sortBy('assessmentSubject.schoolClass.name', SORT_NATURAL)->map(fn (ExamSession $classSession) => [
            'id' => $classSession->id,
            'name' => $classSession->assessmentSubject->schoolClass->name,
            'campus' => $classSession->campus?->name,
            'room' => $classSession->room_name,
            'source' => $classSession->sourceSession?->formattedWindow(),
            'counts' => $participantCounts->get($classSession->id, array_fill_keys(['total', ...array_keys(self::PARTICIPANT_LABELS)], 0)),
        ]) : collect();

        return [
            'date' => $start->locale('id')->isoFormat('dddd, D MMMM YYYY'),
            'time' => $start->format('H:i').' – '.$end->format($endFormat),
            'subject' => $session->assessmentSubject->subject->name,
            'subjectCode' => $session->assessmentSubject->subject->code,
            'grade' => $this->gradeLabel($session->assessmentSubject->schoolClass->grade_level),
            'kind' => $detailed ? ExamSessionFilters::SECTIONS[$section] : ($session->makeup_mode?->label() ?? self::KINDS[$session->kind->value]),
            'section' => $section,
            'classSessions' => $classSessions,
            'makeup' => $session->kind === SessionKind::Makeup,
            'status' => self::STATUSES[$session->status->value],
            'draft' => $session->status === SessionStatus::Draft,
            'locations' => $sessions->pluck('campus.name')->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'duration' => $session->duration_minutes,
            'participants' => $detailed ? $classSessions->sum('counts.total') : $sessions->sum('participant_count'),
        ];
    }
}
