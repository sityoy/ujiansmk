@extends('layouts.app')

@section('title', 'Riwayat Pengerjaan Peserta')
@section('eyebrow', 'Pemantauan Peserta')
@section('heading', 'Riwayat Pengerjaan Peserta')

@section('content')
    @php
        $attempt = $assignment->attempt;
        $resetLimit = app(\App\Services\Exams\ExamResetAllowance::class)->limit();
        $session = $assignment->examSession;
        $subject = $assignment->assessmentSubject;
        $statuses = [
            'scheduled' => 'Belum mulai', 'started' => 'Mengerjakan', 'in_progress' => 'Mengerjakan',
            'completed' => 'Dikumpulkan', 'submitted' => 'Dikumpulkan', 'terminated' => 'Dihentikan',
            'absent' => 'Tidak hadir', 'cancelled' => 'Dibatalkan',
        ];
        $status = $attempt?->security_locked_at ? 'Terkunci' : $statuses[$attempt?->status->value ?? $assignment->status->value];
    @endphp
    <a href="{{ $backUrl }}" class="text-sm font-semibold text-cyan-300">← Kembali ke Aktivitas Pengerjaan Terbaru</a>

    <section class="mt-5 rounded-3xl border border-white/10 bg-white/[0.035] p-6">
        <h2 class="text-xl font-semibold text-white">{{ $assignment->student->full_name }}</h2>
        <p class="mt-2 text-sm text-slate-300">{{ $subject->schoolClass->name }} · {{ $subject->subject->name }}</p>
        <p class="mt-1 text-sm text-slate-400">{{ $session->formattedWindow() }}</p>
        <dl class="mt-5 grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
            <div><dt class="text-slate-400">Status</dt><dd class="font-semibold text-white">{{ $status }}</dd></div>
            <div><dt class="text-slate-400">Mulai</dt><dd>{{ $attempt?->started_at?->format('d/m/Y H:i:s') ?? '—' }}</dd></div>
            <div><dt class="text-slate-400">Dikumpulkan</dt><dd>{{ $attempt?->submitted_at?->format('d/m/Y H:i:s') ?? '—' }}</dd></div>
            <div><dt class="text-slate-400">Simpan terakhir</dt><dd>{{ $attempt?->last_seen_at?->format('d/m/Y H:i:s') ?? '—' }}</dd></div>
            <div><dt class="text-slate-400">Nilai percobaan aktif</dt><dd>{{ $attempt?->score ?? '—' }}</dd></div>
            <div><dt class="text-slate-400">Sisa jatah reset</dt><dd>{{ max(0, $resetLimit - $assignment->security_reset_count) }}/{{ $resetLimit }}</dd></div>
        </dl>
        <a href="{{ route('operations.sessions.show', $session) }}" class="mt-4 inline-flex text-sm font-semibold text-cyan-300">Buka detail sesi</a>
    </section>

    @if ($errors->any())
        <p class="mt-5 rounded-xl border border-rose-400/30 p-4 text-sm text-rose-200" role="alert">{{ $errors->first() }}</p>
    @endif

    @if ($canResetViolations)
        <section id="reset-pelanggaran" class="mt-5 scroll-mt-24 rounded-3xl border border-amber-300/30 p-6">
            <h2 class="text-lg font-semibold text-white">Reset Pelanggaran &amp; Lanjut</h2>
            @include('operations.reset-violations-form', ['resetAttempt' => $attempt])
        </section>
    @endif

    <section id="reset-ulang" class="mt-5 scroll-mt-24 rounded-3xl border border-white/10 bg-white/[0.035] p-6">
        <h2 class="text-lg font-semibold text-white">Riwayat pengawasan dan reset</h2>
        @if ($attempt)
            <x-exam-incident-history :incidents="$attempt->securityIncidents" />
        @endif
        @forelse ($assignment->attemptResets as $reset)
            <div class="mt-4 rounded-xl border border-white/10 p-4 text-sm">
                <p class="font-semibold text-white">Reset &amp; Ulang · {{ $reset->created_at->format('d/m/Y H:i:s') }}</p>
                <p class="mt-1 text-slate-400">Petugas {{ $reset->performedBy?->name ?? 'Akun dihapus' }}</p>
                <p class="mt-2 text-slate-300">{{ $reset->reason }}</p>
                <p class="mt-2 text-xs text-slate-400">Status sebelumnya {{ $statuses[$reset->snapshot['status'] ?? ''] ?? '—' }} · Nilai sebelumnya {{ $reset->snapshot['score'] ?? '—' }}</p>
                <x-exam-incident-history :incidents="$reset->snapshot['security_incidents'] ?? []" />
            </div>
        @empty
            <p class="mt-3 text-sm text-slate-400">Belum ada catatan reset ulang.</p>
        @endforelse
        @if ($canRestart)
            <form method="POST" action="{{ route('operations.assignments.reset-attempt', $assignment) }}"
                class="mt-5 space-y-3 border-t border-white/10 pt-5"
                onsubmit="return confirm('Ulangi ujian peserta ini dari awal? Jawaban dan nilai percobaan ini akan diarsipkan.')">
                @csrf
                <input type="hidden" name="attempt_id" value="{{ $attempt->id }}">
                <label for="restart-reason" class="block text-sm font-semibold text-slate-300">Alasan reset ulang</label>
                <textarea id="restart-reason" name="reason" required minlength="5" maxlength="1000" rows="2"
                    class="w-full rounded-xl border border-white/10 bg-slate-950 p-3 text-sm text-white">{{ old('reason') }}</textarea>
                <p class="text-sm text-slate-400">Peserta mengulang dari awal dalam sesi yang sama. Percobaan lama diarsipkan dan satu jatah pemulihan digunakan.</p>
                <button class="rounded-xl bg-rose-400 px-4 py-2 text-sm font-semibold text-slate-950">Reset &amp; Ulang</button>
            </form>
        @endif
    </section>
@endsection
