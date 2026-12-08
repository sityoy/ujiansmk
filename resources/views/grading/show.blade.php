@extends('layouts.app')

@section('title', 'Koreksi Jawaban Peserta')
@section('eyebrow', 'Penilaian Guru Mapel')
@section('heading', $attempt->assignment->student->full_name)

@section('content')
    @if ($errors->any())
        <div class="mb-6 rounded-2xl border border-rose-400/20 bg-rose-400/10 px-4 py-3 text-sm text-rose-200">{{ $errors->first() }}</div>
    @endif
    @php
        $labels = [
            'multiple_choice' => 'Nilai PG',
            'short_answer' => 'Nilai Isian Singkat',
            'essay' => 'Nilai Esai',
            \App\Services\Exams\ExamScoreCalculator::COMBINED_WRITTEN => 'Nilai Tertulis Gabungan',
        ];
        $listUrl = route('grading.index', $returnFilters).'#daftar-koreksi';
        $finalScore = $attempt->reportableScore();
        $writtenTypes = $questions->pluck('question_type')->unique()->values();
        $directLabel = match ($writtenTypes->count()) {
            0 => 'Nilai Esai langsung',
            1 => 'Nilai '.$writtenTypes->first()->label().' langsung',
            default => 'Nilai Isian Singkat dan Esai gabungan',
        };
    @endphp
    <a href="{{ $listUrl }}" class="text-sm text-violet-300">← Daftar koreksi</a>
    <section class="mt-5 rounded-3xl border border-violet-400/20 bg-violet-400/[0.045] p-6">
        <p class="text-xs uppercase tracking-wider text-violet-300">{{ $attempt->assignment->assessmentSubject->subject->name }} · {{ $attempt->assignment->assessmentSubject->schoolClass->name }}</p>
        <h2 class="mt-3 text-xl font-semibold text-white">{{ $attempt->assignment->student->full_name }}</h2>
        <p class="mt-2 text-sm text-slate-400">NIS {{ $attempt->assignment->student->student_number }} · Dikumpulkan {{ $attempt->submitted_at?->format('d/m/Y H:i:s') }}</p>
        <div class="mt-5 grid gap-3 sm:grid-cols-3">
            @foreach ($labels as $type => $label)
                <div data-grading-component="{{ $type }}" @if (!array_key_exists($type, $componentScores)) hidden @endif
                    class="rounded-2xl border border-white/10 bg-slate-950/40 p-4">
                    <p class="text-xs text-slate-400">{{ $label }}</p>
                    <p data-grading-score class="mt-2 font-semibold text-cyan-300">
                        {{ isset($componentScores[$type]) ? number_format($componentScores[$type], 2, ',', '.') : 'Menunggu koreksi' }}
                    </p>
                </div>
            @endforeach
            <div class="rounded-2xl border border-emerald-400/20 bg-slate-950/40 p-4">
                <p class="text-xs text-slate-400">Nilai akhir</p>
                <p data-grading-total class="mt-2 font-semibold text-emerald-300">{{ $finalScore === null ? 'Menunggu koreksi' : number_format((float) $finalScore, 2, ',', '.') }}</p>
                <p data-grading-status class="mt-1 text-xs text-slate-400">{{ $attempt->grading_status->label() }}</p>
            </div>
        </div>
        <p class="mt-4 text-xs leading-5 text-slate-400">
            @if (!$attempt->uses_point_sum && $attempt->score !== null)
                Nilai yang tersimpan mengikuti aturan saat koreksi sebelumnya. Simpan koreksi lagi untuk memakai penjumlahan poin.
            @else
                Nilai akhir dijumlahkan dari poin PG, Isian Singkat, dan Esai, maksimal 100.
            @endif
        </p>
    </section>

    <form method="POST" action="{{ route('grading.update', [$attempt, ...$returnFilters]) }}" class="mt-6 space-y-4" data-grading-form>
        @csrf @method('PUT')
        @forelse ($questions as $question)
            @php($answer = $answers->get($question->id))
            <article class="rounded-2xl border border-white/10 bg-white/[0.035] p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-xs font-semibold text-violet-300">Soal {{ $question->position }} · {{ $question->question_type->label() }}</p>
                    <p class="text-xs text-slate-400">Bobot maksimal {{ number_format((float) $question->points, 2, ',', '.') }}</p>
                </div>
                <x-question-prompt :question="$question" class="mt-3" />
                <div class="mt-4 rounded-xl border border-white/10 bg-slate-950/60 p-4">
                    <p class="text-xs text-slate-500">Jawaban siswa</p>
                    <p class="mt-2 whitespace-pre-line text-sm leading-7 {{ filled($answer?->answer) ? 'text-slate-200' : 'text-amber-300' }}">{{ filled($answer?->answer) ? $answer->answer : 'Tidak dijawab / dikerjakan manual di luar sistem' }}</p>
                </div>
                <label class="mt-4 block text-xs text-slate-400">Nilai soal
                    <input type="number" name="scores[{{ $question->id }}]" value="{{ old('scores.'.$question->id, $answer?->points_awarded) }}" min="0" max="{{ $question->points }}" step="0.01" class="mt-2 w-40 rounded-xl border border-white/10 bg-slate-950 px-4 py-3 text-sm text-white">
                </label>
            </article>
        @empty
            <p class="rounded-2xl border border-white/10 p-6 text-sm text-slate-500">Jika esai dikerjakan di luar sistem, masukkan nilainya pada kolom berikut.</p>
        @endforelse

        @if ($manualLimit > 0)
        <section class="rounded-2xl border border-amber-400/20 bg-amber-400/[0.045] p-5">
            <label class="block text-sm font-semibold text-amber-200">{{ $directLabel }} (opsional)
                <input type="number" name="manual_score" value="{{ old('manual_score', $questions->isEmpty() && $attempt->uses_point_sum ? $attempt->manual_score : '') }}" min="0" max="{{ $manualLimit }}" step="0.01" placeholder="0–{{ $manualLimit }}" class="mt-3 w-full rounded-xl border border-white/10 bg-slate-950 px-4 py-3 text-sm text-white sm:w-56">
            </label>
            <p class="mt-3 text-xs leading-5 text-slate-400">Jika diisi, total ini menjadi komponen tertulis, maksimal {{ number_format($manualLimit, 2, ',', '.') }} poin.</p>
        </section>
        @endif

        @if ($questions->isNotEmpty())
            <p class="text-xs text-slate-400">Biarkan kolom kosong jika soal belum dinilai. Isi 0 untuk memberi nilai nol.</p>
        @endif
        <button type="submit" class="w-full rounded-xl bg-violet-400 px-5 py-4 font-semibold text-slate-950" onclick="return confirm('Simpan koreksi peserta ini?')">Simpan koreksi</button>
        <p data-grading-feedback role="status" class="min-h-5 text-sm text-slate-400"></p>
        <a href="{{ $listUrl }}" class="inline-flex text-sm font-semibold text-violet-300">← Kembali ke daftar koreksi</a>
    </form>
    @unless ($returnAfterSaving)
        <script src="{{ asset('js/grading-form.js') }}" defer></script>
    @endunless
@endsection
