<article class="report-page" style="page: report-student-{{ $pageIndex }}">
    <header>
        @if ($letterhead)
            <div class="letterhead"><img src="{{ $letterhead }}" alt="Kop surat {{ $report['school_name'] ?? $school?->name }}"></div>
        @elseif ($schoolLogo || ($report['school_name'] ?? $school?->name))
            <div class="letterhead letterhead-default">
                @if ($schoolLogo)<img src="{{ $schoolLogo }}" alt="">@endif
                <div>
                    <strong>{{ $report['school_name'] ?? $school?->name }}</strong>
                    <p>{{ $report['school_address'] ?? $school?->address }}</p>
                </div>
            </div>
        @endif
        <div class="identity">
            <dl>
                <dt>Nama siswa</dt><dd>{{ $report['name'] }}</dd>
                <dt>NIS / NISN</dt><dd>{{ $report['student_number'] ?: '—' }} / {{ $report['nisn'] ?: '—' }}</dd>
                <dt>Sekolah</dt><dd>{{ $report['school_name'] ?? $school?->name ?? '—' }}</dd>
                <dt>Alamat sekolah</dt><dd>{{ $report['school_address'] ?? $school?->address ?? '—' }}</dd>
            </dl>
            <dl>
                <dt>Kelas</dt><dd>{{ $report['class'] }}</dd>
                <dt>Fase</dt><dd>{{ $report['phase'] ?? '—' }}</dd>
                <dt>Semester</dt><dd>{{ $report['semester'] ?? '—' }}</dd>
                <dt>Tahun ajaran</dt><dd>{{ $report['year'] }}</dd>
            </dl>
        </div>
        <h1>Laporan Hasil Belajar</h1>
        <h2>{{ $report['period'] }}</h2>
    </header>
    <div class="report-table" role="region" aria-label="Nilai akhir dan capaian kompetensi" tabindex="0">
        <table>
            <thead>
                <tr><th class="number" style="width:7%">No.</th><th style="width:27%">Mata pelajaran</th><th class="score" style="width:13%">Nilai akhir</th><th>Capaian kompetensi</th></tr>
            </thead>
            @foreach (collect($report['subjects'])->groupBy('group') as $group => $subjects)
                <tbody>
                    <tr class="group"><th scope="rowgroup" colspan="4">{{ $group }}</th></tr>
                    @foreach ($subjects as $subject)
                        <tr>
                            <td class="number">{{ $loop->iteration }}</td>
                            <th scope="row">{{ $subject['name'] }}</th>
                            <td class="score"><strong>{{ $subject['score'] === null ? '—' : number_format((float) $subject['score'], 2, ',', '.') }}</strong></td>
                            <td class="note">{{ $subject['description'] ?: '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            @endforeach
        </table>
    </div>
    <p class="summary"><strong>Rata-rata nilai akhir {{ $report['average'] === null ? '—' : number_format((float) $report['average'], 2, ',', '.') }}</strong>
        @if (!($report['complete'] ?? true) && $report['average'] !== null) · Sementara · {{ $report['scored_subjects'] ?? '—' }}/{{ $report['subject_count'] ?? count($report['subjects']) }} mapel @endif
    </p>

    @include('reports.report-card-complements', ['details' => $report])
    @if ($options['signature'] !== 'none')
        @php($signWithNames = $options['signature'] === 'names')
        <section class="signatures {{ $options['principal_position'] === 'side' ? 'side' : '' }}" aria-label="Tanda tangan">
            <div><p class="date"></p><p>Orang Tua / Wali</p><strong>........................................</strong></div>
            <div>
                <p class="date">{{ implode(', ', array_filter([$report['place'], $report['date']])) }}</p>
                <p>Wali Kelas</p>
                <strong>{{ $signWithNames && $options['show_homeroom'] ? ($report['homeroom'] ?: '........................................') : '........................................' }}</strong>
            </div>
            <div class="{{ $options['principal_position'] === 'below' ? 'below' : '' }}">
                <p class="date"></p><p>Kepala Sekolah</p><strong>{{ $signWithNames ? ($report['principal'] ?? $school?->principal_name ?? '........................................') : '........................................' }}</strong>
            </div>
        </section>
    @endif
</article>
