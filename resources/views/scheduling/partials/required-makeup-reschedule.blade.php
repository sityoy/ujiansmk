@php
    $scheduledRequiredSubjects = $period->assessmentSubjects->where('has_required_makeup', true)
        ->pluck('subject')->unique('id')->sortBy('name');
    $editingRequiredMakeup = (int) old('_required_makeup_period') === $period->id;
    $requiredEditResult = session('required_makeup_reschedule.period_id') === $period->id
        ? session('required_makeup_reschedule.message') : null;
@endphp
<details class="mt-4 rounded-xl border border-cyan-400/30 p-3" @if ($requiredEditOpen) open @endif>
    <summary class="cursor-pointer text-sm font-semibold text-cyan-300">Edit jadwal Wajib Susulan semua mapel</summary>
    @if ($requiredEditResult)
        <p class="mt-2 text-xs text-cyan-200" role="status">{{ $requiredEditResult }}</p>
        <a href="{{ route('scheduling.index', ['session_period_id' => $period->id, 'schedule_section' => 'required']) }}#sesi-ujian"
            class="mt-1 inline-block text-xs font-semibold text-cyan-300 underline">Lihat jadwal Wajib Susulan</a>
    @endif
    @if ($editingRequiredMakeup && $errors->requiredMakeupReschedule->any())
        <p class="mt-2 text-xs text-rose-200" role="alert">{{ $errors->requiredMakeupReschedule->first() }}</p>
    @endif
    @if ($scheduledRequiredSubjects->isNotEmpty())
        <p class="mt-2 text-xs text-slate-300">Atur ulang semua mapel sekaligus atau pilih satu mapel. CBT mencari jam yang tidak bentrok untuk peserta yang belum pernah mulai. Durasi tiap ujian tetap mengikuti jadwal asal.</p>
        <form method="POST" action="{{ route('scheduling.periods.required-makeup.update', $period) }}" class="mt-3 grid gap-3 sm:grid-cols-2">
            @csrf @method('PATCH')
            <label class="block text-xs text-slate-300 sm:col-span-2">Mata pelajaran
                <select name="makeup_subject_id" class="{{ $makeupInput }}">
                    <option value="">Semua mapel yang sudah dijadwalkan</option>
                    @foreach ($scheduledRequiredSubjects as $subject)
                        <option value="{{ $subject->id }}" @selected($editingRequiredMakeup && (int) old('makeup_subject_id') === $subject->id)>{{ $subject->code }} · {{ $subject->name }}</option>
                    @endforeach
                </select>
            </label>
            @include('scheduling.partials.period-makeup-window', [
                'editingMakeup' => $editingRequiredMakeup,
                'firstMakeupDate' => $editingRequiredMakeup ? old('makeup_starts_on') : now()->toDateString(),
            ])
            <button type="submit" class="rounded-xl bg-cyan-400 px-4 py-2.5 text-sm font-semibold text-slate-950 sm:col-span-2">Simpan perubahan jadwal Wajib Susulan</button>
        </form>
    @else
        <p class="mt-2 text-xs text-slate-400">Jadwalkan Wajib Susulan pada periode ini agar mapelnya bisa diedit.</p>
    @endif
</details>
