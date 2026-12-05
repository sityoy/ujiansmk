<div class="mt-5 overflow-x-auto rounded-2xl border border-white/10 bg-white/[0.035]" tabindex="0" role="region" aria-label="Cek penilaian rapor">
    <table class="data-grid w-full text-left text-sm">
        <thead class="bg-slate-950/60 text-slate-300">
            <tr><th class="min-w-40 px-4 py-3" scope="col">Mata pelajaran</th><th class="px-4 py-3" scope="col">Siswa</th><th class="px-4 py-3" scope="col">Sudah ada nilai</th><th class="px-4 py-3" scope="col">Menunggu koreksi CBT</th><th class="px-4 py-3" scope="col">Belum ada nilai akhir</th><th class="px-4 py-3" scope="col">Disesuaikan</th><th class="px-4 py-3" scope="col">Status</th></tr>
        </thead>
        <tbody class="divide-y divide-white/10">
            @foreach ($subjects as $subject)
                @php
                    $grades = $rows->map(fn ($row) => $row['grades'][$subject->id]);
                    $done = $grades->whereNotNull('final')->count();
                    $missing = $grades->count() - $done;
                @endphp
                <tr>
                    <th class="px-4 py-3" scope="row"><a class="font-semibold text-cyan-300" href="{{ route('reports.exam-report.show', [$period, $schoolClass, 'section' => 'saved', 'component' => $subject->id]) }}">{{ $subject->subject->name }}</a></th>
                    <td class="px-4 py-3">{{ $grades->count() }}</td>
                    <td class="px-4 py-3">{{ $done }}</td>
                    <td class="px-4 py-3">{{ $grades->where('pending', true)->count() }}</td>
                    <td class="px-4 py-3">{{ $missing }}</td>
                    <td class="px-4 py-3">{{ $grades->where('adjusted', true)->count() }}</td>
                    <td class="whitespace-nowrap px-4 py-3">{{ $grades->isEmpty() ? 'Belum ada siswa' : ($missing > 0 ? 'Belum lengkap' : 'Lengkap') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
