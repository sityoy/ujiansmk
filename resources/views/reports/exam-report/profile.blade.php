@extends('layouts.app')
@section('title', 'Identitas Siswa')
@section('eyebrow', 'Rapor · Data Siswa')
@section('heading', $student->full_name)

@section('content')
    <div class="flex flex-wrap items-center justify-between gap-3">
        <a class="text-sm font-medium text-cyan-300" href="{{ route('reports.exam-report.students', [$period, $class]) }}">← Data siswa {{ $class->name }}</a>
        <div class="flex flex-wrap gap-2">
            <a class="rounded-lg border border-white/10 px-3 py-2 text-sm font-semibold text-cyan-300" href="{{ route('reports.exam-report.archive', [$period, $class, $student]) }}">Arsip rapor terbit</a>
            <a class="rounded-lg border border-cyan-400/30 px-3 py-2 text-sm font-semibold text-cyan-300" href="{{ route('reports.exam-report.print-settings', [$period, $class, 'document' => 'complement', 'student_id' => $student->id]) }}">Cetak pelengkap siswa ini</a>
        </div>
    </div>
    <div class="mt-4 rounded-xl border border-white/10 bg-white/[0.035] px-4 py-3 text-sm text-slate-300">
        <p>{{ $class->name }} · NIS {{ $student->student_number ?: '—' }} · NISN {{ $student->nisn ?: '—' }}</p>
    </div>
    @if ($errors->any())
        <div role="alert" class="mt-4 rounded-xl border border-rose-400/30 p-3 text-sm text-rose-300">{{ $errors->first() }}</div>
    @endif
    <form method="post" action="{{ route('reports.exam-report.profile.update', [$period, $class, $student]) }}" class="mt-4 space-y-4" autocomplete="off">
        @csrf @method('put')
        @foreach (\App\Models\StudentReportProfile::FIELDS as $group => $fields)
            <section class="rounded-2xl border border-white/10 bg-white/[0.035] p-4 sm:p-6">
                <h2 class="font-semibold text-white">{{ $group }}</h2>
                <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($fields as $key => [$label, $type, $limit])
                        @php
                            $name = 'details['.$key.']';
                            $value = old('details.'.$key, $details[$key] ?? '');
                            $style = 'mt-1 block w-full min-w-0 rounded-lg border border-white/10 bg-slate-950 px-3 py-2';
                        @endphp
                        <label class="block min-w-0 text-sm text-slate-300">{{ $label }}
                            @if (!$canEdit)
                                <span class="mt-1 block whitespace-pre-wrap break-words font-medium text-white">{{ $value !== '' && $value !== null ? $value : '—' }}</span>
                            @elseif ($type === 'textarea')
                                <textarea name="{{ $name }}" rows="2" maxlength="{{ $limit }}" class="{{ $style }}">{{ $value }}</textarea>
                            @else
                                <input name="{{ $name }}" type="{{ $type }}" value="{{ $value }}" @if($type === 'number') min="1" max="{{ $limit }}" @elseif($limit) maxlength="{{ $limit }}" @endif class="{{ $style }}">
                            @endif
                        </label>
                    @endforeach
                </div>
            </section>
        @endforeach
        @if ($canEdit)
            <button class="rounded-xl bg-cyan-400 px-4 py-2.5 text-sm font-semibold text-slate-950">Simpan data siswa</button>
        @endif
    </form>
@endsection
