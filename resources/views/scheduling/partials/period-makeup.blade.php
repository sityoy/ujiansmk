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
    $makeupSubjectId = $makeupResult ? session('period_makeup_result.subject_id') : null;
    $firstMakeupDate = $editingMakeup ? old('makeup_starts_on') : now()->toDateString();
@endphp
<details class="mt-3 rounded-xl border border-white/10 p-3" @if ($editingMakeup || $makeupResult) open @endif>
    <summary class="cursor-pointer text-sm font-medium text-cyan-300">{{ $label }}</summary>
    @if ($isSubject)
        <p class="mt-2 text-xs text-slate-400">Jadwalkan ulang satu mapel untuk seluruh rombel, termasuk peserta yang sudah selesai. Saat jadwal disimpan, jawaban dan nilai lama masuk riwayat. Peserta mengerjakan ujian dari awal dan nilai terbaru masuk ke rekap aktif.</p>
    @else
        <p class="mt-2 text-xs text-slate-400">Jadwalkan susulan semua mapel bagi peserta aktif yang belum pernah mulai mengerjakan, termasuk yang tidak hadir pada sesi yang sudah berakhir.</p>
    @endif
    @if ($makeupResult)
        <p class="mt-3 text-sm text-cyan-200" role="status">{{ $makeupResult }}</p>
        <a href="{{ route('scheduling.index', ['session_period_id' => $period->id, 'schedule_section' => $mode, 'session_subject_id' => $makeupSubjectId]) }}#sesi-ujian"
            class="mt-2 inline-block text-xs font-semibold text-cyan-300 underline">Lihat jadwal susulan periode ini</a>
    @endif
    @if ($editingMakeup && $errors->periodMakeup->any())
        <p class="mt-2 text-sm text-rose-200" role="alert">{{ $errors->periodMakeup->first() }}</p>
    @endif
    <form method="POST" action="{{ route('scheduling.periods.makeup', $period) }}" class="mt-3 grid gap-3 sm:grid-cols-2">
        @csrf
        <input type="hidden" name="makeup_mode" value="{{ $mode }}">
        @if ($isSubject)
            <label class="block text-xs text-slate-300 sm:col-span-2">Mata pelajaran
                <select name="makeup_subject_id" required class="{{ $makeupInput }}">
                    <option value="">Pilih satu mapel</option>
                    @foreach ($makeupSubjects as $subject)
                        <option value="{{ $subject->id }}" @selected(($editingMakeup ? old('makeup_subject_id') : $makeupSubjectId) == $subject->id)>{{ $subject->code }} · {{ $subject->name }}</option>
                    @endforeach
                </select>
            </label>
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
