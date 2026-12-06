@php
    $makeupSubjects = $period->assessmentSubjects->pluck('subject')->filter()->unique('id')->sortBy('name');
    $makeupInput = 'mt-2 w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm';
@endphp
@foreach (\App\Enums\MakeupMode::cases() as $makeupMode)
@php
    $mode = $makeupMode->value;
    $label = $makeupMode->label();
    $isSubject = $mode === 'subject';
    $editingMakeup = (int) old('_makeup_period') === $period->id && old('makeup_mode', 'required') === $mode;
    $makeupResult = session('period_makeup_result.period_id') === $period->id
        && session('period_makeup_result.mode') === $mode ? session('period_makeup_result.message') : null;
    $scheduledSubjects = $makeupResult ? session('period_makeup_result.subject_ids', []) : [];
    $subjectResults = $makeupResult && $isSubject ? session('period_makeup_result.subjects', []) : [];
    $scheduleFilters = ['session_period_id' => $period->id, 'schedule_section' => $mode];
    $selectedSubjects = $editingMakeup ? (array) old('makeup_subject_ids', []) : $scheduledSubjects;
    $makeupSubjectId = count($scheduledSubjects) === 1 ? $scheduledSubjects[0] : null;
    $firstMakeupDate = $editingMakeup ? old('makeup_starts_on') : now()->toDateString();
