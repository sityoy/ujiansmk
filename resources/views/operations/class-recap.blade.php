@php
    $columns = [
        'total' => 'Total', 'scheduled' => 'Belum mulai', 'working' => 'Mengerjakan',
        'locked' => 'Terkunci', 'submitted' => 'Dikumpulkan', 'absent' => 'Tidak hadir',
        'terminated' => 'Dihentikan', 'cancelled' => 'Dibatalkan',
    ];
@endphp
<section class="rounded-2xl border border-white/10 bg-white/[0.035]" aria-label="Rekap peserta per kelas">
    <div class="border-b border-white/10 p-4">
        <h3 class="font-semibold text-white">Rekap peserta per kelas</h3>
        @isset($recapDescription)<p class="mt-1 text-xs text-slate-400">{{ $recapDescription }}</p>@endisset
    </div>
    <div class="overflow-x-auto" data-class-recap-scroll>
        <table class="data-grid min-w-full text-left text-sm">
            <thead class="bg-slate-950/60 text-xs text-slate-400">
                <tr>
                    <th scope="col" class="px-4 py-3">Rombel</th>
                    @foreach ($columns as $column)
                        <th scope="col" class="whitespace-nowrap px-4 py-3 text-right">{{ $column }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-white/5">
                @forelse ($classRecap as $class)
                    <tr data-class-recap-row="{{ $class['id'] }}">
                        <th scope="row" class="whitespace-nowrap px-4 py-3 font-medium text-white">{{ $class['name'] }}</th>
                        @foreach ($columns as $key => $column)
                            <td data-recap-stat="{{ $key }}" class="px-4 py-3 text-right text-slate-300">{{ $key === 'working' ? $class['statistics']['in_progress'] - $class['statistics']['locked'] : $class['statistics'][$key] }}</td>
                        @endforeach
                    </tr>
                @empty
                    <tr><td colspan="{{ count($columns) + 1 }}" class="px-4 py-6 text-center text-slate-500">Tidak ada kelas sesuai filter.</td></tr>
                @endforelse
            </tbody>
            <tfoot class="border-t border-cyan-400/30 font-semibold text-cyan-300">
                <tr data-class-recap-row="total">
                    <th scope="row" class="whitespace-nowrap px-4 py-3">{{ $classRecap->count() === 1 ? 'Total kelas' : 'Total semua kelas' }}</th>
                    @foreach ($columns as $key => $column)
                        <td data-recap-stat="{{ $key }}" class="px-4 py-3 text-right">{{ $key === 'working' ? $classTotals['in_progress'] - $classTotals['locked'] : $classTotals[$key] }}</td>
                    @endforeach
                </tr>
            </tfoot>
        </table>
    </div>
</section>
