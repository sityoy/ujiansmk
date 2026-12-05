<div class="table-wrap" role="region" aria-label="Ringkasan per jenis ujian" tabindex="0">
    <table class="compact">
        <thead>
            <tr><th colspan="10" class="period">Ringkasan per jenis ujian</th></tr>
            <tr>
                <th scope="col" style="width:22%">Jenis</th>
                <th scope="col" class="num" style="width:9%">Jadwal</th>
                <th scope="col" class="num" style="width:9%">Sesi rombel</th>
                <th scope="col" class="num">Peserta</th>
                @foreach ($participantLabels as $label)
                    <th scope="col" class="num">{{ $label }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach (\App\Support\ExamSessionFilters::SECTIONS as $kind => $label)
                @if (empty($filters['schedule_section']) || $filters['schedule_section'] === $kind)
                    @php($summary = $sectionSummary->get($kind))
                    <tr>
                        <th scope="row">{{ $label }}</th>
                        <td class="num">{{ $summary['schedules'] ?? 0 }}</td>
                        <td class="num">{{ $summary['classes'] ?? 0 }}</td>
                        <td class="num">{{ $summary['stats']['total'] ?? 0 }}</td>
                        @foreach ($participantLabels as $key => $statusLabel)
                            <td class="num">{{ $summary['stats'][$key] ?? 0 }}</td>
                        @endforeach
                    </tr>
                @endif
            @endforeach
            <tr class="total">
                <th scope="row">Total</th>
                <td class="num">{{ $sessionCount }}</td>
                <td class="num">{{ $sectionSummary->sum('classes') }}</td>
                <td class="num">{{ $participantTotals['total'] }}</td>
                @foreach ($participantLabels as $key => $label)
                    <td class="num">{{ $participantTotals[$key] }}</td>
                @endforeach
            </tr>
        </tbody>
    </table>
</div>
<p class="note" data-print-block>Peserta dihitung per penugasan ujian. Satu siswa dapat tercatat di beberapa mapel atau sesi.</p>
@foreach ($groups as $group)
    <div class="table-wrap" role="region" aria-label="{{ $group['period'] }}" tabindex="0">
        <table class="compact" aria-label="{{ $group['period'] }}">
            <colgroup>
                <col style="width:19%"><col style="width:15%"><col style="width:9%"><col style="width:11%">
                <col style="width:14%"><col style="width:6%"><col style="width:18%"><col style="width:8%">
            </colgroup>
            <thead>
                <tr><th colspan="8" class="period">{{ $group['period'] }}</th></tr>
                <tr>
                    <th scope="col">Jadwal (WIB)</th><th scope="col">Mata pelajaran</th><th scope="col">Rombel</th>
                    <th scope="col">Jenis sesi</th><th scope="col">Lokasi dan ruang</th><th scope="col" class="num">Peserta</th>
                    <th scope="col">Progres peserta</th><th scope="col">Status sesi</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($group['rows'] as $row)
                    @foreach ($row['classSessions'] as $session)
                        <tr data-recap-session="{{ $session['id'] }}">
                            <td>
                                <strong class="session-date">{{ $row['date'] }}</strong>
                                <span class="session-time">{{ $row['time'] }}</span>
                                <span class="session-duration">{{ $row['duration'] }} menit</span>
                                @if ($session['source'])
                                    <span class="subtle">Jadwal asal {{ $session['source'] }}</span>
                                @endif
                            </td>
                            <td><strong>{{ $row['subject'] }}</strong><span class="subtle">{{ $row['subjectCode'] }}</span></td>
                            <th scope="row">{{ $session['name'] }}</th>
                            <td>{{ $row['kind'] }}</td>
                            <td>{{ $session['campus'] ?? '—' }}<span class="subtle">{{ $session['room'] ?: 'Ruang belum diisi' }}</span></td>
                            <td class="num">{{ $session['counts']['total'] }}</td>
                            <td>
                                @if ($session['counts']['total'])
                                    @foreach ($participantLabels as $key => $label)
                                        @if ($session['counts'][$key])
                                            <span class="subtle">{{ $label }} <strong>{{ $session['counts'][$key] }}</strong></span>
                                        @endif
                                    @endforeach
                                @else
                                    <span class="subtle">Belum ada peserta</span>
                                @endif
                                <a class="screen-only" href="{{ route('operations.sessions.recap', $session['id']) }}">Daftar peserta</a>
                            </td>
                            <td @class(['is-draft' => $row['draft']])>{{ $row['status'] }}</td>
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </table>
    </div>
@endforeach
