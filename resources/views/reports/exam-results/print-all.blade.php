<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Hasil {{ $period->name }} · Semua kelas</title>
    <style>
        @page { size: A4 landscape; margin: 10mm; }
        * { box-sizing: border-box; }
        body { max-width: 1200px; margin: auto; padding: 0 12px; color: #0f172a; font: 12px/1.45 Arial, sans-serif; }
        .toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem; padding: .75rem; background: #0f172a; color: white; }
        .toolbar button { padding: .5rem .8rem; border: 0; border-radius: .35rem; background: #34d399; font: inherit; font-weight: bold; cursor: pointer; }
        .class-sheet { margin-top: 1rem; }
        .letterhead { display: block; width: 100%; max-height: 30mm; object-fit: contain; margin-bottom: .5rem; }
        h1 { margin: 0 0 .35rem; font-size: 17px; }
        p { margin: .35rem 0; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; font-size: 11px; }
        th, td { padding: 3px 4px; border: 1px solid #94a3b8; text-align: center; vertical-align: top; overflow-wrap: anywhere; }
        th { background: #e2e8f0; }
        thead { display: table-header-group; }
        tr { break-inside: avoid; }
        .num { width: 4%; }
        .id { width: 12%; }
        .name { width: 20%; text-align: left; }
        .average, .rank { width: 7%; }
        @media screen { table { min-width: 700px; } }
        @media print {
            body { padding: 0; }
            .toolbar { display: none; }
            .class-sheet { margin-top: 0; }
            .class-sheet + .class-sheet, .subject-sheet + .subject-sheet { break-before: page; }
            .table-wrap { overflow: visible; }
            th { print-color-adjust: exact; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <strong>{{ $period->name }} · {{ $reports->count() }} kelas</strong>
        <button type="button" onclick="window.print()">Cetak semua kelas / Simpan PDF</button>
    </div>
    @foreach ($reports as $report)
        <section class="class-sheet" aria-label="Kelas {{ $report['schoolClass']->name }}">
            @foreach ($report['subjects']->chunk(7) as $subjects)
                <div class="subject-sheet">
                    @if ($letterheadData && ! $school?->logo_path)
                        <img src="{{ $letterheadData }}" alt="Kop sekolah" class="letterhead">
                    @else
                        <x-school-logo :school="$school" width="44" height="44" />
                    @endif
                    <h1>Hasil {{ $period->name }} · {{ $report['schoolClass']->name }}</h1>
                    <p>{{ $school?->name ?? config('app.name') }} · {{ $period->academicYear->name }} · {{ $period->type->label() }}</p>
                    @if ($loop->count > 1)<p>Kelompok mata pelajaran {{ $loop->iteration }} dari {{ $loop->count }}</p>@endif
                    <div class="table-wrap">
                        <table>
                            <thead><tr>
                                <th scope="col" class="num">No.</th><th scope="col" class="id">NIS/NISN</th><th scope="col" class="name">Nama peserta</th>
                                @foreach ($subjects as $subject)<th scope="col">{{ $subject->subject->name }}</th>@endforeach
                                <th scope="col" class="average">Rata-rata</th><th scope="col" class="rank">Peringkat</th>
                            </tr></thead>
                            <tbody>
                                @forelse ($report['rows'] as $index => $row)
                                    <tr>
                                        <td>{{ $index + 1 }}</td>
                                        <td>{{ $row['student']->student_number }}<br>{{ $row['student']->nisn ?? '—' }}</td>
                                        <td class="name">{{ $row['student']->full_name }}</td>
                                        @foreach ($subjects as $subject)
                                            @php($score = $row['scores'][$subject->id])
                                            <td>{{ $score === null ? '—' : number_format($score, 2, ',', '.') }}</td>
                                        @endforeach
                                        <td>{{ $row['average'] === null ? '—' : number_format($row['average'], 2, ',', '.') }}</td>
                                        <td>{{ $row['rank'] ?? '—' }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="{{ $subjects->count() + 5 }}">Belum ada peserta terdaftar pada periode ini.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            @endforeach
        </section>
    @endforeach
</body>
</html>
