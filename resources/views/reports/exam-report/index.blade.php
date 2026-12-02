@extends('layouts.app')
@section('title', 'Rapor')
@section('heading', 'Rapor')

@section('content')
    <section class="rounded-2xl border border-white/10 bg-white/[0.035] p-4 sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-lg font-semibold text-white">Nilai Rapor {{ \App\Enums\AssessmentType::from($type)->label() }}</h2>
            <a class="text-sm text-cyan-300" href="{{ route('reports.midterm.index') }}">Buka Rapor ATS</a>
        </div>
        <form class="mt-4 flex flex-wrap items-end gap-3">
            <label class="text-sm text-slate-300">Tahun ajaran
                <select name="academic_year_id" class="mt-1 block rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5">
                    <option value="">Semua tahun</option>
                    @foreach ($years as $option)
                        <option value="{{ $option->id }}" @selected($year === $option->id)>{{ $option->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-sm text-slate-300">Jenis ujian
                <select name="type" class="mt-1 block rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5">
                    @foreach ($types as $option)
                        <option value="{{ $option->value }}" @selected($type === $option->value)>{{ $option->label() }}</option>
                    @endforeach
                </select>
            </label>
            <button class="rounded-xl bg-cyan-400 px-4 py-2.5 font-semibold text-slate-950">Tampilkan</button>
        </form>
        @if (!$controls->get($type))
            <p class="mt-3 text-sm text-amber-300">Pengisian nilai {{ \App\Enums\AssessmentType::from($type)->label() }} sedang ditutup.</p>
        @endif
        <div class="mt-5 space-y-4">
            @forelse ($periods as $period)
                <article class="rounded-xl border border-white/10 p-4">
                    <h3 class="font-semibold text-white">{{ $period->name }}</h3>
                    <p class="mt-1 text-sm text-slate-400">{{ $period->academicYear->name }} · {{ $period->semester === \App\Enums\Semester::Odd ? 'Ganjil' : 'Genap' }}</p>
                    <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($period->assessmentSubjects->groupBy('school_class_id')->sortBy(fn ($subjects) => $subjects->first()->schoolClass->name, SORT_NATURAL) as $subjects)
                            @php($class = $subjects->first()->schoolClass)
                            @php($access = app(\App\Services\Reports\MidtermReportAccess::class))
                            <div class="rounded-xl border border-white/10 px-3 py-3">
                                <p class="font-medium text-white">{{ $class->name }}</p>
                                <div class="mt-2 flex flex-wrap gap-x-4 gap-y-2 text-sm">
                                    @if ($access->canPrint(auth()->user(), $class) || $subjects->contains('teacher_user_id', auth()->id()))
                                        <a class="text-cyan-300" href="{{ route('reports.exam-report.show', [$period, $class]) }}">Nilai dan TP</a>
                                    @endif
                                    <a class="text-cyan-300" href="{{ route('reports.exam-report.complements', [$period, $class]) }}">Kelengkapan</a>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </article>
            @empty
                <p class="text-sm text-slate-400">Belum ada periode dengan mata pelajaran yang dapat Anda akses.</p>
            @endforelse
        </div>
        <div class="mt-4">{{ $periods->links() }}</div>
    </section>

    @if (auth()->user()->role === \App\Enums\UserRole::SuperAdmin)
        <details class="mt-5 rounded-2xl border border-white/10 bg-white/[0.035] p-4 sm:p-6">
            <summary class="cursor-pointer font-semibold text-white">Pengaturan akses pengisian nilai</summary>
            <form method="post" action="{{ route('reports.exam-report.controls.update') }}" class="mt-4 space-y-3">
                @csrf @method('put')
                <p class="text-sm text-slate-400">Anda dapat menutup pengisian per jenis ujian. Rapor yang sudah ada tetap bisa dilihat dan dicetak oleh pengguna berwenang.</p>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($types as $option)
                        <label class="block text-sm text-slate-300">{{ $option->label() }}
                            <select name="types[{{ $option->value }}]" class="mt-1 block w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5">
                                <option value="1" @selected($controls->get($option->value))>Aktif</option>
                                <option value="0" @selected(!$controls->get($option->value))>Nonaktif</option>
                            </select>
                        </label>
                    @endforeach
                </div>
                <button class="rounded-xl bg-cyan-400 px-4 py-2.5 font-semibold text-slate-950">Simpan akses</button>
            </form>
        </details>
    @endif
@endsection
