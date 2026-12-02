@extends('layouts.app')
@section('title', 'Nilai Rapor '.$period->type->label())
@section('heading', $period->name.' · '.$schoolClass->name)

@section('content')
    @php
        $activeSubject = $subjectId ? $subjects->first() : null;
        $subjectTeacher = $activeSubject && $activeSubject->teacher_user_id === auth()->id() && auth()->user()->role === \App\Enums\UserRole::Teacher;
        $canEditGrade = $entryEnabled && ($subjectTeacher || $canConfigure);
        $objectiveService = app(\App\Services\Reports\ExamReportObjectives::class);
        $formatScore = fn ($score) => $score === null ? '—' : number_format((float) $score, 2, ',', '.');
    @endphp
    <div class="flex flex-wrap justify-between gap-3">
        <a class="py-2 text-sm text-cyan-300" href="{{ route('reports.exam-report.index', ['type' => $period->type->value]) }}">← Daftar periode</a>
        <a class="py-2 text-sm text-cyan-300" href="{{ route('reports.exam-report.complements', [$period, $schoolClass]) }}">Kelengkapan rapor</a>
        @if ($canPrint && $rows->isNotEmpty())
            <a class="rounded-xl border border-cyan-400/30 px-4 py-2.5 text-sm font-semibold text-cyan-300" href="{{ route('reports.exam-report.print', [$period, $schoolClass]) }}">Cetak / Simpan PDF satu kelas</a>
        @endif
    </div>
    @if ($errors->any())
        <div role="alert" class="mt-3 rounded-xl border border-rose-400/30 p-3 text-rose-300">{{ $errors->first() }}</div>
    @endif
    @if (!$entryEnabled)
        <p class="mt-3 text-sm text-amber-300">Pengisian dan perubahan nilai sedang ditutup oleh Super Admin.</p>
    @endif
    <section class="mt-4 rounded-2xl border border-white/10 bg-white/[0.035] p-4 sm:p-6">
        <form class="flex flex-wrap items-end gap-3">
            <label class="min-w-0 text-sm text-slate-300">Mata pelajaran
                <select name="component" class="mt-1 block w-full max-w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2.5">
                    <option value="">Semua mapel yang dapat diakses</option>
                    @foreach ($subjectOptions as $subject)
                        <option value="{{ $subject->id }}" @selected((int) $subjectId === $subject->id)>{{ $subject->subject->name }}</option>
                    @endforeach
                </select>
            </label>
            <button class="rounded-xl bg-cyan-400 px-4 py-2.5 font-semibold text-slate-950">Tampilkan</button>
        </form>
        @if (!$activeSubject)
            <p class="mt-3 text-sm text-slate-400">Pilih satu mapel untuk melihat nilai ujian, nilai rapor, tujuan pembelajaran, dan riwayat perubahan.</p>
        @else
            <div class="mt-4 grid gap-4 lg:grid-cols-2">
                <div class="min-w-0 rounded-xl border border-white/10 p-4">
                    <h2 class="font-semibold text-white">Tujuan pembelajaran</h2>
                    @if ($subjectTeacher)
                        <p class="mt-1 text-sm text-slate-400">Tulis satu TP per baris.@if ($period->type !== \App\Enums\AssessmentType::ATS) Daftar ini dipakai untuk mapel, tingkat, dan periode yang sama.@endif</p>
                        <form method="post" action="{{ route('reports.exam-report.objective.update', $activeSubject) }}" class="mt-3 space-y-3">
                            @csrf @method('put')
                            <textarea aria-label="Tujuan pembelajaran" name="learning_objective" required rows="4" maxlength="{{ $period->type === \App\Enums\AssessmentType::ATS ? 4000 : 12000 }}" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2">{{ implode("\n", $learningObjectives) }}</textarea>
                            <button class="rounded-lg border border-cyan-400/30 px-3 py-2 text-sm text-cyan-300">Simpan TP</button>
                        </form>
                    @else
                        <ul class="mt-2 space-y-1 text-sm text-slate-300">
                            @forelse ($learningObjectives as $objective)
                                <li class="break-words">{{ $loop->iteration }}. {{ $objective }}</li>
                            @empty
                                <li>Belum diisi oleh guru pengampu.</li>
                            @endforelse
                        </ul>
                    @endif
                </div>
                <div class="min-w-0 rounded-xl border border-white/10 p-4">
                    <h2 class="font-semibold text-white">Kelompok mata pelajaran</h2>
                    @if ($canConfigure)
                        <form method="post" action="{{ route('reports.exam-report.group.update', $activeSubject) }}" class="mt-3 space-y-3">
                            @csrf @method('put')
                            <input aria-label="Kelompok mata pelajaran" name="report_group" maxlength="100" placeholder="Umum" value="{{ $activeSubject->report_group }}" class="w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2">
                            <p class="text-sm text-slate-400">Pengaturan ini berlaku untuk mapel yang sama pada seluruh kelas dalam periode ini.</p>
                            <button class="rounded-lg border border-cyan-400/30 px-3 py-2 text-sm text-cyan-300">Simpan kelompok</button>
                        </form>
                    @else
                        <p class="mt-2 break-words text-sm text-slate-300">{{ $activeSubject->report_group ?: 'Umum' }}</p>
                    @endif
                </div>
            </div>
        @endif
    </section>
    <div class="mt-5 rounded-2xl border border-white/10">
        <div class="overflow-x-auto exam-data-scroll" tabindex="0" role="region" aria-label="Daftar nilai rapor">
            <table class="data-grid exam-report-table min-w-full text-left text-sm">
                <thead class="bg-slate-950/60 text-slate-300">
                    <tr>
                        <th class="px-4 py-3" scope="col">Peserta didik</th>
                        @if ($activeSubject)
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
                        @if ($activeSubject)
                            @php($grade = $row['grades'][$activeSubject->id])
                            <td class="px-4 py-3">{{ $formatScore($grade['original']) }}</td>
                            <td class="px-4 py-3">{{ $formatScore($grade['final']) }}</td>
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
                            <td class="px-4 py-3">{{ $formatScore($row['average']) }} @if (!$row['complete'] && $row['average'] !== null)<span class="text-xs text-amber-300">Sementara</span>@endif</td>
                        @endif
                        @if ($canPrint)
                            <td class="px-4 py-3"><a class="text-cyan-300" href="{{ route('reports.exam-report.print', [$period, $schoolClass, $student]) }}">Rapor siswa</a></td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-4 py-8 text-center text-slate-400">Belum ada peserta aktif di kelas ini.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <script>
        document.addEventListener('change', (event) => {
            const checkbox = event.target.closest('input[data-report-objective]');
            if (!checkbox?.checked) return;
            checkbox.closest('fieldset').querySelectorAll('input[data-report-objective]').forEach((option) => {
                if (option !== checkbox) option.checked = false;
            });
        });
    </script>
@endsection
