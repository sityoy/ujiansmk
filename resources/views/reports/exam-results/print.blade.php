<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Nilai {{ $period->name }} - {{ $schoolClass->name }}{{ $selectedSubject ? ' - '.$selectedSubject->name : '' }}</title>
    @include('reports.exam-results.print-styles')
</head>
<body>
    <div class="toolbar">
        <span>{{ $period->name }} · {{ $schoolClass->name }}</span>
        <form class="result-filters" method="GET" action="{{ route('reports.exam-results.print', [$period, $schoolClass]) }}">
            <label class="result-field" for="print-class">
                <span>Kelas</span>
                <select id="print-class" name="class_id" required>
                    @foreach ($classOptions as $class)
                        <option value="{{ $class->id }}" @selected($schoolClass->is($class))>{{ $class->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="result-field" for="print-subject">
                <span>Mata pelajaran</span>
                <select id="print-subject" name="subject_id">
                    <option value="">{{ $isTeacher ? 'Semua mapel yang diampu' : 'Semua mata pelajaran' }}</option>
                    @foreach ($subjectOptions as $option)
                        <option value="{{ $option->id }}" @selected($selectedSubject?->id === $option->id)>{{ $option->name }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit">Tampilkan</button>
        </form>
        @php($printFilename = 'rekap-nilai-ujian-inti'.($selectedSubject ? '-'.str($selectedSubject->name)->slug() : '').'-'.$filename)
        <x-print-actions :filename="$printFilename" landscape :margin="10" />
    </div>

    <main class="screen-results report-sheet" aria-labelledby="screen-results-title">
        <x-school-logo :school="$school" custom-only width="38" height="38" />
        <h1 id="screen-results-title">Rekap Hasil Ujian</h1>
        <p>{{ $school?->name ?? config('app.name') }} · {{ $period->academicYear->name }} · {{ $period->type->label() }}</p>
        <p class="note">Geser tabel ke samping jika ada kolom yang belum terlihat. {{ $scoreNote }}</p>
        <div class="results-scroll" role="region" aria-labelledby="screen-results-title" tabindex="0">
            @include('reports.exam-results.table', ['groups' => $subjectGroups, 'compact' => true])
        </div>
    </main>

    @include('reports.exam-results.print-document')
</body>
</html>
