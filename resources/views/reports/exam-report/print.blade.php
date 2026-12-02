<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Rapor {{ $period->type->label() }} · {{ $schoolClass->name }}</title>
    @include('reports.report-card-style')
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
            <div class="report-table" role="region" aria-label="Nilai dan deskripsi capaian kompetensi">
                <table>
                    <thead><tr><th style="width:24%">Mata pelajaran</th><th class="score" style="width:12%">Nilai ujian</th><th class="score" style="width:13%">Nilai rapor</th><th>Deskripsi capaian kompetensi</th></tr></thead>
                    <tbody>
                    @foreach ($subjects->groupBy(fn ($item) => $item->report_group ?: 'Umum') as $group => $members)
                        <tr class="group"><th scope="colgroup" colspan="4">{{ $group }}</th></tr>
                        @foreach ($members as $subject)
                            @php($grade = $row['grades'][$subject->id])
                            <tr>
                                <th scope="row">{{ $subject->subject->name }}</th>
                                <td class="score">{{ $formatScore($grade['original']) }}</td>
                                <td class="score"><strong>{{ $formatScore($grade['final']) }}</strong></td>
                                <td>{{ $grade['competency_description'] ?: '—' }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                    </tbody>
                </table>
            </div>
            <p class="summary">Rata-rata ujian {{ $formatScore($row['exam_average']) }} · <strong>Rata-rata rapor {{ $formatScore($row['average']) }}</strong> @if (!$row['complete'] && $row['average'] !== null)(sementara)@endif</p>
            @include('reports.report-card-complements', ['details' => $complements->get($row['student']->id)])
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
