<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 0 12px; background: #e2e8f0; color: #0f172a; font: 13px/1.4 Arial, sans-serif; }
        .tools, .sheet { max-width: 1080px; margin: 16px auto; padding: 16px; border: 1px solid #94a3b8; background: white; }
        .tools { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; border-radius: 12px; }
        .back { color: #075985; font-weight: 700; }
        .tools p { flex: 1 0 100%; margin: 0; color: #475569; }
        .brand { display: flex; align-items: center; gap: 14px; border-bottom: 3px solid #155e75; padding: 0 0 10px; }
        .brand-logo { flex: none; width: 46px; height: 46px; }
        .brand-copy, .meta { overflow-wrap: anywhere; }
        .brand .school { color: #475569; font-weight: 700; }
        .brand .title { font-weight: 700; font-size: 21px; }
        .meta { margin: 12px 0; padding: 9px 12px; background: #f1f5f9; color: #334155; }
        .meta p { margin: 3px 0; }
        .meta .scope { font-weight: 700; font-size: 14px; color: #0f172a; }
        .table-wrap { overflow-x: auto; margin: 12px 0 0; }
        .recap-sheet table { width: 100%; border-collapse: collapse; table-layout: fixed; font: inherit; }
        .recap-sheet th, .recap-sheet td {
            padding: 8px 10px;
            border: 1px solid #9aabbc;
            text-align: left;
            vertical-align: top;
            overflow-wrap: anywhere;
        }
        .recap-sheet thead { display: table-header-group; }
        .recap-sheet thead th { color: #172b40; background: #e4ecf5; }
        .recap-sheet th.section-title { background: #155e75; color: #fff; font-size: 15px; }
        .recap-sheet tr.total > * { background: #ecfeff; font-weight: 700; }
        .recap-sheet .number { text-align: center; font-variant-numeric: tabular-nums; }
        .recap-sheet .sequence { color: #334155; font-weight: 700; background: #edf3f8; }
        .participant-name { display: block; margin-bottom: 3px; }
        .muted { color: #334155; }
        .identifier, .time { display: inline-block; white-space: nowrap; }
        .identifier + .identifier { margin-left: 5px; }
        .time-label { display: inline-block; min-width: 49px; }
        .recap-sheet tr { break-inside: avoid; }
        @media screen {
            .table-wrap table { min-width: 980px; }
            .document-export .table-wrap table { min-width: 0; }
        }
        .document-export .sheet { border: 0; display: flow-root; }
        @page { size: A4 landscape; margin: 10mm; }
        @media print {
            body { padding: 0; background: #fff; }
            .tools { display: none; }
            .sheet { margin: 0; padding: 0; border: 0; max-width: none; }
            .table-wrap { overflow: visible; }
        }
    </style>
</head>
<body>
    <header class="tools">
        <a class="back" href="{{ $backUrl }}">← Kembali ke pemantauan</a>
        <x-print-actions :filename="$filename" landscape :margin="10" />
        <p>A4 lanskap · Jika rekap lebih dari satu halaman, gambar PNG diunduh bersama dalam satu ZIP.</p>
    </header>
    <main class="sheet report-sheet recap-sheet" style="font: 14px/1.38 Arial, sans-serif" data-print-content data-print-table-pages>
        <header class="brand" data-print-block>
            <x-school-print-heading :school="$school" :title="$title" />
        </header>
        <div class="meta" data-print-block>
            <p class="scope">{{ $subtitle }}</p>
            <p>{{ collect($scope)->filter()->implode(' · ') }}</p>
            <p>{{ $participants->count() }} baris peserta dalam rincian · Dibuat {{ $generatedAt }} WIB</p>
        </div>

        @php
            $statuses = [
                'total' => 'Total', 'scheduled' => 'Belum mulai', 'working' => 'Mengerjakan',
                'locked' => 'Terkunci', 'submitted' => 'Dikumpulkan', 'absent' => 'Tidak hadir',
                'terminated' => 'Dihentikan', 'cancelled' => 'Dibatalkan',
            ];
            $recapRows = $classRecap->concat([[
                'name' => $classRecap->count() === 1 ? 'Total kelas' : 'Total semua kelas',
                'statistics' => $classTotals,
            ]]);
        @endphp
        <div class="table-wrap" role="region" aria-label="Rekap peserta per kelas" tabindex="0">
            <table cellpadding="8">
                <colgroup><col style="width:20%"><col span="8" style="width:10%"></colgroup>
                <thead>
                    <tr><th colspan="9" class="section-title">Rekap peserta per kelas{{ $isSessionReport ? ' · seluruh peserta dalam sesi dan kelas yang dipilih' : '' }}</th></tr>
                    <tr>
                        <th scope="col">Kelas</th>
                        @foreach ($statuses as $label)<th scope="col" class="number">{{ $label }}</th>@endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($recapRows as $class)
                        <tr @class(['total' => $loop->last])>
                            <th scope="row">{{ $class['name'] }}</th>
                            @foreach ($statuses as $key => $label)
                                <td class="number">{{ $key === 'working' ? $class['statistics']['in_progress'] - $class['statistics']['locked'] : $class['statistics'][$key] }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @php
            $headers = $isSessionReport
                ? ['No.' => 5, 'Peserta dan kelas' => 27, 'Absensi sesi' => 11, 'Status ujian' => 13, 'Jawaban' => 8, 'Waktu (WIB)' => 17, 'Nilai' => 12, 'Insiden' => 7]
                : ['No.' => 5, 'Siswa' => 25, 'Kelas' => 8, 'Mapel' => 17, 'Status ujian' => 13, 'Simpan terakhir (WIB)' => 15, 'Nilai' => 10, 'Insiden' => 7];
            $numericHeaders = ['No.', 'Jawaban', 'Nilai', 'Insiden'];
        @endphp
        <div class="table-wrap" role="region" aria-label="Rincian peserta" tabindex="0">
            <table cellpadding="8">
                <colgroup>
                    @foreach ($headers as $width)<col style="width:{{ $width }}%">@endforeach
                </colgroup>
                <thead>
                    <tr><th colspan="{{ count($headers) }}" class="section-title">{{ $isSessionReport ? 'Rincian peserta sesi' : 'Rincian aktivitas peserta' }}</th></tr>
                    <tr>
                        @foreach ($headers as $label => $width)
                            <th scope="col" @class(['number' => in_array($label, $numericHeaders, true)])>{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($participants as $participant)
                        @php
                            $attempt = $isSessionReport ? $participant->attempt : null;
                            $status = ($isSessionReport ? $attempt?->status : $participant->attempt_status)?->value ?? $participant->status->value;
                            $lockedAt = $isSessionReport ? $attempt?->security_locked_at : $participant->security_locked_at;
                            if ($status === 'in_progress' && $lockedAt) $status = 'locked';
                            $score = $isSessionReport ? $attempt?->score : $participant->score;
                            $grading = $isSessionReport ? $attempt?->grading_status : \App\Enums\GradingStatus::tryFrom($participant->grading_status ?? '');
                            $incidents = $isSessionReport ? $attempt?->violation_count : $participant->violation_count;
                        @endphp
                        <tr>
                            <td class="number sequence">{{ $loop->iteration }}</td>
                            @if ($isSessionReport)
                                <td>
                                    <strong class="participant-name">{{ $participant->student->full_name }}</strong>
                                    <span class="muted">{{ $participant->assessmentSubject->schoolClass->name }}{{ $participant->examSession->room_name ? ' · '.$participant->examSession->room_name : '' }}</span><br>
                                    <span class="muted identifier">NIS {{ $participant->student->student_number ?: '—' }}</span>
                                    <span class="muted identifier">NISN {{ $participant->student->nisn ?: '—' }}</span>
                                </td>
                                <td>{{ $checkinLabels[$participant->attendance_status] ?? 'Belum tercatat' }}</td>
                            @else
                                <td><strong>{{ $participant->participant_name }}</strong></td>
                                <td>{{ $participant->class_name }}</td>
                                <td>{{ $participant->subject_name }}</td>
                            @endif
                            <td>{{ $participantLabels[$status] ?? 'Perlu pemeriksaan' }}</td>
                            @if ($isSessionReport)
                                <td class="number">{{ $attempt?->answers_count ?? 0 }} / {{ $participant->assessmentSubject->questions_count }}</td>
                                <td>
                                    <span class="time"><span class="muted time-label">Mulai</span> {{ $attempt?->started_at?->timezone('Asia/Jakarta')->format('H:i:s') ?? '—' }}</span><br>
                                    <span class="time"><span class="muted time-label">Simpan</span> {{ $attempt?->last_seen_at?->timezone('Asia/Jakarta')->format('H:i:s') ?? '—' }}</span><br>
                                    <span class="time"><span class="muted time-label">Kumpul</span> {{ $attempt?->submitted_at?->timezone('Asia/Jakarta')->format('H:i:s') ?? '—' }}</span>
                                </td>
                            @else
                                <td>{{ $participant->last_seen_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i:s') ?? '—' }}</td>
                            @endif
                            <td class="number">{{ $score ?? '—' }}@if ($grading && $grading !== \App\Enums\GradingStatus::Automatic)<br><span class="muted">{{ $grading->label() }}</span>@endif</td>
                            <td class="number">{{ $incidents ?? 0 }}{{ $attempt?->security_enabled ? '/'. \App\Services\Exams\ExamSecurityService::LIMIT : '' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ count($headers) }}">Tidak ada peserta sesuai filter.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="table-wrap" role="region" aria-label="Riwayat pengawasan peserta" tabindex="0">
            <table cellpadding="8">
                <colgroup><col style="width:28%"><col style="width:25%"><col style="width:47%"></colgroup>
                <thead>
                    <tr><th colspan="3" class="section-title">Riwayat pengawasan peserta</th></tr>
                    <tr><th scope="col">Peserta dan kelas</th><th scope="col">Mapel dan jadwal (WIB)</th><th scope="col">Waktu dan kejadian (WIB)</th></tr>
                </thead>
                <tbody>
                    @php
                        $hasAuditRows = false;
                    @endphp
                    @foreach ($participants as $participant)
                        @php
                            $history = $participant->attemptResets->flatMap(fn ($reset) => [
                                ...($reset->archived_incidents ?? []),
                                [
                                    'category' => 'supervisor_restart', 'occurred_at' => $reset->created_at,
                                    'details' => ['reviewer_name' => $reset->performedBy?->name, 'reason' => $reset->reason],
                                ],
                            ])->concat($participant->attempt?->securityIncidents ?? []);
                            $participantName = $isSessionReport ? $participant->student->full_name : $participant->participant_name;
                            $className = $isSessionReport ? $participant->assessmentSubject->schoolClass->name : $participant->class_name;
                            $subjectName = $isSessionReport ? $participant->assessmentSubject->subject->name : $participant->subject_name;
                            $startsAt = $isSessionReport ? $participant->examSession->starts_at : $participant->session_starts_at;
                        @endphp
                        @foreach ($history as $incident)
                            @php
                                $hasAuditRows = true;
                            @endphp
                            <tr>
                                <td><strong>{{ $participantName }}</strong><br><span class="muted">{{ $className }}</span></td>
                                <td>{{ $subjectName }}<br><span class="muted">{{ $startsAt->timezone('Asia/Jakarta')->format('d/m/Y H:i') }}</span></td>
                                <td><x-exam-incident-entry :incident="$incident" for-print /></td>
                            </tr>
                        @endforeach
                    @endforeach
                    @unless ($hasAuditRows)
                        <tr><td colspan="3">Belum ada riwayat pengawasan sesuai filter.</td></tr>
                    @endunless
                </tbody>
            </table>
        </div>
    </main>
</body>
</html>