@endphp
<details class="mt-3 rounded-xl border border-white/10 p-3" @if ($editingMakeup || $makeupResult) open @endif>
    <summary class="cursor-pointer text-sm font-medium text-cyan-300">{{ $label }}</summary>
    @if ($isSubject)
        <p class="mt-2 text-xs text-slate-400">Jadwalkan ulang mapel yang dicentang untuk seluruh rombel, termasuk peserta yang sudah selesai, tidak hadir, atau belum sempat mengumpulkan saat sesi berakhir. Siswa terdaftar yang belum mendapat penugasan pada mapel itu ikut ditempatkan jika sesi reguler rombelnya sudah berakhir. Jawaban dan nilai lama peserta yang mendapat jadwal tersimpan di riwayat. Peserta mengerjakan ujian dari awal pada jadwal baru.</p>
    @else
        <p class="mt-2 text-xs text-slate-400">Jadwalkan semua mapel bagi peserta aktif yang belum pernah mulai mengerjakan, termasuk yang tidak hadir atau belum mendapat penugasan pada sesi reguler yang sudah berakhir.</p>
    @endif
    @if ($makeupResult)
        <p class="mt-3 text-sm text-cyan-200" role="status">{{ $makeupResult }}</p>
        @if ($subjectResults)
            <ul class="mt-2 divide-y divide-white/10">
                @foreach ($makeupSubjects->whereIn('id', array_keys($subjectResults)) as $subject)
                    @php($result = $subjectResults[$subject->id])
                    <li class="flex flex-wrap justify-between gap-2 py-2 text-xs">
                        <div>
                            <p class="font-semibold text-white">{{ $subject->code }} · {{ $subject->name }}</p>
                            @if ($result['participants'])
                                <p class="text-cyan-200">{{ $result['participants'] }} penugasan peserta masuk jadwal · {{ $result['sessions'] }} sesi baru</p>
                            @endif
                            @if (! empty($result['already_scheduled']))
                                <p class="text-cyan-200">{{ $result['already_scheduled'] }} penugasan sudah memiliki jadwal Susulan Khusus.</p>
                            @endif
                            @if ($result['remaining'])
                                <p class="text-amber-200">{{ $result['remaining'] }} penugasan belum dijadwalkan. Perpanjang rentang jam atau tanggal susulan.</p>
                            @elseif (! $result['participants'] && empty($result['already_scheduled']))
                                <p class="text-slate-300">{{ $result['ended'] ? 'Belum ada peserta yang perlu dipindahkan dari sesi asal yang sudah selesai.' : 'Mapel ini belum memiliki sesi asal yang sudah berakhir.' }}</p>
                            @endif
                        </div>
                        <a href="{{ route('scheduling.index', $scheduleFilters + ['session_subject_id' => $subject->id]) }}#sesi-ujian"
                            class="font-semibold text-cyan-300 underline">Lihat jadwal {{ $subject->code }}</a>
                    </li>
                @endforeach
            </ul>
        @endif
        <a href="{{ route('scheduling.index', $scheduleFilters + ['session_subject_id' => $makeupSubjectId]) }}#sesi-ujian"
            class="mt-2 inline-block text-xs font-semibold text-cyan-300 underline">Lihat jadwal susulan periode ini</a>
    @endif
    @if ($editingMakeup && $errors->periodMakeup->any())
        <p class="mt-2 text-sm text-rose-200" role="alert">{{ $errors->periodMakeup->first() }}</p>
    @endif
    <form method="POST" action="{{ route('scheduling.periods.makeup', $period) }}" class="mt-3 grid gap-3 sm:grid-cols-2">
        @csrf
        <input type="hidden" name="makeup_mode" value="{{ $mode }}">
        @if ($isSubject)
            <fieldset class="min-w-0 sm:col-span-2">
                <legend class="text-xs text-slate-300">Mata pelajaran</legend>
                <p class="mt-1 text-xs text-slate-400">Centang satu atau beberapa mapel. Gunakan rentang tanggal, jam, lokasi, dan status yang sama untuk pilihan ini.</p>
                <div class="mt-2 grid max-h-56 gap-1 overflow-y-auto rounded-xl border border-white/10 bg-slate-950 p-2 sm:grid-cols-2">
                    @forelse ($makeupSubjects as $subject)
                        <label class="flex cursor-pointer items-start gap-2 rounded-lg px-2 py-1.5 text-sm hover:bg-white/5">
                            <input type="checkbox" name="makeup_subject_ids[]" value="{{ $subject->id }}" class="mt-1 accent-cyan-400"
                                @checked(in_array($subject->id, $selectedSubjects))>
                            <span>{{ $subject->code }} · {{ $subject->name }}</span>
                        </label>
                    @empty
                        <p class="px-2 py-1.5 text-xs text-slate-400 sm:col-span-2">Tambahkan komponen ujian pada periode ini untuk memilih mapel.</p>
                    @endforelse
                </div>
            </fieldset>
        @endif
        <label class="block text-xs text-slate-300">Tanggal awal susulan
            <input type="date" name="makeup_starts_on" required value="{{ $firstMakeupDate }}" class="{{ $makeupInput }}">
        </label>
        <label class="block text-xs text-slate-300">Tanggal terakhir susulan
            <input type="date" name="makeup_ends_on" required value="{{ $editingMakeup ? old('makeup_ends_on') : $firstMakeupDate }}" class="{{ $makeupInput }}">
        </label>
        <label class="block text-xs text-slate-300">Jam mulai harian
            <input type="time" name="makeup_start_time" required value="{{ $editingMakeup ? old('makeup_start_time') : '08:00' }}" class="{{ $makeupInput }}">
        </label>
        <label class="block text-xs text-slate-300">Jam selesai harian
            <input type="time" name="makeup_end_time" required value="{{ $editingMakeup ? old('makeup_end_time') : '14:00' }}" class="{{ $makeupInput }}">
        </label>
        <label class="block text-xs text-slate-300">Lokasi jadwal baru
            <select name="campus_id" required class="{{ $makeupInput }}">
                <option value="">Pilih lokasi</option>
                @foreach ($campuses->where('is_active', true) as $campus)
                    <option value="{{ $campus->id }}" @selected($editingMakeup && old('campus_id') == $campus->id)>{{ $campus->name }}</option>
                @endforeach
            </select>
        </label>
        <label class="block text-xs text-slate-300">Status jadwal baru
            <select name="makeup_status" required class="{{ $makeupInput }}">
                <option value="published" @selected(!$editingMakeup || old('makeup_status') === 'published')>Terbit</option>
                <option value="draft" @selected($editingMakeup && old('makeup_status') === 'draft')>Draf</option>
            </select>
        </label>
        <button type="submit" class="rounded-xl bg-cyan-400 px-4 py-2.5 text-sm font-semibold text-slate-950 sm:col-span-2">Jadwalkan {{ $label }}</button>
    </form>
</details>
@endforeach
