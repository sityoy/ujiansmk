@extends('layouts.app')
@section('title', 'Rapor Saya')
@section('heading', 'Rapor saya')

@section('content')
    <section class="space-y-3 rounded-2xl border border-white/10 bg-white/[0.035] p-4 sm:p-6">
        @forelse ($publications as $publication)
            <article class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-white/10 p-4">
                <div>
                    <h2 class="font-semibold text-white">{{ $publication->assessmentPeriod->name }}</h2>
                    <p class="mt-1 text-sm text-slate-400">{{ $publication->assessmentPeriod->academicYear->name }} · Terbit {{ $publication->published_at->locale('id')->translatedFormat('d F Y') }}</p>
                </div>
                <a href="{{ route('student.reports.show', $publication) }}" class="rounded-lg border border-cyan-400/25 px-3 py-2 text-sm font-semibold text-cyan-300">Lihat rapor</a>
            </article>
        @empty
            <p class="text-sm text-slate-400">Belum ada rapor yang diterbitkan untuk Anda.</p>
        @endforelse
        {{ $publications->links() }}
    </section>
@endsection
