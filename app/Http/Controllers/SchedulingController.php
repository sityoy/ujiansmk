<?php

namespace App\Http\Controllers;

use App\Enums\AssessmentType;
use App\Enums\AssignmentStatus;
use App\Enums\PeriodStatus;
use App\Enums\Semester;
use App\Enums\MakeupMode;
use App\Enums\SessionKind;
use App\Enums\SessionStatus;
use App\Enums\UserRole;
use App\Models\AcademicYear;
use App\Models\AssessmentPeriod;
use App\Models\AssessmentSubject;
use App\Models\Campus;
use App\Models\ExamAssignment;
use App\Models\ExamSession;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\Exams\CoreQuestionBank;
use App\Services\Exams\ExamAssignmentService;
use App\Services\Exams\ExamAttemptResetService;
use App\Services\Exams\ExamSessionService;
use App\Services\Exams\MakeupScheduleDeletion;
use App\Services\Exams\PeriodMakeupScheduler;
use App\Support\ExamSessionFilters;
use App\Support\TablePagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SchedulingController extends Controller
{
    public function __construct(private readonly CoreQuestionBank $questionBanks) {}

    public function index(Request $request): View
    {
        $filters = $request->validate(ExamSessionFilters::rules());
        $sessionClassId = (int) ($filters['session_class_id'] ?? 0);
        $hasWindowFilter = array_filter($request->only(['session_id', 'date', 'weekday', 'month', 'year', 'session_kind', 'status', 'schedule_section'])) !== [];
        $matchingSessions = $hasWindowFilter ? ExamSessionFilters::sessions(ExamSession::query(), $filters)->pluck('exam_sessions.id')->flip() : null;

        $catalog = AssessmentSubject::query()
            ->with([
                'assessmentPeriod.academicYear',
                'subject',
                'schoolClass', 'teacher',
                'examSessions' => fn ($query) => $query
                    ->with(['campus', 'assessmentSubject.schoolClass'])
                    ->withExists([
                        'makeupSessions',
                        'assignments as has_started_attempt' => fn ($assignments) => $assignments->whereHas('attempt'),
                    ])
                    ->withCount([
                        'assignments',
                        'assignments as participant_count' => fn ($assignments) => $assignments->visibleInRoster(),
                        'assignments as finished_count' => fn ($assignments) => $assignments->visibleInRoster()->whereHas('attempt', fn ($attempts) => $attempts->where('status', 'submitted')),
                        'assignments as working_count' => fn ($assignments) => $assignments->visibleInRoster()->whereHas('attempt', fn ($attempts) => $attempts->where('status', 'in_progress')),
                        'assignments as pending_count' => fn ($assignments) => $assignments->visibleInRoster()->whereDoesntHave('attempt')->where('status', '!=', 'cancelled'),
                        'assignments as deletion_blocker_count' => $this->withUnresetAttempts(...),
                        'assignments as reset_participant_count' => fn ($assignments) => $assignments->whereHas('attemptResets'),
                    ])
                    ->orderBy('starts_at'),
            ])
            ->withCount(['assignments', 'questions'])
            ->tap(fn (Builder $query) => ExamSessionFilters::subjects($query, array_diff_key($filters, ['session_class_id' => true])))
            ->latest()
            ->get()
            ->groupBy(fn (AssessmentSubject $component): string => implode('|', [
                $component->assessment_period_id, $component->subject_id, $component->schoolClass->grade_level,
            ]))
            ->filter(fn ($group): bool => ! $sessionClassId || $group->contains('school_class_id', $sessionClassId))
            ->filter(fn ($group): bool => $matchingSessions === null || $group->flatMap->examSessions
                ->contains(fn (ExamSession $session) => $matchingSessions->has($session->id)))
            ->map(function ($group): AssessmentSubject {
                $representative = clone $group->first();
                $representative->setRelation('scheduledClasses', $group->sortBy('schoolClass.name', SORT_NATURAL)->values());
                $representative->setAttribute('grade_level', $representative->schoolClass->grade_level);

                return $representative;
            })->values();
        $components = TablePagination::collection($catalog, 'session_page');

        return view('scheduling.index', [
            'academicYears' => AcademicYear::query()->orderByDesc('starts_on')->get(),
            'campuses' => Campus::query()
                ->withCount(['examSessions', 'dailyCheckins'])
                ->orderBy('name')
                ->get(),
            'subjects' => Subject::query()->where('is_active', true)->orderBy('name')->get(),
            'teachers' => User::query()->where('role', UserRole::Teacher)->where('is_active', true)->orderBy('name')->get(),
            'classes' => SchoolClass::query()->with('academicYear')->orderBy('name')->get(),
            'periods' => AssessmentPeriod::query()
                ->with([
                    'academicYear',
                    'assessmentSubjects' => fn ($query) => $query->select('id', 'assessment_period_id', 'subject_id')
                        ->withExists(['examSessions as has_required_makeup' => fn ($sessions) => $sessions
                            ->where('kind', SessionKind::Makeup)->where('makeup_mode', MakeupMode::Required)]),
                    'assessmentSubjects.subject:id,code,name',
                ])
                ->withCount('assessmentSubjects')
                ->orderByDesc('starts_on')
                ->get(),
            'components' => $components,
            'movableAssignments' => ExamAssignment::query()
                ->with(['student', 'assessmentSubject.subject', 'assessmentSubject.schoolClass', 'assessmentSubject.assessmentPeriod'])
                ->awaitingMakeup()
                ->orderByDesc('assigned_at')
                ->get(),
            'makeupSessions' => ExamSession::query()
                ->with(['assessmentSubject.subject', 'assessmentSubject.schoolClass', 'assessmentSubject.assessmentPeriod', 'campus'])
                ->where('kind', SessionKind::Makeup)
                ->where('ends_at', '>', now())
                ->whereIn('status', [SessionStatus::Draft, SessionStatus::Published, SessionStatus::Active])
                ->orderBy('starts_at')
                ->get(),
            'assessmentTypes' => AssessmentType::cases(),
            'semesters' => Semester::cases(),
            'periodStatuses' => PeriodStatus::cases(),
            'sessionStatuses' => SessionStatus::cases(),
            'sessionFilters' => $filters,
            'sessionFilterOptions' => ExamSessionFilters::options($filters, ExamSession::query()),
            'matchingSessions' => $matchingSessions,
        ]);
    }

    public function storePeriod(Request $request): RedirectResponse
    {
        $request->merge([
            'code' => Str::upper(trim((string) $request->input('code'))),
        ]);

        $validated = $request->validate([
            'academic_year_id' => ['required', 'exists:academic_years,id'],
            'code' => [
                'required',
                'string',
                'max:50',
                Rule::unique('assessment_periods')->where(
                    fn ($query) => $query->where('academic_year_id', $request->integer('academic_year_id')),
                ),
            ],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::enum(AssessmentType::class)],
            'semester' => ['required', Rule::enum(Semester::class)],
            'sequence_no' => ['nullable', 'integer', 'between:1,20'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
        ]);

        AssessmentPeriod::create([...$validated, 'status' => PeriodStatus::Draft]);

        return back()->with('status', 'Periode asesmen berhasil dibuat.');
    }

    public function updatePeriod(Request $request, AssessmentPeriod $assessmentPeriod): RedirectResponse
    {
        $dates = $request->validateWithBag('periodDates', [
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ], [
            'starts_on.required' => 'Isi tanggal mulai periode.',
            'ends_on.required' => 'Isi tanggal akhir periode.',
            'ends_on.after_or_equal' => 'Tanggal akhir harus sama dengan atau setelah tanggal mulai.',
        ]);
        $assessmentPeriod->update($dates);

        return back()->with('status', 'Tanggal periode asesmen berhasil diperbarui.');
    }

    public function updatePeriodStatus(Request $request, AssessmentPeriod $assessmentPeriod): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::enum(PeriodStatus::class)],
        ]);

        $assessmentPeriod->update($validated);

        return back()->with('status', 'Status periode berhasil diperbarui.');
    }

    public function destroyPeriod(AssessmentPeriod $assessmentPeriod): RedirectResponse
    {
        if ($assessmentPeriod->assessmentSubjects()->exists()) {
            return back()->withErrors([
                'period' => 'Periode tidak dapat dihapus karena sudah memiliki mapel, kelas, atau jadwal ujian.',
            ]);
        }

        return $this->deleteSafely(
            fn () => $assessmentPeriod->delete(),
            'Periode asesmen berhasil dihapus.',
            'Periode tidak dapat dihapus karena sudah memiliki jadwal atau hasil ujian.',
        );
    }

    public function storeComponent(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'assessment_period_id' => ['required', 'exists:assessment_periods,id'],
            'subject_id' => ['required', 'exists:subjects,id'],
            'teacher_user_id' => [
                'nullable',
                Rule::exists('users', 'id')->where(fn ($query) => $query
                    ->where('role', UserRole::Teacher->value)
                    ->where('is_active', true)),
            ],
            'school_class_id' => ['required', 'exists:school_classes,id'],
        ]);

        $this->assertComponentAcademicYear($validated);

        $component = DB::transaction(function () use ($validated): AssessmentSubject {
            AssessmentPeriod::query()->lockForUpdate()->findOrFail($validated['assessment_period_id']);
            $component = AssessmentSubject::query()->firstOrCreate([
                'assessment_period_id' => $validated['assessment_period_id'],
                'subject_id' => $validated['subject_id'],
                'school_class_id' => $validated['school_class_id'],
            ], [
                'teacher_user_id' => $validated['teacher_user_id'] ?? null,
            ]);

            if ($component->wasRecentlyCreated) {
                $this->synchronizeQuestionBank($component);
            }

            return $component;
        }, 3);

        if (! $component->wasRecentlyCreated) {
            $url = route('scheduling.index', [
                'session_period_id' => $component->assessment_period_id,
                'session_subject_id' => $component->subject_id,
                'session_class_id' => $component->school_class_id,
                'component_id' => $component->id,
            ]);

            return redirect()->to($url.'#komponen-'.$component->id)
                ->with('status', 'Mapel dan kelas ini sudah terdaftar. Gunakan komponen ini untuk mengatur jadwal atau guru pengoreksi.');
        }

        return back()->with('status', 'Mapel dan kelas berhasil dimasukkan ke periode asesmen.');
    }

    public function updateComponent(
        Request $request,
        AssessmentSubject $assessmentSubject,
    ): RedirectResponse {
        $validated = $request->validate([
            'assessment_period_id' => ['required', 'exists:assessment_periods,id'],
            'subject_id' => ['required', 'exists:subjects,id'],
            'school_class_id' => [
                'required',
                'exists:school_classes,id',
                Rule::unique('assessment_subjects')->where(fn ($query) => $query
                    ->where('assessment_period_id', $request->integer('assessment_period_id'))
                    ->where('subject_id', $request->integer('subject_id')))
                    ->ignore($assessmentSubject->id),
            ],
        ]);

        $this->assertComponentAcademicYear($validated);
        DB::transaction(function () use ($assessmentSubject, $validated): void {
            AssessmentPeriod::query()
                ->whereKey([$assessmentSubject->assessment_period_id, (int) $validated['assessment_period_id']])
                ->orderBy('id')->lockForUpdate()->get();
            $component = AssessmentSubject::query()->lockForUpdate()->findOrFail($assessmentSubject->id);
            $component->fill($validated);

            if ($component->isDirty(['assessment_period_id', 'subject_id', 'school_class_id'])) {
                if ($component->examSessions()->exists()
                    || $component->assignments()->exists()
                    || $component->questions()->exists()) {
                    throw ValidationException::withMessages([
                        'component' => 'Periode, mapel, atau kelas tidak dapat diubah setelah komponen memiliki sesi, peserta, atau soal.',
                    ]);
                }

                $component->save();
                $this->synchronizeQuestionBank($component);
            }
        });

        return back()->with('status', 'Komponen asesmen berhasil diperbarui.');
    }

    public function updateComponentTeacher(Request $request, AssessmentSubject $assessmentSubject): RedirectResponse
    {
        $validated = $request->validate([
            'teacher_user_id' => [
                'nullable',
                Rule::exists('users', 'id')->where(fn ($query) => $query
                    ->where('role', UserRole::Teacher->value)
                    ->where('is_active', true)),
            ],
        ]);
        DB::transaction(function () use ($assessmentSubject, $validated): void {
            AssessmentPeriod::query()->lockForUpdate()->findOrFail($assessmentSubject->assessment_period_id);
            $component = AssessmentSubject::query()->lockForUpdate()->findOrFail($assessmentSubject->id);
            $component->teacher_user_id = $validated['teacher_user_id'] ?? null;
            if ($component->isDirty('teacher_user_id')) {
                $component->save();
                $this->synchronizeQuestionBank($component);
            }
        });

        return back()->with('status', 'Guru pengoreksi berhasil diperbarui.');
    }

    private function synchronizeQuestionBank(AssessmentSubject $component): void
    {
        if ($component->teacher_user_id !== null) {
            $group = $component->questionBankGroup()->orderBy('id')->lockForUpdate()->get();
            $this->questionBanks->synchronize($group, 'component');
        }
    }

    public function destroyComponent(AssessmentSubject $assessmentSubject): RedirectResponse
    {
        if ($assessmentSubject->examSessions()->exists() || $assessmentSubject->questions()->exists()) {
            return back()->withErrors([
                'component' => 'Komponen tidak dapat dihapus karena sudah memiliki sesi atau bank soal.',
            ]);
        }

        return $this->deleteSafely(
            fn () => $assessmentSubject->delete(),
            'Komponen asesmen berhasil dihapus.',
            'Komponen tidak dapat dihapus karena ujian sudah memiliki aktivitas atau nilai.',
        );
    }

    public function storeSession(Request $request): RedirectResponse
    {
        $identity = $request->validate([
            'assessment_subject_id' => ['required', 'exists:assessment_subjects,id'],
            'scope' => ['nullable', Rule::in(['class', 'grade'])],
            'campus_id' => ['required', Rule::exists('campuses', 'id')->where('is_active', true)],
            'rooms' => ['nullable', 'array'],
            'rooms.*' => ['nullable', 'string', 'max:100'],
        ]);
        $component = AssessmentSubject::query()->findOrFail($identity['assessment_subject_id']);
        $wholeGrade = ($identity['scope'] ?? 'class') === 'grade';

        DB::transaction(function () use ($request, $component, $wholeGrade): void {
            Campus::query()->lockForUpdate()->findOrFail($request->integer('campus_id'));
            $period = AssessmentPeriod::query()->lockForUpdate()->findOrFail($component->assessment_period_id);
            $component->refresh();
            if ($component->assessment_period_id !== $period->id) {
                throw ValidationException::withMessages([
                    'assessment_subject_id' => 'Periode komponen baru saja berubah. Muat ulang Penjadwalan Ujian dan pilih kembali mapel.',
                ]);
            }
            $components = $wholeGrade
                ? AssessmentSubject::query()->where('assessment_period_id', $component->assessment_period_id)
                    ->where('subject_id', $component->subject_id)
                    ->whereHas('schoolClass', fn ($classes) => $classes->where('grade_level', $component->schoolClass->grade_level))
                    ->orderBy('id')->lockForUpdate()->get()
                : AssessmentSubject::query()->whereKey($component->id)->lockForUpdate()->get();
            SchoolClass::query()->whereKey($components->pluck('school_class_id'))
                ->orderBy('id')->lockForUpdate()->get();
            $groupId = $wholeGrade ? (string) Str::uuid() : null;
            $created = new Collection;
            foreach ($components as $member) {
                $data = $wholeGrade ? $this->sessionRequestForClass($request, $member) : $request;
                $validated = $this->validatedSessionData($data, $member);
                if ($wholeGrade && $validated['status'] === SessionStatus::Closed->value) {
                    throw ValidationException::withMessages(['status' => 'Buat jadwal sebagai draf, terbit, atau aktif terlebih dahulu.']);
                }
                $created->push(ExamSession::create([
                    ...$validated,
                    'assessment_subject_id' => $member->id,
                    'schedule_group_id' => $groupId,
                ]));
            }

            $first = $created->first();
            if ($first->kind === SessionKind::Regular && $first->status !== SessionStatus::Closed && $first->ends_at->isFuture()) {
                $this->assignStudents($created, app(ExamAssignmentService::class));
            }
        }, 3);

        return back()->with('status', match (true) {
            $request->input('kind') === SessionKind::Makeup->value => 'Jadwal susulan berhasil dibuat.',
            $wholeGrade => 'Jadwal bersama berhasil dibuat. Siswa aktif yang belum memiliki penugasan ditempatkan ke sesi reguler masing-masing rombel.',
            default => 'Sesi ujian berhasil dijadwalkan.',
        });
    }

    public function updateSession(Request $request, ExamSession $examSession): RedirectResponse
    {
        $request->merge(['editing_session' => $examSession->id]);
        $request->validate([
            'campus_id' => ['required', Rule::exists('campuses', 'id')->where('is_active', true)],
            'rooms' => ['nullable', 'array'], 'rooms.*' => ['nullable', 'string', 'max:100'],
        ]);
        DB::transaction(function () use ($request, $examSession): void {
            Campus::query()->whereKey([$examSession->campus_id, $request->integer('campus_id')])
                ->orderBy('id')->lockForUpdate()->get();
            $examSession->loadMissing('assessmentSubject');
            AssessmentPeriod::query()->lockForUpdate()->findOrFail($examSession->assessmentSubject->assessment_period_id);
            $group = $examSession->scheduleGroup()->with('assessmentSubject')->orderBy('id')->lockForUpdate()->get();
            SchoolClass::query()->whereKey($group->pluck('assessmentSubject.school_class_id'))
                ->orderBy('id')->lockForUpdate()->get();
            $attributes = [];
            $rooms = [];
            foreach ($group as $session) {
                $data = $this->sessionRequestForClass($request, $session->assessmentSubject, $session);
                $validated = $this->validatedSessionData($data, $session->assessmentSubject, $session, $group->modelKeys());
                $this->assertSessionUpdate($session, $validated);
                $room = Str::lower($validated['room_name'] ?? '');
                if ($validated['kind'] === SessionKind::Regular->value && $room !== '' && in_array($room, $rooms, true)) {
                    throw ValidationException::withMessages(['rooms' => 'Gunakan ruangan berbeda untuk rombel yang mengikuti jadwal bersamaan.']);
                }
                $rooms[] = $room;
                $attributes[$session->id] = $validated;
            }

            app(ExamSessionService::class)->update($examSession, [], $attributes);
        }, 3);

        $message = 'Jadwal seluruh rombel diperbarui. Durasi dihitung dari waktu mulai dan selesai.';
        $updated = $examSession->fresh();
        if ($updated?->kind === SessionKind::Makeup && $updated->makeup_mode !== null && $updated->makeup_mode !== $examSession->makeup_mode) {
            return redirect()->to(route('scheduling.index', [
                'schedule_section' => $updated->makeup_mode->value,
                'session_id' => $updated->id,
            ]).'#sesi-ujian')->with('status', $message);
        }

        return back()->with('status', $message);
    }

    public function rescheduleRequiredMakeup(Request $request, ExamSession $examSession): RedirectResponse
    {
        $request->merge(['editing_session' => $examSession->id, 'editing_required_makeup' => true]);
        $request->validate([
            'campus_id' => ['required', Rule::exists('campuses', 'id')->where('is_active', true)],
            'status' => ['required', Rule::in([SessionStatus::Draft->value, SessionStatus::Published->value])],
            'rooms' => ['nullable', 'array'],
            'rooms.*' => ['nullable', 'string', 'max:100'],
        ]);

        [$destination, $count] = DB::transaction(function () use ($request, $examSession): array {
            Campus::query()->where('is_active', true)->lockForUpdate()->findOrFail($request->integer('campus_id'));
            $periodId = $examSession->assessmentSubject->assessment_period_id;
            AssessmentPeriod::query()->lockForUpdate()->findOrFail($periodId);
            $group = $examSession->scheduleGroup()->with('assessmentSubject')->orderBy('id')->lockForUpdate()->get();

            abort_unless($group->contains('id', $examSession->id), 404);
            if ($group->contains(fn (ExamSession $session) => $session->kind !== SessionKind::Makeup
                || $session->makeup_mode !== MakeupMode::Required
                || $session->assessmentSubject->assessment_period_id !== $periodId)) {
                throw ValidationException::withMessages(['session' => 'Edit paksa hanya tersedia untuk grup Wajib Susulan.']);
            }
            SchoolClass::query()->whereKey($group->pluck('assessmentSubject.school_class_id'))
                ->orderBy('id')->lockForUpdate()->get();

            $pending = ExamAssignment::query()->whereIn('exam_session_id', $group->modelKeys())
                ->matchesSessionComponent()->forActiveStudents($periodId)->awaitingRequiredMakeup()
                ->orderBy('id')->lockForUpdate()->get();

            if ($pending->isEmpty()) {
                throw ValidationException::withMessages(['session' => 'Tidak ada peserta aktif yang belum pernah mulai ujian pada jadwal ini.']);
            }

            $pendingBySession = $pending->groupBy('exam_session_id');
            $sessionsWithPending = $group->whereIn('id', $pendingBySession->keys());
            $attributes = [];
            foreach ($sessionsWithPending as $session) {
                $data = clone $request;
                $data->merge([
                    'kind' => SessionKind::Makeup->value,
                    'makeup_mode' => MakeupMode::Required->value,
                    'source_session_id' => $session->source_session_id,
                    'room_name' => $request->input('rooms.'.$session->assessment_subject_id, $session->room_name),
                ]);
                $attributes[$session->id] = $this->validatedSessionData(
                    $data, $session->assessmentSubject, $session, keepUnlinkedRequired: true,
                );
            }

            $window = reset($attributes);
            if ($window['ends_at']->lte(now())) {
                throw ValidationException::withMessages(['ends_at' => 'Waktu selesai jadwal baru harus melewati waktu sekarang.']);
            }

            if (ExamAssignment::query()->whereIn('student_id', $pending->pluck('student_id'))
                ->whereNotIn('exam_session_id', $group->modelKeys())
                ->whereIn('status', [AssignmentStatus::Scheduled, AssignmentStatus::Started])
                ->whereHas('examSession', fn (Builder $sessions) => $sessions
                    ->where('status', '!=', SessionStatus::Closed)
                    ->where('starts_at', '<', $window['ends_at'])->where('ends_at', '>', $window['starts_at']))
                ->exists()) {
                throw ValidationException::withMessages(['starts_at' => 'Ada peserta yang mempunyai jadwal ujian lain pada waktu tersebut.']);
            }

            $groupId = (string) Str::uuid();
            $firstDestination = null;
            foreach ($sessionsWithPending as $session) {
                $target = ExamSession::create($attributes[$session->id] + [
                    'assessment_subject_id' => $session->assessment_subject_id,
                    'schedule_group_id' => $groupId,
                ]);
                ExamAssignment::query()->whereKey($pendingBySession[$session->id]->pluck('id')->all())->update([
                    'exam_session_id' => $target->id,
                    'status' => AssignmentStatus::Scheduled,
                    'assigned_at' => now(),
                ]);
                $firstDestination ??= $target->id;
            }

            return [$firstDestination, $pending->count()];
        }, 3);

        return redirect()->to(route('scheduling.index', ['schedule_section' => 'required', 'session_id' => $destination]).'#sesi-ujian')
            ->with('status', "$count peserta Wajib Susulan dipindahkan ke jadwal baru. Pengerjaan dan riwayat sesi asal tetap tersimpan.");
    }

    private function sessionRequestForClass(Request $request, AssessmentSubject $component, ?ExamSession $session = null): Request
    {
        $data = clone $request;
        $source = $request->integer('source_session_id') ? ExamSession::findOrFail($request->integer('source_session_id')) : null;
        $classSource = $source?->scheduleGroup()->where('assessment_subject_id', $component->id)->lockForUpdate()->first();
        $data->merge([
            'room_name' => $request->input('rooms.'.$component->id, $request->input('room_name', $session?->room_name)),
            'source_session_id' => $classSource?->id,
        ]);

        return $data;
    }

    private function assertSessionUpdate(ExamSession $session, array $validated): void
    {
        if ($session->kind->value !== $validated['kind']
            && ($session->assignments()->exists() || ExamSession::query()->where('source_session_id', $session->id)->exists())) {
            throw ValidationException::withMessages([
                'kind' => 'Jenis sesi tidak dapat diubah setelah memiliki peserta atau menjadi sumber sesi susulan.',
            ]);
        }

        if ($validated['kind'] === SessionKind::Makeup->value) {
            if (($validated['makeup_mode'] ?? null) === MakeupMode::Required->value
                && $session->makeup_mode !== MakeupMode::Required
                && $session->assignments()->whereHas('attemptResets')->exists()) {
                throw ValidationException::withMessages([
                    'makeup_mode' => 'Jadwal memiliki peserta dengan riwayat percobaan. Simpan sebagai Susulan Khusus.',
                ]);
            }

            return;
        }

        $assignedStudentIds = $session->assignments()->pluck('student_id');
        if ($assignedStudentIds->isNotEmpty() && ExamAssignment::query()
            ->whereIn('student_id', $assignedStudentIds)
            ->where('exam_session_id', '!=', $session->id)
            ->whereIn('status', [AssignmentStatus::Scheduled, AssignmentStatus::Started])
            ->whereHas('examSession', fn ($query) => $query
                ->where('kind', SessionKind::Regular)
                ->where('starts_at', '<', $validated['ends_at'])->where('ends_at', '>', $validated['starts_at']))->exists()) {
            throw ValidationException::withMessages([
                'starts_at' => 'Perubahan ditolak karena ada peserta yang mempunyai ujian lain pada waktu tersebut.',
            ]);
        }
    }

    private function validatedSessionData(
        Request $request,
        AssessmentSubject $component,
        ?ExamSession $currentSession = null,
        array $excludedSessionIds = [],
        bool $keepUnlinkedRequired = false,
    ): array {
        $validated = $request->validate([
            'campus_id' => ['required', Rule::exists('campuses', 'id')->where('is_active', true)],
            'kind' => ['required', Rule::enum(SessionKind::class)],
            'makeup_mode' => ['nullable', Rule::enum(MakeupMode::class)],
            'source_session_id' => ['nullable', 'exists:exam_sessions,id'],
            'room_name' => ['nullable', 'string', 'max:100'],
            'status' => ['required', Rule::enum(SessionStatus::class)],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'required_without:duration_minutes', 'date', 'after:starts_at'],
            'duration_minutes' => [
                Rule::excludeIf($request->filled('ends_at')),
                'required_without:ends_at',
                'integer',
                'between:'.ExamSession::MIN_DURATION_MINUTES.','.ExamSession::MAX_DURATION_MINUTES,
            ],
        ], [
            'ends_at.required_without' => 'Isi tanggal dan jam selesai.',
            'ends_at.after' => 'Waktu selesai harus setelah waktu mulai.',
        ]);

        $sourceSession = ! empty($validated['source_session_id'])
            ? ExamSession::query()->lockForUpdate()->findOrFail($validated['source_session_id'])
            : null;
        $timezone = config('app.timezone');
        $startsAt = Carbon::parse($validated['starts_at'], $timezone)->setTimezone($timezone);
        // Older requests supplied a duration instead of an end time.
        $explicitEnd = isset($validated['ends_at']);
        $endsAt = $explicitEnd
            ? Carbon::parse($validated['ends_at'], $timezone)->setTimezone($timezone)
            : $startsAt->copy()->addMinutes((int) $validated['duration_minutes']);
        $seconds = $endsAt->getTimestamp() - $startsAt->getTimestamp();
        $duration = intdiv($seconds, 60);
        $isMakeup = $validated['kind'] === SessionKind::Makeup->value;

        if (! $startsAt->isSameDay($endsAt)) {
            throw ValidationException::withMessages([
                $explicitEnd ? 'ends_at' : 'duration_minutes' => 'Tanggal selesai harus sama dengan tanggal mulai karena absensi tercatat per hari.',
            ]);
        }

        if ($seconds % 60 !== 0 || $duration < ExamSession::MIN_DURATION_MINUTES || $duration > ExamSession::MAX_DURATION_MINUTES) {
            throw ValidationException::withMessages([
                'ends_at' => 'Selisih waktu mulai dan selesai harus '
                    .ExamSession::MIN_DURATION_MINUTES.'–'.ExamSession::MAX_DURATION_MINUTES.' menit penuh.',
            ]);
        }

        if (! $isMakeup) {
            $this->assertRegularSessionAvailability($validated, $component, $startsAt, $endsAt, $currentSession, $excludedSessionIds);
        }

        if ($isMakeup) {
            $editingUnlinkedMakeup = $sourceSession === null
                && $currentSession?->kind === SessionKind::Makeup
                && $currentSession->source_session_id === null
                && (($currentSession->makeup_mode === MakeupMode::Subject
                        && ($validated['makeup_mode'] ?? MakeupMode::Subject->value) === MakeupMode::Subject->value)
                    || ($keepUnlinkedRequired && $currentSession->makeup_mode === MakeupMode::Required
                        && ($validated['makeup_mode'] ?? null) === MakeupMode::Required->value));

            if (! $editingUnlinkedMakeup && (
                ! $sourceSession
                || ($currentSession && $sourceSession->is($currentSession))
                || $sourceSession->kind !== SessionKind::Regular
                || $sourceSession->assessment_subject_id !== $component->id
            )) {
                throw ValidationException::withMessages([
                    'source_session_id' => 'Sesi susulan harus merujuk sesi reguler dari mapel dan kelas yang sama.',
                ]);
            }

            if ($sourceSession && $startsAt->lt($sourceSession->ends_at)) {
                throw ValidationException::withMessages([
                    'starts_at' => 'Sesi susulan harus dimulai setelah sesi reguler selesai.',
                ]);
            }
        } else {
            $validated['source_session_id'] = null;

            if ($currentSession && ExamSession::query()
                ->where('source_session_id', $currentSession->id)
                ->where('starts_at', '<', $endsAt)
                ->exists()) {
                throw ValidationException::withMessages([
                    'starts_at' => 'Sesi reguler harus selesai sebelum seluruh sesi susulannya dimulai.',
                ]);
            }
        }

        $validated['makeup_mode'] = $isMakeup ? ($validated['makeup_mode'] ?? $currentSession?->makeup_mode?->value) : null;
        $validated['room_name'] = filled($validated['room_name'] ?? null)
            ? trim($validated['room_name'])
            : null;
        $validated['starts_at'] = $startsAt;
        $validated['ends_at'] = $endsAt;
        $validated['duration_minutes'] = $duration;

        return $validated;
    }

    private function assertRegularSessionAvailability(
        array $validated,
        AssessmentSubject $component,
        Carbon $startsAt,
        Carbon $endsAt,
        ?ExamSession $currentSession,
        array $excludedSessionIds,
    ): void {
        $classConflict = ExamSession::query()->lockForUpdate()
            ->whereNotIn('id', $excludedSessionIds)
            ->where('kind', SessionKind::Regular)
            ->when($currentSession, fn ($query) => $query->where('id', '!=', $currentSession->id))
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->whereHas('assessmentSubject', fn ($query) => $query
                ->where('school_class_id', $component->school_class_id))
            ->exists();

        if ($classConflict) {
            throw ValidationException::withMessages([
                'starts_at' => 'Kelas tersebut sudah memiliki ujian lain pada waktu yang bertabrakan.',
            ]);
        }

        if (! empty($validated['room_name'])) {
            $overlappingRoomSessions = ExamSession::query()->lockForUpdate()
                ->whereNotIn('id', $excludedSessionIds)
                ->where('kind', SessionKind::Regular)
                ->when($currentSession, fn ($query) => $query->where('id', '!=', $currentSession->id))
                ->where('campus_id', $validated['campus_id'])
                ->whereRaw('LOWER(room_name) = ?', [Str::lower(trim($validated['room_name']))])
                ->where('starts_at', '<', $endsAt)
                ->where('ends_at', '>', $startsAt);

            if ($this->hasRoomConflict($overlappingRoomSessions, $component)) {
                throw ValidationException::withMessages([
                    'room_name' => 'Ruangan tersebut sudah dipakai oleh sesi lain pada waktu yang sama.',
                ]);
            }
        }
    }

    private function hasRoomConflict(Builder $overlappingSessions, AssessmentSubject $component): bool
    {
        // A trailing variant label identifies parallel versions of the same mapel.
        $pattern = '/^(.+) \(([^()]*[^()\s][^()]*)\)$/u';
        $normalizedName = fn (string $name): string => Str::lower(Str::squish($name));

        if (preg_match($pattern, $normalizedName($component->subject->name), $requestedVariant) !== 1) {
            return $overlappingSessions->exists();
        }

        return $overlappingSessions->with(['assessmentSubject.schoolClass', 'assessmentSubject.subject'])->get()
            ->contains(function (ExamSession $session) use ($component, $pattern, $normalizedName, $requestedVariant): bool {
                $other = $session->assessmentSubject;

                return $other->assessment_period_id !== $component->assessment_period_id
                    || $other->school_class_id === $component->school_class_id
                    || $other->schoolClass->grade_level !== $component->schoolClass->grade_level
                    || $other->subject_id === $component->subject_id
                    || preg_match($pattern, $normalizedName($other->subject->name), $existingVariant) !== 1
                    || $existingVariant[1] !== $requestedVariant[1]
                    || trim($existingVariant[2]) === trim($requestedVariant[2]);
            });
    }

    public function assignClass(
        AssessmentSubject $assessmentSubject,
        ExamSession $examSession,
        ExamAssignmentService $assignmentService,
    ): RedirectResponse {
        if (
            $examSession->assessment_subject_id !== $assessmentSubject->id
            || $examSession->kind !== SessionKind::Regular
        ) {
            throw ValidationException::withMessages([
                'session' => 'Penempatan massal hanya dapat dilakukan ke sesi reguler yang sesuai.',
            ]);
        }

        $count = DB::transaction(function () use ($examSession, $assignmentService): int {
            $group = $examSession->scheduleGroup()->orderBy('id')->lockForUpdate()->get();
            if ($group->contains(fn (ExamSession $session): bool => $session->kind !== SessionKind::Regular || $session->status === SessionStatus::Closed)) {
                throw ValidationException::withMessages(['session' => 'Penempatan siswa hanya tersedia untuk sesi reguler yang belum ditutup.']);
            }

            return $this->assignStudents($group, $assignmentService);
        }, 3);

        return back()->with('status', $count.' siswa aktif baru berhasil ditempatkan tanpa data ganda.');
    }

    private function assignStudents(Collection $sessions, ExamAssignmentService $assignmentService): int
    {
        $sessions->loadMissing('assessmentSubject');
        $byClass = $sessions->keyBy('assessmentSubject.school_class_id');
        $students = Student::query()->whereIn('school_class_id', $byClass->keys())
            ->where('is_active', true)->with('examPeriods:id')->orderBy('id')->lockForUpdate()->get();
        $count = 0;
        foreach ($students as $student) {
            $session = $byClass->get($student->school_class_id);
            if (! $student->allowsExamPeriod($session->assessmentSubject->assessment_period_id)) {
                continue;
            }

            $assignment = $assignmentService->assign($student, $session->assessmentSubject, $session);
            $count += (int) $assignment->wasRecentlyCreated;
        }

        return $count;
    }

    public function moveToMakeup(Request $request, ExamAssignmentService $assignmentService): RedirectResponse
    {
        $validated = $request->validate([
            'assignment_id' => ['required', 'exists:exam_assignments,id'],
            'makeup_session_id' => ['required', 'exists:exam_sessions,id'],
        ]);

        $assignment = ExamAssignment::findOrFail($validated['assignment_id']);
        $makeupSession = ExamSession::findOrFail($validated['makeup_session_id']);

        $assignmentService->moveToMakeup($assignment, $makeupSession);

        return back()->with('status', 'Peserta dipindahkan ke sesi susulan tanpa membuat penugasan baru.');
    }

    public function schedulePeriodMakeup(
        Request $request,
        AssessmentPeriod $assessmentPeriod,
        PeriodMakeupScheduler $scheduler,
    ): RedirectResponse {
        $request->merge([
            '_makeup_period' => $assessmentPeriod->id,
            'makeup_mode' => $request->input('makeup_mode', $request->boolean('include_completed') ? 'subject' : 'required'),
        ]);
        if ($request->missing('makeup_subject_ids') && $request->filled('makeup_subject_id')) {
            $request->merge(['makeup_subject_ids' => [$request->input('makeup_subject_id')]]);
        }

        $settings = $request->validateWithBag('periodMakeup', [
            ...$this->periodMakeupWindowRules(),
            'makeup_mode' => ['required', Rule::enum(MakeupMode::class)],
            'makeup_subject_ids' => ['required_if:makeup_mode,subject', 'nullable', 'array', 'list', 'min:1'],
            'makeup_subject_ids.*' => [
                'bail', 'required', 'integer', 'distinct',
                Rule::exists('assessment_subjects', 'subject_id')->where('assessment_period_id', $assessmentPeriod->id),
            ],
            'include_completed' => ['sometimes', 'boolean'],
        ], [
            'makeup_subject_ids.required_if' => 'Pilih minimal satu mata pelajaran untuk Susulan Khusus.',
            'makeup_subject_ids.*.distinct' => 'Pilih setiap mata pelajaran satu kali.',
            'makeup_subject_ids.*.exists' => 'Pilih mata pelajaran yang terdaftar pada periode ini.',
            'makeup_starts_on.after_or_equal' => 'Tanggal awal susulan paling cepat hari ini.',
            'makeup_ends_on.after_or_equal' => 'Tanggal terakhir susulan harus sama dengan atau setelah tanggal awal.',
            'makeup_end_time.after' => 'Jam selesai harian harus setelah jam mulai.',
        ]);
        $result = $scheduler->schedule($assessmentPeriod, $settings, $request->user());
        $message = $result['participants'] || $result['remaining']
            ? $result['participants'].' penugasan peserta dijadwalkan. '.$result['sessions'].' sesi susulan baru dibuat.'
            : 'Tidak ada peserta yang masih perlu ditempatkan dari sesi asal yang sudah selesai.';
        if ($result['participants'] === 0 && $result['remaining'] === 0 && array_sum(array_column($result['subjects'], 'already_scheduled')) > 0) {
            $message = 'Sebagian atau seluruh peserta sudah memiliki jadwal Susulan Khusus. Lihat rincian tiap mapel.';
        }
        if ($result['remaining'] > 0) {
            $message .= ' Masih ada '.$result['remaining'].' penugasan tanpa jam yang cocok. Perluas rentang susulan dan jalankan lagi.';
        }

        return redirect()->to(route('scheduling.index').'#periode-'.$assessmentPeriod->id)
            ->with('period_makeup_result', [
                'period_id' => $assessmentPeriod->id,
                'subject_ids' => $settings['makeup_subject_ids'] ?? [],
                'subjects' => $result['subjects'],
                'mode' => $settings['makeup_mode'],
                'message' => $message,
            ]);
    }

    public function reschedulePeriodRequiredMakeup(
        Request $request,
        AssessmentPeriod $assessmentPeriod,
        PeriodMakeupScheduler $scheduler,
    ): RedirectResponse {
        $request->merge(['_required_makeup_period' => $assessmentPeriod->id]);
        $settings = $request->validateWithBag('requiredMakeupReschedule', [
            ...$this->periodMakeupWindowRules(),
            'makeup_subject_id' => ['nullable', 'integer',
                Rule::exists('assessment_subjects', 'subject_id')->where('assessment_period_id', $assessmentPeriod->id)],
        ]);
        $result = $scheduler->rescheduleRequired($assessmentPeriod, $settings, $request->user());
        $message = match (true) {
            $result['participants'] > 0 => "{$result['sessions']} jadwal Wajib Susulan diperbarui untuk {$result['participants']} penugasan peserta.",
            $result['unchanged'] > 0 => 'Jadwal Wajib Susulan sudah sesuai dengan pilihan ini.',
            default => 'Belum ada peserta yang perlu dijadwalkan ulang pada pilihan ini.',
        };

        return redirect()->to(route('scheduling.index').'#periode-'.$assessmentPeriod->id)
            ->with('required_makeup_reschedule', ['period_id' => $assessmentPeriod->id, 'message' => $message]);
    }

    private function periodMakeupWindowRules(): array
    {
        return [
            'campus_id' => ['required', Rule::exists('campuses', 'id')->where('is_active', true)],
            'makeup_starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now()->toDateString()],
            'makeup_ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:makeup_starts_on'],
            'makeup_start_time' => ['required', 'date_format:H:i'],
            'makeup_end_time' => ['required', 'date_format:H:i', 'after:makeup_start_time'],
            'makeup_status' => ['required', Rule::in([SessionStatus::Draft->value, SessionStatus::Published->value])],
        ];
    }

    public function forceDestroyMakeup(Request $request, ExamSession $examSession, MakeupScheduleDeletion $deletion): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'confirm_delete' => ['accepted'],
        ], [
            'reason.required' => 'Isi alasan penghapusan jadwal susulan.',
            'confirm_delete.accepted' => 'Centang konfirmasi sebelum menghapus jadwal.',
        ]);

        return $this->deleteSafely(
            fn () => $deletion->forceDelete($examSession, $request->user(), $data['reason']),
            'Jadwal Susulan dihapus. Percobaan lama tersimpan di arsip.',
            'Jadwal Susulan belum dapat dihapus karena masih terkait dengan data lain.',
        );
    }

    public function destroySession(ExamSession $examSession, ExamAttemptResetService $resets): RedirectResponse
    {
        return $this->deleteSafely(
            fn () => DB::transaction(function () use ($examSession, $resets): void {
                $group = $examSession->scheduleGroup()->orderBy('id')->lockForUpdate()->get(['id', 'kind']);
                abort_unless($group->contains('id', $examSession->id), 404);
                $sessionIds = $group->modelKeys();

                // Exam starts also lock the session and assignment before writing an attempt.
                $assignments = ExamAssignment::query()->whereIn('exam_session_id', $sessionIds);
                $assignmentIds = (clone $assignments)->orderBy('id')->lockForUpdate()->pluck('id');
                if ($this->withUnresetAttempts(clone $assignments)->exists()) {
                    throw ValidationException::withMessages([
                        'session' => 'Jadwal masih memiliki peserta yang mengerjakan atau sudah menyelesaikan ujian. Gunakan Reset dan ulang pada peserta ini untuk setiap peserta terkait sebelum menghapus jadwal.',
                    ]);
                }
                if (ExamSession::query()->whereIn('source_session_id', $sessionIds)->exists()) {
                    throw ValidationException::withMessages([
                        'session' => 'Jadwal reguler ini masih digunakan oleh sesi susulan. Hapus sesi susulan terkait terlebih dahulu.',
                    ]);
                }
                if ($assignmentIds->isNotEmpty() && $group->contains('kind', SessionKind::Makeup)
                    && ! $assignments->whereHas('attemptResets')->exists()) {
                    throw ValidationException::withMessages([
                        'session' => 'Sesi susulan ini masih memiliki peserta. Pindahkan peserta ke sesi susulan lain terlebih dahulu.',
                    ]);
                }

                $resets->archiveForDeletedSchedule($assignmentIds->all());
                ExamAssignment::query()->whereKey($assignmentIds)->delete();
                ExamSession::query()->whereKey($sessionIds)->delete();
            }, 3),
            'Sesi ujian berhasil dihapus.',
            'Sesi ujian tidak dapat dihapus karena masih terkait dengan data ujian lain.',
        );
    }

    private function withUnresetAttempts(Builder $assignments): Builder
    {
        return $assignments->where(fn ($query) => $query
            ->whereIn('status', [AssignmentStatus::Started, AssignmentStatus::Completed])
            ->orWhereHas('attempt'));
    }

    private function assertComponentAcademicYear(array $validated): void
    {
        $period = AssessmentPeriod::findOrFail($validated['assessment_period_id']);
        $schoolClass = SchoolClass::findOrFail($validated['school_class_id']);

        if ($period->academic_year_id !== $schoolClass->academic_year_id) {
            throw ValidationException::withMessages([
                'school_class_id' => 'Kelas dan periode asesmen harus berada pada tahun ajaran yang sama.',
            ]);
        }
    }

    private function deleteSafely(callable $callback, string $success, string $failure): RedirectResponse
    {
        try {
            $callback();

            return back()->with('status', $success);
        } catch (QueryException) {
            return back()->withErrors(['data' => $failure]);
        }
    }
}
