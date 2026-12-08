@extends('layouts.app')
@section('title', 'Data Siswa Rapor')
@section('eyebrow', 'Rapor')
@section('heading', 'Data Siswa · '.$class->name)

@section('content')
    <div class="flex flex-wrap items-center justify-between gap-3">
        <a class="text-sm font-medium text-cyan-300" href="{{ route('reports.exam-report.index', ['section' => 'profiles', 'type' => $period->type->value, 'academic_year_id' => $period->academic_year_id, 'semester' => $period->semester->value]) }}">← Pilih kelas</a>
        <a class="rounded-lg border border-cyan-400/30 px-3 py-2 text-sm font-semibold text-cyan-300" href="{{ route('reports.exam-report.print-settings', [$period, $class, 'document' => 'complement']) }}">Cetak pelengkap rapor</a>
    </div>
    <section class="mt-4 rounded-2xl border border-white/10 bg-white/[0.035]">
        <form class="flex flex-wrap items-end gap-3 p-4 sm:px-6">
            <label class="w-full max-w-sm text-sm text-slate-300">Cari siswa
                <input name="q" type="search" maxlength="100" value="{{ $search }}" placeholder="Nama, NIS, atau NISN" class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
            </label>
            <button class="rounded-lg bg-cyan-400 px-4 py-2 text-sm font-semibold text-slate-950">Cari</button>
            @if ($search !== '')
                <a class="py-2 text-sm text-cyan-300" href="{{ route('reports.exam-report.students', [$period, $class]) }}">Hapus pencarian</a>
            @endif
        </form>
        <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Data siswa kelas">
            <table class="data-grid w-full text-left text-sm">
                <thead class="bg-slate-950/60 text-slate-300">
                    <tr><th class="min-w-36 px-4 py-3" scope="col">Siswa</th><th class="min-w-32 px-4 py-3" scope="col">NIS / NISN</th><th class="min-w-32 px-4 py-3" scope="col">Data pelengkap</th><th class="px-4 py-3" scope="col">Tindakan</th></tr>
                </thead>
                <tbody class="divide-y divide-white/10">
                    @forelse ($students as $student)
                        <tr>
                            <th class="px-4 py-3 text-white" scope="row">{{ $student->full_name }}
                                @if (!$student->is_active)<span class="block text-xs font-normal text-slate-400">Nonaktif</span>@endif
                            </th>
                            <td class="px-4 py-3">{{ $student->student_number ?: '—' }} / {{ $student->nisn ?: '—' }}</td>
                            <td class="px-4 py-3">{{ $student->report_profile_exists ? 'Tersimpan' : 'Belum diisi' }}</td>
                            <td class="whitespace-nowrap px-4 py-3"><a class="font-medium text-cyan-300" href="{{ route('reports.exam-report.profile', [$period, $class, $student]) }}">Buka data</a></td>
                        </tr>
                    @empty
                        <tr><td class="px-4 py-6 text-center text-slate-400" colspan="4">Tidak ada siswa yang cocok.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="p-4 sm:px-6">{{ $students->links() }}</div>
    </section>
@endsection
