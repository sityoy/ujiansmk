@php
    $members = $group->scheduledClasses;
    $opensComponent = $members->contains('id', request()->integer('component_id'));
    $allSessions = $members->flatMap(fn ($member) => $member->examSessions)->sortBy('starts_at');
    $schedules = $allSessions->groupBy(fn ($session) => $session->schedule_group_id ?? 'class-'.$session->id);
    $sourceSchedules = $schedules->filter(fn ($sessions) => $sessions->first()->kind->value === 'regular');
    $editingSessionId = (int) old('editing_session', request('session_id'));
    if ($matchingSessions !== null) {
        $schedules = $schedules->filter(fn ($sessions) => $sessions->contains(fn ($session) => $matchingSessions->has($session->id)));
    }
@endphp
<details class="rounded-3xl border border-white/10 bg-white/[0.035]" @if($opensComponent || $allSessions->contains('id', $editingSessionId)) open @endif>
    <summary class="flex cursor-pointer list-none flex-wrap items-center justify-between gap-3 p-5">
        <div>
            <p class="font-semibold text-white">{{ $group->subject->name }} · Kelas {{ $group->grade_level }}</p>
            <p class="mt-1 text-xs text-slate-400">{{ $group->assessmentPeriod->name }} · {{ $group->assessmentPeriod->academicYear->name }}</p>
            <p class="mt-1 text-xs text-cyan-300">{{ $members->pluck('schoolClass.name')->join(', ') }} · {{ $schedules->count() }} jadwal</p>
        </div>
        <span class="rounded-full bg-cyan-400/10 px-3 py-1 text-xs text-cyan-200">Buka pengaturan</span>
    </summary>
    <div class="space-y-5 border-t border-white/10 p-5">
        <details class="rounded-2xl border border-cyan-400/20 bg-cyan-400/[0.04] p-4">
            <summary class="cursor-pointer font-semibold text-cyan-300">Tambah jadwal seluruh rombel</summary>
            <p class="mt-3 text-sm text-slate-400">Berlaku untuk {{ $members->pluck('schoolClass.name')->join(', ') }}. Tentukan waktu mulai dan selesai. Durasi berlaku sama untuk seluruh rombel.</p>
            <p class="mt-2 text-sm text-slate-300">
                Periode administrasi {{ $group->assessmentPeriod->name }} ({{ $group->assessmentPeriod->code }}) · {{ $group->assessmentPeriod->starts_on->format('d/m/Y') }}–{{ $group->assessmentPeriod->ends_on->format('d/m/Y') }}
                <a href="#periode-{{ $group->assessment_period_id }}" class="ml-2 font-medium text-cyan-300 underline">Buka pengaturan periode</a>
            </p>
            <form method="POST" action="{{ route('scheduling.sessions.store') }}" class="mt-4 space-y-4">
                @csrf
                <input type="hidden" name="assessment_subject_id" value="{{ $group->id }}">
                <input type="hidden" name="scope" value="grade">
                @include('scheduling.partials.session-fields', ['session' => null, 'sessions' => collect()])
                <p class="text-xs text-slate-400">Sesi reguler menempatkan siswa aktif yang belum terdaftar. Untuk susulan, pindahkan peserta melalui bagian Peserta Susulan.</p>
                <button class="rounded-xl bg-cyan-400 px-5 py-3 text-sm font-semibold text-slate-950">Buat jadwal semua rombel</button>
            </form>
        </details>

        @php
            $sections = $schedules->groupBy(fn ($sessions) => $sessions->first()->kind->value === 'regular' ? 'regular' : ($sessions->first()->makeup_mode?->value ?? 'unclassified'));
            $sectionLabels = \App\Support\ExamSessionFilters::SECTIONS;
        @endphp
        @foreach ($sectionLabels as $key => $label)
            @if ($sections->has($key))
                <h3 class="border-b border-white/10 pb-2 text-sm font-semibold text-cyan-200">{{ $label }}</h3>
            @endif
            @foreach ($sections->get($key, []) as $sessions)
            @php
                $session = $sessions->first();
                $unresetCount = $sessions->sum('deletion_blocker_count');
                $hasMakeup = $sessions->contains('makeup_sessions_exists', true);
                $hasMakeupRoster = $session->kind->value === 'makeup' && $sessions->sum('assignments_count') > 0
                    && $sessions->sum('reset_participant_count') === 0;
                $canDelete = ! $hasMakeup && ! $hasMakeupRoster && $unresetCount === 0;
            @endphp
            <section class="rounded-2xl border border-white/10 p-4">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <p class="font-semibold text-white">{{ $session->kind->value === 'regular' ? 'Reguler' : ($session->makeup_mode?->label() ?? 'Susulan') }} · {{ $session->formattedWindow() }}</p>
                        <p class="mt-1 text-xs text-slate-400">{{ $session->campus->name }} · {{ $session->duration_minutes }} menit · {{ $sessions->pluck('assessmentSubject.schoolClass.name')->join(', ') }}</p>
                    </div>
                    <form method="POST" action="{{ route('operations.sessions.status', $session) }}" class="flex flex-wrap gap-2"
                        onsubmit="return this.elements.status.value !== 'closed' || confirm('Tutup jadwal seluruh rombel? Jawaban peserta dikumpulkan dan sesi tidak dapat dibuka ulang.')">
                        @csrf @method('PATCH')
                        <select name="status" aria-label="Status jadwal seluruh rombel" @disabled($session->status->value === 'closed') class="rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-xs">
                            @foreach ($sessionStatuses as $status)
                                <option value="{{ $status->value }}" @selected($session->status === $status)>{{ $statusLabels[$status->value] }}</option>
                            @endforeach
                        </select>
                        <button @disabled($session->status->value === 'closed') class="rounded-lg border border-cyan-400/30 px-3 py-2 text-xs text-cyan-300 disabled:opacity-40">Simpan status semua rombel</button>
                    </form>
                </div>
                <div class="mt-4 overflow-x-auto">
                    <table class="data-grid w-full text-left text-sm">
                        <thead class="text-xs text-slate-400"><tr><th class="p-2">Rombel / Ruangan</th><th class="p-2">Peserta</th><th class="p-2">Belum mulai</th><th class="p-2">Mengerjakan</th><th class="p-2">Selesai</th><th class="p-2">Pemantauan</th></tr></thead>
                        <tbody>
                            @foreach ($sessions->sortBy('assessmentSubject.schoolClass.name', SORT_NATURAL) as $classSession)
                                <tr class="border-t border-white/10">
                                    <td class="p-2 text-white">{{ $classSession->assessmentSubject->schoolClass->name }}<span class="block text-xs text-slate-500">{{ $classSession->room_name ?? 'Ruangan belum diisi' }}</span></td>
                                    <td class="p-2">{{ $classSession->participant_count }}</td>
                                    <td class="p-2 text-amber-300">{{ $classSession->pending_count }}</td>
                                    <td class="p-2 text-cyan-300">{{ $classSession->working_count }}</td>
                                    <td class="p-2 text-emerald-300">{{ $classSession->finished_count }}</td>
                                    <td class="p-2"><a href="{{ route('operations.sessions.show', $classSession) }}" class="text-xs font-semibold text-cyan-300">Lihat peserta {{ $classSession->assessmentSubject->schoolClass->name }} →</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($sessions->contains('has_started_attempt', true))
                    <p class="mt-4 text-xs text-slate-400">Pengaturan jadwal terkunci setelah peserta mulai ujian.</p>
                @else
                <details class="mt-4 rounded-xl border border-white/10 p-3" @if($editingSessionId === $session->id && !old('editing_required_makeup')) open @endif>
                    <summary class="cursor-pointer text-sm text-cyan-300">{{ $session->kind->value === 'makeup' ? 'Edit jadwal susulan semua rombel' : 'Edit jadwal semua rombel' }}</summary>
                    @if ($session->kind->value === 'makeup')
                        <p class="mt-2 text-xs text-slate-400">Ubah jenis susulan, waktu, lokasi, ruangan, atau status dalam satu kali simpan. Daftar peserta tetap mengikuti jadwal ini.</p>
                    @endif
                    <form method="POST" action="{{ route('scheduling.sessions.update', $session) }}" class="mt-4 space-y-4">
                        @csrf @method('PATCH')
                        @include('scheduling.partials.session-fields')
                        <button class="rounded-lg bg-cyan-400 px-4 py-2.5 text-sm font-semibold text-slate-950">Simpan perubahan jadwal</button>
                    </form>
                </details>
                @endif
                @if ($session->makeup_mode === \App\Enums\MakeupMode::Required && auth()->user()->role === \App\Enums\UserRole::SuperAdmin)
                    <details class="mt-4 rounded-xl border border-cyan-400/30 p-3" @if($editingSessionId === $session->id && old('editing_required_makeup')) open @endif>
                        <summary class="cursor-pointer text-sm font-semibold text-cyan-300">Edit paksa Wajib Susulan</summary>
                        <p class="mt-2 text-xs text-slate-300">Atur jadwal baru untuk peserta di grup ini yang belum pernah mulai ujian. Peserta yang sedang atau sudah mengerjakan tetap di sesi asal.</p>
                        <form method="POST" action="{{ route('scheduling.sessions.reschedule-required-makeup', $session) }}" class="mt-4 space-y-4">
                            @csrf @method('PATCH')
                            @include('scheduling.partials.session-fields', ['forceRequired' => true])
                            <button type="submit" class="rounded-lg bg-cyan-400 px-4 py-2.5 text-sm font-semibold text-slate-950">Simpan jadwal baru Wajib Susulan</button>
                        </form>
                    </details>
                @endif
                <div class="mt-4 flex flex-wrap justify-between gap-3">
                    @if ($session->kind->value === 'regular' && $session->status->value !== 'closed')
                        <p class="text-xs text-slate-400">Daftar peserta mengikuti status siswa di rombel secara otomatis.</p>
                    @endif
                    @if ($canDelete)
                        <form method="POST" action="{{ route('scheduling.sessions.destroy', $session) }}"
                            onsubmit="return confirm('Hapus jadwal ini untuk seluruh rombel yang tercantum beserta penempatan pesertanya?')">
                            @csrf @method('DELETE')
                            <button class="rounded-lg border border-rose-400/40 px-3 py-2 text-xs font-semibold text-rose-300">Hapus jadwal</button>
                        </form>
                    @endif
                </div>
                @if ($session->kind->value === 'makeup' && auth()->user()->role === \App\Enums\UserRole::SuperAdmin)
                    <details class="mt-3 rounded-xl border border-rose-400/30 p-3 text-sm">
                        <summary class="cursor-pointer font-semibold text-rose-200">Hapus paksa jadwal Susulan</summary>
                        <p class="mt-2 text-xs text-slate-300">Jadwal seluruh rombel dalam grup ini akan dihapus. Percobaan lama diarsipkan. Peserta dikembalikan ke sesi reguler asal jika masih tersedia.</p>
                        <form method="POST" action="{{ route('scheduling.sessions.force-destroy', $session) }}" class="mt-3 grid gap-3"
                            onsubmit="return confirm('Hapus paksa jadwal Susulan untuk seluruh rombel dalam grup ini?')">
                            @csrf @method('DELETE')
                            <label class="grid gap-1 text-xs text-slate-300">Alasan penghapusan
                                <textarea name="reason" rows="2" required minlength="5" maxlength="500" class="rounded-lg border border-white/10 bg-slate-950 px-3 py-2"></textarea>
                            </label>
                            <label class="flex items-start gap-2 text-xs text-slate-300">
                                <input type="checkbox" name="confirm_delete" value="1" required class="mt-0.5 accent-rose-400">
                                Saya konfirmasi penghapusan jadwal Susulan ini.
                            </label>
                            <button type="submit" class="justify-self-start rounded-lg bg-rose-400 px-3 py-2 text-xs font-semibold text-slate-950">Hapus paksa</button>
                        </form>
                    </details>
                @endif
                @if ($unresetCount > 0)
                    <p class="mt-3 text-xs leading-5 text-amber-200">{{ $unresetCount }} peserta masih memiliki percobaan ujian. Buka <strong>Lihat peserta</strong> pada rombel terkait, lalu pilih <strong>Reset dan ulang pada peserta ini</strong> untuk setiap peserta tersebut sebelum menghapus jadwal.</p>
                @elseif ($hasMakeup)
                    <p class="mt-3 text-xs text-amber-200">Jadwal ini masih menjadi sumber sesi susulan. Hapus sesi susulan terkait terlebih dahulu.</p>
                @elseif ($hasMakeupRoster)
                    <p class="mt-3 text-xs text-amber-200">Pindahkan peserta ke sesi susulan lain sebelum menghapus jadwal ini.</p>
                @endif
            </section>
            @endforeach
        @endforeach
        @if ($schedules->isEmpty())
            <p class="text-sm text-slate-400">Belum ada jadwal pada bagian ini.</p>
        @endif

        <details class="rounded-2xl border border-violet-400/20 p-4" @if($opensComponent) open @endif>
            <summary class="cursor-pointer text-sm font-semibold text-violet-300">Bank soal dan guru per rombel</summary>
            <div class="mt-4 space-y-4">
                @foreach ($members as $component)
                    <section id="komponen-{{ $component->id }}" class="scroll-mt-24 rounded-xl border border-white/10 p-4">
                        @include('scheduling.partials.component-settings')
                    </section>
                @endforeach
            </div>
        </details>
    </div>
</details>
