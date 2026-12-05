@extends('layouts.app')

@section('title', 'Ujian Selesai')
@section('heading', 'Ujian Selesai')

@section('content')
    <x-exam-completed :participant="$student->full_name" :exam="$attempt->assignment->assessmentSubject->subject->name"
        :dashboard-url="route('student.exams.index')">
        <a class="mt-4 inline-block text-sm font-semibold text-cyan-300" href="{{ route('student.exams.history', $attempt->exam_assignment_id) }}">Lihat riwayat pengawasan</a>
    </x-exam-completed>
@endsection
