@php
    $editingMakeup = (int) old('_makeup_period') === $period->id;
    $makeupResult = session('period_makeup_result.period_id') === $period->id ? session('period_makeup_result.message') : null;
    $firstMakeupDate = $editingMakeup ? old('makeup_starts_on') : now()->toDateString();
    $makeupInput = 'mt-2 w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm';
@endphp
<details class="mt-3 rounded-xl border border-white/10 p-3" @if ($editingMakeup || $makeupResult) open @endif>
    <summary class="cursor-pointer text-sm font-medium text-cyan-300">Jadwal susulan massal</summary>
    <p class="mt-2 text-xs text-slate-400">Gunakan satu pengaturan untuk semua mapel dan rombel dalam periode ini. Peserta aktif yang belum mulai atau tidak hadir dari sesi reguler yang sudah selesai akan ditempatkan ke susulan. Jadwal baru mengikuti durasi sesi reguler dan mengisi jam kosong dalam rentang yang dipilih.</p>
    @if ($makeupResult)
        <p class="mt-3 text-sm text-cyan-200" role="status">{{ $makeupResult }}</p>
        <a href="{{ route('scheduling.index', ['session_period_id' => $period->id, 'session_kind' => 'makeup']) }}#sesi-ujian"
            class="mt-2 inline-block text-xs font-semibold text-cyan-300 underline">Lihat jadwal susulan periode ini</a>
    @endif
    @if ($editingMakeup && $errors->periodMakeup->any())
        <p class="mt-2 text-sm text-rose-200" role="alert">{{ $errors->periodMakeup->first() }}</p>
    @endif
    <form method="POST" action="{{ route('scheduling.periods.makeup', $period) }}" class="mt-3 grid gap-3 sm:grid-cols-2">
        @csrf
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
        <button type="submit" class="rounded-xl bg-cyan-400 px-4 py-2.5 text-sm font-semibold text-slate-950 sm:col-span-2">Jadwalkan susulan satu periode</button>
    </form>
</details>
