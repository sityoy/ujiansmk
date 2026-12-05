<?php

namespace App\Services\Reports;

use App\Enums\Semester;
use App\Models\AssessmentPeriod;
use App\Models\SchoolClass;
use App\Services\Students\StudentSpreadsheetService;
use Illuminate\Database\Eloquent\Collection;

class ReportLedger
{
    public function __construct(
        private ExamReportGrades $grades,
        private StudentSpreadsheetService $spreadsheets,
    ) {}

    public function periods(SchoolClass $class): Collection
    {
        return AssessmentPeriod::query()
            ->where('academic_year_id', $class->academic_year_id)
            ->whereHas('assessmentSubjects', fn ($subjects) => $subjects->where('school_class_id', $class->id))
            ->with('academicYear')->orderBy('starts_on')->orderBy('id')->get();
    }

    public function export(SchoolClass $class, Collection $periods): string
    {
        abort_if($periods->isEmpty(), 404);
        $sheets = $periods->values()->map(fn (AssessmentPeriod $period, int $index) => $this->sheet($class, $period, $index + 1));

        return $this->spreadsheets->createMultiSheetWorkbook($sheets->all());
    }

    private function sheet(SchoolClass $class, AssessmentPeriod $period, int $number): array
    {
        $report = $this->grades->build($period, $class, includeInactive: true);
        $semester = $period->semester === Semester::Odd ? 'Ganjil' : 'Genap';
        $subjects = $report['subjects'];
        $rows = $report['rows']->values()->map(function (array $row, int $index) use ($subjects): array {
            $student = $row['student'];
            $final = $subjects->map(fn ($subject) => $row['grades'][$subject->id]['final']);
            $adjustments = $row['grades']->where('adjusted', true)->count();

            return [
                $index + 1, (string) $student->student_number, (string) $student->nisn, $student->full_name,
                ...$final->map(fn ($score) => $score === null ? null : (float) $score)->all(),
                $row['average'], $row['complete'] ? 'Lengkap' : ($row['average'] === null ? 'Belum ada nilai' : 'Sebagian'), $adjustments,
            ];
        });

        return [
            'name' => $number.' '.$semester.' '.$period->type->label(),
            'caption' => $class->name.' · '.$period->name.' · '.$period->academicYear->name.' '.$semester,
            'headers' => [
                'No.', 'NIS', 'NISN', 'Nama siswa', ...$subjects->pluck('subject.name')->all(),
                'Rata-rata', 'Status penilaian', 'Mapel disesuaikan',
            ],
            'widths' => [8, 14, 16, 30, ...array_fill(0, $subjects->count(), 22), 14, 20, 18],
            'frozen_columns' => 4,
            'rows' => $rows->all(),
        ];
    }
}
