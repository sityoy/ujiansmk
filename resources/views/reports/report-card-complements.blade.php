<section class="report-complements" aria-label="Kelengkapan hasil belajar">
    <section class="complement-box">
        <h3>Kokurikuler</h3>
        <p class="note">{{ $details['co_curricular'] ?? '—' }}</p>
    </section>

    @if ($details['activities'])
        <div class="report-table complement-box" role="region" aria-label="Nilai ekstrakurikuler" tabindex="0">
            <h3>Ekstrakurikuler</h3>
            <table>
                <thead><tr><th class="number" style="width:7%">No.</th><th style="width:25%">Kegiatan</th><th style="width:17%">Predikat</th><th>Keterangan</th></tr></thead>
                <tbody>
                    @foreach ($details['activities'] as $activity)
                        <tr><td class="number">{{ $loop->iteration }}</td><th scope="row">{{ $activity['name'] }}</th><td>{{ $activity['rating'] ?? '—' }}</td><td>{{ $activity['description'] ?? '—' }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="complement-grid">
        <section class="complement-box">
            <h3>Ketidakhadiran</h3>
            <dl>
                @foreach (['sick_days' => 'Sakit', 'excused_days' => 'Izin', 'unexcused_days' => 'Tanpa keterangan'] as $key => $label)
                    <dt>{{ $label }}</dt><dd>{{ isset($details['attendance'][$key]) ? $details['attendance'][$key].' hari' : '—' }}</dd>
                @endforeach
            </dl>
        </section>
        <section class="complement-box">
            <h3>Catatan Wali Kelas</h3>
            <p class="note">{{ $details['attendance']['notes'] ?? '—' }}</p>
        </section>
    </div>
    <section class="complement-box compact">
        <h3>Keterangan Kenaikan Kelas</h3>
        <p>{{ $details['promotion_note'] ?? '—' }}</p>
    </section>
    <section class="complement-box feedback">
        <h3>Tanggapan Orang Tua / Wali</h3>
        <p class="note">{{ $details['parent_feedback'] ?? '' }}</p>
    </section>
</section>
