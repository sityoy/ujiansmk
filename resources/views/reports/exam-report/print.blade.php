<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Rapor {{ $period->type->label() }} · {{ $schoolClass->name }}</title>
    <style>
        @page { size: A4 portrait; margin: 14mm; }
        * { box-sizing: border-box; }
        body { margin: 0; font: 10pt/1.38 Arial, sans-serif; color: #17233a; background: #eef2f7; }
        .toolbar, article { width: min(100%, 210mm); margin: 14px auto; padding: 14mm; background: white; }
        .toolbar { display: flex; align-items: center; flex-wrap: wrap; justify-content: space-between; gap: 12px; padding: 12px; }
        button { font: inherit; padding: 8px 12px; cursor: pointer; }
        .letterhead { border-bottom: 2px solid #1a416b; padding-bottom: 7px; margin-bottom: 13px; text-align: center; }
        .letterhead img { display: block; width: 100%; max-height: 32mm; object-fit: contain; }
        h1 { font-size: 14pt; text-align: center; margin: 0 0 3px; }
        h2 { font-size: 11pt; text-align: center; margin: 0 0 14px; }
        dl { display: grid; grid-template-columns: max-content 1fr; gap: 2px 10px; margin: 0 0 10px; }
        dt { font-weight: bold; } dd { margin: 0; }
        table { border-collapse: collapse; width: 100%; table-layout: fixed; }
        thead { display: table-header-group; }
        th, td { padding: 5px 7px; border: 1px solid #a6b7c9; overflow-wrap: anywhere; text-align: left; vertical-align: top; }
        thead th { background: #e6eef7; }
        .group th { background: #f4f7fa; }
        .score { text-align: center; }
        .summary { margin: 10px 0 4px; }
        .signature { margin: 14px 0 0 auto; width: 45%; text-align: center; break-inside: avoid; }
        .signature p { margin: 0; }
        .signature strong { display: block; margin-top: 16mm; }
        @media(max-width: 650px) { article { padding: 12px; } .report-table { overflow-x: auto; } table { min-width: 560px; } }
        @media print {
            body { background: white; }
            .toolbar { display: none; }
            article { width: auto; padding: 0; margin: 0; break-before: page; }
            article:first-of-type { break-before: auto; }
            table { min-width: 0; }
            tr { break-inside: avoid; }
            .group { break-after: avoid; }
        }
    </style>
</head>
<body>
    @php($formatScore = fn ($score) => $score === null ? '—' : number_format((float) $score, 2, ',', '.'))
    <div class="toolbar">
        <a href="{{ route('reports.exam-report.show', [$period, $schoolClass]) }}">← Kembali ke nilai rapor</a>
        @if ($rows->isNotEmpty())<button type="button" onclick="window.print()">Cetak / Simpan PDF</button>@endif
    </div>
    @forelse ($rows as $row)
        <article>
            <div class="letterhead">
                @if ($letterhead)
                    <img src="{{ $letterhead }}" alt="Kop surat {{ $school?->name }}">
                @else
                    <strong>{{ $school?->name ?? 'Nama Sekolah' }}</strong><br>{{ $school?->address }}
                @endif
            </div>
            <h1>RAPOR {{ $period->type->label() }}</h1>
            <h2>{{ $period->name }} · {{ $period->academicYear->name }}</h2>
            <dl>
                <dt>Peserta didik</dt><dd>{{ $row['student']->full_name }}</dd>
                <dt>NIS / NISN</dt><dd>{{ $row['student']->student_number ?: '—' }} / {{ $row['student']->nisn ?: '—' }}</dd>
                <dt>Kelas</dt><dd>{{ $schoolClass->name }}</dd>
            </dl>
            <div class="report-table" role="region" aria-label="Nilai dan tujuan pembelajaran">
                <table>
                    <thead><tr><th style="width:24%">Mata pelajaran</th><th class="score" style="width:12%">Nilai ujian</th><th class="score" style="width:13%">Nilai rapor</th><th>Tujuan pembelajaran dan keterangan</th></tr></thead>
                    <tbody>
                    @foreach ($subjects->groupBy(fn ($item) => $item->report_group ?: 'Umum') as $group => $members)
                        <tr class="group"><th scope="colgroup" colspan="4">{{ $group }}</th></tr>
                        @foreach ($members as $subject)
                            @php($grade = $row['grades'][$subject->id])
                            <tr>
                                <th scope="row">{{ $subject->subject->name }}</th>
                                <td class="score">{{ $formatScore($grade['original']) }}</td>
                                <td class="score"><strong>{{ $formatScore($grade['final']) }}</strong></td>
                                <td>@if ($subject->learning_objective){!! nl2br(e($subject->learning_objective)) !!}<br>@endif{{ $grade['description'] }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                    </tbody>
                </table>
            </div>
            <p class="summary">Rata-rata ujian {{ $formatScore($row['exam_average']) }} · <strong>Rata-rata rapor {{ $formatScore($row['average']) }}</strong> @if (!$row['complete'] && $row['average'] !== null)(sementara)@endif</p>
            <div class="signature">
                <p>{{ $period->report_place ?: ($school?->city ?: 'Jakarta') }}, {{ ($period->report_date ?? now())->locale('id')->translatedFormat('d F Y') }}</p>
                <p>Wali Kelas</p>
                <strong>{{ $schoolClass->homeroomTeacher?->name ?: '........................................' }}</strong>
            </div>
        </article>
    @empty
        <article>Belum ada peserta aktif yang dapat dicetak.</article>
    @endforelse
</body>
</html>
