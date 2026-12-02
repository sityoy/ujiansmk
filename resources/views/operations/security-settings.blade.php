@extends('layouts.app')

@section('title', 'Pengaturan Pelanggaran')
@section('eyebrow', 'Ruang Kendali')
@section('heading', 'Pengaturan Pelanggaran')

@section('content')
    <a href="{{ route('operations.index') }}" class="text-sm font-semibold text-cyan-300">← Pemantauan peserta</a>
    <section class="mt-5 max-w-xl rounded-2xl border border-white/10 bg-white/[0.035] p-5 sm:p-6">
        <h2 class="text-lg font-semibold">Batas pelanggaran per percobaan</h2>
        <p class="mt-2 text-sm leading-6 text-slate-300">Ujian terkunci saat peserta mencapai batas ini. Pengaturan berlaku untuk percobaan baru di Ujian Inti dan Uji Coba. Peserta yang sudah mulai memakai batas saat mereka memulai.</p>
        <form method="POST" action="{{ route('operations.security-settings.update') }}" class="mt-5 space-y-4">
            @csrf
            @method('PUT')
            <label for="violation-limit" class="block text-sm font-semibold">Batas pelanggaran</label>
            <div class="flex items-center gap-3">
                <input id="violation-limit" name="violation_limit" type="number" inputmode="numeric" min="1" max="{{ $maxLimit }}" step="1" required
                    value="{{ old('violation_limit', $limit) }}" @error('violation_limit') aria-invalid="true" aria-describedby="limit-error" @enderror
                    class="w-24 rounded-lg border border-white/10 bg-slate-950 px-3 py-2.5 text-sm">
                <span class="text-sm text-slate-300">kali</span>
            </div>
            @error('violation_limit')<p id="limit-error" role="alert" class="text-sm text-rose-300">{{ $message }}</p>@enderror
            <button type="submit" class="rounded-lg bg-cyan-400 px-4 py-2.5 text-sm font-semibold text-slate-950">Simpan batas</button>
        </form>
    </section>
@endsection
