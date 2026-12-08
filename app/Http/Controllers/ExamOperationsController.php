<?php

namespace App\Http\Controllers;

use App\Enums\AssignmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\SessionKind;
use App\Enums\SessionStatus;
use App\Enums\UserRole;
use App\Models\AcademicYear;
use App\Models\AssessmentPeriod;
use App\Models\DailyCheckin;
use App\Models\ExamAssignment;
use App\Models\ExamAttempt;
use App\Models\ExamSession;
use App\Models\SchoolProfile;
use App\Models\TrialExam;
use App\Services\Exams\ExamAttemptResetService;
use App\Services\Exams\ExamAttemptService;
use App\Services\Exams\ExamResetAllowance;
use App\Services\Exams\ExamSecurityService;
use App\Services\Exams\ExamSessionService;
use App\Support\ExamParticipantStatus;
use App\Support\ExamSchedule;
use App\Support\ExamSessionFilters;
use App\Support\TablePagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ExamOperationsController extends Controller
{
    private const WEEKDAYS = ExamSessionFilters::WEEKDAYS;

    private const ACTIVITY_PAGE_SIZES = ['10' => '10', '15' => '15', '20' => '20', '50' => '50'];

    private const RECAP_STATUSES = ['total', 'scheduled', 'in_progress', 'locked', 'submitted', 'absent', 'terminated', 'cancelled'];

    private const SESSION_LABELS = ['draft' => 'Draf', 'published' => 'Terbit', 'active' => 'Aktif', 'closed' => 'Ditutup'];

    private const PARTICIPANT_LABELS = ExamParticipantStatus::LABELS;

    private const ACTIVITY_STATUS_FILTERS = [
        'scheduled', 'in_progress', 'submitted', 'makeup_required', 'makeup_completed', 'locked', 'terminated', 'cancelled',
    ];

    private const CHECKIN_LABELS = ['verified' => 'Terverifikasi', 'review' => 'Perlu diperiksa', 'rejected' => 'Ditolak'];

    public function index(Request $request): View
    {
        $filters = $this->indexFilters($request);
        $sessions = $this->indexSessions($request, $filters);
        $attempts = ExamAttempt::query()->whereHas('assignment', fn ($query) => $query
            ->whereIn('exam_session_id', (clone $sessions)->select('id')));

        $sessionRows = (clone $sessions)
            ->with(['assessmentSubject.assessmentPeriod', 'assessmentSubject.subject', 'assessmentSubject.schoolClass', 'campus'])
            ->withCount(['assignments' => fn ($query) => $query->visibleInRoster()])->orderByDesc('starts_at')->get();
        $groups = $sessionRows
            ->groupBy(fn (ExamSession $session): string => $session->schedule_group_id ?? 'class-'.$session->id)
            ->map(function ($members): ExamSession {
                $representative = clone $members->first();
                $representative->setRelation('scheduleMembers', $members->sortBy('assessmentSubject.schoolClass.name', SORT_NATURAL)->values());

                return $representative;
            })->values();
        $groupedSessions = TablePagination::collection($groups, 'sessions_page');
        $activitySessions = $this->activitySessions($sessions, $filters);
        $classSessions = $sessionRows->filter(fn (ExamSession $session) => ! isset($filters['activity_date'])
            || $session->starts_at->toDateString() === $filters['activity_date']);
        $subjectSessions = $classSessions->filter(function (ExamSession $session) use ($filters): bool {
            $class = $session->assessmentSubject->schoolClass;

            return (! isset($filters['activity_class_id']) || $class->id === (int) $filters['activity_class_id'])
                && (! isset($filters['activity_grade_level']) || $class->grade_level === (int) $filters['activity_grade_level']);
        });

        return view('operations.index', [
            'filters' => $filters,
            'sessionFilterOptions' => ExamSessionFilters::options($filters, $this->allowedSessions($request)),
            'weekdays' => self::WEEKDAYS,
            'academicYears' => AcademicYear::query()->orderByDesc('starts_on')->get(),
            'flyerPeriods' => AssessmentPeriod::with('academicYear')
                ->when($filters['academic_year_id'] ?? null, fn ($query, $year) => $query->where('academic_year_id', $year))
                ->orderByDesc('starts_on')->get(),
            'sessions' => $groupedSessions,
            ...$this->activityData($activitySessions, $filters),
            'activityStatusOptions' => Arr::only(self::PARTICIPANT_LABELS, self::ACTIVITY_STATUS_FILTERS),
            'activityDates' => $sessionRows->mapWithKeys(fn (ExamSession $session) => [
                $session->starts_at->toDateString() => $session->starts_at->locale('id')->isoFormat('dddd, D MMMM YYYY'),
            ]),
            'activityClasses' => $classSessions->pluck('assessmentSubject.schoolClass')->unique('id')->sortBy('name', SORT_NATURAL),
            'activitySubjects' => $subjectSessions->pluck('assessmentSubject.subject')->unique('id')->sortBy('name', SORT_NATURAL),
            'activityGradeLabel' => $this->gradeLabel(...),
            'trialExams' => TrialExam::query()
                ->visibleToMonitor($request->user())
                ->with(['questionBank.subject'])
                ->withCount('currentAttempts as attempts_count')
                ->latest()
                ->paginateForDisplay('trials_page')
                ->withQueryString(),
            'canPrintTrialScores' => in_array($request->user()->role, [UserRole::SuperAdmin, UserRole::Committee, UserRole::Principal, UserRole::Proctor], true),
            'sessionStatuses' => self::SESSION_LABELS,
            'statistics' => [
                'activeSessions' => $groups->where('status', SessionStatus::Active)->count(),
                'startedAttempts' => (clone $attempts)->where('status', AttemptStatus::InProgress)->count(),
                'submittedAttempts' => (clone $attempts)->where('status', AttemptStatus::Submitted)->count(),
                'violations' => (clone $attempts)->sum('violation_count'),
            ],
        ]);
    }

    public function activity(Request $request): JsonResponse
    {
        $filters = $this->indexFilters($request);
        $sessions = $this->activitySessions($this->indexSessions($request, $filters), $filters);

        return response()->json([
            'html' => view('operations.activity-table', $this->activityData($sessions, $filters))->render(),
            'updated_at' => now()->format('H:i:s'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function activityReport(Request $request): Response
    {
        $filters = $this->indexFilters($request);
        $sessions = $this->activitySessions($this->indexSessions($request, $filters), $filters);
        $date = $filters['activity_date'] ?? $filters['date'] ?? null;
        $day = self::WEEKDAYS[$filters['weekday'] ?? 0] ?? 'Semua hari';
        $scope = [
            isset($filters['academic_year_id']) ? AcademicYear::find($filters['academic_year_id'])?->name : 'Semua tahun ajaran',
            $date ? Carbon::parse($date, ExamSchedule::TIMEZONE)->locale('id')->isoFormat('dddd, D MMMM YYYY') : $day,
            self::SESSION_LABELS[$filters['status'] ?? ''] ?? 'Semua status sesi',
            isset($filters['activity_status']) ? 'Status peserta '.self::PARTICIPANT_LABELS[$filters['activity_status']] : null,
            isset($filters['session_search']) ? 'Pencarian mapel “'.$filters['session_search'].'”' : null,
            isset($filters['activity_q']) ? 'Pencarian peserta “'.$filters['activity_q'].'”' : null,
        ];
        $roster = $this->filteredActivityRoster($sessions, $filters);
        $classRecap = $this->classRecap($sessions, $roster);
        $participants = $this->activityRoster($roster)
            ->with(['attempt.securityIncidents' => fn ($query) => $query->orderBy('id')])->get();
        $classLabel = isset($filters['activity_class_id']) ? ($classRecap->first()['name'] ?? 'Kelas yang dipilih')
            : (isset($filters['activity_grade_level']) ? 'Semua Kelas '.$this->gradeLabel((int) $filters['activity_grade_level']) : 'Semua kelas');
        $subjectLabel = isset($filters['activity_subject_id'])
            ? ($sessions->with('assessmentSubject.subject')->first()?->assessmentSubject->subject->name ?? 'Mapel yang dipilih')
            : 'Semua mapel';

        return $this->reportResponse([
            'isSessionReport' => false,
            'title' => 'Rekap Aktivitas Pengerjaan',
            'subtitle' => $classLabel.' · '.$subjectLabel,
            'scope' => $scope,
            'filename' => Str::slug('Rekap aktivitas '.($date ?? $day).' '.$classLabel.' '.Str::limit($subjectLabel, 60, '')),
            'backUrl' => route('operations.index', $filters + $request->only('attempts_page', 'attempts_per_page')).'#aktivitas-pengerjaan',
            'classRecap' => $classRecap,
            'participants' => $participants,
        ]);
    }

    public function activityHistory(Request $request, ExamAssignment $assignment): Response
    {
        $this->authorizeSessionAccess($request, $assignment->examSession);
        $filters = $this->indexFilters($request);
        $assignment->load([
            'student', 'assessmentSubject.subject', 'assessmentSubject.schoolClass',
            'attempt.securityIncidents' => fn ($query) => $query->orderBy('id'),
            'attemptResets' => fn ($query) => $query->with('performedBy')->latest(),
        ]);

        $attempt = $assignment->attempt;
        $canUseReset = $attempt && $assignment->security_reset_count < app(ExamResetAllowance::class)->limit()
            && in_array($request->user()->role, [UserRole::SuperAdmin, UserRole::Committee, UserRole::Principal], true);

        return response()->view('operations.activity-history', [
            'assignment' => $assignment,
            'backUrl' => route('operations.index', $filters + $request->only('attempts_page', 'attempts_per_page')).'#aktivitas-pengerjaan',
            'canRestart' => $canUseReset && $assignment->examSession->status !== SessionStatus::Closed
                && now()->lt($assignment->examSession->ends_at),
            'canResetViolations' => $canUseReset && $attempt->status === AttemptStatus::InProgress
                && $attempt->security_enabled && ExamSecurityService::canResetCount($attempt->violation_count, $attempt->security_locked_at !== null, $attempt->violation_limit)
                && ! app(ExamAttemptService::class)->isExpired($attempt->setRelation('assignment', $assignment)),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function indexFilters(Request $request): array
    {
        $filters = $request->validate([
            ...ExamSessionFilters::rules(),
            'activity_q' => ['nullable', 'string', 'max:100'],
            'activity_date' => ['nullable', 'date_format:Y-m-d'],
            'activity_grade_level' => ['nullable', 'integer', 'between:1,12'],
            'activity_class_id' => ['nullable', 'integer', 'min:1'],
            'activity_subject_id' => ['nullable', 'integer', 'min:1'],
            'activity_status' => ['nullable', Rule::in(self::ACTIVITY_STATUS_FILTERS)],
            'activity_refresh' => ['nullable', Rule::in(['30', '60'])],
        ]);

        if (isset($filters['date'])) {
            unset($filters['weekday']);
        }

        return $filters;
    }

    private function indexSessions(Request $request, array $filters): Builder
    {
        return ExamSessionFilters::sessions($this->allowedSessions($request), $filters);
    }

    private function allowedSessions(Request $request): Builder
    {
        return ExamSession::query()->when($request->user()->role === UserRole::Teacher, fn (Builder $query) => $query
            ->whereHas('assessmentSubject', fn (Builder $component) => $component->where('teacher_user_id', $request->user()->id)));
    }

    private function activitySessions(Builder $sessions, array $filters): Builder
    {
        return (clone $sessions)
            ->when($filters['activity_date'] ?? null, fn (Builder $query, $date) => $query->whereDate('exam_sessions.starts_at', $date))
            ->when($filters['activity_grade_level'] ?? null, fn (Builder $query, $grade) => $query
                ->whereHas('assessmentSubject.schoolClass', fn (Builder $class) => $class->where('grade_level', $grade)))
            ->when($filters['activity_class_id'] ?? null, fn (Builder $query, $classId) => $query
                ->whereHas('assessmentSubject', fn (Builder $subject) => $subject->where('school_class_id', $classId)))
            ->when($filters['activity_subject_id'] ?? null, fn (Builder $query, $subjectId) => $query
                ->whereHas('assessmentSubject', fn (Builder $subject) => $subject->where('subject_id', $subjectId)));
    }

    private function gradeLabel(int $grade): string
    {
        return match ($grade) {
            10 => 'X',
            11 => 'XI',
            12 => 'XII',
            default => (string) $grade,
        };
    }

    private function filteredActivityRoster(Builder $sessions, array $filters): Builder
    {
        return $this->filterRosterStatus(
            $this->filterRosterSearch($this->monitorRoster($sessions), $filters['activity_q'] ?? null),
            $filters['activity_status'] ?? null,
        );
    }

    private function activityData(Builder $sessions, array $filters): array
    {
        $roster = $this->filteredActivityRoster($sessions, $filters);
        $classRecap = $this->classRecap($sessions, $roster);

        return [
            'activity' => TablePagination::query($this->activityRoster($roster), 'attempts_page', self::ACTIVITY_PAGE_SIZES)
                ->withPath(route('operations.index'))->fragment('aktivitas-pengerjaan'),
            'participantLabels' => self::PARTICIPANT_LABELS,
            'classRecap' => $classRecap,
            'classTotals' => $this->recapTotals($classRecap),
            'activityPageSizes' => self::ACTIVITY_PAGE_SIZES,
        ];
    }

    private function activityRoster(Builder $roster): Builder
    {
        return $roster->join('students', 'students.id', '=', 'exam_assignments.student_id')
            ->join('assessment_subjects', 'assessment_subjects.id', '=', 'exam_assignments.assessment_subject_id')
            ->join('school_classes', 'school_classes.id', '=', 'assessment_subjects.school_class_id')
            ->join('subjects', 'subjects.id', '=', 'assessment_subjects.subject_id')
            ->join('exam_sessions', 'exam_sessions.id', '=', 'exam_assignments.exam_session_id')
            ->leftJoin('exam_attempts as activity_attempt', 'activity_attempt.exam_assignment_id', '=', 'exam_assignments.id')
            ->select([
                'exam_assignments.id', 'exam_assignments.security_reset_count',
                'exam_sessions.kind as session_kind', 'exam_sessions.status as session_status', 'exam_sessions.ends_at as session_ends_at', 'exam_sessions.starts_at as session_starts_at',
                'students.full_name as participant_name', 'school_classes.name as class_name', 'subjects.name as subject_name',
                'exam_assignments.status', 'activity_attempt.status as attempt_status', 'activity_attempt.last_seen_at',
                'activity_attempt.score', 'activity_attempt.grading_status', 'activity_attempt.violation_count',
                'activity_attempt.security_locked_at', 'activity_attempt.security_enabled', 'activity_attempt.violation_limit',
            ])
            ->withCasts(['attempt_status' => AttemptStatus::class, 'last_seen_at' => 'datetime', 'score' => 'decimal:2',
                'session_kind' => SessionKind::class, 'session_status' => SessionStatus::class, 'session_ends_at' => 'datetime',
                'session_starts_at' => 'datetime', 'security_enabled' => 'boolean'])
            ->orderByRaw('CASE WHEN activity_attempt.id IS NULL THEN 1 ELSE 0 END')
            ->orderByRaw('COALESCE(activity_attempt.submitted_at, activity_attempt.last_seen_at, activity_attempt.started_at) DESC')
            ->orderBy('exam_assignments.id');
    }

    public function show(Request $request, ExamSession $examSession): View
    {
        $this->authorizeSessionAccess($request, $examSession);
        $filters = $this->sessionFilters($request);
        $examSession->load(['assessmentSubject.assessmentPeriod.academicYear',
            'assessmentSubject.subject', 'assessmentSubject.schoolClass', 'campus']);
        $examSession->assessmentSubject->loadCount('questions');
        $scope = $filters['class'] ?? null;
        $allClasses = $scope !== null;
        $sessions = $this->monitorSessions($request, $examSession, $scope);
        $roster = $this->filteredSessionRoster($sessions, $filters);
        $classRecap = $this->classRecap($sessions, $roster);
        $statuses = (clone $sessions)->toBase()->distinct()->pluck('exam_sessions.status');
        $participants = $this->withMonitorAttendance($roster)->with([
            'student', 'examSession', 'assessmentSubject.schoolClass',
            'assessmentSubject' => fn ($query) => $query->withCount('questions'),
            'attempt' => fn ($query) => $query->withCount('answers')->with(['securityIncidents' => fn ($events) => $events->orderBy('id')]),
            'attemptResets' => fn ($query) => $query->with('performedBy')->latest(),
        ])->when($allClasses, fn (Builder $query) => $query->orderBy('exam_session_id'))
            ->orderBy('id')->paginateForDisplay()->withQueryString();

        return view('operations.show', [
            'resetLimit' => app(ExamResetAllowance::class)->limit(),
            'scheduleNavigator' => $this->scheduleNavigator($request, $examSession, $filters),
            'sessionLive' => $statuses->contains(fn (string $status) => $status !== SessionStatus::Closed->value),
            'sessionStatusLabel' => $statuses->count() > 1 ? 'Status berbeda per rombel' : self::SESSION_LABELS[$examSession->status->value],
            'classScopeLabel' => $this->sessionClassLabel($examSession, $scope),
            'allClasses' => $allClasses,
            'session' => $examSession, 'participants' => $participants,
            'statistics' => $this->recapTotals($classRecap), 'classRecap' => $classRecap,
            'filters' => $filters,
            'statusLabels' => array_diff_key(self::PARTICIPANT_LABELS, ['started' => true, 'completed' => true]),
            'participantLabels' => self::PARTICIPANT_LABELS,
            'checkinLabels' => self::CHECKIN_LABELS,
        ]);
    }

    public function sessionReport(Request $request, ExamSession $examSession): Response
    {
        $this->authorizeSessionAccess($request, $examSession);
        $filters = $this->sessionFilters($request);
        $examSession->load(['assessmentSubject.assessmentPeriod.academicYear',
            'assessmentSubject.subject', 'assessmentSubject.schoolClass']);
        $component = $examSession->assessmentSubject;
        $subject = $component->subject->name;
        $scope = $filters['class'] ?? null;
        $classLabel = $this->sessionClassLabel($examSession, $scope);
        $sessions = $this->monitorSessions($request, $examSession, $scope);
        $roster = $this->filteredSessionRoster($sessions, $filters);
        $classRecap = $this->classRecap($sessions, $roster);
        $participants = $this->withMonitorAttendance($roster)->with([
            'student', 'examSession', 'assessmentSubject.schoolClass', 'assessmentSubject.subject',
            'assessmentSubject' => fn ($query) => $query->withCount('questions'),
            'attempt' => fn ($query) => $query->withCount('answers')->with(['securityIncidents' => fn ($events) => $events->orderBy('id')]),
        ])->orderBy('exam_session_id')->orderBy('id')->get();

        return $this->reportResponse([
            'isSessionReport' => true,
            'title' => 'Rekap Peserta Sesi Ujian',
            'subtitle' => $subject.' · '.$classLabel,
            'scope' => [
                $component->assessmentPeriod->name.' · '.$component->assessmentPeriod->academicYear->name,
                $examSession->formattedWindow().' · '.$examSession->duration_minutes.' menit',
                $examSession->makeup_mode?->label() ?? ($examSession->kind->value === 'makeup' ? 'Susulan' : 'Reguler'),
                isset($filters['status']) ? 'Status peserta '.self::PARTICIPANT_LABELS[$filters['status']] : null,
                isset($filters['q']) ? 'Pencarian peserta “'.$filters['q'].'”' : null,
            ],
            'filename' => Str::slug('Rekap sesi '.Str::limit($subject, 60, '').' '.$examSession->scheduleDate().' '.$classLabel.' '.$examSession->id),
            'backUrl' => route('operations.sessions.show', [$examSession, ...$filters, ...$request->only('page', 'per_page')]).'#peserta-sesi',
            'classRecap' => $classRecap,
            'participants' => $participants,
        ]);
    }

    private function reportResponse(array $data): Response
    {
        $data['participants']->load(['attemptResets' => fn ($query) => $query
            ->select('id', 'exam_assignment_id', 'performed_by_user_id', 'reason', 'created_at')
            ->addSelect('snapshot->security_incidents as archived_incidents')
            ->withCasts(['archived_incidents' => 'array'])->with('performedBy:id,name')->orderBy('id')]);

        return response()->view('operations.recap-report', [
            ...$data,
            'classTotals' => $this->recapTotals($data['classRecap']),
            'participantLabels' => self::PARTICIPANT_LABELS,
            'checkinLabels' => self::CHECKIN_LABELS,
            'school' => SchoolProfile::query()->first(),
            'generatedAt' => now(ExamSchedule::TIMEZONE)->format('d/m/Y H:i'),
        ])->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    private function sessionFilters(Request $request): array
    {
        return $request->validate([
            'class' => ['nullable', Rule::in(['all', 'grade'])],
            'schedule_date' => ['nullable', 'date_format:Y-m-d'],
            'schedule_grade' => ['nullable', 'integer', 'between:1,12'],
            'schedule_subject' => ['nullable', 'string', 'max:100'],
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in([...self::ACTIVITY_STATUS_FILTERS, 'absent'])],
        ]);
    }

    private function filteredSessionRoster(Builder $sessions, array $filters): Builder
    {
        $roster = $this->filterRosterSearch($this->monitorRoster($sessions), $filters['q'] ?? null);

        return $this->filterRosterStatus($roster, $filters['status'] ?? null);
    }

    private function filterRosterStatus(Builder $roster, ?string $status): Builder
    {
        return match ($status) {
            null => $roster,
            'locked' => $roster->whereHas('attempt', fn ($query) => $query->where('status', AttemptStatus::InProgress)->whereNotNull('security_locked_at')),
            'in_progress' => $roster->where(fn (Builder $working) => $working
                ->whereHas('attempt', fn (Builder $attempt) => $attempt->where('status', AttemptStatus::InProgress)->whereNull('security_locked_at'))
                ->orWhere(fn (Builder $assignment) => $assignment->whereDoesntHave('attempt')->where('exam_assignments.status', AssignmentStatus::Started))),
            'submitted', 'makeup_completed' => $roster->whereHas('examSession', fn (Builder $session) => $session
                ->where('kind', $status === 'makeup_completed' ? SessionKind::Makeup : SessionKind::Regular))
                ->where(fn (Builder $submitted) => $submitted
                    ->whereHas('attempt', fn (Builder $attempt) => $attempt->where('status', AttemptStatus::Submitted))
                    ->orWhere(fn (Builder $assignment) => $assignment->whereDoesntHave('attempt')->where('exam_assignments.status', AssignmentStatus::Completed))),
            'makeup_required' => $roster->whereDoesntHave('attempt')
                ->whereIn('exam_assignments.status', [AssignmentStatus::Absent, AssignmentStatus::Scheduled])
                ->where(fn (Builder $pending) => $pending->where('exam_assignments.status', AssignmentStatus::Absent)
                    ->orWhereHas('examSession', fn (Builder $session) => $session->where('kind', SessionKind::Makeup)
                        ->orWhere(fn (Builder $ended) => $ended->where('status', '!=', SessionStatus::Draft)
                            ->where('starts_at', '<=', now())
                            ->where(fn (Builder $time) => $time->where('status', SessionStatus::Closed)->orWhere('ends_at', '<=', now()))))),
            'scheduled' => $roster->whereDoesntHave('attempt')->where('exam_assignments.status', AssignmentStatus::Scheduled)
                ->whereHas('examSession', fn (Builder $session) => $session->where('kind', SessionKind::Regular)
                    ->where(fn (Builder $available) => $available->where('status', SessionStatus::Draft)
                        ->orWhere('starts_at', '>', now())
                        ->orWhere(fn (Builder $open) => $open->where('status', '!=', SessionStatus::Closed)->where('ends_at', '>', now())))),
            'terminated' => $roster->whereHas('attempt', fn (Builder $attempt) => $attempt->where('status', AttemptStatus::Terminated)),
            default => $roster->whereDoesntHave('attempt')->where('exam_assignments.status', $status),
        };
    }

    private function filterRosterSearch(Builder $roster, ?string $search): Builder
    {
        if ($search === null || trim($search) === '') {
            return $roster;
        }

        $pattern = '%'.trim($search).'%';

        return $roster->whereHas('student', fn (Builder $student) => $student->where(fn (Builder $matches) => $matches
            ->where('full_name', 'like', $pattern)
            ->orWhere('student_number', 'like', $pattern)
            ->orWhere('nisn', 'like', $pattern)));
    }

    public function progress(Request $request, ExamSession $examSession): JsonResponse
    {
        $this->authorizeSessionAccess($request, $examSession);
        $filters = $this->sessionFilters($request);
        $validated = $request->validate([
            'assignment_ids' => ['sometimes', 'array', 'max:50'],
            'assignment_ids.*' => ['integer'],
        ]);

        $sessions = $this->monitorSessions($request, $examSession, $filters['class'] ?? null);
        $classRecap = $this->classRecap($sessions, $this->filteredSessionRoster($sessions, $filters));
        $roster = $this->monitorRoster($sessions);

        $participants = $this->withMonitorAttendance($roster)
            ->whereIn('id', $validated['assignment_ids'] ?? [])
            ->with(['examSession', 'attempt' => fn ($query) => $query->withCount('answers')])
            ->get()
            ->mapWithKeys(function (ExamAssignment $assignment): array {
                $attempt = $assignment->attempt;
                $status = $attempt?->status->value ?? $assignment->status->value;
                if ($status === AttemptStatus::InProgress->value && $attempt?->security_locked_at) {
                    $status = 'locked';
                }

                return [(string) $assignment->id => [
                    'status' => $status,
                    'display_status' => $assignment->monitorStatus(),
                    'attendance' => $assignment->attendance_status,
                    'answered' => $attempt?->answers_count ?? 0,
                    'started_at' => $attempt?->started_at?->format('H:i:s'),
                    'last_seen_at' => $attempt?->last_seen_at?->format('H:i:s'),
                    'submitted_at' => $attempt?->submitted_at?->format('H:i:s'),
                    'score' => $attempt?->score,
                    'violations' => $attempt?->violation_count ?? 0,
                    'violation_limit' => $attempt?->violation_limit,
                    'security_enabled' => (bool) $attempt?->security_enabled,
                    'reset_used' => (int) $assignment->security_reset_count,
                ]];
            });

        return response()->json([
            'statistics' => $this->recapTotals($classRecap),
            'class_recap' => $classRecap->pluck('statistics', 'id'),
            'participants' => $participants,
            'reset_limit' => app(ExamResetAllowance::class)->limit(),
            'updated_at' => now()->format('H:i:s'),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function sessionClassLabel(ExamSession $session, ?string $scope): string
    {
        $class = $session->assessmentSubject->schoolClass;

        return match ($scope) {
            'grade' => 'Semua Kelas '.$this->gradeLabel($class->grade_level),
            'all' => 'Semua Kelas',
            default => $class->name,
        };
    }

    private function scheduleNavigator(Request $request, ExamSession $session, array $filters): array
    {
        $component = $session->assessmentSubject;
        $periodSessions = $this->permittedSessions($request, ExamSession::query())
            ->whereHas('assessmentSubject', fn (Builder $query) => $query->where('assessment_period_id', $component->assessment_period_id));
        $dates = (clone $periodSessions)->reorder()->selectRaw('DATE(starts_at) as schedule_day')
            ->distinct()->orderBy('schedule_day')->get()->mapWithKeys(
                fn (ExamSession $row) => [$row->schedule_day => Carbon::parse($row->schedule_day)->locale('id')->isoFormat('dddd, D MMMM YYYY')],
            );
        $date = $filters['schedule_date'] ?? $session->scheduleDate();

        $daySessions = $periodSessions->whereDate('exam_sessions.starts_at', $date)
            ->with(['assessmentSubject.subject', 'assessmentSubject.schoolClass'])
            ->orderBy('starts_at')->orderBy('id')->get();
        $gradeLabels = $daySessions->pluck('assessmentSubject.schoolClass.grade_level')->unique()->sort()
            ->mapWithKeys(fn (int $grade) => [$grade => $this->gradeLabel($grade)]);
        $selectedGrade = (int) ($filters['schedule_grade'] ?? 0);
        $search = $filters['schedule_subject'] ?? '';
        $groups = $daySessions->filter(function (ExamSession $entry) use ($search, $selectedGrade): bool {
            $subject = $entry->assessmentSubject->subject;

            return (! $selectedGrade || $entry->assessmentSubject->schoolClass->grade_level === $selectedGrade)
                && ($search === '' || (Str::contains($subject->name, $search, ignoreCase: true) || Str::contains($subject->code, $search, ignoreCase: true)));
        })->groupBy(fn (ExamSession $entry) => implode('|', [
            $entry->assessmentSubject->subject_id, $entry->assessmentSubject->schoolClass->grade_level,
            $entry->getRawOriginal('starts_at'), $entry->getRawOriginal('ends_at'), $entry->duration_minutes, $entry->kind->value,
        ]));

        return [
            'date' => $date,
            'dates' => $dates,
            'grades' => $gradeLabels,
            'groups' => $groups,
            'query' => Arr::only($filters, ['schedule_date', 'schedule_grade', 'schedule_subject']),
        ];
    }

    private function monitorSessions(Request $request, ExamSession $session, ?string $scope): Builder
    {
        $sessions = match ($scope) {
            'all' => $session->scheduleGroup(),
            'grade' => $this->sessionsInGradeSlot($session),
            default => ExamSession::query()->whereKey($session->id),
        };

        return $this->permittedSessions($request, $sessions);
    }

    private function sessionsInGradeSlot(ExamSession $session): Builder
    {
        $component = $session->loadMissing('assessmentSubject.schoolClass')->assessmentSubject;

        return ExamSession::query()
            ->where('exam_sessions.starts_at', $session->getRawOriginal('starts_at'))
            ->where('exam_sessions.ends_at', $session->getRawOriginal('ends_at'))
            ->where('exam_sessions.duration_minutes', $session->duration_minutes)
            ->where('exam_sessions.kind', $session->kind)
            ->whereHas('assessmentSubject', fn (Builder $subject) => $subject
                ->where('assessment_period_id', $component->assessment_period_id)
                ->where('subject_id', $component->subject_id)
                ->whereHas('schoolClass', fn (Builder $class) => $class->where('grade_level', $component->schoolClass->grade_level)));
    }

    private function permittedSessions(Request $request, Builder $sessions): Builder
    {
        return $sessions->when($request->user()->role === UserRole::Teacher, fn (Builder $query) => $query->whereHas(
            'assessmentSubject', fn (Builder $subject) => $subject->where('teacher_user_id', $request->user()->id),
        ));
    }

    private function monitorRoster(Builder $sessions): Builder
    {
        return ExamAssignment::query()->visibleInRoster()
            ->whereIn('exam_assignments.exam_session_id', (clone $sessions)->select('exam_sessions.id'));
    }

    private function withMonitorAttendance(Builder $roster): Builder
    {
        return $roster->addSelect(['attendance_status' => DailyCheckin::query()->select('daily_checkins.status')
            ->join('exam_sessions', 'exam_sessions.campus_id', '=', 'daily_checkins.campus_id')
            ->whereColumn('exam_sessions.id', 'exam_assignments.exam_session_id')
            ->whereColumn('daily_checkins.student_id', 'exam_assignments.student_id')
            ->whereRaw('DATE(daily_checkins.attendance_date) = DATE(exam_sessions.starts_at)')
            ->limit(1)]);
    }

    private function classRecap(Builder $sessions, Builder $roster): Collection
    {
        $roster = (clone $roster)->select('id', 'exam_session_id', 'status');
        $terminatedAlias = $sessions->getQuery()->getGrammar()->wrap('terminated');

        return (clone $sessions)->toBase()
            ->join('assessment_subjects as recap_subject', 'recap_subject.id', '=', 'exam_sessions.assessment_subject_id')
            ->join('school_classes', 'school_classes.id', '=', 'recap_subject.school_class_id')
            ->leftJoinSub($roster, 'recap_roster', 'recap_roster.exam_session_id', '=', 'exam_sessions.id')
            ->leftJoin('exam_attempts as recap_attempt', 'recap_attempt.exam_assignment_id', '=', 'recap_roster.id')
            ->groupBy('school_classes.id', 'school_classes.name')
            ->select('school_classes.id', 'school_classes.name')
            ->selectRaw('COUNT(recap_roster.id) as total')
            ->selectRaw('COUNT(CASE WHEN COALESCE(recap_attempt.status, recap_roster.status) = ? THEN 1 END) as scheduled', [AssignmentStatus::Scheduled->value])
            ->selectRaw('COUNT(CASE WHEN COALESCE(recap_attempt.status, recap_roster.status) IN (?, ?) THEN 1 END) as in_progress', [AttemptStatus::InProgress->value, AssignmentStatus::Started->value])
            ->selectRaw('COUNT(CASE WHEN recap_attempt.status = ? AND recap_attempt.security_locked_at IS NOT NULL THEN 1 END) as locked', [AttemptStatus::InProgress->value])
            ->selectRaw('COUNT(CASE WHEN COALESCE(recap_attempt.status, recap_roster.status) IN (?, ?) THEN 1 END) as submitted', [AttemptStatus::Submitted->value, AssignmentStatus::Completed->value])
            ->selectRaw('COUNT(CASE WHEN COALESCE(recap_attempt.status, recap_roster.status) = ? THEN 1 END) as absent', [AssignmentStatus::Absent->value])
            ->selectRaw('COUNT(CASE WHEN recap_attempt.status = ? THEN 1 END) as '.$terminatedAlias, [AttemptStatus::Terminated->value])
            ->selectRaw('COUNT(CASE WHEN COALESCE(recap_attempt.status, recap_roster.status) = ? THEN 1 END) as cancelled', [AssignmentStatus::Cancelled->value])
            ->get()
            ->sortBy('name', SORT_NATURAL)
            ->values()
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'name' => $row->name,
                'statistics' => array_map('intval', array_intersect_key((array) $row, array_flip(self::RECAP_STATUSES))),
            ]);
    }

    private function recapTotals(Collection $recap): array
    {
        return array_combine(self::RECAP_STATUSES, array_map(
            fn (string $status) => $recap->sum('statistics.'.$status),
            self::RECAP_STATUSES,
        ));
    }

    public function reviewSecurity(Request $request, ExamAttempt $attempt, ExamSecurityService $security): RedirectResponse
    {
        $this->authorizeAttemptAccess($request, $attempt);
        abort_unless(in_array($request->user()->role, [UserRole::SuperAdmin, UserRole::Committee, UserRole::Principal, UserRole::Proctor], true), 403);
        $validated = $request->validate([
            'action' => ['required', Rule::in(['resume', 'submit'])],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'lock_version' => ['required', 'integer', 'min:1'],
        ]);
        $security->review($attempt, $request->user(), $validated['action'], $validated['reason'], (int) $validated['lock_version']);

        return back()->with('status', 'Pemeriksaan dicatat. Jawaban, batas waktu, dan riwayat pelanggaran tetap dipertahankan.');
    }

    public function resetViolations(Request $request, ExamAttempt $attempt, ExamSecurityService $security): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'lock_version' => ['sometimes', 'required', 'integer', 'min:0'],
        ]);
        $security->resetViolations(
            $attempt, $request->user(), $validated['reason'],
            isset($validated['lock_version']) ? (int) $validated['lock_version'] : null,
        );

        return back()->with('status', 'Hitungan pelanggaran direset ke 0. Jawaban, waktu, dan riwayat pengawasan tetap dipertahankan.');
    }

    public function resetLockedViolations(Request $request, ExamSecurityService $security): RedirectResponse
    {
        $filters = $this->indexFilters($request);
        $validated = $request->validateWithBag('activityReset', ['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $sessions = $this->activitySessions($this->indexSessions($request, $filters), $filters)
            ->where('exam_sessions.status', '!=', SessionStatus::Closed)
            ->where('ends_at', '>', now());

        $locked = ExamAttempt::query()
            ->where('status', AttemptStatus::InProgress)
            ->where('security_enabled', true)
            ->where(fn (Builder $query) => $query->whereColumn('violation_count', '>=', 'violation_limit')
                ->orWhere('violation_count', '>=', ExamSecurityService::PREVIOUS_LOCK_LIMIT))
            ->whereNotNull('security_locked_at')
            ->whereIn('exam_assignment_id', $this->filteredActivityRoster($sessions, $filters)->select('exam_assignments.id'))
            ->orderBy('id')
            ->get(['id', 'exam_assignment_id', 'security_lock_version']);

        $reset = 0;
        foreach ($locked as $attempt) {
            try {
                $security->resetViolations($attempt, $request->user(), $validated['reason'], $attempt->security_lock_version);
                $reset++;
            } catch (ValidationException|ModelNotFoundException) {
                // Batas pemulihan, waktu, atau status kunci dapat berubah selama pemrosesan.
            }
        }

        $message = $locked->isEmpty()
            ? 'Tidak ada peserta terkunci yang memenuhi syarat reset pada sesi berjalan sesuai filter.'
            : $reset.' peserta berhasil direset. '.($locked->count() - $reset).' dilewati karena status berubah, waktu habis, atau batas pemulihan tercapai.';

        return redirect()->to(route('operations.index', $filters).'#aktivitas-pengerjaan')->with('activity_reset_status', $message);
    }

    public function resetAttempt(
        Request $request,
        ExamAssignment $assignment,
        ExamAttemptResetService $resets,
    ): RedirectResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'attempt_id' => ['sometimes', 'required', 'integer', 'min:1'],
        ]);
        $resets->reset($assignment, $request->user(), $validated['reason'], isset($validated['attempt_id']) ? (int) $validated['attempt_id'] : null);

        return back()->with('status', 'Ujian peserta direset. Siswa dapat memulai lagi dari awal; audit reset tetap tersimpan.');
    }

    public function updateSessionStatus(
        Request $request,
        ExamSession $examSession,
        ExamSessionService $sessions,
    ): RedirectResponse {
        $this->authorizeSessionAccess($request, $examSession);
        abort_unless(in_array($request->user()->role, [UserRole::SuperAdmin, UserRole::Committee, UserRole::Proctor], true), 403);
        $validated = $request->validate([
            'status' => ['required', Rule::enum(SessionStatus::class)],
        ]);

        $sessions->update($examSession, $validated);

        return back()->with('status', 'Status pelaksanaan sesi berhasil diperbarui.');
    }

    private function authorizeSessionAccess(Request $request, ExamSession $session): void
    {
        if ($request->user()->role === UserRole::Teacher) {
            $session->loadMissing('assessmentSubject');
            abort_unless($session->assessmentSubject->teacher_user_id === $request->user()->id, 403);
        }
    }

    private function authorizeAttemptAccess(Request $request, ExamAttempt $attempt): void
    {
        $attempt->loadMissing('assignment.examSession');
        $this->authorizeSessionAccess($request, $attempt->assignment->examSession);
    }
}
