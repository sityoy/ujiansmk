@props(['period'])

@php
    $inputId = 'core-question-deadline-'.$period->id;
    $editing = (int) old('_question_deadline_period') === $period->id;
    $value = $period->core_question_deadline_at?->timezone(\App\Models\AssessmentPeriod::CORE_QUESTION_TIMEZONE)->format('Y-m-d\TH:i');
@endphp

<form method="POST" action="{{ route('question-bank.deadline.update', $period) }}" class="mt-3">
    @csrf @method('PATCH')
    <input type="hidden" name="_question_deadline_period" value="{{ $period->id }}">
    <div class="flex flex-wrap items-end gap-3">
        <label class="block text-sm text-slate-300" for="{{ $inputId }}">Tanggal dan jam penutupan (WIB)
            <input id="{{ $inputId }}" type="datetime-local" name="core_question_deadline_at" step="60"
                value="{{ $editing ? old('core_question_deadline_at') : $value }}"
                aria-describedby="{{ $inputId }}-help"
                class="mt-2 block w-full rounded-xl border border-white/10 bg-slate-950/70 px-3 py-2.5 text-sm">
        </label>
        <button type="submit" class="rounded-xl bg-violet-400 px-4 py-2.5 text-sm font-semibold text-slate-950">Simpan batas</button>
    </div>
    @if ($editing)
        @error('core_question_deadline_at', 'questionDeadline')
            <p role="alert" class="mt-2 text-sm text-rose-300">{{ $message }}</p>
        @enderror
    @endif
    <p id="{{ $inputId }}-help" class="mt-2 text-xs leading-6 text-slate-400">Bank soal dikunci saat tenggat ini tercapai atau sesi resmi pertama dimulai, mana yang lebih dulu. Kosongkan untuk membatalkan tenggat periode.</p>
</form>
