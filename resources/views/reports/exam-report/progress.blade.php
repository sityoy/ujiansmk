<section class="mt-4 rounded-2xl border border-white/10 bg-white/[0.035] p-4 sm:p-6">
    <h2 class="font-semibold text-white">{{ $studentId ? 'Perkembangan nilai siswa' : 'Perkembangan nilai kelas' }} · {{ $period->academicYear->name }}</h2>
    <p class="mt-1 text-sm text-slate-400">
        {{ $studentId ? 'Rata-rata dihitung dari mapel yang sudah mempunyai nilai akhir.' : 'Rata-rata kelas dihitung dari siswa yang nilai mapelnya sudah lengkap pada tiap periode.' }}
    </p>
    <div class="mt-4 space-y-3">
        @forelse ($progress as $item)
            <div class="rounded-lg border border-white/10 p-3">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <p class="text-sm font-medium text-white">{{ $item['period']->name }}</p>
                        <p class="mt-1 text-xs text-slate-400">{{ $item['period']->semester === \App\Enums\Semester::Odd ? 'Ganjil' : 'Genap' }} · {{ $item['scored'] }} / {{ $item['total'] }} {{ $studentId ? 'mapel' : 'siswa' }} lengkap</p>
                    </div>
                    <div class="text-right text-sm font-semibold text-cyan-300">{{ $formatScore($item['average']) }}
                        @if (!$item['complete'] && $item['average'] !== null)<span class="block text-xs text-amber-300">Sementara</span>@endif
                    </div>
                </div>
                @if ($item['average'] !== null)
                    <div aria-hidden="true" class="mt-2 h-1.5 overflow-hidden rounded-full bg-white/10">
                        <div class="h-full rounded-full bg-cyan-400" style="width: {{ max(0, min(100, (float) $item['average'])) }}%"></div>
                    </div>
                @endif
            </div>
        @empty
            <p class="text-sm text-slate-400">Belum tersedia riwayat penilaian pada pilihan ini.</p>
        @endforelse
    </div>
</section>
