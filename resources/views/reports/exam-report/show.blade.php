@extends('layouts.app')
@section('title', 'Nilai Rapor '.$period->type->label())
@section('heading', $period->name.' · '.$schoolClass->name)
@section('eyebrow', match($section) {
    'objectives' => 'Tujuan Pembelajaran',
    'entry' => 'Input Nilai',
    'saved' => 'Nilai Tersimpan',
    'descriptions' => 'Cek Deskripsi',
    'statistics' => 'Statistik Nilai',
    'progress' => 'Perkembangan Nilai',
    'mapping' => 'Pemetaan Mapel',
    'status' => 'Cek Penilaian',
    default => 'Rapor',
})

@section('content')
    @php
        $activeSubject = $subjectId ? $subjects->first() : null;
        $subjectTeacher = $activeSubject && $activeSubject->teacher_user_id === auth()->id() && auth()->user()->role === \App\Enums\UserRole::Teacher;
        $canEditGrade = $entryEnabled && in_array($section, ['overview', 'entry'], true) && ($subjectTeacher || $canConfigure);
        $objectiveService = app(\App\Services\Reports\ExamReportObjectives::class);
        $formatScore = fn ($score) => $score === null ? '—' : number_format((float) $score, 2, ',', '.');
    @endphp
    <div class="flex flex-wrap items-center justify-between gap-3">
        <a class="py-2 text-sm font-medium text-cyan-300" href="{{ route('reports.exam-report.index', ['type' => $period->type->value, 'academic_year_id' => $period->academic_year_id, 'semester' => $period->semester->value, 'section' => $section]) }}">← Pilih kelas</a>
        @if ($canPrint && $section === 'overview')
            <div class="flex flex-wrap gap-2">
                <a class="rounded-lg border border-cyan-400/30 px-3 py-2 text-sm font-semibold text-cyan-300" href="{{ route('reports.exam-report.print-settings', [$period, $schoolClass]) }}">Cetak nilai</a>
                <a class="rounded-lg border border-white/10 px-3 py-2 text-sm font-semibold text-cyan-300" href="{{ route('reports.exam-report.print-settings', [$period, $schoolClass, 'document' => 'ledger']) }}">Leger rapor</a>
                <a class="rounded-lg border border-white/10 px-3 py-2 text-sm font-semibold text-cyan-300" href="{{ route('reports.exam-report.complements', [$period, $schoolClass]) }}">Kelengkapan rapor</a>
            </div>
        @endif
    </div>
    @php
        $mayEnter = auth()->user()->role !== \App\Enums\UserRole::Teacher
            || $subjectOptions->contains('teacher_user_id', auth()->id());
        $modes = array_filter([
            'objectives' => $mayEnter ? 'Tujuan Pembelajaran' : null,
            'entry' => $mayEnter ? 'Input Nilai' : null,
            'saved' => 'Nilai Tersimpan',
            'descriptions' => 'Cek Deskripsi',
            'statistics' => 'Statistik Nilai',
            'progress' => 'Perkembangan Nilai',
            'mapping' => $canConfigure ? 'Pemetaan Mapel' : null,
            'status' => 'Cek Penilaian',
        ]);
    @endphp
    <nav aria-label="Menu penilaian kelas" class="mt-3 flex flex-wrap gap-2">
        @foreach ($modes as $key => $label)
            @php($retainSubject = $activeSubject && $key !== 'mapping' && (!in_array($key, ['entry', 'objectives'], true) || $subjectTeacher || $canConfigure))
            <a class="rounded-lg px-3 py-2 text-sm font-semibold {{ $section === $key ? 'bg-cyan-400 text-slate-950' : 'border border-white/10 text-cyan-300' }}"
               @if($section === $key) aria-current="page" @endif
               href="{{ route('reports.exam-report.show', [$period, $schoolClass, 'section' => $key, 'component' => $retainSubject ? $subjectId : null]) }}">{{ $label }}</a>
        @endforeach
    </nav>
    @if ($errors->any())
        <div role="alert" class="mt-3 rounded-xl border border-rose-400/30 p-3 text-rose-300">{{ $errors->first() }}</div>
    @endif
    @if (!$entryEnabled && in_array($section, ['overview', 'entry'], true))
        <p class="mt-3 text-sm text-amber-300">Pengisian dan perubahan nilai sedang ditutup oleh Super Admin.</p>
    @endif
    @unless ($section === 'mapping')
    <section class="mt-4 rounded-2xl border border-white/10 bg-white/[0.035] p-4 sm:p-6">
        <form class="flex flex-wrap items-end gap-3">
            <input type="hidden" name="section" value="{{ $section }}">
            <label class="min-w-0 text-sm text-slate-300">Mata pelajaran
                <select name="component" class="mt-1 block w-full max-w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5">
                    @if (!in_array($section, ['entry', 'objectives', 'descriptions'], true))
                        <option value="">Semua mapel yang dapat diakses</option>
                    @endif
                    @foreach ($subjectOptions as $subject)
                        <option value="{{ $subject->id }}" @selected((int) $subjectId === $subject->id)>{{ $subject->subject->name }}</option>
                    @endforeach
                </select>
            </label>
            @if (in_array($section, ['overview', 'entry', 'saved', 'descriptions'], true))
                <label class="min-w-0 text-sm text-slate-300">Cari siswa
                    <input type="search" name="q" value="{{ $search }}" maxlength="100" placeholder="Nama, NIS, atau NISN" class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
                </label>
            @endif
            @if ($section === 'progress')
                <label class="min-w-0 max-w-full text-sm text-slate-300">Siswa
                    <select name="student_id" class="mt-1 block w-full max-w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
                        <option value="">Rata-rata kelas</option>
                        @foreach ($students as $student)
                            <option value="{{ $student->id }}" @selected($studentId === $student->id)>{{ $student->full_name }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <button class="rounded-lg bg-cyan-400 px-4 py-2 text-sm font-semibold text-slate-950">Tampilkan</button>
        </form>
        @if ($activeSubject && in_array($section, ['overview', 'objectives'], true))
            @include('reports.exam-report.objectives')
        @elseif (!$activeSubject && $section === 'overview')
            <p class="mt-3 text-sm text-slate-400">Pilih satu mapel untuk melihat nilai, tujuan pembelajaran, dan riwayat perubahan.</p>
        @endif
        @if ($section === 'entry' && $canEditGrade)
            <details class="mt-4 rounded-lg border border-white/10 p-3" @if($errors->has('file')) open @endif>
                <summary class="cursor-pointer text-sm font-semibold text-cyan-300">Impor Nilai Rapor dari Excel</summary>
                <form method="post" action="{{ route('reports.exam-report.grade-import.preview', $activeSubject) }}" enctype="multipart/form-data" class="mt-3 space-y-3">
                    @csrf
                    <p class="text-sm text-slate-400">Isi nilai akhir untuk siswa yang ingin diperbarui, lalu periksa pratinjaunya.</p>
                    <a class="inline-block text-sm font-semibold text-cyan-300" href="{{ route('reports.exam-report.grade-import.template', $activeSubject) }}">Unduh template kelas dan mapel ini</a>
                    <label class="block w-full max-w-sm text-sm text-slate-300">File Excel
                        <input name="file" type="file" accept=".xlsx" required class="mt-1 block w-full min-w-0 rounded-lg border border-white/10 p-2 text-xs">
                    </label>
                    <button class="rounded-lg bg-cyan-400 px-3 py-2 text-sm font-semibold text-slate-950">Periksa file</button>
                </form>
            </details>
        @endif
    </section>
    @endunless
    @if ($section === 'mapping')
        @include('reports.exam-report.mapping')
    @elseif ($section === 'statistics')
        @include('reports.exam-report.statistics')
    @elseif ($section === 'progress')
        @include('reports.exam-report.progress')
    @elseif ($section === 'status')
        @include('reports.exam-report.status')
    @elseif ($section !== 'objectives')
    <div class="mt-5 rounded-2xl border border-white/10">
        <div class="overflow-x-auto exam-data-scroll" tabindex="0" role="region" aria-label="Daftar nilai rapor">
            <table class="data-grid exam-report-table min-w-full text-left text-sm">
                <thead class="bg-slate-950/60 text-slate-300">
                    <tr>
                        <th class="px-4 py-3" scope="col">Peserta didik</th>
                        @if ($section === 'descriptions')
                            <th class="px-4 py-3" scope="col">Deskripsi capaian tersimpan</th>
                            <th class="px-4 py-3" scope="col">Status</th>
                        @elseif ($activeSubject)
                            <th class="score-heading px-4 py-3" scope="col">Nilai acuan CBT</th><th class="score-heading px-4 py-3" scope="col">Nilai akhir rapor</th>
                            <th class="px-4 py-3" scope="col">Deskripsi capaian</th><th class="px-4 py-3" scope="col">Riwayat dan tindakan</th>
                        @else
                            <th class="score-heading px-4 py-3" scope="col">Rata-rata ujian</th><th class="score-heading px-4 py-3" scope="col">Rata-rata rapor</th>
                        @endif
                        @if ($canPrint)<th class="px-4 py-3" scope="col">Cetak</th>@endif
                    </tr>
                </thead>
                <tbody>
                @forelse ($rows as $row)
                    @php($student = $row['student'])
                    <tr class="border-t border-white/10">
                        <th scope="row" class="min-w-36 px-4 py-3 font-semibold text-white">{{ $student->full_name }}<br><span class="text-xs font-normal text-slate-400">NIS {{ $student->student_number }}</span></th>
                        @if ($section === 'descriptions')
                            @php($grade = $row['grades'][$activeSubject->id])
                            <td class="min-w-48 break-words px-4 py-3">{{ $grade['competency_description'] ?? '—' }}</td>
                            <td class="px-4 py-3">{{ $grade['competency_description'] ? 'Tersimpan' : 'Belum ada deskripsi' }}</td>
                        @elseif ($activeSubject)
                            @php($grade = $row['grades'][$activeSubject->id])
                            <td class="px-4 py-3">{{ $formatScore($grade['original']) }}</td>
                            <td class="px-4 py-3">{{ $formatScore($grade['final']) }}<span class="mt-1 block text-xs text-slate-400">{{ $grade['source'] }}</span></td>
                            <td class="min-w-36 break-words px-4 py-3">{{ $grade['description'] }}</td>
                            <td class="min-w-40 px-4 py-3">
                                <a class="text-cyan-300" href="{{ route('reports.exam-report.grade.history', [$activeSubject, $student]) }}">Riwayat</a>
                                @if ($canEditGrade)
                                    <details class="mt-2">
                                        <summary class="cursor-pointer font-semibold text-cyan-300">Input nilai dan capaian</summary>
                                        <form method="post" action="{{ route('reports.exam-report.grade.update', [$activeSubject, $student]) }}" class="mt-2 space-y-2">
                                            @csrf @method('put')
                                            <label class="block text-xs">Nilai akhir rapor
                                                <input name="score" required type="number" min="0" max="100" step="0.01" value="{{ $grade['final'] }}" class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-2 py-2">
                                            </label>
                                            <input type="hidden" name="competencies_present" value="1">
                                            @include('reports.exam-report.objective-choices', [
                                                'choices' => $objectiveService->choices($learningObjectives, [...$grade['optimal_objectives'], ...$grade['support_objectives']]),
                                            ])
                                            <label class="block text-xs">Alasan perubahan
                                                <input name="reason" required maxlength="500" class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-2 py-2">
                                            </label>
                                            <div class="flex flex-wrap gap-2">
                                                <button name="action" value="adjust" class="rounded-lg bg-cyan-400 px-3 py-2 font-semibold text-slate-950">Simpan</button>
                                                @if ($grade['adjusted'])
                                                    <button name="action" value="restore" class="rounded-lg border border-white/10 px-3 py-2">Hapus penyesuaian</button>
                                                @endif
                                            </div>
                                        </form>
                                    </details>
                                @endif
                            </td>
                        @else
                            <td class="px-4 py-3">{{ $formatScore($row['exam_average']) }}</td>
                            <td class="px-4 py-3">
                                {{ $formatScore($row['average']) }}
                                @if (!$row['complete'])
                                    <span class="block text-xs text-amber-300">{{ $row['average'] === null ? 'Belum ada nilai' : 'Sementara' }} · {{ $row['scored_subjects'] }}/{{ $row['subject_count'] }} mapel</span>
                                @endif
                            </td>
                        @endif
                        @if ($canPrint)
                            <td class="px-4 py-3"><a class="text-cyan-300" href="{{ route('reports.exam-report.print-settings', [$period, $schoolClass, 'student_id' => $student->id]) }}">Rapor siswa</a></td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-4 py-8 text-center text-slate-400">Tidak ada siswa yang cocok.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
    @endif
    @if ($canEditGrade)
    <script>
        document.addEventListener('change', (event) => {
            const checkbox = event.target.closest('input[data-report-objective]');
            if (!checkbox?.checked) return;
            checkbox.closest('fieldset').querySelectorAll('input[data-report-objective]').forEach((option) => {
                if (option !== checkbox) option.checked = false;
            });
        });
    </script>
    @endif
@endsection
