@php
    $statuses = [
        'scheduled' => 'Belum mulai', 'started' => 'Mengerjakan', 'in_progress' => 'Mengerjakan',
        'completed' => 'Dikumpulkan', 'submitted' => 'Dikumpulkan', 'terminated' => 'Dihentikan',
        'locked' => 'Terkunci', 'absent' => 'Tidak hadir', 'cancelled' => 'Dibatalkan',
    ];
@endphp
<div class="p-5">
    @include('operations.class-recap', ['recapDescription' => 'Menghitung peserta per sesi sesuai filter. Siswa yang mengikuti beberapa sesi dihitung pada tiap sesi.'])
</div>
<div class="overflow-x-auto" data-activity-scroll>
    <table class="data-grid min-w-full text-left text-sm">
        <thead class="bg-slate-950/60 text-xs uppercase tracking-wider text-slate-500">
            <tr>
                <th class="px-5 py-4">Siswa</th><th class="px-5 py-4">Kelas</th><th class="px-5 py-4">Mapel</th>
                <th class="px-5 py-4">Status</th><th class="px-5 py-4">Simpan terakhir</th>
                <th class="px-5 py-4">Nilai</th><th class="px-5 py-4">Insiden</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-white/5">
            @forelse ($activity as $participant)
                @php
                    $status = $participant->attempt_status?->value ?? $participant->status->value;
                    if ($status === 'in_progress' && $participant->security_locked_at) $status = 'locked';
                @endphp
                <tr>
                    <td class="px-5 py-4 font-medium text-white">{{ $participant->participant_name }}</td>
                    <td class="whitespace-nowrap px-5 py-4 text-slate-300">{{ $participant->class_name }}</td>
                    <td class="px-5 py-4 text-slate-400">{{ $participant->subject_name }}</td>
                    <td class="px-5 py-4 text-slate-300">{{ $statuses[$status] ?? 'Perlu pemeriksaan' }}</td>
                    <td class="px-5 py-4 text-slate-400">{{ $participant->last_seen_at?->format('d/m/Y H:i:s') ?? '—' }}</td>
                    <td class="px-5 py-4 text-slate-300">{{ $participant->score ?? '—' }}@if ($participant->grading_status === 'pending')<br><span class="text-xs text-amber-300">Menunggu koreksi</span>@endif</td>
                    <td class="px-5 py-4 {{ $participant->violation_count ? 'text-rose-300' : 'text-slate-500' }}">{{ $participant->violation_count ?? 0 }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="px-6 py-12 text-center text-slate-500">Tidak ada peserta pada jadwal dan kelas yang dipilih.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
<div class="p-5">{{ $activity->links('pagination.data', ['sizeOptions' => $activityPageSizes]) }}</div>
