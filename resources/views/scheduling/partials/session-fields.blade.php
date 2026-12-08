@php
    $editingMembers = $session ? $members->whereIn('id', $sessions->pluck('assessment_subject_id')) : $members;
    $sourceOptions = $sourceSchedules->map(fn ($sources) => $session && ! $session->schedule_group_id
        ? $sources->firstWhere('assessment_subject_id', $session->assessment_subject_id)
        : $sources->first())->filter()->where('id', '!=', $session?->id);
    $forceRequired = $forceRequired ?? false;
    $editingThisSession = $session?->kind->value === 'makeup' && (int) old('editing_session') === $session->id
        && (bool) old('editing_required_makeup') === $forceRequired;
    $field = fn ($key, $default) => $editingThisSession ? old($key, $default) : $default;
    $sourceId = $field('source_session_id', $session?->source_session_id);
    $selectedSource = $allSessions->firstWhere('id', (int) $sourceId);
    $selectedSourceGroup = $selectedSource?->schedule_group_id;
    $formatDateInput = fn ($date) => $date?->format($date?->second ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i');
    $timeStep = ($session?->starts_at->second || $session?->ends_at->second) ? 1 : 60;
    $minimum = \App\Models\ExamSession::MIN_DURATION_MINUTES;
    $maximum = \App\Models\ExamSession::MAX_DURATION_MINUTES;
@endphp
<div data-session-window data-min-duration="{{ $minimum }}" data-max-duration="{{ $maximum }}" class="grid gap-3 md:grid-cols-2">
    <label class="text-xs text-slate-400">Lokasi
        <select name="campus_id" required class="mt-2 w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm">
            <option value="">Pilih lokasi</option>
            @foreach ($campuses->where('is_active', true) as $campus)
                <option value="{{ $campus->id }}" @selected((int) $field('campus_id', $session?->campus_id) === $campus->id)>{{ $campus->name }}</option>
            @endforeach
        </select>
    </label>
    @unless ($forceRequired)
    @if($session?->kind->value === 'makeup')
        <input type="hidden" name="kind" value="makeup">
    @else
    <label class="text-xs text-slate-400">Jenis sesi
        <select name="kind" required class="mt-2 w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm">
            <option value="regular" @selected($session?->kind->value === 'regular')>Reguler</option>
            <option value="makeup" @selected($session?->kind->value === 'makeup')>Susulan</option>
        </select>
    </label>
    @endif
    <label class="text-xs text-slate-400" data-makeup-field @if ($session?->kind->value !== 'makeup') hidden @endif>Jenis susulan
        <select name="makeup_mode" @required($session?->kind->value === 'makeup') class="mt-2 w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm">
            @if ($session?->makeup_mode === null)
                <option value="">Pilih jenis susulan</option>
            @endif
            @foreach (\App\Enums\MakeupMode::cases() as $mode)
                <option value="{{ $mode->value }}" @selected($field('makeup_mode', $session?->makeup_mode?->value) === $mode->value)>{{ $mode->label() }}</option>
            @endforeach
        </select>
    </label>
    @endunless
    <label class="text-xs text-slate-400">Tanggal dan jam mulai
        <input type="datetime-local" name="starts_at" step="{{ $timeStep }}" value="{{ $field('starts_at', $formatDateInput($session?->starts_at)) }}" required class="mt-2 w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm">
    </label>
    <label class="text-xs text-slate-400">Tanggal dan jam selesai
        <input type="datetime-local" name="ends_at" step="{{ $timeStep }}" value="{{ $field('ends_at', $formatDateInput($session?->ends_at)) }}" required class="mt-2 w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm">
    </label>
    <div class="md:col-span-2 rounded-xl border border-white/10 px-3 py-2 text-xs text-slate-400">
        Durasi <output data-session-duration aria-live="polite" class="ml-1 font-semibold text-cyan-300">{{ $session ? $session->duration_minutes.' menit' : '—' }}</output>
        <p class="mt-1">Untuk reguler dan susulan, peserta hanya dapat memulai ujian dalam rentang waktu ini. Isi waktu mulai dan selesai pada tanggal yang sama. Durasi dihitung otomatis ({{ $minimum }}–{{ $maximum }} menit).</p>
    </div>
    <label class="text-xs text-slate-400">Status
        <select name="status" required class="mt-2 w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm">
            @foreach ($sessionStatuses as $status)
                @if ($forceRequired ? in_array($status->value, ['draft', 'published'], true) : ($session || $status->value !== 'closed'))
                    <option value="{{ $status->value }}" @selected($field('status', $forceRequired ? 'published' : $session?->status?->value) === $status->value)>{{ $statusLabels[$status->value] }}</option>
                @endif
            @endforeach
        </select>
    </label>
    @unless ($forceRequired)
    <label class="text-xs text-slate-400">Jadwal reguler sumber (khusus susulan)
        <select name="source_session_id" class="mt-2 w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5 text-sm">
            <option value="">Pilih sumber untuk sesi susulan</option>
            @foreach ($sourceOptions as $source)
                <option value="{{ $source->id }}" @selected($source->id === (int) $sourceId || ($selectedSourceGroup && $source->schedule_group_id === $selectedSourceGroup))>{{ $source->formattedWindow() }} · {{ $source->assessmentSubject->schoolClass->name }}{{ $source->schedule_group_id ? ' dan rombel satu jadwal' : '' }}</option>
            @endforeach
        </select>
    </label>
    @endunless
</div>
<details class="rounded-xl border border-white/10 p-3">
    <summary class="cursor-pointer text-xs text-slate-400">Ruangan per rombel (opsional)</summary>
    <div class="mt-3 grid gap-3 md:grid-cols-2">
        @foreach ($editingMembers as $member)
            <label class="text-xs text-slate-400">{{ $member->schoolClass->name }}
                <input name="rooms[{{ $member->id }}]" value="{{ $field('rooms.'.$member->id, $sessions->firstWhere('assessment_subject_id', $member->id)?->room_name) }}" maxlength="100" placeholder="Ruangan {{ $member->schoolClass->name }}" class="mt-2 w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2 text-sm">
            </label>
        @endforeach
    </div>
</details>
