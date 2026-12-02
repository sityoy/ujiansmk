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
            <div class="border-t border-white/10 pt-4">
                <label for="reset-limit" class="block text-sm font-semibold">Jatah pemulihan per peserta per ujian</label>
                <p id="reset-help" class="mt-2 text-sm leading-6 text-slate-300">Jatah dipakai bersama untuk Reset Pelanggaran, Reset &amp; Ulang, dan Izin Lanjut yang memakai jatah. Sisa dihitung dari jatah maksimal dikurangi yang sudah dipakai. Perubahan segera berlaku di Ujian Inti dan Uji Coba. Isi 0 untuk menonaktifkan pemulihan.</p>
                <div class="mt-3 flex items-center gap-3">
                    <input id="reset-limit" name="reset_limit" type="number" inputmode="numeric" min="0" max="{{ $maxLimit }}" step="1" required
                        value="{{ old('reset_limit', $resetLimit) }}" aria-describedby="reset-help @error('reset_limit') reset-error @enderror" @error('reset_limit') aria-invalid="true" @enderror
                        class="w-24 rounded-lg border border-white/10 bg-slate-950 px-3 py-2.5 text-sm">
                    <span class="text-sm text-slate-300">kali</span>
                </div>
                @error('reset_limit')<p id="reset-error" role="alert" class="mt-2 text-sm text-rose-300">{{ $message }}</p>@enderror
            </div>
            <button type="submit" class="rounded-lg bg-cyan-400 px-4 py-2.5 text-sm font-semibold text-slate-950">Simpan pengaturan</button>
        </form>
    </section>
@endsection
