@extends('layouts.app')

@section('title', 'Peserta Uji Coba')
@section('eyebrow', 'Pemantauan Ujian Uji Coba')
@section('heading', $trialExam->title)

@section('content')
    @if ($errors->any())<div class="mb-5 rounded-2xl border border-rose-400/20 bg-rose-400/10 p-4 text-sm text-rose-200">{{ $errors->first() }}</div>@endif
    @php
        $selectedClassId = (int) ($filters['class_id'] ?? 0);
        $classFilter = $selectedClassId ? ['class_id' => $selectedClassId] : [];
        $classLinkFilters = request()->only('q', 'status', 'per_page');
        $returnFilters = $filters + ['page' => $participants->currentPage()] + request()->only('per_page');
        $progressUrl = route('tryouts.progress', [$trialExam, ...$classFilter]);
    @endphp

    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <a href="{{ route('operations.index') }}#pemantauan-uji-coba" class="text-sm text-cyan-300">← Pemantauan peserta</a>
        <a href="{{ request()->fullUrl() }}" class="text-xs text-cyan-300">Muat ulang riwayat pelanggaran</a>
        @if ($canPrintScores)
            <div class="flex flex-wrap gap-2">
                <x-trial-score-link :trial="$trialExam" />
                <x-trial-score-link />
                @if ($trialExam->trial_location_id)
                    <a href="{{ route('tryouts.attendance.print', $trialExam) }}" class="inline-flex rounded-xl border border-emerald-400/30 px-4 py-2 text-sm font-semibold text-emerald-200">Laporan Absensi Simulasi</a>
                @endif
                @if (in_array(auth()->user()->role->value, ['super_admin', 'committee', 'principal'], true))
                    <a href="{{ route('tryouts.links', ['grade' => $trialExam->questionBank->grade_level]) }}" class="inline-flex rounded-xl border border-violet-400/30 px-4 py-2 text-sm font-semibold text-violet-200">Cetak / Salin Tautan per Kelas</a>
                @endif
            </div>
        @endif
        @if(in_array(auth()->user()->role->value, ['super_admin','committee'], true))
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('tryouts.cards', $trialExam) }}" target="_blank" class="rounded-xl bg-cyan-400/10 px-4 py-2 text-sm font-semibold text-cyan-200">Cetak kartu peserta</a>
                <a href="{{ route('tryout.entry', $trialExam) }}" target="_blank" class="rounded-xl border border-white/10 px-4 py-2 text-sm text-slate-300">Buka tautan peserta</a>
            </div>
        @endif
    </div>

    <section class="grid gap-5 rounded-3xl border border-cyan-400/20 bg-cyan-400/[0.04] p-6 lg:grid-cols-2 lg:items-end">
        <div>
            <p class="text-xs uppercase tracking-wider text-cyan-300">{{ $trialExam->questionBank->subject->name }} · Kelas {{ $trialExam->questionBank->grade_level }}</p>
            <h2 class="mt-2 text-2xl font-semibold">{{ $trialExam->title }}</h2>
            <p class="mt-2 text-sm text-slate-400">{{ $trialExam->duration_minutes }} menit · Batas {{ \App\Services\Exams\TrialExamSecurityService::LIMIT }} pelanggaran</p>
        </div>
        <form method="GET" action="{{ route('tryouts.participants.switch') }}">
            <label for="monitored-exam" class="text-sm font-medium text-slate-300">Pilih mata pelajaran</label>
            <div class="mt-2 flex flex-wrap gap-2 sm:flex-nowrap">
                <select id="monitored-exam" name="exam" class="w-full min-w-0 flex-1 rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm">
                    @foreach ($trialsByGrade as $grade => $exams)
                        <optgroup label="Kelas {{ $grade }}">
                            @foreach ($exams as $exam)
                                <option value="{{ $exam->slug }}" @selected($exam->is($trialExam))>
                                    {{ $exam->questionBank->subject->name }} · {{ $exam->title }}
                                </option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
                <button type="submit" class="rounded-xl bg-cyan-400 px-4 py-2.5 text-sm font-semibold text-slate-950">Lihat Peserta</button>
            </div>
        </form>
    </section>

    @if ($classes->count() > 1)
        <nav aria-label="Peserta per kelas" class="mt-5 flex flex-wrap gap-2">
            @foreach ([0 => 'Semua Kelas'] + $classes->pluck('name', 'id')->all() as $classId => $label)
                <a href="{{ route('tryouts.participants', [$trialExam, ...($classId ? ['class_id' => $classId] : []), ...$classLinkFilters]) }}"
                   @if ($classId === $selectedClassId) aria-current="page" @endif
                   class="rounded-xl border px-4 py-2 text-sm {{ $classId === $selectedClassId ? 'border-cyan-400/40 bg-cyan-400/10 text-cyan-300' : 'border-white/10 text-slate-400' }}">{{ $label }}</a>
            @endforeach
        </nav>
    @endif

    <div class="mt-5 grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
        @foreach (['total' => ['Total siswa', $statistics['total']], 'not_started' => ['Belum mengerjakan', $statistics['not_started']], 'in_progress' => ['Mengerjakan', $statistics['in_progress']], 'locked' => ['Terkunci', $statistics['locked']], 'submitted' => ['Selesai', $statistics['submitted']]] as $key => [$label, $value])
            <div class="rounded-2xl border border-white/10 bg-white/[0.035] p-4"><p class="text-xs text-slate-400">{{ $label }}</p><p data-trial-stat="{{ $key }}" class="mt-2 text-2xl font-semibold text-cyan-300">{{ $value }}</p></div>
        @endforeach
    </div>

    <section id="peserta-uji-coba" class="mt-6 scroll-mt-24 overflow-hidden rounded-3xl border border-white/10 bg-white/[0.035]">
        <div class="border-b border-white/10 p-5">
            <h2 class="text-lg font-semibold">Peserta · {{ $classes->firstWhere('id', $selectedClassId)?->name ?? 'Semua Kelas' }}</h2>
            <p class="mt-1 text-xs text-slate-500">Data diperbarui setiap 30 detik saat tab aktif · pembaruan terakhir <span data-trial-updated>{{ now()->format('H:i:s') }}</span>.</p>
            <form method="GET" class="mt-4 flex flex-wrap gap-3">
                @if (!empty($filters['class_id']))<input type="hidden" name="class_id" value="{{ $filters['class_id'] }}">@endif
                <input name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Cari nama, NIS, atau NISN" class="min-w-0 flex-1 rounded-xl border border-white/10 bg-slate-950 px-4 py-2.5 text-sm">
                <select name="status" class="rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm">
                    <option value="">Semua status</option>
                    @foreach(['not_started'=>'Belum mengerjakan','in_progress'=>'Mengerjakan','locked'=>'Terkunci','submitted'=>'Selesai'] as $value=>$label)<option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>@endforeach
                </select>
                <button class="rounded-xl bg-cyan-400 px-4 py-2.5 text-sm font-semibold text-slate-950">Tampilkan</button>
                <a href="{{ route('tryouts.participants', [$trialExam, ...$classFilter]) }}" class="px-2 py-2.5 text-sm text-slate-400">Reset</a>
            </form>
        </div>
        <div class="overflow-x-auto">
            <table class="data-grid min-w-full text-left text-sm">
                <thead class="bg-slate-950/60 text-xs uppercase text-slate-500"><tr><th class="px-5 py-4">Peserta</th><th class="px-5 py-4">Mulai</th><th class="px-5 py-4">Selesai</th><th class="px-5 py-4">Status</th><th class="px-5 py-4">Pelanggaran</th><th class="px-5 py-4">Tindakan</th></tr></thead>
                <tbody class="divide-y divide-white/5">
                    @forelse ($participants as $row)
                        @php
                            $student = $row['student'];
                            $attempt = $row['attempt'];
                            $locked = $attempt?->status === 'in_progress' && $attempt?->security_locked_at;
                            $status = ['not_started' => 'Belum mengerjakan', 'in_progress' => 'Mengerjakan', 'locked' => 'Terkunci', 'submitted' => 'Selesai'][$row['status']];
                        @endphp
                        <tr data-trial-student="{{ $student->id }}">
                            <td class="px-5 py-4"><p class="font-medium text-white">{{ $student->full_name }}</p><p class="mt-1 text-xs text-slate-500">{{ $student->schoolClass->name }} · NIS {{ $student->student_number }} · NISN {{ $student->nisn ?: '—' }}</p></td>
                            <td data-trial-started class="whitespace-nowrap px-5 py-4 text-slate-400">{{ $attempt?->started_at?->format('d/m/Y H:i:s') ?? '—' }}</td>
                            <td data-trial-submitted class="whitespace-nowrap px-5 py-4 text-slate-400">{{ $attempt?->submitted_at?->format('d/m/Y H:i:s') ?? '—' }}</td>
                            <td class="px-5 py-4"><span data-trial-status class="rounded-full px-2.5 py-1 text-xs {{ !$attempt ? 'bg-slate-400/10 text-slate-300' : ($locked ? 'bg-rose-400/10 text-rose-200' : ($attempt->status === 'submitted' ? 'bg-emerald-400/10 text-emerald-200' : 'bg-amber-400/10 text-amber-200')) }}">{{ $status }}</span></td>
                            <td class="px-5 py-4 text-slate-300"><p data-trial-violations>{{ $attempt ? $attempt->violation_count.'/'. \App\Services\Exams\TrialExamSecurityService::LIMIT : '—' }} @if($attempt)<span class="text-xs text-slate-500">({{ $attempt->security_incidents_count }} catatan)</span>@endif</p>@if($attempt)<x-exam-incident-history :incidents="$attempt->securityIncidents" />@endif</td>
                            <td class="min-w-64 px-5 py-4">
                                @if ($canGrade)
                                    @php($gradeUrl = $attempt?->status === 'submitted' && in_array($attempt->grading_status?->value, ['pending', 'graded'], true)
                                        ? route('tryouts.attempts.grade.edit', [$trialExam, $attempt, ...$returnFilters]) : null)
                                    <a data-trial-grade @if ($gradeUrl) href="{{ $gradeUrl }}" @else hidden @endif
                                        class="mb-2 inline-flex rounded-lg border border-cyan-400/30 px-3 py-2 text-xs font-semibold text-cyan-300">Koreksi Jawaban</a>
                                @endif
                                @if ($canRestart)
                                    <form method="POST" action="{{ $attempt ? route('tryouts.attempts.restart', [$trialExam, $attempt]) : '' }}"
                                        data-trial-restart @if (! $attempt) hidden @endif class="mb-2"
                                        onsubmit="return confirm('Reset peserta agar bisa mengulang dari awal? Nilai lama akan dikeluarkan dari rekap aktif.')">
                                        @csrf
                                        <button type="submit" class="rounded-lg border border-amber-300/30 px-3 py-2 text-xs font-semibold text-amber-200">Reset &amp; ulangi simulasi</button>
                                    </form>
                                @endif
                                @if($attempt)<p data-reset-used class="mb-2 text-xs text-amber-200">Pemulihan terpakai {{ $attempt->security_reset_count }}/{{ \App\Services\Exams\ExamResetAllowance::LIMIT }} · jatah bersama seluruh petugas</p>@endif
                                @if ($attempt && $attempt->security_reset_count < \App\Services\Exams\ExamResetAllowance::LIMIT && $attempt->status === 'in_progress' && $attempt->violation_count > 0 && in_array(auth()->user()->role->value, ['super_admin','committee','principal'], true))
                                    <details><summary class="cursor-pointer text-xs font-semibold text-rose-300">Reset pelanggaran</summary>
                                        <form method="POST" action="{{ route('tryouts.attempts.reset-violations', [$trialExam, $attempt]) }}" class="mt-3 space-y-2" onsubmit="return confirm('Reset pelanggaran peserta ini? Jawaban dan waktu tidak direset.')">
                                            @csrf
                                            <textarea name="reason" required minlength="5" maxlength="1000" rows="2" placeholder="Alasan reset..." class="w-full rounded-lg border border-white/10 bg-slate-950 p-2 text-xs"></textarea>
                                            <button class="rounded-lg border border-rose-300/30 px-3 py-2 text-xs text-rose-200">Reset ke 0/{{ \App\Services\Exams\TrialExamSecurityService::LIMIT }}</button>
                                        </form>
                                    </details>
                                @else
                                    <span class="text-xs text-slate-500">{{ $attempt?->security_reset_count >= \App\Services\Exams\ExamResetAllowance::LIMIT ? 'Batas reset atau izin lanjut tercapai.' : ($attempt ? 'Pemantauan saja' : 'Belum ada aktivitas') }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-6 py-12 text-center text-slate-500">Tidak ada peserta sesuai filter.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="p-5">{{ $participants->links() }}</div>
    </section>
    @if ($statistics['total'])
        <script src="{{ asset('js/participant-polling.js') }}"></script>
        <script>
            (() => {
                const rows = [...document.querySelectorAll('[data-trial-student]')];
                const url = new URL(@json($progressUrl), window.location.origin);
                if (!rows.length) url.searchParams.set('summary_only', '1');
                const returnFilters = @json($returnFilters);
                const labels = {not_started: 'Belum mengerjakan', in_progress: 'Mengerjakan', locked: 'Terkunci', submitted: 'Selesai'};
                const styles = {
                    not_started: 'bg-slate-400/10 text-slate-300',
                    in_progress: 'bg-amber-400/10 text-amber-200',
                    locked: 'bg-rose-400/10 text-rose-200',
                    submitted: 'bg-emerald-400/10 text-emerald-200',
                };
                window.startParticipantPolling({
                    url, rows, parameter: 'student_ids', rowKey: 'trialStudent',
                    update(data, rows) {
                        Object.entries(data.statistics ?? {}).forEach(([key, value]) => {
                            const element = document.querySelector('[data-trial-stat="' + key + '"]');
                            if (element) element.textContent = value;
                        });
                        rows.forEach((row) => {
                            const participant = data.participants?.[row.dataset.trialStudent];
                            if (!participant) return;
                            const status = row.querySelector('[data-trial-status]');
                            const started = row.querySelector('[data-trial-started]');
                            const submitted = row.querySelector('[data-trial-submitted]');
                            const violations = row.querySelector('[data-trial-violations]');
                            if (status) {
                                status.textContent = labels[participant.status] ?? 'Perlu pemeriksaan';
                                status.className = 'rounded-full px-2.5 py-1 text-xs ' + (styles[participant.status] ?? styles.not_started);
                            }
                            const restart = row.querySelector('[data-trial-restart]');
                            if (restart) {
                                restart.hidden = !participant.restart_url;
                                if (participant.restart_url) restart.action = participant.restart_url;
                            }
                            const grade = row.querySelector('[data-trial-grade]');
                            if (grade) {
                                grade.hidden = !participant.grade_url;
                                if (participant.grade_url) {
                                    const gradeUrl = new URL(participant.grade_url, window.location.origin);
                                    for (const [key, value] of Object.entries(returnFilters)) {
                                        if (value !== null) gradeUrl.searchParams.set(key, value);
                                    }
                                    grade.href = gradeUrl.href;
                                }
                            }
                            const resets = row.querySelector('[data-reset-used]');
                            if (resets) resets.textContent = 'Pemulihan terpakai ' + participant.reset_used + '/' + @json(\App\Services\Exams\ExamResetAllowance::LIMIT) + ' · jatah bersama seluruh petugas';
                            if (started) started.textContent = participant.started_at ?? '—';
                            if (submitted) submitted.textContent = participant.submitted_at ?? '—';
                            if (violations) violations.textContent = participant.violations === null
                                ? '—'
                                : participant.violations + '/' + @json(\App\Services\Exams\TrialExamSecurityService::LIMIT) + ' (' + participant.incidents + ' catatan)';
                        });
                        const updated = document.querySelector('[data-trial-updated]');
                        if (updated) updated.textContent = data.updated_at;
                    },
                });
            })();
        </script>
    @endif
@endsection
