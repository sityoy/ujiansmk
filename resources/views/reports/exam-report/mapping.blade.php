<form method="post" action="{{ route('reports.exam-report.mapping.update', [$period, $schoolClass]) }}" class="mt-4 rounded-2xl border border-white/10 bg-white/[0.035] p-4 sm:p-6">
    @csrf @method('put')
    <h2 class="font-semibold text-white">Kelompok mapel · {{ $schoolClass->name }}</h2>
    <p class="mt-1 text-sm text-slate-400">Kelompok ini dipakai pada rapor kelas ini untuk periode {{ $period->name }}. Kolom kosong memakai kelompok Umum.</p>
    <datalist id="report-group-options">
        @foreach ($subjects->pluck('report_group')->filter()->unique() as $group)
            <option value="{{ $group }}"></option>
        @endforeach
    </datalist>
    <div class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
        @foreach ($subjects as $item)
            <label class="min-w-0 text-sm text-slate-300">{{ $item->subject->name }}
                <input name="groups[{{ $item->id }}]" maxlength="100" list="report-group-options" value="{{ old('groups.'.$item->id, $item->report_group) }}" placeholder="Umum" class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
            </label>
        @endforeach
    </div>
    <button class="mt-4 rounded-lg bg-cyan-400 px-4 py-2 text-sm font-semibold text-slate-950">Simpan pemetaan</button>
</form>
