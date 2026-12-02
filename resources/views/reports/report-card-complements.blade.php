<section class="report-complements">
    <h3>Ketidakhadiran</h3>
    @if ($details['attendance'])
        <p>Sakit {{ $details['attendance']['sick_days'] }} hari · Izin {{ $details['attendance']['excused_days'] }} hari · Tanpa keterangan {{ $details['attendance']['unexcused_days'] }} hari</p>
    @else
        <p>Rekap ketidakhadiran belum diisi.</p>
    @endif
    <h3>Catatan wali kelas</h3>
    <p class="note">{{ $details['attendance']['notes'] ?? '—' }}</p>

    @if ($details['activities'])
        <h3>Ekstrakurikuler</h3>
        <div class="report-table" role="region" aria-label="Nilai ekstrakurikuler">
            <table>
                <thead><tr><th style="width:28%">Kegiatan</th><th style="width:17%">Predikat</th><th>Deskripsi</th></tr></thead>
                <tbody>
                    @foreach ($details['activities'] as $activity)
                        <tr><th scope="row">{{ $activity['name'] }}</th><td>{{ $activity['rating'] ?? '—' }}</td><td>{{ $activity['description'] ?? '—' }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
