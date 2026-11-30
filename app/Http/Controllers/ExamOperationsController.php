<?php

namespace App\Http\Controllers;

use App\Enums\AssignmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\SessionStatus;
use App\Enums\UserRole;
use App\Models\AcademicYear;
use App\Models\AssessmentPeriod;
use App\Models\DailyCheckin;
use App\Models\ExamAssignment;
use App\Models\ExamAttempt;
use App\Models\ExamSession;
use App\Models\TrialExam;
use App\Services\Exams\ExamAttemptResetService;
use App\Services\Exams\ExamResetAllowance;
use App\Services\Exams\ExamSecurityService;
use App\Services\Exams\ExamSessionService;
use App\Support\TablePagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ExamOperationsController extends Controller
{
    private const WEEKDAYS = [1 => 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];

    private const ACTIVITY_PAGE_SIZES = ['10' => '10', '15' => '15', '20' => '20', '50' => '50'];

    private const RECAP_STATUSES = ['total', 'scheduled', 'in_progress', 'locked', 'submitted', 'absent', 'terminated', 'cancelled'];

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

        return view('operations.index', [
            'filters' => $filters,
            'weekdays' => self::WEEKDAYS,
            'academicYears' => AcademicYear::query()->orderByDesc('starts_on')->get(),
            'flyerPeriods' => AssessmentPeriod::with('academicYear')
                ->when($filters['academic_year_id'] ?? null, fn ($query, $year) => $query->where('academic_year_id', $year))
                ->orderByDesc('starts_on')->get(),
            'sessions' => $groupedSessions,
            ...$this->activityData($activitySessions),
            'activityClasses' => $sessionRows->pluck('assessmentSubject.schoolClass')->unique('id')->sortBy('name', SORT_NATURAL),
            'activitySubjects' => $sessionRows->pluck('assessmentSubject.subject')->unique('id')->sortBy('name', SORT_NATURAL),
            'trialExams' => TrialExam::query()
                ->visibleToMonitor($request->user())
                ->with(['questionBank.subject'])
                ->withCount('currentAttempts as attempts_count')
                ->latest()
                ->paginateForDisplay('trials_page')
                ->withQueryString(),
            'canPrintTrialScores' => in_array($request->user()->role, [UserRole::SuperAdmin, UserRole::Committee, UserRole::Principal, UserRole::Proctor], true),
            'sessionStatuses' => SessionStatus::cases(),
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
            'html' => view('operations.activity-table', $this->activityData($sessions))->render(),
            'updated_at' => now()->format('H:i:s'),
        ])->header('Cache-Control', 'private, no-store');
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

        return response()->view('operations.activity-history', [
            'assignment' => $assignment,
            'backUrl' => route('operations.index', $filters + $request->only('attempts_page', 'attempts_per_page')).'#aktivitas-pengerjaan',
            'canReset' => $assignment->attempt && $assignment->security_reset_count < ExamResetAllowance::LIMIT
                && $assignment->examSession->status !== SessionStatus::Closed && now()->lt($assignment->examSession->ends_at)
                && in_array($request->user()->role, [UserRole::SuperAdmin, UserRole::Committee, UserRole::Principal], true),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function indexFilters(Request $request): array
    {
        $filters = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'weekday' => ['nullable', 'integer', 'between:1,7'],
            'status' => ['nullable', Rule::enum(SessionStatus::class)],
            'activity_class_id' => ['nullable', 'integer', 'min:1'],
            'activity_subject_id' => ['nullable', 'integer', 'min:1'],
            'activity_refresh' => ['nullable', Rule::in(['30', '60'])],
        ]);

        if (isset($filters['date'])) {
            unset($filters['weekday']);
        }

        return $filters;
    }

    private function indexSessions(Request $request, array $filters): Builder
    {
        $sessions = ExamSession::query()
            ->when($filters['academic_year_id'] ?? null, fn (Builder $query, $year) => $query
                ->whereHas('assessmentSubject.assessmentPeriod', fn (Builder $period) => $period->where('academic_year_id', $year)))
            ->when($filters['date'] ?? null, fn (Builder $query, $date) => $query->whereDate('starts_at', $date))
            ->when($filters['status'] ?? null, fn (Builder $query, $status) => $query->where('exam_sessions.status', $status))
            ->when($request->user()->role === UserRole::Teacher, fn (Builder $query) => $query
                ->whereHas('assessmentSubject', fn (Builder $component) => $component->where('teacher_user_id', $request->user()->id)));

        if (isset($filters['weekday'])) {
            $weekdaySql = match ($sessions->getModel()->getConnection()->getDriverName()) {
                'sqlite' => "(CAST(strftime('%w', starts_at) AS INTEGER) + 6) % 7 + 1",
                'pgsql' => 'EXTRACT(ISODOW FROM starts_at)',
                'sqlsrv' => "((DATEDIFF(day, '19000101', starts_at) % 7 + 7) % 7) + 1",
                default => 'WEEKDAY(starts_at) + 1',
            };
            $sessions->whereRaw("($weekdaySql) = ?", [(int) $filters['weekday']]);
        }

        return $sessions;
    }

    private function activitySessions(Builder $sessions, array $filters): Builder
    {
        return (clone $sessions)
            ->when($filters['activity_class_id'] ?? null, fn (Builder $query, $classId) => $query
                ->whereHas('assessmentSubject', fn (Builder $subject) => $subject->where('school_class_id', $classId)))
            ->when($filters['activity_subject_id'] ?? null, fn (Builder $query, $subjectId) => $query
                ->whereHas('assessmentSubject', fn (Builder $subject) => $subject->where('subject_id', $subjectId)));
    }

    private function activityData(Builder $sessions): array
    {
        $classRecap = $this->classRecap($sessions);

        return [
            'activity' => $this->activityParticipants($sessions),
            'classRecap' => $classRecap,
            'classTotals' => $this->recapTotals($classRecap),
            'activityPageSizes' => self::ACTIVITY_PAGE_SIZES,
        ];
    }

    private function activityParticipants(Builder $sessions): LengthAwarePaginator
    {
        $roster = ExamAssignment::query()->visibleInRoster()
            ->whereIn('exam_assignments.exam_session_id', (clone $sessions)->select('id'))
            ->join('students', 'students.id', '=', 'exam_assignments.student_id')
            ->join('assessment_subjects', 'assessment_subjects.id', '=', 'exam_assignments.assessment_subject_id')
            ->join('school_classes', 'school_classes.id', '=', 'assessment_subjects.school_class_id')
            ->join('subjects', 'subjects.id', '=', 'assessment_subjects.subject_id')
            ->join('exam_sessions', 'exam_sessions.id', '=', 'exam_assignments.exam_session_id')
            ->leftJoin('exam_attempts as activity_attempt', 'activity_attempt.exam_assignment_id', '=', 'exam_assignments.id')
            ->select([
                'exam_assignments.id', 'exam_assignments.security_reset_count',
                'exam_sessions.status as session_status', 'exam_sessions.ends_at as session_ends_at',
                'students.full_name as participant_name', 'school_classes.name as class_name', 'subjects.name as subject_name',
                'exam_assignments.status', 'activity_attempt.status as attempt_status', 'activity_attempt.last_seen_at',
                'activity_attempt.score', 'activity_attempt.grading_status', 'activity_attempt.violation_count',
                'activity_attempt.security_locked_at',
            ])
            ->withCasts(['attempt_status' => AttemptStatus::class, 'last_seen_at' => 'datetime', 'score' => 'decimal:2',
                'session_status' => SessionStatus::class, 'session_ends_at' => 'datetime'])
            ->orderByRaw('CASE WHEN activity_attempt.id IS NULL THEN 1 ELSE 0 END')
            ->orderByRaw('COALESCE(activity_attempt.submitted_at, activity_attempt.last_seen_at, activity_attempt.started_at) DESC')
            ->orderBy('exam_assignments.id');

        return TablePagination::query($roster, 'attempts_page', self::ACTIVITY_PAGE_SIZES)
            ->withPath(route('operations.index'))->fragment('aktivitas-pengerjaan');
    }

    public function show(Request $request, ExamSession $examSession): View
    {
        $this->authorizeSessionAccess($request, $examSession);
        $statusLabels = [
            'scheduled' => 'Belum mulai', 'in_progress' => 'Mengerjakan',
            'submitted' => 'Dikumpulkan', 'terminated' => 'Dihentikan',
            'absent' => 'Tidak hadir ujian', 'cancelled' => 'Dibatalkan',
            'locked' => 'Terkunci (perlu pengawas)',
        ];
        $filters = $request->validate([
            'class' => ['nullable', Rule::in(['all'])],
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(array_keys($statusLabels))],
        ]);
        $examSession->load(['assessmentSubject.assessmentPeriod.academicYear',
            'assessmentSubject.subject', 'assessmentSubject.schoolClass', 'campus']);
        $examSession->assessmentSubject->loadCount('questions');
        $allClasses = ($filters['class'] ?? null) === 'all';
        $sessions = $allClasses ? $this->monitorSessions($request, $examSession) : ExamSession::query()->whereKey($examSession->id);
        $classRecap = $this->classRecap($sessions);
        $roster = $this->monitorRoster($sessions);
        $search = trim($filters['q'] ?? '');
        if ($search !== '') {
            $roster->whereHas('student', fn ($query) => $query->where(fn ($student) => $student
                ->where('full_name', 'like', '%'.$search.'%')
                ->orWhere('student_number', 'like', '%'.$search.'%')
                ->orWhere('nisn', 'like', '%'.$search.'%')));
        }
        if ($status = $filters['status'] ?? null) {
            if ($status === 'locked') {
                $roster->whereHas('attempt', fn ($query) => $query->where('status', AttemptStatus::InProgress)->whereNotNull('security_locked_at'));
            } elseif (in_array($status, ['in_progress', 'submitted', 'terminated'], true)) {
                $roster->whereHas('attempt', fn ($query) => $query->where('status', $status));
            } else {
                $roster->whereDoesntHave('attempt')->where('status', $status);
            }
        }
        $participants = $this->withMonitorAttendance($roster)->with([
            'student', 'examSession', 'assessmentSubject.schoolClass',
            'assessmentSubject' => fn ($query) => $query->withCount('questions'),
            'attempt' => fn ($query) => $query->withCount('answers')->with(['securityIncidents' => fn ($events) => $events->orderBy('id')]),
            'attemptResets' => fn ($query) => $query->with('performedBy')->latest(),
        ])->when($allClasses, fn (Builder $query) => $query->orderBy('exam_session_id'))
            ->orderBy('id')->paginateForDisplay()->withQueryString();

        return view('operations.show', [
            'relatedSessions' => $this->monitorSessions($request, $examSession)->with('assessmentSubject.schoolClass')->get(),
            'allClasses' => $allClasses,
            'session' => $examSession, 'participants' => $participants,
            'statistics' => $this->recapTotals($classRecap), 'classRecap' => $classRecap,
            'filters' => $filters, 'statusLabels' => $statusLabels,
        ]);
    }

    public function progress(Request $request, ExamSession $examSession): JsonResponse
    {
        $this->authorizeSessionAccess($request, $examSession);
        $validated = $request->validate([
            'class' => ['nullable', Rule::in(['all'])],
            'assignment_ids' => ['sometimes', 'array', 'max:50'],
            'assignment_ids.*' => ['integer'],
        ]);

        $sessions = ($validated['class'] ?? null) === 'all'
            ? $this->monitorSessions($request, $examSession)
            : ExamSession::query()->whereKey($examSession->id);
        $classRecap = $this->classRecap($sessions);
        $roster = $this->monitorRoster($sessions);

        $participants = $this->withMonitorAttendance($roster)
            ->whereIn('id', $validated['assignment_ids'] ?? [])
            ->with(['attempt' => fn ($query) => $query->withCount('answers')])
            ->get()
            ->mapWithKeys(function (ExamAssignment $assignment): array {
                $attempt = $assignment->attempt;
                $status = $attempt?->status->value ?? $assignment->status->value;
                if ($status === AttemptStatus::InProgress->value && $attempt?->security_locked_at) {
                    $status = 'locked';
                }

                return [(string) $assignment->id => [
                    'status' => $status,
                    'attendance' => $assignment->attendance_status,
                    'answered' => $attempt?->answers_count ?? 0,
                    'started_at' => $attempt?->started_at?->format('H:i:s'),
                    'last_seen_at' => $attempt?->last_seen_at?->format('H:i:s'),
                    'submitted_at' => $attempt?->submitted_at?->format('H:i:s'),
                    'score' => $attempt?->score,
                    'violations' => $attempt?->violation_count ?? 0,
                    'security_enabled' => (bool) $attempt?->security_enabled,
                    'reset_used' => (int) $assignment->security_reset_count,
                ]];
            });

        return response()->json([
            'statistics' => $this->recapTotals($classRecap),
            'class_recap' => $classRecap->pluck('statistics', 'id'),
            'participants' => $participants,
            'updated_at' => now()->format('H:i:s'),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function monitorSessions(Request $request, ExamSession $session): Builder
    {
        return $session->scheduleGroup()
            ->when($request->user()->role === UserRole::Teacher, fn (Builder $query) => $query->whereHas(
                'assessmentSubject', fn (Builder $subject) => $subject->where('teacher_user_id', $request->user()->id),
            ));
    }

    private function monitorRoster(Builder $sessions): Builder
    {
        return ExamAssignment::query()->visibleInRoster()
            ->whereIn('exam_session_id', (clone $sessions)->select('exam_sessions.id'));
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

    private function classRecap(Builder $sessions): Collection
    {
        $roster = $this->monitorRoster($sessions)->select('id', 'exam_session_id', 'status');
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
        ]);
        $security->resetViolations($attempt, $request->user(), $validated['reason']);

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
            ->whereNotNull('security_locked_at')
            ->whereHas('assignment', fn (Builder $query) => $query->visibleInRoster()
                ->whereIn('exam_session_id', $sessions->select('id')))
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
            ? 'Tidak ada peserta terkunci pada sesi berjalan sesuai filter.'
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
