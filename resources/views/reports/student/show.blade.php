<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Rapor {{ $report['type'] }} · {{ $report['name'] }}</title>
    @include('reports.report-card-style')
</head>
<body>
    <div class="toolbar">
        <a href="{{ route('student.reports.index') }}">← Kembali ke rapor saya</a>
        <button type="button" onclick="window.print()">Cetak / Simpan PDF</button>
    </div>
    <article>
        <div class="letterhead">
            @if ($letterhead)
                <img src="{{ $letterhead }}" alt="Kop surat {{ $school?->name }}">
            @else
                <strong>{{ $school?->name ?? 'Nama Sekolah' }}</strong><br>{{ $school?->address }}
            @endif
        </div>
        <h1>RAPOR {{ $report['type'] }}</h1>
        <h2>{{ $report['period'] }} · {{ $report['year'] }}</h2>
        <dl>
            <dt>Peserta didik</dt><dd>{{ $report['name'] }}</dd>
            <dt>NIS / NISN</dt><dd>{{ $report['student_number'] ?: '—' }} / {{ $report['nisn'] ?: '—' }}</dd>
            <dt>Kelas</dt><dd>{{ $report['class'] }}</dd>
        </dl>
        <div class="report-table" role="region" aria-label="Nilai rapor dan deskripsi capaian kompetensi">
            <table>
                <thead><tr><th style="width:30%">Mata pelajaran</th><th class="score" style="width:14%">Nilai</th><th>Deskripsi capaian kompetensi</th></tr></thead>
                <tbody>
                    @foreach (collect($report['subjects'])->groupBy('group') as $group => $subjects)
                        <tr class="group"><th scope="colgroup" colspan="3">{{ $group }}</th></tr>
                        @foreach ($subjects as $subject)
                            <tr>
                                <th scope="row">{{ $subject['name'] }}</th>
                                <td class="score">{{ number_format((float) $subject['score'], 2, ',', '.') }}</td>
                                <td>{{ $subject['description'] ?: '—' }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="summary"><strong>Rata-rata {{ number_format((float) $report['average'], 2, ',', '.') }}</strong></p>
        @include('reports.report-card-complements', ['details' => $report])
        <div class="signature">
            <p>{{ $report['place'] }}, {{ $report['date'] }}</p>
            <p>Wali Kelas</p>
            <strong>{{ $report['homeroom'] ?: '........................................' }}</strong>
        </div>
    </article>
</body>
</html>
