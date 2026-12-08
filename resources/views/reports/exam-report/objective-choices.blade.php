@if ($choices->isNotEmpty())
    <div class="space-y-2">
        <p class="text-xs text-slate-300">Centang capaian siswa untuk menyusun deskripsi rapor otomatis.</p>
        @foreach ($choices as $key => $objective)
            <fieldset class="min-w-56 rounded-lg border border-white/10 px-2 py-1.5 text-xs">
                <legend class="max-w-64 break-words px-1 font-medium">{{ $objective }}</legend>
                @if (!in_array($objective, $learningObjectives, true))
                    <p class="text-slate-400">TP arsip</p>
                @endif
                <div class="flex flex-wrap gap-x-3 gap-y-1">
                    <label class="inline-flex min-h-8 items-center gap-1.5">
                        <input type="checkbox" name="optimal_objectives[]" value="{{ $key }}" data-report-objective @checked(in_array($objective, $grade['optimal_objectives'], true))>
                        Tercapai optimal
                    </label>
                    <label class="inline-flex min-h-8 items-center gap-1.5">
                        <input type="checkbox" name="support_objectives[]" value="{{ $key }}" data-report-objective @checked(in_array($objective, $grade['support_objectives'], true))>
                        Perlu pendampingan
                    </label>
                </div>
            </fieldset>
        @endforeach
    </div>
@else
    <p class="text-xs text-slate-400">Daftar TP belum tersedia. Guru pengampu dapat mengisinya pada bagian Tujuan Pembelajaran.</p>
@endif
