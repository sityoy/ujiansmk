@extends('layouts.app')
@section('title', 'Rapor')
@section('heading', 'Rapor')

@section('content')
    @php
        $filters = array_filter(['type' => $type, 'academic_year_id' => $year, 'semester' => $semester]);
        $access = app(\App\Services\Reports\MidtermReportAccess::class);
        $user = auth()->user();
    @endphp
    <nav aria-label="Menu rapor" class="flex flex-wrap gap-2 rounded-2xl border border-white/10 bg-white/[0.035] p-3">
        @foreach ($sections as $key => $label)
            <a href="{{ route('reports.exam-report.index', [...$filters, 'section' => $key]) }}"
               @if($section === $key) aria-current="page" @endif
               class="rounded-lg px-3 py-2 text-sm font-semibold {{ $section === $key ? 'bg-cyan-400 text-slate-950' : 'border border-white/10 text-slate-300 hover:border-cyan-400/40 hover:text-cyan-300' }}">{{ $label }}</a>
        @endforeach
    </nav>

    <section class="mt-4 rounded-2xl border border-white/10 bg-white/[0.035] p-4 sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-lg font-semibold text-white">{{ $section === 'overview' ? 'Nilai Rapor ' : $sections[$section].' · ' }}{{ \App\Enums\AssessmentType::from($type)->label() }}</h2>
            @if ($section === 'overview' && isset($sections['entry']))
                <a class="text-sm font-semibold text-cyan-300" href="{{ route('reports.midterm.index') }}">Buka Rapor ATS</a>
            @endif
        </div>
        <form class="mt-4 grid items-end gap-3 sm:grid-cols-2 xl:grid-cols-[1fr_1fr_1fr_auto]">
            <input type="hidden" name="section" value="{{ $section }}">
            <label class="block min-w-0 text-sm text-slate-300">Tahun ajaran
                <select name="academic_year_id" class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
                    <option value="">Semua tahun</option>
                    @foreach ($years as $option)
                        <option value="{{ $option->id }}" @selected($year === $option->id)>{{ $option->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block min-w-0 text-sm text-slate-300">Semester
                <select name="semester" class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
                    <option value="">Semua semester</option>
                    <option value="odd" @selected($semester === 'odd')>Ganjil</option>
                    <option value="even" @selected($semester === 'even')>Genap</option>
                </select>
            </label>
            <label class="block min-w-0 text-sm text-slate-300">Jenis ujian
                <select name="type" class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
                    @foreach ($types as $option)
                        <option value="{{ $option->value }}" @selected($type === $option->value)>{{ $option->label() }}</option>
                    @endforeach
                </select>
            </label>
            <button class="rounded-lg bg-cyan-400 px-4 py-2 text-sm font-semibold text-slate-950">Tampilkan</button>
        </form>
        @if ($section === 'entry' && !$controls->get($type))
            <p class="mt-3 text-sm text-amber-300">Pengisian nilai {{ \App\Enums\AssessmentType::from($type)->label() }} sedang ditutup.</p>
        @endif

        <div class="mt-5 space-y-4">
            @forelse ($periods as $period)
                @php
                    $classes = $useYearClasses ? $period->academicYear->classes : $period->assessmentSubjects->pluck('schoolClass')->unique('id');
                    $periodSemester = $period->semester === \App\Enums\Semester::Odd ? 'Ganjil' : 'Genap';
                @endphp
                <article class="rounded-xl border border-white/10 p-4">
                    <h3 class="font-semibold text-white">{{ $period->name }}</h3>
                    <p class="mt-1 text-sm text-slate-400">{{ $period->academicYear->name }} · {{ $periodSemester }}</p>
                    <ul class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($classes->sortBy('name', SORT_NATURAL) as $class)
                            @php
                                $context = [$period, $class];
                                $target = match ($section) {
                                    'print', 'complement', 'ledger' => route('reports.exam-report.print-settings', [...$context, 'document' => $section === 'print' ? 'grades' : $section]),
                                    'profiles' => route('reports.exam-report.students', $context),
                                    'activities' => route('reports.exam-report.complements', $context),
                                    default => route('reports.exam-report.show', [...$context, 'section' => $section]),
                                };
                            @endphp
                            <li class="min-w-0 rounded-xl border border-white/10 p-3">
                                <p class="break-words font-medium text-white">{{ $class->name }}</p>
                                @if ($section === 'overview')
                                    <div class="mt-2 flex flex-wrap gap-x-4 gap-y-2 text-sm">
                                        @if ($access->canPrint($user, $class) || $period->assessmentSubjects->where('school_class_id', $class->id)->contains('teacher_user_id', $user->id))
                                            <a class="font-medium text-cyan-300" href="{{ $target }}">Nilai dan TP</a>
                                        @endif
                                        @if ($access->canPrint($user, $class) || $class->has_coached_students)
                                            <a class="font-medium text-cyan-300" href="{{ route('reports.exam-report.complements', $context) }}">{{ $class->has_coached_students && !$access->canPrint($user, $class) ? 'Nilai Ekskul' : 'Kelengkapan rapor' }}</a>
                                        @endif
                                    </div>
                                @else
                                    <a class="mt-2 inline-block text-sm font-medium text-cyan-300" href="{{ $target }}">{{ $sections[$section] }}</a>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </article>
            @empty
                <p class="rounded-xl border border-dashed border-white/10 p-4 text-sm text-slate-400">Belum ada kelas yang dapat Anda buka pada pilihan ini.</p>
            @endforelse
        </div>
        <div class="mt-4">{{ $periods->links() }}</div>
    </section>

    @if ($section === 'overview' && $user->role === \App\Enums\UserRole::SuperAdmin)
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
