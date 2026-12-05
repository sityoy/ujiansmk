@extends('layouts.app')

@section('title', 'Dashboard')
@section('eyebrow', 'Pusat Kendali')
@section('heading', 'Dashboard Sistem Ujian')

@section('content')
    <section class="rounded-3xl border border-white/10 bg-gradient-to-br from-cyan-400/15 via-slate-900 to-blue-500/10 p-6 md:p-8">
        <div class="max-w-3xl">
            <span class="inline-flex rounded-full border border-cyan-300/20 bg-cyan-300/10 px-3 py-1 text-xs font-medium text-cyan-200">
                {{ $user->role->label() }}
            </span>
            <h2 class="mt-5 text-2xl font-semibold text-white md:text-3xl">Selamat datang, {{ $user->name }}.</h2>
            <p class="mt-3 max-w-2xl text-sm leading-6 text-slate-300">
                Sistem ujian {{ $schoolProfile?->name ? 'untuk '.$schoolProfile->name : 'sekolah' }} siap digunakan untuk mengelola jadwal, sesi susulan, absensi, dan laporan hasil ATS.
            </p>
        </div>
    </section>

    @if ($questionDeadlines->isNotEmpty())
        <section class="mt-7 rounded-2xl border border-violet-400/25 bg-violet-400/[0.045] p-5" aria-labelledby="teacher-question-deadlines">
            <h2 id="teacher-question-deadlines" class="font-semibold text-white">Pemberitahuan batas pembuatan soal</h2>
            <ul class="mt-3 divide-y divide-white/10">
                @foreach ($questionDeadlines as ['bank' => $bank, 'deadline' => $deadline, 'closed' => $closed])
                    @php
                        $localDeadline = $deadline->copy()->timezone(\App\Models\AssessmentPeriod::CORE_QUESTION_TIMEZONE);
                    @endphp
                    <li class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
                        <div>
                            <p class="font-semibold text-white">{{ $bank->subject->name }} · Kelas {{ $bank->schoolClass->grade_level }}</p>
                            <p class="text-xs text-slate-400">{{ $bank->assessmentPeriod->name }}</p>
                            <p class="mt-1 {{ $closed ? 'text-amber-300' : 'text-cyan-200' }}">
                                {{ $closed ? 'Bank soal terkunci' : 'Batas pembuatan soal' }} ·
                                <time datetime="{{ $localDeadline->toIso8601String() }}">{{ $localDeadline->format('d/m/Y H:i') }} WIB</time>
                            </p>
                        </div>
                        <a href="{{ route('scheduling.questions.index', $bank) }}" class="font-semibold text-violet-300">Buka bank soal →</a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="mt-7 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @php
            $cards = [
                ['label' => 'Siswa aktif', 'value' => $statistics['students'], 'accent' => 'text-cyan-300', 'note' => 'Peserta terdaftar'],
                ['label' => 'Periode asesmen', 'value' => $statistics['assessmentPeriods'], 'accent' => 'text-violet-300', 'note' => 'ATS, ASAS/AAT, UUB'],
                ['label' => 'Sesi ujian', 'value' => $statistics['examSessions'], 'accent' => 'text-amber-300', 'note' => 'Reguler dan susulan'],
                ['label' => 'Hadir hari ini', 'value' => $statistics['checkinsToday'], 'accent' => 'text-emerald-300', 'note' => 'Terverifikasi sistem'],
            ];
        @endphp

        @foreach ($cards as $card)
            <article class="rounded-2xl border border-white/10 bg-white/[0.035] p-5">
                <p class="text-sm text-slate-400">{{ $card['label'] }}</p>
                <p class="mt-3 text-3xl font-semibold {{ $card['accent'] }}">{{ number_format($card['value'], 0, ',', '.') }}</p>
                <p class="mt-2 text-xs text-slate-500">{{ $card['note'] }}</p>
            </article>
        @endforeach
    </section>

    <section class="mt-7 grid gap-6 xl:grid-cols-[1.35fr_.65fr]">
        <article class="rounded-3xl border border-white/10 bg-white/[0.035] p-6">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-[0.18em] text-cyan-300">Alur Operasional</p>
                    <h3 class="mt-2 text-lg font-semibold text-white">Kesiapan sistem ujian</h3>
                </div>
                <span class="rounded-full border border-emerald-400/20 bg-emerald-400/10 px-3 py-1 text-xs font-medium text-emerald-200">Siap digunakan</span>
            </div>

            <div class="mt-6 grid gap-3 md:grid-cols-2">
                @foreach ([
                    ['01', 'Data akademik', 'Tahun ajaran, kelas, siswa, dan mata pelajaran.'],
                    ['02', 'Periode asesmen', 'ATS, ASAS/AAT, UUB ganjil maupun genap.'],
                    ['03', 'Sesi & susulan', 'Penempatan peserta tanpa membuat data ganda.'],
                    ['04', 'Rapor ATS', 'Nilai per mapel, rata-rata, dan peringkat kelas.'],
                ] as [$number, $title, $description])
                    <div class="rounded-2xl border border-white/10 bg-slate-950/40 p-4">
                        <div class="flex items-start gap-3">
                            <span class="grid size-9 shrink-0 place-items-center rounded-xl bg-cyan-400/10 text-xs font-semibold text-cyan-300">{{ $number }}</span>
                            <div>
                                <h4 class="text-sm font-semibold text-slate-100">{{ $title }}</h4>
                                <p class="mt-1 text-xs leading-5 text-slate-500">{{ $description }}</p>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        </article>

        <aside class="rounded-3xl border border-white/10 bg-white/[0.035] p-6">
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-cyan-300">Status Akses</p>
            <h3 class="mt-2 text-lg font-semibold text-white">Akun terverifikasi</h3>

            <dl class="mt-6 space-y-4 text-sm">
                <div class="border-b border-white/10 pb-4">
                    <dt class="text-xs text-slate-500">Nama pengguna</dt>
                    <dd class="mt-1 font-medium text-slate-200">{{ $user->name }}</dd>
                </div>
                <div class="border-b border-white/10 pb-4">
                    <dt class="text-xs text-slate-500">Email</dt>
                    <dd class="mt-1 break-all font-medium text-slate-200">{{ $user->email }}</dd>
                </div>
                <div>
                    <dt class="text-xs text-slate-500">Hak akses</dt>
                    <dd class="mt-1 font-medium text-emerald-300">{{ $user->role->label() }}</dd>
                </div>
            </dl>
        </aside>
    </section>
@endsection
