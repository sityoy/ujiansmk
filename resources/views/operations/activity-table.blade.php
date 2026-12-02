@php
    $historyFilters = request()->only('academic_year_id', 'date', 'weekday', 'status', 'session_search', 'activity_q',
        'activity_date', 'activity_grade_level', 'activity_class_id', 'activity_subject_id', 'activity_refresh', 'attempts_page', 'attempts_per_page');
    $canResetParticipant = in_array(auth()->user()->role->value, ['super_admin', 'committee', 'principal'], true);
    $resetLimit = app(\App\Services\Exams\ExamResetAllowance::class)->limit();
    $hasHistory = \Illuminate\Support\Facades\Route::has('operations.activity.history');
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
                @if ($hasHistory)<th class="px-5 py-4">Tindakan</th>@endif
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
                    <td class="px-5 py-4 text-slate-300">{{ $participantLabels[$status] ?? 'Perlu pemeriksaan' }}</td>
                    <td class="px-5 py-4 text-slate-400">{{ $participant->last_seen_at?->format('d/m/Y H:i:s') ?? '—' }}</td>
                    <td class="px-5 py-4 text-slate-300">{{ $participant->score ?? '—' }}@if ($participant->grading_status === 'pending')<br><span class="text-xs text-amber-300">Menunggu koreksi</span>@endif</td>
                    <td class="px-5 py-4 {{ $participant->violation_count ? 'text-rose-300' : 'text-slate-500' }}">{{ $participant->violation_count ?? 0 }}</td>
                    @if ($hasHistory)
                        @php
                            $historyUrl = route('operations.activity.history', ['assignment' => $participant->id, ...$historyFilters]);
                            $remainingResets = max(0, $resetLimit - $participant->security_reset_count);
                            $canRestart = $canResetParticipant && $participant->attempt_status && $remainingResets > 0
                                && $participant->session_status !== \App\Enums\SessionStatus::Closed && now()->lt($participant->session_ends_at);
                        @endphp
                        <td class="px-5 py-4 text-xs">
                            <div class="flex flex-wrap gap-2">
                                <a href="{{ $historyUrl }}" class="whitespace-nowrap font-semibold text-cyan-300">Lihat Riwayat</a>
                                @if ($canRestart && $participant->attempt_status === \App\Enums\AttemptStatus::InProgress
                                    && $participant->security_enabled && \App\Services\Exams\ExamSecurityService::canResetCount($participant->violation_count, (bool) $participant->security_locked_at, (int) $participant->violation_limit))
                                    <a href="{{ $historyUrl }}#reset-pelanggaran" class="whitespace-nowrap font-semibold text-amber-300">Reset Pelanggaran &amp; Lanjut</a>
                                @endif
                                @if ($canRestart)
                                    <a href="{{ $historyUrl }}#reset-ulang" class="whitespace-nowrap font-semibold text-rose-300">Reset &amp; Ulang</a>
                                @endif
                            </div>
                            @if ($canResetParticipant)
                                <p class="mt-2 text-slate-400">Sisa jatah reset {{ $remainingResets }}/{{ $resetLimit }}</p>
                            @endif
                        </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $hasHistory ? 8 : 7 }}" class="px-6 py-12 text-center text-slate-500">Tidak ada peserta sesuai filter aktivitas.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
<div class="p-5">{{ $activity->links('pagination.data', ['sizeOptions' => $activityPageSizes]) }}</div>
