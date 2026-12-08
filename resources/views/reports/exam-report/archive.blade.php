@extends('layouts.app')
@section('title', 'Arsip Rapor Siswa')
@section('eyebrow', 'Rapor')
@section('heading', 'Arsip Rapor Siswa')

@section('content')
    <style>
        @media print {
            @page { size: A4; margin: 16mm; }
            .app-sidebar, .app-sidebar-overlay, .app-main > header, .archive-actions { display: none !important; }
            .app-shell { display: block !important; min-height: 0 !important; }
            .app-main { margin: 0 !important; width: 100% !important; }
            .app-main > div { padding: 0 !important; }
            .report-archive, .report-archive * { color: #171717 !important; background: white !important; }
            .report-archive section, .report-archive [role=region] { overflow: visible !important; }
            .report-archive table { width: 100%; }
            .report-archive thead { display: table-header-group; }
            .report-archive tr { break-inside: avoid; }
            .report-archive h2, .report-archive h3 { break-after: avoid; }
        }
    </style>
    <div class="archive-actions mb-4 flex flex-wrap items-center justify-between gap-3">
        <a class="text-sm font-semibold text-cyan-300" href="{{ route('reports.exam-report.profile', [$period, $class, $student]) }}">← Identitas siswa</a>
        @if ($reports->isNotEmpty())
            <button type="button" onclick="window.print()" class="rounded-lg bg-cyan-400 px-4 py-2 text-sm font-semibold text-slate-950">Cetak riwayat nilai rapor</button>
        @endif
    </div>
    <div class="report-archive space-y-3">
        <header class="rounded-xl border border-white/10 bg-white/[0.035] p-4">
            <h2 class="text-lg font-semibold text-white">Riwayat nilai rapor · {{ $student->full_name }}</h2>
            <p class="mt-1 text-sm text-slate-400">{{ $school?->name ?? 'Sekolah' }} · NIS {{ $student->student_number }} · Kelas saat ini {{ $class->name }}</p>
            <p class="mt-2 text-sm text-slate-400">Nilai diambil dari rapor yang telah diterbitkan.</p>
        </header>
        @forelse ($reports as $record)
            @php($snapshot = $record->snapshot)
            <section class="overflow-hidden rounded-xl border border-white/10 bg-white/[0.035]">
                <div class="p-4">
                    <h3 class="font-semibold text-white">{{ $snapshot['period'] }} · {{ $snapshot['class'] }}</h3>
                    <p class="mt-1 text-sm text-slate-400">{{ $snapshot['year'] }} · {{ $record->assessmentPeriod->semester === \App\Enums\Semester::Odd ? 'Ganjil' : 'Genap' }} · Terbit {{ $record->published_at->format('d/m/Y') }}</p>
                </div>
                <div class="overflow-x-auto" role="region" tabindex="0" aria-label="Daftar nilai rapor per periode">
                    <table class="data-grid w-full text-left text-sm">
                        <thead class="bg-slate-950/60 text-slate-300">
                            <tr><th class="px-4 py-2" scope="col">Mata pelajaran</th><th class="px-4 py-2" scope="col">Kelompok</th><th class="px-4 py-2" scope="col">Nilai akhir</th></tr>
                        </thead>
                        <tbody class="divide-y divide-white/10">
                            @foreach ($snapshot['subjects'] as $subject)
                                <tr>
                                    <th class="px-4 py-2 font-semibold text-white" scope="row">{{ $subject['name'] }}</th>
                                    <td class="px-4 py-2">{{ $subject['group'] }}</td>
                                    <td class="px-4 py-2">{{ $subject['score'] === null ? '—' : number_format($subject['score'], 2, ',', '.') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @empty
            <p class="rounded-xl border border-dashed border-white/10 p-4 text-sm text-slate-400">Belum ada rapor terbit yang dapat dilihat untuk siswa ini.</p>
        @endforelse
    </div>
@endsection
