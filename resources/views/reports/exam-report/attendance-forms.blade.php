<div class="mt-4 space-y-2">
    @forelse ($rows as $row)
        @php
            $studentId = $row['student']->id;
            $attendance = $row['attendance'];
        @endphp
        <details class="rounded-xl border border-white/10 p-3" @if(old('attendance.'.$studentId)) open @endif>
            <summary class="cursor-pointer text-sm font-semibold text-white">{{ $row['student']->full_name }}</summary>
            <form method="post" action="{{ route('reports.midterm.attendance.update', [$period, $schoolClass]) }}" class="mt-3 space-y-3">
                @csrf @method('put')
                <div class="grid gap-3 sm:grid-cols-3">
                    @foreach (['sick_days' => 'Sakit (hari)', 'excused_days' => 'Izin (hari)', 'unexcused_days' => 'Tanpa keterangan (hari)'] as $field => $label)
                        <label class="text-sm text-slate-300">{{ $label }}
                            <input type="number" name="attendance[{{ $studentId }}][{{ $field }}]" value="{{ old('attendance.'.$studentId.'.'.$field, $attendance->{$field}) }}" min="0" max="366" required class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
                        </label>
                    @endforeach
                </div>
                <div class="grid gap-3 sm:grid-cols-2">
                    @foreach (['notes' => 'Catatan wali kelas', 'co_curricular' => 'Kokurikuler', 'promotion_note' => 'Keterangan kenaikan kelas', 'parent_feedback' => 'Tanggapan orang tua / wali'] as $field => $label)
                        <label class="block min-w-0 text-sm text-slate-300">{{ $label }}
                            <textarea name="attendance[{{ $studentId }}][{{ $field }}]" rows="2" maxlength="{{ $field === 'promotion_note' ? 255 : 1000 }}" class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">{{ old('attendance.'.$studentId.'.'.$field, $attendance->{$field}) }}</textarea>
                        </label>
                    @endforeach
                </div>
                <button type="submit" class="rounded-lg bg-cyan-400 px-3 py-2 text-sm font-semibold text-slate-950">Simpan kelengkapan siswa</button>
            </form>
        </details>
    @empty
        <p class="text-sm text-slate-400">Belum ada siswa aktif di kelas ini.</p>
    @endforelse
</div>
