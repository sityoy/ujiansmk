<details id="pilih-sesi" class="mb-5 scroll-mt-24 rounded-2xl border border-white/10 bg-white/[0.035] p-4" @if (request()->boolean('pilih_jadwal')) open @endif>
    <summary class="cursor-pointer font-semibold text-cyan-300">Pindah Sesi Ujian <span class="ml-2 text-xs font-normal text-slate-400">Pilih tanggal, mapel, atau kelas</span></summary>
    <form method="GET" action="{{ route('operations.sessions.show', $session) }}#pilih-sesi" class="mt-4 flex flex-wrap items-end gap-3">
        <input type="hidden" name="pilih_jadwal" value="1">
        @include('pagination.query-inputs', ['values' => $participantFilters + Illuminate\Support\Arr::only($filters, ['class']), 'prefix' => null])
        <label class="w-full text-xs text-slate-400 sm:w-auto">Hari dan tanggal ujian
            <select name="schedule_date" class="mt-1 w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-slate-200">
                @foreach ($scheduleNavigator['dates'] as $date => $label)
                    <option value="{{ $date }}" @selected($date === $scheduleNavigator['date'])>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="w-full text-xs text-slate-400 sm:w-auto">Tingkat
            <select name="schedule_grade" class="mt-1 w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-slate-200">
                <option value="">Semua tingkat</option>
                @foreach ($scheduleNavigator['grades'] as $grade => $label)
                    <option value="{{ $grade }}" @selected((int) ($filters['schedule_grade'] ?? 0) === $grade)>Kelas {{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="w-full text-xs text-slate-400 sm:w-56">Cari mata pelajaran
            <input name="schedule_subject" type="search" maxlength="100" value="{{ $filters['schedule_subject'] ?? '' }}"
                placeholder="Nama atau kode mapel" class="mt-1 w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-slate-200">
        </label>
        <button class="rounded-xl bg-cyan-400 px-3 py-2 text-sm font-semibold text-slate-950">Tampilkan Jadwal</button>
        @if ($scheduleNavigator['query'])
            <a href="{{ route('operations.sessions.show', [$session, ...$participantFilters, ...Illuminate\Support\Arr::only($filters, ['class']), 'pilih_jadwal' => 1]) }}#pilih-sesi"
                class="px-2 py-2 text-sm text-slate-400">Reset jadwal</a>
        @endif
    </form>

    <div class="mt-4 space-y-3" aria-label="Pilihan mapel dan kelas">
        @forelse ($scheduleNavigator['groups'] as $members)
            @php
                $members = $members->sortBy('assessmentSubject.schoolClass.name', SORT_NATURAL);
                $anchor = $members->firstWhere('id', $session->id)
                    ?? $members->firstWhere('assessmentSubject.school_class_id', $session->assessmentSubject->school_class_id)
                    ?? $members->first();
                $grade = $anchor->assessmentSubject->schoolClass->grade_level;
                $gradeName = $scheduleNavigator['grades'][$grade];
                $scopeLinks = $scheduleNavigator['query'] + $participantFilters;
                $isCurrent = $members->contains('id', $session->id);
                $selectedWholeGrade = $isCurrent && ($filters['class'] ?? null) === 'grade';
            @endphp
            <details class="rounded-xl border border-white/10 px-3 py-2" @if ($isCurrent || $scheduleNavigator['groups']->count() === 1) open @endif>
                <summary class="cursor-pointer text-sm font-semibold text-slate-200">
                    {{ $anchor->assessmentSubject->subject->name }} · Kelas {{ $gradeName }}
                    <span class="text-xs font-normal text-slate-400">· {{ $anchor->formattedWindow() }} @if ($anchor->kind->value === 'makeup') · Susulan @endif</span>
                </summary>
                <nav class="mt-3 flex flex-wrap gap-2" aria-label="Rombel {{ $anchor->assessmentSubject->subject->name }} kelas {{ $gradeName }}">
                    <a href="{{ route('operations.sessions.show', [$anchor, 'class' => 'grade', ...$scopeLinks]) }}#sesi-terpilih"
                        @if ($selectedWholeGrade) aria-current="page" @endif
                        class="rounded-xl border px-3 py-2 text-xs font-semibold {{ $selectedWholeGrade ? 'border-cyan-400/40 bg-cyan-400/10 text-cyan-300' : 'border-white/10 text-slate-300' }}">Semua Kelas {{ $gradeName }}</a>
                    @foreach ($members as $member)
                        <a href="{{ route('operations.sessions.show', [$member, ...$scopeLinks]) }}#sesi-terpilih"
                            @if (!$allClasses && $member->id === $session->id) aria-current="page" @endif
                            class="rounded-xl border px-3 py-2 text-xs {{ !$allClasses && $member->id === $session->id ? 'border-cyan-400/40 bg-cyan-400/10 text-cyan-300' : 'border-white/10 text-slate-400' }}">{{ $member->assessmentSubject->schoolClass->name }}</a>
                    @endforeach
                </nav>
            </details>
        @empty
            <p class="text-sm text-slate-400">Tidak ada jadwal ujian sesuai filter di periode ini.</p>
        @endforelse
    </div>
</details>
