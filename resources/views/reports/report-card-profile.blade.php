@php
    $profile = $student->reportProfile?->details ?? [];
    $schoolName = $school?->name ?? 'Sekolah Menengah Kejuruan';
@endphp
<article class="report-page cover" style="page: report-student-{{ $pageIndex }}">
    <p>Sekolah Menengah Kejuruan</p>
    @if ($schoolLogo)
        <img class="school-logo" src="{{ $schoolLogo }}" alt="Logo {{ $schoolName }}">
    @endif
    <h1>Pelengkap Rapor</h1>
    <h2>{{ $schoolName }}</h2>
    <div class="cover-identity">
        <p>Nama siswa</p><p><strong>{{ $student->full_name }}</strong></p>
        <p>NIS / NISN</p><p><strong>{{ $student->student_number ?: '—' }} / {{ $student->nisn ?: '—' }}</strong></p>
    </div>
    <p>{{ $class->name }} · {{ $period->academicYear->name }} {{ $period->semester === \App\Enums\Semester::Odd ? 'Ganjil' : 'Genap' }}</p>
</article>
<article class="report-page" style="page: report-student-{{ $pageIndex }}">
    <h1>Identitas Sekolah</h1>
    <section class="profile-section">
        <h2>Sekolah Menengah Kejuruan</h2>
        <dl>
            <dt>Nama sekolah</dt><dd>{{ $school?->name ?? '—' }}</dd>
            <dt>NPSN</dt><dd>{{ $school?->npsn ?? '—' }}</dd>
            <dt>Alamat</dt><dd>{{ $school?->address ?? '—' }}</dd>
            <dt>Kota / Kabupaten</dt><dd>{{ $school?->city ?? '—' }}</dd>
            <dt>Telepon</dt><dd>{{ $school?->phone ?? '—' }}</dd>
            <dt>Surel</dt><dd>{{ $school?->email ?? '—' }}</dd>
            <dt>Kepala sekolah</dt><dd>{{ $school?->principal_name ?? '—' }}</dd>
        </dl>
    </section>
</article>
<article class="report-page" style="page: report-student-{{ $pageIndex }}">
    <h1>Identitas Siswa</h1>
    <section class="profile-section">
        <h2>Data pokok siswa</h2>
        <dl>
            <dt>Nama lengkap</dt><dd>{{ $student->full_name }}</dd>
            <dt>NIS / NISN</dt><dd>{{ $student->student_number ?: '—' }} / {{ $student->nisn ?: '—' }}</dd>
            <dt>Kelas saat ini</dt><dd>{{ $class->name }}</dd>
        </dl>
    </section>
    @foreach (\App\Models\StudentReportProfile::FIELDS as $group => $fields)
        <section class="profile-section">
            <h2>{{ $group }}</h2>
            <dl>
                @foreach ($fields as $key => [$label, $type])
                    @php($value = $profile[$key] ?? null)
                    <dt>{{ $label }}</dt>
                    <dd @if ($value === null) data-empty @endif>{{ $value && $type === 'date' ? \Illuminate\Support\Carbon::parse($value)->locale('id')->translatedFormat('d F Y') : ($value ?? '—') }}</dd>
                @endforeach
            </dl>
        </section>
    @endforeach
    <div class="profile-footer">
        <div class="photo">Pasfoto<br>3 × 4 cm</div>
        @if ($options['signature'] !== 'none')
            <div class="signatures">
                <p>{{ implode(', ', array_filter([$period->report_place ?: $school?->city, ($period->report_date ?? now())->locale('id')->translatedFormat('d F Y')])) }}</p>
                <p>Kepala Sekolah</p><strong>{{ $options['signature'] === 'names' ? ($school?->principal_name ?? '........................................') : '........................................' }}</strong>
            </div>
        @endif
    </div>
</article>
<article class="report-page transfer" style="page: report-student-{{ $pageIndex }}">
    <h1>Keterangan Pindah Sekolah</h1>
    <h2>Siswa keluar</h2>
    <p>Nama siswa <strong>{{ $student->full_name }}</strong></p>
    <div class="transfer-sheet" role="region" aria-label="Formulir siswa keluar" tabindex="0">
        <table>
            <thead>
                <tr><th style="width:16%">Tanggal</th><th style="width:18%">Kelas yang ditinggalkan</th><th style="width:31%">Alasan pindah</th><th>Pengesahan</th></tr>
            </thead>
            <tbody>
                @for ($entry = 1; $entry <= 3; $entry++)
                    <tr><td></td><td></td><td></td><td>Kepala Sekolah<span class="signature-line"></span>Orang Tua / Wali<span class="signature-line"></span></td></tr>
                @endfor
            </tbody>
        </table>
    </div>
</article>
<article class="report-page transfer" style="page: report-student-{{ $pageIndex }}">
    <h1>Keterangan Pindah Sekolah</h1>
    <h2>Siswa masuk</h2>
    <p>Nama siswa <strong>{{ $student->full_name }}</strong></p>
    <div class="transfer-sheet" role="region" aria-label="Formulir siswa masuk" tabindex="0">
        <table>
            <thead><tr><th class="number" style="width:8%">No.</th><th style="width:58%">Penerimaan di sekolah tujuan</th><th>Pengesahan</th></tr></thead>
            <tbody>
                @for ($entry = 1; $entry <= 3; $entry++)
                    <tr>
                        <td class="number">{{ $entry }}</td>
                        <td class="transfer-lines">
                            <dl>
                                @foreach (['NIS', 'Nama sekolah', 'Tanggal diterima', 'Kelas', 'Tahun ajaran'] as $label)
                                    <dt>{{ $label }}</dt><dd></dd>
                                @endforeach
                            </dl>
                        </td>
                        <td>Kepala Sekolah<span class="signature-line"></span></td>
                    </tr>
                @endfor
            </tbody>
        </table>
    </div>
</article>
