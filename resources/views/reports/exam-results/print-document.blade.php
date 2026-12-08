<section class="print-results report-sheet" aria-label="Kelas {{ $schoolClass->name }}" data-print-content data-print-table-pages>
    <header class="results-heading" data-print-block>
        @if ($letterheadData && ! $school?->logo_path)
            <img src="{{ $letterheadData }}" alt="Kop sekolah" class="letterhead">
        @else
            <x-school-logo :school="$school" width="44" height="44" style="display:block;margin:0 auto 4px" />
        @endif
        <h1>REKAP HASIL {{ strtoupper($period->name) }}</h1>
        <div class="meta">
            <strong>Sekolah</strong><span>: {{ $school?->name ?? config('app.name') }}</span>
            <strong>Kelas</strong><span>: {{ $schoolClass->name }}</span>
            <strong>Tahun Ajaran</strong><span>: {{ $period->academicYear->name }}</span>
            <strong>Jenis Asesmen</strong><span>: {{ $period->type->label() }}</span>
            @if ($selectedSubject)<strong>Mata Pelajaran</strong><span>: {{ $selectedSubject->name }}</span>@endif
        </div>
        <p class="note">{{ $scoreNote }}</p>
    </header>
    <div class="print-table-wrap">
        @include('reports.exam-results.print-table')
    </div>
    <div class="signature" data-print-block>
        <div>{{ $school?->city ?: 'Jakarta' }}, {{ $period->ends_on->translatedFormat('d F Y') }}</div>
        <div>Wali Kelas</div><br><br><br>
        <strong><u>{{ $schoolClass->homeroomTeacher?->name ?? '........................................' }}</u></strong>
    </div>
</section>
