<table aria-label="Rekap nilai per peserta dan mata pelajaran">
    <colgroup>
        <col class="row-number">
        <col class="print-identity">
        <col class="print-subject">
        @foreach ($printColumns as $label)<col>@endforeach
        <col>
        <col class="print-average">
        <col class="print-rank">
    </colgroup>
    <thead>
        <tr>
            <th scope="col">No.</th>
            <th scope="col" class="name">Nama Peserta Didik<br><small>NIS / NISN</small></th>
            <th scope="col" class="name">Mata Pelajaran</th>
            @foreach ($printColumns as $label)<th scope="col">{{ $label }}</th>@endforeach
            <th scope="col" class="final-score">Nilai Akhir</th>
            <th scope="col">Rata-rata<br>peserta</th>
            <th scope="col">Peringkat</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($rows as $index => $row)
            @foreach ($subjectGroups as ['subject' => $subject, 'columns' => $columns])
                @php($result = $row['results'][$subject->id] ?? null)
                <tr @class(['student-start' => $loop->first, 'student-alt' => $index % 2 === 1])>
                    <td>{{ $index + 1 }}</td>
                    <td class="name"><strong>{{ $row['student']->full_name }}</strong><small>{{ $row['student']->student_number }} / {{ $row['student']->nisn ?? '—' }}</small></td>
                    <td class="name">{{ $subject->subject->name }}</td>
                    @foreach ($printColumns as $key => $label)
                        @include('reports.exam-results.score-cell', ['key' => $key, 'result' => isset($columns[$key]) ? $result : null])
                    @endforeach
                    @include('reports.exam-results.score-cell', ['key' => 'final', 'result' => $result])
                    <td>
                        {{ $row['average'] === null ? '—' : number_format($row['average'], 2, ',', '.') }}
                        @if ($row['average'] !== null && ! $row['complete'])<small>Sementara · {{ $row['scored_subjects'] }}/{{ $row['subject_count'] }} mapel</small>@endif
                    </td>
                    <td>{{ $row['rank'] ?? '—' }}</td>
                </tr>
            @endforeach
        @empty
            <tr><td colspan="{{ 6 + count($printColumns) }}">Belum ada peserta pada kelas ini.</td></tr>
        @endforelse
    </tbody>
</table>
