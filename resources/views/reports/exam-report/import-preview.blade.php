@extends('layouts.app')
@section('title', 'Pratinjau Impor Nilai')
@section('eyebrow', 'Rapor')
@section('heading', 'Pratinjau Impor Nilai')

@section('content')
    <a class="text-sm font-medium text-cyan-300" href="{{ route('reports.exam-report.show', [$component->assessment_period_id, $component->school_class_id, 'section' => 'entry', 'component' => $component->id]) }}">← Kembali ke input nilai</a>
    <section class="mt-4 overflow-hidden rounded-2xl border border-white/10 bg-white/[0.035]">
        <header class="p-4 sm:p-6">
            <h2 class="text-lg font-semibold text-white">{{ $component->subject->name }} · {{ $component->schoolClass->name }}</h2>
            <p class="mt-1 text-sm text-slate-400">{{ $component->assessmentPeriod->name }} · {{ count($rows) }} perubahan nilai</p>
        </header>
        <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Pratinjau perubahan nilai">
            <table class="data-grid w-full text-left text-sm">
                <thead class="bg-slate-950/60 text-slate-300">
                    <tr><th class="px-4 py-3" scope="col">NIS</th><th class="min-w-36 px-4 py-3" scope="col">Siswa</th><th class="px-4 py-3" scope="col">Sebelumnya</th><th class="px-4 py-3" scope="col">Nilai baru</th></tr>
                </thead>
                <tbody class="divide-y divide-white/10">
                    @foreach ($rows as $row)
                        <tr><td class="px-4 py-3">{{ $row['nis'] }}</td>
                            <th class="px-4 py-3 font-medium text-white" scope="row">{{ $row['student'] }}</th>
                            <td class="px-4 py-3">{{ $row['previous'] === null ? '—' : number_format($row['previous'], 2, ',', '.') }}</td>
                            <td class="px-4 py-3 font-semibold text-cyan-300">{{ number_format($row['score'], 2, ',', '.') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <form method="post" action="{{ route('reports.exam-report.grade-import.store', $component) }}" class="flex flex-wrap items-end gap-3 p-4 sm:p-6">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <label class="w-full max-w-md text-sm text-slate-300">Alasan perubahan
                <input name="reason" required maxlength="500" class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
            </label>
            <button class="rounded-lg bg-cyan-400 px-4 py-2 text-sm font-semibold text-slate-950">Simpan {{ count($rows) }} nilai</button>
        </form>
    </section>
@endsection
