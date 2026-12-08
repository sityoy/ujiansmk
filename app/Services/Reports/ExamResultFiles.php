<?php

namespace App\Services\Reports;

use App\Models\AssessmentPeriod;
use App\Services\Students\StudentSpreadsheetService;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

class ExamResultFiles
{
    public function __construct(private StudentSpreadsheetService $spreadsheet) {}

    public function download(AssessmentPeriod $period, iterable $reports): BinaryFileResponse
    {
        abort_unless(class_exists(ZipArchive::class), 503, 'Ekstensi PHP ZIP diperlukan untuk mengunduh semua kelas.');

        $archive = tempnam(sys_get_temp_dir(), 'hasil_ujian_');
        if ($archive === false) {
            throw new RuntimeException('Lokasi sementara untuk rekap gagal dibuat.');
        }

        $zip = new ZipArchive;
        $workbooks = [];
        $opened = false;
        $ready = false;

        try {
            if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Arsip rekap gagal dibuat.');
            }
            $opened = true;

            foreach ($reports as $report) {
                $subjects = $report['subjects'];
                $headers = ['No.', 'NIS', 'NISN', 'Nama peserta', ...$subjects->pluck('subject.name')->all(), 'Rata-rata', 'Peringkat'];
                $rows = $report['rows']->map(fn (array $row, int $index) => [
                    $index + 1, $row['student']->student_number, $row['student']->nisn ?? '', $row['student']->full_name,
                    ...$subjects->map(fn ($subject) => $row['scores'][$subject->id] ?? '')->all(),
                    $row['average'] ?? '', $row['rank'] ?? '',
                ])->all();
                $path = $this->spreadsheet->createWorkbook($headers, $rows, 'Hasil ujian');
                $workbooks[] = $path;
                if (! $zip->addFile($path, $report['filename'].'.xlsx')) {
                    throw new RuntimeException('Rekap kelas gagal dimasukkan ke arsip.');
                }
            }

            $opened = false;
            if (! $zip->close()) {
                throw new RuntimeException('Arsip rekap gagal diselesaikan.');
            }

            $response = response()->download($archive, 'hasil-ujian-'.Str::slug($period->code).'-semua-kelas.zip', [
                'Content-Type' => 'application/zip',
                'Cache-Control' => 'private, no-store',
            ])->deleteFileAfterSend(true);
            $ready = true;

            return $response;
        } finally {
            if ($opened) {
                $zip->close();
            }
            foreach ($workbooks as $path) {
                @unlink($path);
            }
            if (! $ready) {
                @unlink($archive);
            }
        }
    }
}
