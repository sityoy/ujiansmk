@extends('layouts.app')

@php($title = ['grades' => 'Cetak Nilai', 'complement' => 'Pelengkap Rapor', 'ledger' => 'Leger Rapor'][$document])
@section('title', $title)
@section('eyebrow', 'Rapor')
@section('heading', $title)

@section('content')
    <div class="flex flex-wrap items-center justify-between gap-3">
        <a class="text-sm font-medium text-cyan-300" href="{{ route('reports.exam-report.index', ['type' => $period->type->value, 'academic_year_id' => $period->academic_year_id, 'semester' => $period->semester->value, 'section' => ['grades' => 'print', 'complement' => 'complement', 'ledger' => 'ledger'][$document]]) }}">← Pilih periode rapor</a>
        <p class="text-sm text-slate-400">{{ $period->academicYear->name }} · {{ $period->semester === \App\Enums\Semester::Odd ? 'Ganjil' : 'Genap' }}</p>
    </div>
    @if ($errors->any())
        <div role="alert" class="mt-4 rounded-xl border border-rose-400/30 p-3 text-sm text-rose-300">{{ $errors->first() }}</div>
    @endif

    <section class="mt-4 rounded-2xl border border-white/10 bg-white/[0.035] p-4 sm:p-6">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h2 class="text-lg font-semibold text-white">{{ $period->name }}</h2>
                <p class="mt-1 text-sm text-slate-400">{{ $class->name }} · {{ number_format($students->count(), 0, ',', '.') }} siswa</p>
            </div>
            @if ($classes->isNotEmpty())
                <form class="flex flex-wrap items-end gap-2">
                    <input type="hidden" name="document" value="{{ $document }}">
                    @foreach ($options as $option => $value)
                        <input type="hidden" name="{{ $option }}" value="{{ $value }}">
                    @endforeach
                    <label class="text-sm text-slate-300">Kelas
                        <select name="class_id" class="mt-1 block rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
                            @foreach ($classes as $option)
                                <option value="{{ $option->id }}" @selected($option->id === $class->id)>{{ $option->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button class="rounded-lg border border-cyan-400/30 px-3 py-2 text-sm font-semibold text-cyan-300">Pilih kelas</button>
                </form>
            @endif
        </div>
        @if ($document === 'ledger')
            <div class="mt-5 grid gap-4 sm:grid-cols-2">
                <div class="rounded-xl border border-white/10 p-4">
                    <h3 class="font-semibold text-white">Semester ini</h3>
                    <p class="mt-1 text-sm text-slate-400">Nilai akhir per mapel pada periode {{ $period->name }}.</p>
                    <a class="mt-4 inline-block rounded-lg bg-cyan-400 px-3 py-2 text-sm font-semibold text-slate-950" href="{{ route('reports.exam-report.ledger', [$period, $class]) }}">Unduh Excel semester ini</a>
                </div>
                <div class="rounded-xl border border-white/10 p-4">
                    <h3 class="font-semibold text-white">Semua semester</h3>
                    <p class="mt-1 text-sm text-slate-400">{{ $ledgerPeriods->count() }} periode yang tersedia di kelas {{ $class->name }}, satu lembar per periode.</p>
                    <a class="mt-4 inline-block rounded-lg border border-cyan-400/30 px-3 py-2 text-sm font-semibold text-cyan-300" href="{{ route('reports.exam-report.ledger', [$period, $class, 'range' => 'all']) }}">Unduh Excel semua semester</a>
                </div>
            </div>
        @else
            <form action="{{ route('reports.exam-report.print', [$period, $class]) }}" method="get" class="mt-5 border-t border-white/10 pt-5">
                <input type="hidden" name="document" value="{{ $document }}">
                <h3 class="font-semibold text-white">Pengaturan hasil cetak</h3>
                <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
                    <label class="block min-w-0 text-sm text-slate-300">Ukuran kertas
                        <select name="paper" class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
                            @foreach (\App\Services\Reports\ReportPrintOptions::PAPER as $key => [$label])
                                <option value="{{ $key }}" @selected($options['paper'] === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    @foreach (\App\Services\Reports\ReportPrintOptions::MARGINS as $key => $side)
                        <label class="block min-w-0 text-sm text-slate-300">Margin {{ strtolower($side) }} (mm)
                            <input type="number" name="{{ $key }}" value="{{ $options[$key] }}" min="8" max="30" required class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
                        </label>
                    @endforeach
                    <label class="block min-w-0 text-sm text-slate-300">Halaman pertama
                        <input type="number" name="first_page" value="{{ $options['first_page'] }}" min="1" max="999" required class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
                    </label>
                </div>
                <div class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <label class="block min-w-0 text-sm text-slate-300">Tanda tangan
                        <select name="signature" class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
                            @foreach (\App\Services\Reports\ReportPrintOptions::SIGNATURES as $key => $label)
                                <option value="{{ $key }}" @selected($options['signature'] === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    @if ($document === 'grades')
                        <label class="block min-w-0 text-sm text-slate-300">Posisi kepala sekolah
                            <select name="principal_position" class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
                                <option value="below" @selected($options['principal_position'] === 'below')>Di bawah wali kelas</option>
                                <option value="side" @selected($options['principal_position'] === 'side')>Sejajar dengan wali kelas</option>
                            </select>
                        </label>
                        <label class="block min-w-0 text-sm text-slate-300">Nama wali kelas
                            <select name="show_homeroom" class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
                                <option value="1" @selected($options['show_homeroom'])>Tampilkan</option>
                                <option value="0" @selected(!$options['show_homeroom'])>Kosongkan</option>
                            </select>
                        </label>
                    @endif
                    <label class="block min-w-0 text-sm text-slate-300">Peserta didik
                        <select name="student_id" class="mt-1 block w-full rounded-lg border border-white/10 bg-slate-950 px-3 py-2">
                            <option value="">Seluruh kelas</option>
                            @foreach ($students as $student)
                                <option value="{{ $student->id }}" @selected($student->id === $studentId)>{{ $student->full_name }} · {{ $student->student_number }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <div class="mt-5 flex flex-wrap items-center gap-3">
                    <button class="rounded-lg bg-cyan-400 px-4 py-2 text-sm font-semibold text-slate-950" @disabled($students->isEmpty())>Buka pratinjau</button>
                    @if ($document === 'complement')
                        <a class="text-sm font-medium text-cyan-300" href="{{ route('reports.exam-report.students', [$period, $class]) }}">Buka data siswa</a>
                    @endif
                </div>
            </form>
        @endif
    </section>
@endsection
