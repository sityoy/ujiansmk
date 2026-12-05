@if ($trialExams->isNotEmpty())
    <section class="mt-6" aria-labelledby="trial-exam-schedule-title">
        <div class="mb-4">
            <h2 id="trial-exam-schedule-title" class="text-xl font-semibold text-white">Ujian Uji Coba</h2>
            <p class="mt-1 text-sm text-slate-500">Identitas peserta mengikuti akun siswa. Nilai uji coba tidak ditampilkan.</p>
        </div>
        <div class="grid gap-4 lg:grid-cols-2">
            @foreach ($trialExams as $trialExam)
                @php
                    $trialAttempt = $trialExam->currentAttempts->first();
                @endphp
                <article class="rounded-3xl border border-violet-400/20 bg-violet-400/[0.04] p-6">
                    <p class="text-xs font-semibold uppercase tracking-[0.16em] text-violet-300">{{ $trialExam->questionBank->subject->name }} · Kelas {{ $trialExam->questionBank->grade_level }}</p>
                    <h3 class="mt-2 text-xl font-semibold text-white">{{ $trialExam->title }}</h3>
                    <p class="mt-2 text-sm text-slate-400">{{ $trialExam->duration_minutes }} menit</p>
                    <div class="mt-5">
                        @if ($trialAttempt?->status === 'submitted')
                            <span class="inline-flex rounded-xl bg-emerald-400/10 px-4 py-3 text-sm font-medium text-emerald-200">Uji coba sudah diselesaikan</span>
                        @elseif ($trialAttempt?->status === 'in_progress')
                            <a href="{{ route('tryout.show', [$trialExam, $trialAttempt]) }}" class="inline-flex rounded-xl bg-violet-400 px-4 py-3 text-sm font-semibold text-slate-950">{{ $trialAttempt->security_locked_at ? 'Ujian terkunci — buka status' : 'Lanjutkan uji coba' }}</a>
                        @else
                            <a href="{{ route('tryout.entry', $trialExam) }}" class="inline-flex rounded-xl bg-violet-400 px-4 py-3 text-sm font-semibold text-slate-950">Buka ujian uji coba</a>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
    </section>
@endif
