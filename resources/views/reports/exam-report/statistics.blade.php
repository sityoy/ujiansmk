<div class="mt-5 overflow-x-auto rounded-2xl border border-white/10 bg-white/[0.035]" tabindex="0" role="region" aria-label="Statistik nilai rapor per mata pelajaran">
    <table class="data-grid w-full text-left text-sm">
        <thead class="bg-slate-950/60 text-slate-300">
            <tr><th class="min-w-40 px-4 py-3" scope="col">Mata pelajaran</th><th class="px-4 py-3" scope="col">Nilai tersedia</th><th class="px-4 py-3" scope="col">Terendah</th><th class="px-4 py-3" scope="col">Rata-rata</th><th class="px-4 py-3" scope="col">Tertinggi</th></tr>
        </thead>
        <tbody class="divide-y divide-white/10">
            @foreach ($subjects as $item)
                @php
                    $scores = $rows->map(fn ($row) => $row['grades'][$item->id]['final'])->filter(fn ($score) => $score !== null);
                @endphp
                <tr>
                    <th class="px-4 py-3 text-white" scope="row">{{ $item->subject->name }}</th>
                    <td class="whitespace-nowrap px-4 py-3">{{ $scores->count() }} / {{ $rows->count() }} siswa</td>
                    <td class="px-4 py-3">{{ $formatScore($scores->min()) }}</td>
                    <td class="px-4 py-3 font-semibold text-cyan-300">{{ $formatScore($scores->avg()) }}</td>
                    <td class="px-4 py-3">{{ $formatScore($scores->max()) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
