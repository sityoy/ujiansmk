<form method="POST" action="{{ route('operations.attempts.reset-violations', $resetAttempt) }}"
    class="mt-3 space-y-2 border-t border-white/10 pt-3"
    onsubmit="return confirm('Gunakan satu jatah untuk mereset pelanggaran ke 0? Peserta dapat melanjutkan dengan jawaban dan batas waktu yang sama.')">
    @csrf
    @if ($resetAttempt->security_locked_at)
        <input type="hidden" name="lock_version" value="{{ $resetAttempt->security_lock_version }}">
    @endif
    <label class="block text-xs text-amber-300">Alasan reset pelanggaran (wajib)
        <textarea name="reason" required minlength="5" maxlength="1000" rows="2"
            class="mt-1 w-full rounded-lg border border-white/20 bg-slate-950 p-2 text-white"></textarea>
    </label>
    <p class="text-xs leading-5 text-slate-400">Memakai satu jatah reset. Peserta melanjutkan dari jawaban terakhir dengan batas waktu dan riwayat yang sama.</p>
    <button class="rounded-lg border border-amber-300/30 px-3 py-2 text-xs font-semibold text-amber-300">Reset pelanggaran ke 0</button>
</form>
