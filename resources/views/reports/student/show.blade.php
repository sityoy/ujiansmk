<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Rapor {{ $report['type'] }} · {{ $report['name'] }}</title>
    @php($options = \App\Services\Reports\ReportPrintOptions::resolve())
    @include('reports.report-card-style')
</head>
<body>
    <div class="toolbar">
        <a href="{{ route('student.reports.index') }}">← Kembali ke rapor saya</a>
        <button type="button" onclick="window.print()">Cetak / Simpan PDF</button>
    </div>
    <main>
        @include('reports.report-card-grade', ['pageIndex' => 1])
    </main>
</body>
</html>
