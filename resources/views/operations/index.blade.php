@extends('layouts.app')

@section('title', 'Pemantauan Peserta')
@section('eyebrow', 'Ruang Kendali')
@section('heading', 'Pemantauan Peserta')

@section('content')
    @php
        $selectedWeekday = (int) ($filters['weekday'] ?? 0);
        $selectedGrade = (int) ($filters['activity_grade_level'] ?? 0);
        $selectedClassId = (int) ($filters['activity_class_id'] ?? 0);
        $selectedSubjectId = (int) ($filters['activity_subject_id'] ?? 0);
        $refreshSeconds = (int) ($filters['activity_refresh'] ?? 30);
        $sessionPageOptions = request()->only('sessions_per_page', 'attempts_per_page', 'trials_per_page');
        $activityContext = request()->only('sessions_page', 'trials_page') + $sessionPageOptions;
        $weekdayLinks = Illuminate\Support\Arr::only($filters, ['academic_year_id', 'status', 'session_search', 'activity_refresh']) + $sessionPageOptions;
        $classLinks = Illuminate\Support\Arr::except($filters, ['activity_class_id', 'activity_grade_level', 'activity_subject_id']) + $activityContext;
        $refreshUrl = route('operations.activity', $filters + $activityContext + ['attempts_page' => $activity->currentPage()]);
        $activityClassLabel = $selectedClassId
            ? ($activityClasses->firstWhere('id', $selectedClassId)?->name ?? 'Kelas yang dipilih')
            : ($selectedGrade ? 'Semua Kelas '.$activityGradeLabel($selectedGrade) : 'Semua Kelas');
        $activitySubjectLabel = $selectedSubjectId
            ? ($activitySubjects->firstWhere('id', $selectedSubjectId)?->name ?? 'Mapel yang dipilih')
            : 'Semua Mapel';
    @endphp

    @if ($errors->any())
        <div class="mb-6 rounded-2xl border border-rose-400/20 bg-rose-400/10 px-4 py-3 text-sm text-rose-200">{{ $errors->first() }}</div>
    @endif

    @if (in_array(auth()->user()->role, [\App\Enums\UserRole::SuperAdmin, \App\Enums\UserRole::Committee, \App\Enums\UserRole::Principal], true))
        <div class="mb-4">
            <a href="{{ route('operations.security-settings.edit') }}" class="inline-flex rounded-lg border border-white/15 px-4 py-2.5 text-sm font-semibold text-cyan-300">Pengaturan pelanggaran</a>
        </div>
    @endif

    <form method="GET" class="mb-6 grid gap-3 rounded-2xl border border-white/10 bg-white/[0.035] p-4 md:grid-cols-4">
        @if ($refreshSeconds === 60)<input type="hidden" name="activity_refresh" value="60">@endif
        @if (isset($filters['session_search']))<input type="hidden" name="session_search" value="{{ $filters['session_search'] }}">@endif
        @if ($selectedWeekday)<input type="hidden" name="weekday" value="{{ $selectedWeekday }}">@endif
        <label class="text-xs text-slate-400">Tahun ajaran
            <select name="academic_year_id" class="mt-2 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2.5 text-sm">
                <option value="">Semua tahun ajaran</option>
                @foreach ($academicYears as $year)<option value="{{ $year->id }}" @selected(($filters['academic_year_id'] ?? '') == $year->id)>{{ $year->name }}</option>@endforeach
            </select>
        </label>
        <label class="text-xs text-slate-400">Tanggal sesi
            <input type="date" name="date" value="{{ $filters['date'] ?? '' }}" class="mt-2 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2.5 text-sm">
        </label>
        <label class="text-xs text-slate-400">Status sesi
            <select name="status" class="mt-2 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2.5 text-sm">
                <option value="">Semua status</option>
                @foreach ($sessionStatuses as $value => $label)<option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>@endforeach
            </select>
        </label>
        <div class="flex items-end gap-3"><button class="rounded-lg bg-cyan-400 px-4 py-2.5 text-sm font-semibold text-slate-950">Terapkan</button><a href="{{ route('operations.index') }}" class="py-2.5 text-sm text-slate-400">Reset</a></div>
        <p class="text-xs text-slate-500 md:col-span-4">Filter sesi juga berlaku pada ringkasan dan Aktivitas Pengerjaan Terbaru.</p>
    </form>

    @if (in_array(auth()->user()->role->value, ['super_admin', 'committee', 'principal'], true))
        <form method="GET" action="{{ route('exam-flyers.core') }}" target="_blank" class="mb-6 grid gap-3 rounded-2xl border border-emerald-400/20 bg-emerald-400/[0.04] p-4 sm:grid-cols-[1fr_auto]">
            <x-assessment-period-select :periods="$flyerPeriods" :required="true" label="Flyer asesmen · pilih periode dan tahun ajaran" />
            <div class="flex flex-wrap items-end gap-2">
                <button class="rounded-xl bg-emerald-400 px-4 py-3 text-sm font-semibold text-slate-950">Cetak Flyer Asesmen</button>
                <a href="#pemantauan-uji-coba" class="rounded-xl border border-violet-400/30 px-4 py-3 text-sm font-semibold text-violet-200">Pilih Flyer Simulasi Ujian</a>
            </div>
        </form>
    @endif

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ([
            ['Sesi aktif', $statistics['activeSessions'], 'text-cyan-300'],
            ['Sedang mengerjakan', $statistics['startedAttempts'], 'text-amber-300'],
            ['Sudah dikumpulkan', $statistics['submittedAttempts'], 'text-emerald-300'],
            ['Insiden tercatat', $statistics['violations'], 'text-rose-300'],
        ] as [$label, $value, $color])
            <div class="rounded-2xl border border-white/10 bg-white/[0.035] p-5">
                <p class="text-sm text-slate-400">{{ $label }}</p>
                <p class="mt-2 text-3xl font-semibold {{ $color }}">{{ $value }}</p>
            </div>
        @endforeach
    </div>

    <section id="sesi-ujian" class="mt-6 scroll-mt-24 rounded-3xl border border-white/10 bg-white/[0.035] p-6">
        <div class="mb-5">
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-cyan-300">Sesi</p>
            <h2 class="mt-2 text-xl font-semibold text-white">Kontrol status sesi ujian</h2>
            <p class="mt-2 text-sm text-slate-500">Penutupan mengumpulkan jawaban dan menandai peserta yang belum mulai sebagai tidak hadir ujian jika waktu mulai sudah tercapai. Sesi tidak dapat dibuka ulang.</p>
        </div>
        <form method="GET" action="{{ route('operations.index') }}#sesi-ujian" class="mb-5 flex flex-wrap items-end gap-2">
            @include('pagination.query-inputs', ['values' => Illuminate\Support\Arr::except($filters, ['session_search', 'activity_date', 'activity_grade_level', 'activity_class_id', 'activity_subject_id', 'activity_q']) + $sessionPageOptions, 'prefix' => null])
            <label class="w-full text-xs text-slate-400 sm:w-56">Cari mata pelajaran
                <input type="search" name="session_search" value="{{ $filters['session_search'] ?? '' }}" maxlength="255"
                    placeholder="Nama atau kode mapel" class="mt-1 w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-slate-200">
            </label>
            <button class="rounded-xl bg-cyan-400 px-3 py-2 text-sm font-semibold text-slate-950">Cari Mapel</button>
            @if (isset($filters['session_search']))
                <a href="{{ route('operations.index', Illuminate\Support\Arr::except($filters, ['session_search']) + $sessionPageOptions) }}#sesi-ujian" class="px-3 py-2 text-sm text-slate-400">Hapus pencarian mapel</a>
            @endif
        </form>
        <nav aria-label="Pilih hari sesi" class="mb-5 flex flex-wrap gap-2">
            @foreach ([0 => 'Semua Hari'] + $weekdays as $day => $label)
                <a href="{{ route('operations.index', $weekdayLinks + ($day ? ['weekday' => $day] : [])) }}#sesi-ujian"
                    @if ($day === $selectedWeekday && empty($filters['date'])) aria-current="page" @endif
                    class="rounded-xl border px-4 py-2 text-sm {{ $day === $selectedWeekday && empty($filters['date']) ? 'border-cyan-400/40 bg-cyan-400/10 text-cyan-300' : 'border-white/10 text-slate-400' }}">{{ $label }}</a>
            @endforeach
        </nav>
        <div class="grid gap-3 xl:grid-cols-2">
            @forelse ($sessions as $session)
                <div class="rounded-2xl border border-white/10 bg-slate-950/40 p-4">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <p class="font-medium text-white">{{ $session->assessmentSubject->subject->name }} · Kelas {{ $session->assessmentSubject->schoolClass->grade_level }}</p>
                            <p class="mt-1 text-xs text-slate-500">{{ $session->assessmentSubject->assessmentPeriod->name }} · {{ $session->kind->value === 'makeup' ? 'Susulan' : 'Reguler' }}</p>
                            <p class="mt-2 text-sm text-slate-300">{{ $session->formattedWindow() }} · {{ $session->duration_minutes }} menit</p>
                            <p class="mt-1 text-xs text-slate-500">{{ $session->campus->name }}{{ $session->room_name ? ' · '.$session->room_name : '' }} · {{ $session->scheduleMembers->sum('assignments_count') }} peserta</p>
                        </div>
                        @if (in_array(auth()->user()->role->value, ['super_admin', 'committee', 'proctor'], true))
                        <form method="POST" action="{{ route('operations.sessions.status', $session) }}" class="flex items-center gap-2" onsubmit="return this.elements.status.value !== 'closed' || confirm('Tutup jadwal semua rombel yang tercantum? Jawaban dikumpulkan dan sesi tidak dapat dibuka ulang.')">
                            @csrf @method('PATCH')
                            <select name="status" @disabled($session->status->value === 'closed') class="rounded-lg border border-white/10 bg-slate-950 px-2 py-2 text-xs">
                                @foreach ($sessionStatuses as $value => $label)<option value="{{ $value }}" @selected($session->status->value === $value)>{{ $label }}</option>@endforeach
                            </select>
                            <button @disabled($session->status->value === 'closed') class="text-xs font-medium text-cyan-300 disabled:opacity-40">Simpan semua rombel</button>
                        </form>
                        @else
                            <span class="rounded-full border border-white/10 px-3 py-1 text-xs text-slate-300">{{ $sessionStatuses[$session->status->value] }}</span>
                        @endif
                    </div>
                    <div class="mt-4 flex flex-wrap gap-2">
                        @if ($session->scheduleMembers->count() > 1)
                            <a href="{{ route('operations.sessions.show', [$session, 'class' => 'all']) }}" class="inline-flex rounded-lg bg-cyan-400 px-3 py-2 text-xs font-semibold text-slate-950">Rekap Semua Kelas</a>
                        @endif
                        @foreach ($session->scheduleMembers as $member)
                            <a href="{{ route('operations.sessions.show', $member) }}" class="inline-flex rounded-lg border border-cyan-400/30 px-3 py-2 text-xs font-semibold text-cyan-300">Peserta {{ $member->assessmentSubject->schoolClass->name }} · {{ $member->assignments_count }}</a>
                            @if (in_array(auth()->user()->role->value, ['super_admin', 'committee', 'principal'], true))
                                <a href="{{ route('exam-flyers.core-session', $member) }}" target="_blank" rel="noopener" class="inline-flex rounded-lg border border-emerald-400/30 px-3 py-2 text-xs font-semibold text-emerald-300">Flyer {{ $member->assessmentSubject->schoolClass->name }}</a>
                            @endif
                        @endforeach
                    </div>
                </div>
            @empty
                <p class="text-sm text-slate-500">Tidak ada sesi ujian sesuai filter.</p>
            @endforelse
        </div>
        <div class="mt-5">{{ $sessions->links() }}</div>
    </section>

    <section id="pemantauan-uji-coba" class="mt-6 scroll-mt-6 rounded-3xl border border-violet-400/20 bg-violet-400/[0.035] p-6">
        <div class="mb-5 flex flex-wrap items-start justify-between gap-3">
            <div>
                <p class="text-xs font-semibold uppercase tracking-[0.18em] text-violet-300">Ujian Uji Coba</p>
                <h2 class="mt-2 text-xl font-semibold text-white">Pemantauan peserta uji coba</h2>
                <p class="mt-2 text-sm text-slate-500">Daftar peserta mencakup siswa yang belum login/belum memulai, sedang mengerjakan, terkunci, dan sudah selesai.</p>
            </div>
            <div class="flex flex-wrap gap-2">
                @if ($canPrintTrialScores && $trialExams->total() > 0)
                    <x-trial-score-link />
                @endif
                @if (in_array(auth()->user()->role->value, ['super_admin', 'committee', 'principal'], true) && $trialExams->total() > 0)
                    <a href="{{ route('tryouts.links') }}" class="inline-flex rounded-xl border border-violet-400/30 px-4 py-2 text-sm font-semibold text-violet-200">Cetak / Salin Tautan per Kelas</a>
                    <a href="{{ route('exam-flyers.trials') }}" target="_blank" rel="noopener" class="inline-flex rounded-xl border border-emerald-400/30 px-4 py-2 text-sm font-semibold text-emerald-300">Cetak Flyer Semua Simulasi</a>
                @endif
            </div>
        </div>
        <div class="grid gap-3 xl:grid-cols-2">
            @forelse($trialExams as $trialExam)
                <article class="rounded-2xl border border-white/10 bg-slate-950/40 p-4">
                    <p class="font-medium text-white">{{ $trialExam->title }}</p>
                    <p class="mt-1 text-xs text-slate-500">{{ $trialExam->questionBank->subject->name }} · Kelas {{ $trialExam->questionBank->grade_level }} · {{ $trialExam->attempts_count }} sudah memulai</p>
                    <a href="{{ route('tryouts.participants', $trialExam) }}" class="mt-4 inline-flex rounded-lg border border-violet-400/30 px-3 py-2 text-xs font-semibold text-violet-300">Lihat seluruh peserta & pelanggaran</a>
                    @if ($canPrintTrialScores)
                        <x-trial-score-link :trial="$trialExam" class="mt-4" />
                        @if ($trialExam->trial_location_id)
                            <a href="{{ route('tryouts.attendance.print', $trialExam) }}" class="mt-4 inline-flex rounded-lg border border-emerald-400/30 px-3 py-2 text-xs font-semibold text-emerald-200">Laporan Absensi Simulasi</a>
                        @endif
                    @endif
                    @if (in_array(auth()->user()->role->value, ['super_admin', 'committee', 'principal'], true))
                        <a href="{{ route('exam-flyers.trial', $trialExam) }}" target="_blank" rel="noopener" class="mt-4 inline-flex rounded-lg border border-emerald-400/30 px-3 py-2 text-xs font-semibold text-emerald-300">Cetak flyer simulasi</a>
                    @endif
                </article>
            @empty
                <p class="text-sm text-slate-500">Belum ada Ujian Uji Coba.</p>
            @endforelse
        </div>
        <div class="mt-5">{{ $trialExams->links() }}</div>
    </section>

    @if (in_array(auth()->user()->role->value, ['super_admin', 'committee', 'principal'], true))
        <section id="tautan-pemantauan" class="mt-6 scroll-mt-24 rounded-3xl border border-white/10 bg-white/[0.035] p-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-lg font-semibold text-white">Tautan pemantauan peserta</h2>
                    <p class="mt-1 text-sm text-slate-400">Bagikan status pengerjaan ujian tanpa nilai. Tautan dapat dibuka tanpa login selama tujuh hari.</p>
                </div>
                <form method="POST" action="{{ route('operations.participant-monitor-links.store') }}" class="flex flex-wrap items-end gap-2">
                    @csrf
                    <label class="text-xs text-slate-400">Tahun ajaran
                        <select name="academic_year_id" class="mt-1 block rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-slate-200">
                            <option value="">Tahun ajaran aktif</option>
                            @foreach ($academicYears as $year)
                                <option value="{{ $year->id }}" @selected((int) ($filters['academic_year_id'] ?? 0) === $year->id)>{{ $year->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button type="submit" name="history" value="1" class="rounded-xl bg-cyan-400 px-3 py-2 text-sm font-semibold text-slate-950">Buat Tautan + Riwayat</button>
                    <button type="submit" class="rounded-xl border border-white/10 px-3 py-2 text-sm font-semibold text-slate-300">Buat Tautan Status</button>
                </form>
            </div>
            @if ($monitorLink = session('participantMonitorLink'))
                <div class="mt-4 space-y-2 rounded-xl border border-cyan-400/30 p-4">
                    <label for="participant-monitor-link" class="block text-sm text-slate-300">{{ ($monitorLink['includes_history'] ?? false) ? 'Tautan dengan insiden dan riwayat' : 'Tautan status peserta' }} · {{ $monitorLink['year'] }} · Berlaku sampai {{ $monitorLink['expires'] }}</label>
                    <div class="flex flex-wrap items-center gap-2">
                        <input id="participant-monitor-link" type="url" readonly value="{{ $monitorLink['url'] }}" onclick="this.select()"
                            class="w-full min-w-0 flex-1 rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-slate-200">
                        <button id="copy-participant-monitor-link" type="button" class="rounded-xl border border-cyan-400/30 px-3 py-2 text-sm font-semibold text-cyan-200">Salin Tautan</button>
                        <a href="{{ $monitorLink['url'] }}" target="_blank" rel="noopener noreferrer"
                            class="rounded-xl border border-cyan-400/30 px-3 py-2 text-sm font-semibold text-cyan-200">Buka Pemantauan</a>
                    </div>
                    <p id="participant-monitor-copy-status" role="status" class="text-xs text-slate-400"></p>
                </div>
                <script>
                    document.getElementById('copy-participant-monitor-link').addEventListener('click', async () => {
                        const input = document.getElementById('participant-monitor-link');
                        const status = document.getElementById('participant-monitor-copy-status');
                        try {
                            await navigator.clipboard.writeText(input.value);
                            status.textContent = 'Tautan disalin.';
                        } catch {
                            input.focus();
                            input.select();
                            status.textContent = 'Tautan dipilih. Gunakan menu Salin.';
                        }
                    });
                </script>
            @endif
        </section>
    @endif

    <section id="aktivitas-pengerjaan" class="mt-6 scroll-mt-24 overflow-hidden rounded-3xl border border-white/10 bg-white/[0.035]">
        <div class="border-b border-white/10 p-6">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h2 class="text-xl font-semibold text-white">Aktivitas pengerjaan terbaru</h2>
                    <p class="mt-1 text-sm text-slate-500">Peserta yang belum mulai tetap tercantum. Pembaruan terakhir <span data-activity-updated>{{ now()->format('H:i:s') }}</span>.</p>
                </div>
                <form method="GET" action="{{ route('operations.index') }}#aktivitas-pengerjaan" class="flex flex-wrap items-end gap-2">
                    @include('pagination.query-inputs', ['values' => request()->except('activity_refresh'), 'prefix' => null])
                    <label class="text-xs text-slate-400">Perbarui otomatis saat tab aktif
                        <select name="activity_refresh" class="mt-1 block rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-slate-200">
                            <option value="30" @selected($refreshSeconds === 30)>30 detik</option>
                            <option value="60" @selected($refreshSeconds === 60)>60 detik</option>
                        </select>
                    </label>
                    <button class="rounded-xl bg-cyan-400 px-3 py-2 text-sm font-semibold text-slate-950">Terapkan</button>
                </form>
            </div>
            <form method="GET" action="{{ route('operations.index') }}#aktivitas-pengerjaan" class="mt-4 flex flex-wrap items-end gap-2">
                @include('pagination.query-inputs', ['values' => Illuminate\Support\Arr::except($filters, ['activity_date', 'activity_subject_id']) + $activityContext, 'prefix' => null])
                <label class="text-xs text-slate-400">Hari dan tanggal ujian
                    <select name="activity_date" class="mt-1 block rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-slate-200">
                        <option value="">Semua jadwal sesuai filter sesi</option>
                        @foreach ($activityDates as $date => $label)
                            <option value="{{ $date }}" @selected(($filters['activity_date'] ?? '') === $date)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="rounded-xl bg-cyan-400 px-3 py-2 text-sm font-semibold text-slate-950">Tampilkan Jadwal</button>
            </form>
            @php($classButton = 'rounded-xl border px-4 py-2 text-sm')
            <nav aria-label="Kelas aktivitas peserta" class="mt-4 space-y-3">
                @php($allClassesSelected = ! $selectedGrade && ! $selectedClassId)
                <a href="{{ route('operations.index', $classLinks) }}#aktivitas-pengerjaan" @if ($allClassesSelected) aria-current="page" @endif
                    class="inline-flex {{ $classButton }} {{ $allClassesSelected ? 'border-cyan-400/40 bg-cyan-400/10 text-cyan-300' : 'border-white/10 text-slate-400' }}">Semua Kelas</a>
                @foreach ($activityClasses->groupBy('grade_level')->sortKeys() as $grade => $classes)
                    @php($wholeGradeSelected = $selectedGrade === $grade && ! $selectedClassId)
                    <div class="flex flex-wrap gap-2">
                        <a href="{{ route('operations.index', $classLinks + ['activity_grade_level' => $grade]) }}#aktivitas-pengerjaan" @if ($wholeGradeSelected) aria-current="page" @endif
                            class="{{ $classButton }} font-semibold {{ $wholeGradeSelected ? 'border-cyan-400/40 bg-cyan-400/10 text-cyan-300' : 'border-white/10 text-slate-300' }}">Semua Kelas {{ $activityGradeLabel($grade) }}</a>
                        @foreach ($classes as $class)
                            <a href="{{ route('operations.index', $classLinks + ['activity_class_id' => $class->id]) }}#aktivitas-pengerjaan" @if ($class->id === $selectedClassId) aria-current="page" @endif
                                class="{{ $classButton }} {{ $class->id === $selectedClassId ? 'border-cyan-400/40 bg-cyan-400/10 text-cyan-300' : 'border-white/10 text-slate-400' }}">{{ $class->name }}</a>
                        @endforeach
                    </div>
                @endforeach
            </nav>
            <form method="GET" action="{{ route('operations.index') }}#aktivitas-pengerjaan" class="mt-4 flex flex-wrap items-end gap-2">
                @include('pagination.query-inputs', ['values' => Illuminate\Support\Arr::except($filters, ['activity_subject_id', 'activity_q']) + $activityContext, 'prefix' => null])
                <label class="text-xs text-slate-400">Mata pelajaran sesuai jadwal
                    <select name="activity_subject_id" class="mt-1 block rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-slate-200">
                        <option value="">Semua Mapel</option>
                        @foreach ($activitySubjects as $subject)
                            <option value="{{ $subject->id }}" @selected($subject->id === $selectedSubjectId)>{{ $subject->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="w-full text-xs text-slate-400 sm:w-56">Cari peserta
                    <input type="search" name="activity_q" value="{{ $filters['activity_q'] ?? '' }}" maxlength="100"
                        placeholder="Nama, NIS, atau NISN" class="mt-1 w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-slate-200">
                </label>
                <button class="rounded-xl bg-cyan-400 px-3 py-2 text-sm font-semibold text-slate-950">Tampilkan</button>
                @if (isset($filters['activity_q']))
                    <a href="{{ route('operations.index', Illuminate\Support\Arr::except($filters, ['activity_q']) + $activityContext) }}#aktivitas-pengerjaan" class="px-3 py-2 text-sm text-slate-400">Hapus pencarian peserta</a>
                @endif
                <button type="submit" formaction="{{ route('operations.activity.recap') }}"
                    class="rounded-xl border border-cyan-400/30 px-3 py-2 text-sm font-semibold text-cyan-200">Unduh Rekap PDF / Gambar</button>
            </form>
            <p class="mt-2 text-xs text-slate-500">Unduhan mencakup semua peserta sesuai filter, termasuk yang ada di halaman tabel berikutnya.</p>
            @if (\Illuminate\Support\Facades\Route::has('operations.activity.reset-locked')
                && in_array(auth()->user()->role->value, ['super_admin', 'committee', 'principal'], true))
                @if (session('activity_reset_status'))
                    <p role="status" class="mt-4 rounded-xl border border-cyan-400/30 p-3 text-sm text-cyan-300">{{ session('activity_reset_status') }}</p>
                @endif
                <details class="mt-4 rounded-xl border border-amber-300/30 p-4" @if ($errors->activityReset->any()) open @endif>
                    <summary class="cursor-pointer text-sm font-semibold text-amber-300">Reset Semua yang Terkunci</summary>
                    <form method="POST" action="{{ route('operations.activity.reset-locked', $filters) }}"
                        class="mt-3 space-y-3" onsubmit="return confirm('Reset pelanggaran semua peserta yang terkunci sesuai filter? Peserta yang memenuhi syarat akan melanjutkan ujian yang sama.')">
                        @csrf
                        <p class="text-sm text-slate-300">{{ $activityClassLabel }} · {{ $activitySubjectLabel }} · {{ $filters['activity_date'] ?? $filters['date'] ?? ($weekdays[$selectedWeekday] ?? 'Semua Hari') }}@isset($filters['session_search']) · Mapel “{{ $filters['session_search'] }}”@endisset @isset($filters['activity_q']) · Peserta “{{ $filters['activity_q'] }}”@endisset. Reset berlaku di seluruh halaman tabel dalam filter ini.</p>
                        <p class="text-xs text-slate-400">Berlaku untuk peserta terkunci yang memenuhi syarat reset. Hitungan kembali ke 0 dan peserta melanjutkan dengan jawaban, batas waktu, dan riwayat yang sudah tercatat. Setiap reset memakai satu jatah per peserta.</p>
                        <label for="reset-locked-reason" class="block text-sm text-slate-300">Alasan reset
                            <textarea id="reset-locked-reason" name="reason" required minlength="5" maxlength="1000" rows="2"
                                class="mt-1 w-full rounded-lg border border-white/10 bg-slate-950 p-2 text-sm text-white">{{ old('reason') }}</textarea>
                        </label>
                        @error('reason', 'activityReset')<p class="text-sm text-rose-200">{{ $message }}</p>@enderror
                        <button type="submit" class="rounded-xl bg-amber-400 px-4 py-2 text-sm font-semibold text-slate-950">Reset pelanggaran dan buka kunci</button>
                    </form>
                </details>
            @endif
        </div>
        <div data-activity-content>@include('operations.activity-table')</div>
    </section>
    <script src="{{ asset('js/participant-polling.js') }}?v=2"></script>
    <script>
        (() => {
            const activity = document.querySelector('[data-activity-content]');
            const updated = document.querySelector('[data-activity-updated]');
            let lastTable = activity.innerHTML.trim();
            window.startParticipantPolling({
                url: @json($refreshUrl),
                interval: @json($refreshSeconds) * 1000,
                update(data) {
                    updated.textContent = data.updated_at;
                    const nextTable = data.html.trim();
                    if (nextTable === lastTable || activity.contains(document.activeElement)) return;
                    const scrollAreas = '[data-activity-scroll], [data-class-recap-scroll]';
                    const positions = Array.from(activity.querySelectorAll(scrollAreas), (area) => area.scrollLeft);
                    activity.innerHTML = data.html;
                    activity.querySelectorAll(scrollAreas).forEach((area, index) => {
                        area.scrollLeft = positions[index] ?? 0;
                    });
                    lastTable = nextTable;
                },
            });
        })();
    </script>
@endsection
