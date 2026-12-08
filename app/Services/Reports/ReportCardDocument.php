<?php

namespace App\Services\Reports;

use App\Enums\Semester;
use App\Models\AssessmentPeriod;
use App\Models\SchoolClass;
use App\Models\SchoolProfile;
use Illuminate\Support\Str;

class ReportCardDocument
{
    public static function letterhead(?SchoolProfile $school): ?string
    {
        return $school?->letterhead_path ? SchoolProfile::letterheadData($school) : null;
    }

    public static function printFooter(string $class, string $name, ?string $nis): string
    {
        $label = Str::limit(Str::squish(implode(' · ', array_filter([$class, $name, $nis]))), 52);

        // CSS escapes keep names and school data inside the page margin string.
        return implode('', array_map(fn (string $character) => '\\'.dechex(mb_ord($character)).' ', mb_str_split($label)));
    }

    public static function phase(int $grade): ?string
    {
        return match ($grade) {
            10 => 'E',
            11, 12, 13 => 'F',
            default => null,
        };
    }

    public static function make(AssessmentPeriod $period, SchoolClass $class, ?SchoolProfile $school, iterable $subjects, array $row, array $complements): array
    {
        $student = $row['student'];

        return [
            'name' => $student->full_name,
            'student_number' => $student->student_number,
            'nisn' => $student->nisn,
            'class' => $class->name,
            'phase' => self::phase((int) $class->grade_level),
            'homeroom' => $class->homeroomTeacher?->name,
            'school_name' => $school?->name,
            'school_address' => $school?->address,
            'principal' => $school?->principal_name,
            'period' => $period->name,
            'type' => $period->type->label(),
            'year' => $period->academicYear->name,
            'semester' => $period->semester === Semester::Odd ? 'Ganjil' : 'Genap',
            'place' => $period->report_place ?: $school?->city,
            'date' => ($period->report_date ?? now())->locale('id')->translatedFormat('d F Y'),
            'average' => $row['average'],
            'complete' => $row['complete'],
            'scored_subjects' => $row['scored_subjects'],
            'subject_count' => $row['subject_count'],
            'subjects' => collect($subjects)->map(fn ($subject) => [
                'name' => $subject->subject->name,
                'group' => $subject->report_group ?: 'Umum',
                'score' => $row['grades'][$subject->id]['final'],
                'description' => $row['grades'][$subject->id]['competency_description'],
            ])->all(),
            ...$complements,
        ];
    }
}
