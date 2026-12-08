<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Hasil {{ $period->name }} · Semua kelas</title>
    @include('reports.exam-results.print-styles')
</head>
<body class="document-export all-results">
    <div class="toolbar">
        <strong>{{ $period->name }} · {{ $reports->count() }} kelas</strong>
        <button type="button" onclick="window.print()">Cetak semua kelas / Simpan PDF</button>
    </div>
    <main>
        @foreach ($reports as $report)
            @include('reports.exam-results.print-document', $report)
        @endforeach
    </main>
</body>
</html>
