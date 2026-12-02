@extends('layouts.app')
@section('title', 'Riwayat Nilai Rapor')
@section('heading', 'Riwayat Nilai Rapor')

@section('content')
    <a class="text-sm text-cyan-300" href="{{ route('reports.exam-report.show', [$assessmentSubject->assessment_period_id, $assessmentSubject->school_class_id, 'component' => $assessmentSubject->id]) }}">← Kembali ke nilai rapor</a>
    <section class="mt-4 rounded-2xl border border-white/10 bg-white/[0.035] p-4 sm:p-6">
        <h2 class="text-lg font-semibold text-white">{{ $student->full_name }}</h2>
        <p class="text-sm text-slate-300">{{ $assessmentSubject->subject->name }} · {{ $assessmentSubject->schoolClass->name }}</p>
        <ol class="mt-4 space-y-3">
            @forelse ($changes as $change)
                <li class="break-words rounded-xl border border-white/10 p-3 text-sm">
                    <p class="font-semibold text-white">{{ $change->previous_score ?? '—' }} → {{ $change->new_score ?? '—' }}</p>
                    <p class="text-slate-400">{{ $change->actor_name }} · {{ \Illuminate\Support\Carbon::parse($change->created_at)->format('d/m/Y H:i') }} WIB</p>
                    <p class="mt-1 text-slate-200">{{ $change->reason }}</p>
                    @if ($change->previous_description || $change->new_description)
                        <p class="mt-1 text-slate-400">Keterangan sebelumnya<br>{{ $change->previous_description ?: '—' }}</p>
                        <p class="mt-1 text-slate-400">Keterangan baru<br>{{ $change->new_description ?: '—' }}</p>
                    @endif
                </li>
            @empty
                <li class="text-sm text-slate-400">Belum ada perubahan nilai rapor tercatat.</li>
            @endforelse
        </ol>
        <div class="mt-4">{{ $changes->links() }}</div>
    </section>
@endsection
