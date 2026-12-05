<?php

namespace App\Services\Reports;

use App\Models\AssessmentSubject;
use App\Services\Students\StudentSpreadsheetService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Throwable;

class ReportGradeWorkbook
{
    public function __construct(
        private ExamReportGrades $grades,
        private StudentSpreadsheetService $spreadsheets,
    ) {}

    public function template(AssessmentSubject $component): string
    {
        $roster = $this->roster($component);

        return $this->spreadsheets->createMultiSheetWorkbook([[
            'name' => 'Nilai Rapor', 'headers' => ['NIS', 'Nama Siswa', 'Nilai Akhir Rapor'],
            'widths' => [18, 38, 21],
            'rows' => $roster->map(fn (array $row) => [
                (string) $row['student']->student_number, $row['student']->full_name, '',
            ])->values()->all(),
        ]]);
    }

    public function preview(AssessmentSubject $component, UploadedFile $file): array
    {
        try {
            $table = $this->spreadsheets->readTable($file, columnLimit: 8, expandedByteLimit: 4 * 1024 * 1024);
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => 'File Excel tidak bisa dibaca. Gunakan template dari sistem.']);
        }

        if ($table === [] || ! array_key_exists('nis', $table[0]) || ! array_key_exists('nilai_akhir_rapor', $table[0])) {
            throw ValidationException::withMessages(['file' => 'Kolom NIS dan Nilai Akhir Rapor wajib tersedia.']);
        }

        $roster = $this->roster($component);
        $seen = [];
        $changes = [];
        foreach ($table as $entry) {
            $value = $entry['nilai_akhir_rapor'];
            if ($value === '' || $value === null) {
                continue;
            }

            $line = $entry['_row'];
            $nis = (string) $entry['nis'];
            $candidate = $roster->get($nis);
            if ($nis === '' || $candidate === null) {
                throw ValidationException::withMessages(['file' => 'Baris '.$line.' memuat NIS yang tidak cocok dengan siswa aktif di kelas ini.']);
            }
            if (isset($seen[$nis])) {
                throw ValidationException::withMessages(['file' => 'NIS ganda ditemukan pada baris '.$line.'.']);
            }
            $seen[$nis] = true;
            if (! preg_match('/^\d{1,3}(?:[.,]\d{1,2})?$/D', $value) || (float) str_replace(',', '.', $value) > 100) {
                throw ValidationException::withMessages(['file' => 'Nilai pada baris '.$line.' harus antara 0 dan 100 dengan maksimal dua angka desimal.']);
            }

            $student = $candidate['student'];
            $grade = $candidate['grades'][$component->id];
            $previous = $grade['final'] === null ? null : (float) $grade['final'];
            $score = (float) str_replace(',', '.', $value);
            if ($previous !== $score) {
                $changes[$student->id] = [
                    'student' => $student->full_name, 'nis' => $nis,
                    'score' => $score, 'previous' => $previous, 'adjusted' => $grade['adjusted'],
                ];
            }
        }

        if ($changes === []) {
            throw ValidationException::withMessages(['file' => 'File belum berisi nilai baru atau perubahan nilai.']);
        }

        return $changes;
    }

    private function roster(AssessmentSubject $component): Collection
    {
        $component->loadMissing('assessmentPeriod', 'schoolClass');
        $report = $this->grades->build($component->assessmentPeriod, $component->schoolClass, subjectId: $component->id);

        return $report['rows']->keyBy(fn (array $row) => (string) $row['student']->student_number);
    }
}
