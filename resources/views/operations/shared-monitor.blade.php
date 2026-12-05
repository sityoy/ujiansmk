<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pemantauan Peserta · {{ $school?->name ?? config('app.name') }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #eef3f8; color: #17283d; font: 15px/1.5 system-ui, sans-serif; }
        main { width: min(1120px, calc(100% - 24px)); margin: clamp(14px, 4vw, 48px) auto; }
        header { border-radius: 18px; background: #102743; color: #fff; padding: clamp(20px, 4vw, 34px); }
        .brand { display: flex; align-items: center; gap: 14px; }
        .brand-logo { flex: none; width: 44px; height: 44px; padding: 3px; border-radius: 10px; background: #fff; }
        .brand-name { display: block; color: #c2e7f2; font-size: .9rem; }
        h1 { margin: 2px 0 4px; font-size: clamp(1.45rem, 4vw, 2.15rem); line-height: 1.2; }
        header p { color: #dce9f7; margin: 0; font-size: .9rem; }
        .panel { margin-top: 16px; background: #fff; border: 1px solid #d0dce9; border-radius: 16px; }
        .filters, .summary, .pagination { padding: clamp(14px, 3vw, 22px); }
        .fields { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 12px; }
        label { display: grid; min-width: 0; gap: 5px; font-size: .88rem; font-weight: 650; }
        input, select, .button { min-width: 0; border: 1px solid #aabed1; border-radius: 9px; background: #fff; color: #17283d; font: inherit; padding: 9px 11px; }
        input, select { width: 100%; }
        .actions, .summary, .pagination { display: flex; flex-wrap: wrap; align-items: center; gap: 9px; }
        .actions { margin-top: 14px; }
        .button { display: inline-flex; min-height: 40px; align-items: center; text-decoration: none; cursor: pointer; font-size: .88rem; font-weight: 650; }
        .primary { color: #fff; background: #075985; border-color: #075985; }
        :focus-visible { outline: 3px solid #0284c7; outline-offset: 2px; }
        .summary-controls, .page-size { display: flex; flex-wrap: wrap; align-items: end; gap: 8px; }
        .page-size select { width: auto; }
        .summary { justify-content: space-between; padding-bottom: 14px; }
        .summary h2 { margin: 0; font-size: 1.15rem; }
        .summary p, .pagination { color: #48627a; font-size: .86rem; }
        .summary p { margin: 3px 0 0; }
        .table-scroll { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; text-align: left; }
        th, td { padding: 11px 14px; vertical-align: top; overflow-wrap: anywhere; }
        th { background: #eaf0f7; font-size: .85rem; }
        td { border-top: 1px solid #e2eaf1; }
        tbody tr:nth-child(even) { background: #f8fafc; }
        .name { font-weight: 650; }
        .date { min-width: 128px; font-variant-numeric: tabular-nums; }
        .status { display: inline-block; white-space: nowrap; padding: 4px 8px; border-radius: 7px; font-size: .8rem; font-weight: 650; background: #edf2f7; color: #344a60; }
        .status.working { background: #fff0c2; color: #784700; }
        .status.submitted { background: #ddf4e9; color: #14603f; }
        .history { min-width: 150px; max-width: 290px; font-size: .85rem; }
        .history summary { color: #075985; cursor: pointer; font-weight: 650; }
        .history-caption { margin: 8px 0 4px; font-weight: 650; }
        .history-notice { margin: 0; padding: 10px 22px; border-top: 1px solid #e2eaf1; background: #f8fafc; color: #48627a; font-size: .88rem; }
        .history ul { padding-inline-start: 18px; margin-block: 6px 0; }
        .history li + li { margin-top: 4px; }
        .empty { text-align: center; padding: 24px; }
        .pagination { justify-content: space-between; }
        .pagination > div { display: flex; gap: 8px; flex-wrap: wrap; }
        @media (max-width: 800px) {
            .fields { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 640px) {
            .table-scroll { padding: 10px; }
            table, tbody { display: block; }
            thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
            tbody tr { display: grid; gap: 6px; padding: 12px; border: 1px solid #d0dce9; border-radius: 10px; }
            tbody tr + tr { margin-top: 8px; }
            td { display: block; min-width: 0; max-width: none; padding: 0; border: 0; }
            td[data-label] { display: grid; grid-template-columns: minmax(82px, 31%) minmax(0, 1fr); gap: 8px; align-items: start; }
            td[data-label]::before { content: attr(data-label); color: #48627a; font-size: .8rem; font-weight: 650; }
            td.date, td.history { min-width: 0; max-width: none; }
            td.history { padding-top: 8px; border-top: 1px solid #e2eaf1; }
            .status { justify-self: start; white-space: normal; }
        }
        @media (max-width: 420px) {
            .fields { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
    @php
        $statusLabels = [
            'locked' => ['Terkunci', 'working'],
            'scheduled' => ['Belum mulai', ''],
            'started' => ['Mengerjakan', 'working'],
            'in_progress' => ['Mengerjakan', 'working'],
            'submitted' => ['Dikumpulkan', 'submitted'],
            'completed' => ['Dikumpulkan', 'submitted'],
            'terminated' => ['Ujian berakhir', ''],
            'absent' => ['Tidak hadir', ''],
            'cancelled' => ['Dibatalkan', ''],
        ];
    @endphp
    <main>
        <header>
            <div class="brand">
                <x-school-logo :school="$school" class="brand-logo" width="44" height="44" />
                <div>
                    <span class="brand-name">{{ $school?->name ?? config('app.name') }}</span>
                    <h1>Pemantauan Peserta</h1>
                    <p>Tahun ajaran {{ $year->name }} · Status pengerjaan ujian</p>
                </div>
            </div>
        </header>

        <form action="{{ $path }}" method="GET" class="panel filters" aria-label="Filter peserta">
            @include('pagination.query-inputs', ['values' => $link + ['per_page' => $pageSize], 'prefix' => null])
            <div class="fields">
                <label>Jadwal ujian
                    <select name="date">
                        <option value="">Semua jadwal</option>
                        @foreach ($dates as $day => $label)
                            <option value="{{ $day }}" @selected(($filters['date'] ?? '') === $day)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Kelas
                    <select name="class_scope">
                        <option value="">Semua kelas</option>
                        @foreach ($classes as $grade => $rombel)
                            @php
                                $gradeName = [10 => 'X', 11 => 'XI', 12 => 'XII'][$grade] ?? $grade;
                            @endphp
                            <optgroup label="Kelas {{ $gradeName }}">
                                <option value="grade:{{ $grade }}" @selected($classScope === 'grade:'.$grade)>Semua Kelas {{ $gradeName }}</option>
                                @foreach ($rombel as $class)
                                    <option value="class:{{ $class->class_id }}" @selected($classScope === 'class:'.$class->class_id)>{{ $class->class_name }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </label>
                <label>Ruangan
                    <select name="room">
                        <option value="">Semua ruangan</option>
                        @foreach ($rooms as $room)
                            <option value="{{ $room }}" @selected(($filters['room'] ?? '') === $room)>{{ $room }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Mata pelajaran
                    <select name="subject_id">
                        <option value="">Semua mapel</option>
                        @if ($selectedSubject && ! $subjects->has($filters['subject_id']))
                            <option value="{{ $filters['subject_id'] }}" selected>{{ $selectedSubject }} (di luar jadwal atau kelas terpilih)</option>
                        @endif
                        @foreach ($subjects as $id => $name)
                            <option value="{{ $id }}" @selected((int) ($filters['subject_id'] ?? 0) === (int) $id)>{{ $name }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Nama peserta
                    <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="100" placeholder="Cari nama peserta" autocomplete="off">
                </label>
            </div>
            <div class="actions">
                <button type="submit" class="button primary">Terapkan filter</button>
                <a class="button" href="{{ route('participant-monitor.show', ['academicYear' => $year, ...$link, 'per_page' => $pageSize]) }}">Reset filter</a>
            </div>
        </form>

        <section class="panel" aria-labelledby="participant-list">
            <div class="summary">
                <div>
                    <h2 id="participant-list">Daftar peserta</h2>
                    <p>Menampilkan {{ number_format($participants->firstItem() ?? 0, 0, ',', '.') }}–{{ number_format($participants->lastItem() ?? 0, 0, ',', '.') }} dari {{ number_format($participants->total(), 0, ',', '.') }} data sesi peserta · Dimuat pukul {{ $refreshedAt }} WIB</p>
                </div>
                <div class="summary-controls">
                    <form method="GET" action="{{ $path }}#participant-list" class="page-size">
                        @include('pagination.query-inputs', ['values' => $link + Illuminate\Support\Arr::except($filters, ['page']), 'prefix' => null])
                        <label>Data per halaman
                            <select name="per_page">
                                @foreach ($pageSizes as $size => $label)
                                    <option value="{{ $size }}" @selected($pageSize === (string) $size)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </label>
                        <button type="submit" class="button">Tampilkan</button>
                    </form>
                    <a class="button" href="{{ $participants->url($participants->currentPage()) }}">Muat ulang</a>
                </div>
            </div>
            @unless ($includeHistory)
                <p class="history-notice">Tautan ini memuat status pengerjaan. Untuk melihat insiden dan riwayat penugasan, buka tautan yang dibuat panitia melalui <strong>Buat Tautan + Riwayat</strong>.</p>
            @endunless
            <div class="table-scroll" role="region" aria-label="Tabel status pengerjaan" tabindex="0">
                <table role="table">
                    <thead role="rowgroup">
                        <tr role="row"><th scope="col">Peserta</th><th scope="col">Kelas</th><th scope="col">Ruangan</th><th scope="col">Mata pelajaran</th><th scope="col">Jadwal (WIB)</th><th scope="col">Status</th>@if ($includeHistory)<th scope="col">Insiden &amp; riwayat</th>@endif</tr>
                    </thead>
                    <tbody role="rowgroup">
                        @forelse ($participants as $participant)
                            @php
                                $status = $participant->attempt_status ?? $participant->assignment_status;
                                if ($includeHistory && $status === 'in_progress' && $participant->security_locked_at) {
                                    $status = 'locked';
                                }
                                [$label, $tone] = $statusLabels[$status] ?? ['Belum tercatat', ''];
                                $schedule = \App\Support\ExamSchedule::window(
                                    \Illuminate\Support\Carbon::parse($participant->starts_at),
                                    \Illuminate\Support\Carbon::parse($participant->ends_at),
                                );
                            @endphp
                            <tr role="row">
                                <td role="cell" class="name">{{ $participant->participant_name }}</td>
                                <td role="cell" data-label="Kelas">{{ $participant->class_name }}</td>
                                <td role="cell" data-label="Ruangan">{{ $participant->room_name ?? 'Belum diatur' }}</td>
                                <td role="cell" data-label="Mapel">{{ $participant->subject_name }}</td>
                                <td role="cell" data-label="Jadwal (WIB)" class="date">{{ $schedule }}</td>
                                <td role="cell" data-label="Status"><span class="status {{ $tone }}">{{ $label }}</span></td>
                                @if ($includeHistory)
                                    <td role="cell" class="history">
                                        @php
                                            $incidents = $history[$participant->assignment_id];
                                            $milestones = array_filter([
                                                'Ditugaskan' => $participant->assigned_at,
                                                'Mulai mengerjakan' => $participant->started_at,
                                                'Jawaban dikumpulkan' => $participant->submitted_at,
                                            ]);
                                        @endphp
                                        <div>{{ $participant->violation_count ?? 0 }}{{ $participant->security_enabled ? '/'.$participant->violation_limit : '' }} pelanggaran aktif</div>
                                        <details>
                                            <summary>Lihat riwayat · {{ $incidents->count() }} catatan insiden</summary>
                                            <p class="history-caption">Riwayat penugasan (WIB)</p>
                                            @if ($milestones)
                                                <ul>
                                                    @foreach ($milestones as $label => $time)
                                                        <li>{{ $label }} · {{ \Illuminate\Support\Carbon::parse($time)->timezone(\App\Support\ExamSchedule::TIMEZONE)->format('d/m/Y H:i:s') }}</li>
                                                    @endforeach
                                                </ul>
                                            @else
                                                <p>Belum ada waktu penugasan yang tercatat.</p>
                                            @endif
                                            <p class="history-caption">Insiden dan tindakan pengawas (WIB)</p>
                                            @if ($incidents->isNotEmpty())
                                                <ul>
                                                    @foreach ($incidents as $incident)
                                                        <li><x-exam-incident-entry :incident="$incident" for-print /></li>
                                                    @endforeach
                                                </ul>
                                            @else
                                                <p>Belum ada catatan insiden.</p>
                                            @endif
                                        </details>
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr role="row"><td role="cell" colspan="{{ $includeHistory ? 7 : 6 }}" class="empty">Tidak ada peserta sesuai filter.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($participants->hasPages())
                <nav class="pagination" aria-label="Halaman peserta">
                    <span>Halaman {{ $participants->currentPage() }} dari {{ $participants->lastPage() }}</span>
                    <div>
                        @if ($participants->previousPageUrl())
                            <a class="button" href="{{ $participants->previousPageUrl() }}" rel="prev">Sebelumnya</a>
                        @endif
                        @if ($participants->nextPageUrl())
                            <a class="button" href="{{ $participants->nextPageUrl() }}" rel="next">Berikutnya</a>
                        @endif
                    </div>
                </nav>
            @endif
        </section>
    </main>
</body>
</html>
