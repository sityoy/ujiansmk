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
