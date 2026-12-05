@props(['options', 'filters', 'statuses'])
@php
    $moreActive = array_filter(Illuminate\Support\Arr::only($filters, ['weekday', 'month', 'year', 'session_kind', 'status', 'session_search', 'session_id']));
    $control = 'mt-1 block min-h-10 w-full min-w-0 rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-slate-200';
@endphp
<div class="exam-filter-grid">
    <label>Tahun pelajaran
        <select name="academic_year_id" class="{{ $control }}">
            <option value="">Semua tahun pelajaran</option>
            @foreach ($options['years'] as $year)<option value="{{ $year->id }}" @selected(($filters['academic_year_id'] ?? null) == $year->id)>{{ $year->name }}</option>@endforeach
        </select>
    </label>
    <label>Periode ujian
        <select name="session_period_id" class="{{ $control }}">
            <option value="">Semua periode</option>
            @foreach ($options['periods'] as $period)<option value="{{ $period->id }}" @selected(($filters['session_period_id'] ?? null) == $period->id)>{{ $period->name }} · {{ $period->academicYear->name }}</option>@endforeach
        </select>
    </label>
    <label>Mata pelajaran
        <select name="session_subject_id" class="{{ $control }}">
            <option value="">Semua mapel</option>
            @foreach ($options['subjects'] as $subject)<option value="{{ $subject->id }}" @selected(($filters['session_subject_id'] ?? null) == $subject->id)>{{ $subject->name }} · {{ $subject->code }}</option>@endforeach
        </select>
    </label>
    <label>Kelas
        <select name="session_class_id" class="{{ $control }}">
            <option value="">Semua kelas</option>
            @foreach ($options['classes'] as $class)<option value="{{ $class->id }}" @selected(($filters['session_class_id'] ?? null) == $class->id)>{{ $class->name }} · {{ $class->academicYear->name }}</option>@endforeach
        </select>
    </label>
    <label>Tanggal ujian<input type="date" name="date" value="{{ $filters['date'] ?? '' }}" class="{{ $control }}"></label>
</div>
<details class="mt-3 rounded-xl border border-white/10 p-3" @if($moreActive) open @endif>
    <summary class="cursor-pointer text-sm font-semibold text-cyan-300">Filter tambahan</summary>
    <div class="exam-filter-grid mt-3">
        <label>Hari
            <select name="weekday" class="{{ $control }}">
                <option value="">Semua hari</option>
                @foreach (\App\Support\ExamSessionFilters::WEEKDAYS as $value => $day)<option value="{{ $value }}" @selected(($filters['weekday'] ?? null) == $value)>{{ $day }}</option>@endforeach
            </select>
        </label>
        <label>Bulan
            <select name="month" class="{{ $control }}">
                <option value="">Semua bulan</option>
                @foreach (range(1, 12) as $value)
                    <option value="{{ $value }}" @selected(($filters['month'] ?? null) == $value)>{{ \Illuminate\Support\Carbon::create(2026, $value, 1)->locale('id')->translatedFormat('F') }}</option>
                @endforeach
            </select>
        </label>
        <label>Tahun kalender<input type="number" min="2000" max="2200" placeholder="Semua tahun" name="year" value="{{ $filters['year'] ?? '' }}" class="{{ $control }}"></label>
        @if(empty($filters['schedule_section']))
        <label>Jenis sesi
            <select name="session_kind" class="{{ $control }}">
                <option value="">Semua jenis sesi</option>
                <option value="regular" @selected(($filters['session_kind'] ?? '') === 'regular')>Reguler</option>
                <option value="makeup" @selected(($filters['session_kind'] ?? '') === 'makeup')>Susulan</option>
            </select>
        </label>
        @endif
        <label>Status sesi
            <select name="status" class="{{ $control }}">
                <option value="">Semua status</option>
                @foreach ($statuses as $value => $label)<option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>@endforeach
            </select>
        </label>
        <label>Cari Mapel (nama atau kode)<input type="search" name="session_search" maxlength="255" value="{{ $filters['session_search'] ?? '' }}" class="{{ $control }}"></label>
        <label>Sesi ujian
            <select name="session_id" class="{{ $control }}">
                <option value="">Semua sesi ujian</option>
                @foreach ($options['sessions'] as $session)
                    <option value="{{ $session->id }}" @selected(($filters['session_id'] ?? null) == $session->id)>{{ $session->assessmentSubject->subject->name }} · {{ $session->assessmentSubject->schoolClass->name }} · {{ $session->formattedWindow() }}</option>
                @endforeach
            </select>
        </label>
    </div>
    <p class="mt-3 text-xs text-slate-400">Tanggal spesifik dipakai jika diisi. Gunakan bulan, tahun, atau mapel untuk mempersempit daftar sesi.</p>
</details>
