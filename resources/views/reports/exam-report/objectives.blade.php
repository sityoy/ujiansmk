<div class="mt-4 grid gap-4 {{ $canConfigure && $section === 'overview' ? 'lg:grid-cols-2' : '' }}">
    <section class="min-w-0 rounded-xl border border-white/10 p-4">
        <h2 class="font-semibold text-white">Tujuan Pembelajaran · {{ $activeSubject->subject->name }}</h2>
        @if ($learningObjectives)
            <div class="mt-3 overflow-x-auto" role="region" tabindex="0" aria-label="Daftar tujuan pembelajaran">
                <table class="data-grid w-full text-left text-sm">
                    <thead class="bg-slate-950/60 text-slate-300">
                        <tr><th class="px-3 py-2">No.</th><th class="px-3 py-2">Tingkat / Fase</th><th class="px-3 py-2">Semester</th><th class="min-w-40 px-3 py-2">Tujuan Pembelajaran</th></tr>
                    </thead>
                    <tbody class="divide-y divide-white/10">
                        @foreach ($learningObjectives as $objective)
                            <tr><td class="px-3 py-2">{{ $loop->iteration }}</td>
                                <td class="whitespace-nowrap px-3 py-2">{{ $schoolClass->grade_level }} / {{ \App\Services\Reports\ReportCardDocument::phase((int) $schoolClass->grade_level) ?? '—' }}</td>
                                <td class="px-3 py-2">{{ $period->semester === \App\Enums\Semester::Odd ? 'Ganjil' : 'Genap' }}</td>
                                <td class="break-words px-3 py-2">{{ $objective }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="mt-2 text-sm text-slate-400">TP belum diisi oleh guru pengampu.</p>
        @endif
        @if ($subjectTeacher)
            <div class="mt-4 grid gap-3 lg:grid-cols-2">
                <details class="rounded-lg border border-white/10 p-3" @if(!$learningObjectives || $errors->has('learning_objective')) open @endif>
                    <summary class="cursor-pointer text-sm font-semibold text-cyan-300">Tambah / edit TP</summary>
                    <form method="post" action="{{ route('reports.exam-report.objective.update', $activeSubject) }}" class="mt-3 space-y-2">
                        @csrf @method('put')
                        <label class="block text-sm text-slate-300">Satu TP per baris
                            <textarea name="learning_objective" required rows="5" maxlength="{{ $period->type === \App\Enums\AssessmentType::ATS ? 4000 : 12000 }}" class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">{{ old('learning_objective', implode("\n", $learningObjectives)) }}</textarea>
                        </label>
                        @if ($period->type !== \App\Enums\AssessmentType::ATS)
                            <p class="text-xs text-slate-400">Daftar dipakai untuk mapel, tingkat, dan periode yang sama.</p>
                        @endif
                        <button class="rounded-lg bg-cyan-400 px-3 py-2 text-sm font-semibold text-slate-950">Simpan TP</button>
                    </form>
                </details>
                <details class="rounded-lg border border-white/10 p-3" @if($errors->has('tp_file')) open @endif>
                    <summary class="cursor-pointer text-sm font-semibold text-cyan-300">Impor TP</summary>
                    <form method="post" action="{{ route('reports.exam-report.objective.update', $activeSubject) }}" enctype="multipart/form-data" class="mt-3 space-y-2">
                        @csrf @method('put')
                        <p class="text-sm text-slate-400">Isi satu TP per baris pada template.</p>
                        <a class="inline-block text-sm font-semibold text-cyan-300" href="{{ route('reports.exam-report.objective.template', $activeSubject) }}">Unduh template Excel</a>
                        <label class="block text-sm text-slate-300">File TP
                            <input name="tp_file" type="file" accept=".xlsx,.csv" required class="mt-1 block w-full min-w-0 rounded-lg border border-white/10 p-2 text-xs">
                        </label>
                        <label class="block text-sm text-slate-300">Cara menyimpan
                            <select name="import_mode" class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
                                <option value="append" @selected(old('import_mode', 'append') === 'append')>Gabungkan dengan TP tersimpan</option>
                                <option value="replace" @selected(old('import_mode') === 'replace')>Ganti daftar TP</option>
                            </select>
                        </label>
                        <button class="rounded-lg bg-cyan-400 px-3 py-2 text-sm font-semibold text-slate-950">Impor daftar TP</button>
                    </form>
                </details>
            </div>
        @endif
    </section>
    @if ($canConfigure && $section === 'overview')
        <section class="min-w-0 rounded-xl border border-white/10 p-4">
            <h2 class="font-semibold text-white">Kelompok mata pelajaran</h2>
            <form method="post" action="{{ route('reports.exam-report.group.update', $activeSubject) }}" class="mt-3 space-y-3">
                @csrf @method('put')
                <input aria-label="Kelompok mata pelajaran" name="report_group" maxlength="100" placeholder="Umum" value="{{ $activeSubject->report_group }}" class="w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
                <p class="text-sm text-slate-400">Pengaturan ini berlaku untuk mapel yang sama pada seluruh kelas dalam periode ini.</p>
                <button class="rounded-lg border border-cyan-400/30 px-3 py-2 text-sm font-semibold text-cyan-300">Simpan kelompok</button>
            </form>
        </section>
    @endif
</div>
