<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $document === 'complement' ? 'Pelengkap Rapor' : 'Rapor '.$period->type->label() }} · {{ $class->name }}</title>
    @include('reports.report-card-style')
</head>
<body>
    <div class="toolbar">
        <a href="{{ route('reports.exam-report.print-settings', [$period, $class, 'document' => $document, 'student_id' => $studentId, ...$options]) }}">← Pengaturan cetak</a>
        @if (($students ?? $reports)->isNotEmpty())
            <button type="button" onclick="window.print()">Cetak / Simpan PDF</button>
        @endif
    </div>
    <main>
        @if ($document === 'complement')
            @forelse ($students as $student)
                @include('reports.report-card-profile', ['pageIndex' => $loop->iteration])
            @empty
                <article class="report-page">Belum ada data siswa di kelas ini.</article>
            @endforelse
        @else
            @forelse ($reports as $report)
                @include('reports.report-card-grade', ['pageIndex' => $loop->iteration])
            @empty
                <article class="report-page">Belum ada peserta aktif yang dapat dicetak.</article>
            @endforelse
        @endif
    </main>
</body>
</html>
