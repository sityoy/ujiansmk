@extends('layouts.app')

@section('title', 'Riwayat Penugasan dan Pengawasan')
@section('heading', 'Riwayat Penugasan dan Pengawasan')

@section('content')
    <a class="text-sm font-semibold text-cyan-300" href="{{ route('student.exams.index', ['date' => $assignment->examSession->scheduleDate()]) }}">← Kembali ke jadwal ujian</a>
    <section class="mt-5 rounded-2xl border border-white/10 p-5 sm:p-6">
        <h2 class="text-xl font-semibold">{{ $assignment->assessmentSubject->subject->name }}</h2>
        <p class="mt-2 text-sm text-slate-300">{{ $student->full_name }} · {{ $assignment->examSession->formattedWindow() }}</p>
        @if ($assignment->assigned_at)
            <p class="mt-2 text-sm text-slate-300">Ditugaskan {{ $assignment->assigned_at->copy()->timezone(\App\Support\ExamSchedule::TIMEZONE)->format('d/m/Y H:i') }} WIB</p>
        @endif
        <h3 class="mt-5 font-semibold">Peringatan dan tindakan pengawasan</h3>
        <x-student-exam-incidents :incidents="$assignment->attempt?->securityIncidents ?? []" />
        @foreach ($assignment->attemptResets as $reset)
            <details class="mt-4 rounded-xl border border-white/10 p-4">
                <summary class="cursor-pointer text-sm font-semibold">Ujian diulang · {{ $reset->created_at->copy()->timezone(\App\Support\ExamSchedule::TIMEZONE)->format('d/m/Y H:i') }} WIB</summary>
                <x-student-exam-incidents :incidents="$reset->snapshot['security_incidents'] ?? []" />
            </details>
        @endforeach
    </section>
@endsection
