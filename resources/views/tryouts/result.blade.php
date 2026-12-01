@extends('layouts.tryout')

@section('title', 'Ujian Selesai')

@section('content')
    <x-exam-completed :participant="$trialAttempt->participant_name" :exam="$trialExam->title"
        :dashboard-url="route('dashboard')">
        <p class="mt-4 text-sm leading-6 text-slate-400">Nilai dan jumlah jawaban benar tidak ditampilkan kepada peserta.</p>
    </x-exam-completed>
    <section class="mx-auto mt-6 max-w-2xl rounded-2xl border border-white/10 p-5">
        <h2 class="font-semibold">Riwayat peringatan dan pengawasan</h2>
        <x-student-exam-incidents :incidents="$trialAttempt->securityIncidents" />
    </section>
@endsection
