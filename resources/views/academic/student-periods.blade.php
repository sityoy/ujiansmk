@extends('layouts.app')
@section('title', 'Edit periode ujian siswa')
@section('eyebrow', 'Data Akademik')
@section('heading', 'Edit periode ujian siswa')

@section('content')
    <section class="max-w-3xl space-y-4 rounded-2xl border border-white/10 bg-white/[0.035] p-4 sm:p-6">
        <a href="{{ route('academic.index', ['student_class' => $student->school_class_id]) }}#student-list"
            class="inline-flex rounded-lg border border-white/10 px-3 py-2 text-sm font-semibold text-cyan-200">Kembali ke Daftar Siswa</a>
        <div>
            <h2 class="text-lg font-semibold text-white">{{ $student->full_name }}</h2>
            <p class="mt-1 text-sm text-slate-300">{{ $student->student_number }} · {{ $student->schoolClass->name }} · {{ $student->schoolClass->academicYear->name }}</p>
        </div>
        @if ($errors->any())
            <ul class="space-y-1 rounded-xl border border-rose-400/30 p-3 text-sm text-rose-200" role="alert">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif
        <form method="POST" action="{{ route('academic.students.periods.update', $student) }}" class="space-y-4">
            @csrf @method('PATCH')
            <input type="hidden" name="apply_periods" value="1">
            @php($selected = (array) old('assessment_period_ids', old('apply_periods') ? [] : $registeredPeriodIds))
            <fieldset class="space-y-3">
                <legend class="font-semibold text-white">Periode ujian yang diikuti</legend>
                <p class="text-sm leading-relaxed text-slate-300">Centang periode yang masih diikuti. Kosongkan semua pilihan untuk melepas siswa dari seluruh periode. Nilai dan riwayat pengerjaan tersimpan.</p>
                @forelse ($periods as $period)
                    <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-white/10 px-3 py-3">
                        <input type="checkbox" name="assessment_period_ids[]" value="{{ $period->id }}" class="mt-1 size-4 shrink-0 accent-cyan-400"
                            @checked(in_array($period->id, $selected))>
                        <span class="min-w-0">
                            <span class="block break-words text-sm font-semibold text-white">{{ $period->name }}</span>
                            <span class="block text-xs text-slate-300">{{ $period->code }} · {{ $period->starts_on->format('d/m/Y') }}–{{ $period->ends_on->format('d/m/Y') }}</span>
                        </span>
                    </label>
                @empty
                    <p class="text-sm text-slate-300">Belum ada periode ujian pada tahun ajaran kelas ini.</p>
                @endforelse
            </fieldset>
            <button type="submit" class="w-full rounded-xl bg-cyan-400 px-4 py-3 text-sm font-semibold text-slate-950 sm:w-auto">Simpan periode</button>
        </form>
    </section>
@endsection
