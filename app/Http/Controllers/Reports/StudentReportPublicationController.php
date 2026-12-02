<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\AssessmentPeriod;
use App\Models\SchoolClass;
use App\Models\SchoolProfile;
use App\Models\Student;
use App\Models\StudentReportPublication;
use App\Services\Reports\ExamReportGrades;
use App\Services\Reports\MidtermReportAccess;
use App\Services\Reports\ReportCardComplements;
use App\Services\Reports\ReportCardDocument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StudentReportPublicationController extends Controller
{
    public function update(
        Request $request,
        AssessmentPeriod $assessmentPeriod,
        SchoolClass $schoolClass,
        Student $student,
        MidtermReportAccess $access,
        ExamReportGrades $grades,
        ReportCardComplements $complements,
    ): RedirectResponse {
        abort_unless($access->canRecordAttendance($request->user(), $schoolClass), 403);
        abort_unless($assessmentPeriod->academic_year_id === $schoolClass->academic_year_id, 404);
        $data = $request->validate(['visible' => 'required|boolean']);

        DB::transaction(function () use ($request, $assessmentPeriod, $schoolClass, $student, $access, $grades, $complements, $data): void {
            $period = AssessmentPeriod::query()->lockForUpdate()->findOrFail($assessmentPeriod->id);
            $class = SchoolClass::query()->lockForUpdate()->findOrFail($schoolClass->id);
            abort_unless($access->canRecordAttendance($request->user(), $class), 403);
            abort_unless($period->academic_year_id === $class->academic_year_id, 404);
            $student = $class->students()->where('is_active', true)->lockForUpdate()->findOrFail($student->id);
            $key = ['assessment_period_id' => $period->id, 'student_id' => $student->id];
            if (! $data['visible']) {
                StudentReportPublication::query()->where($key)->where('school_class_id', $class->id)
                    ->update(['published_at' => null]);

                return;
            }

            $report = $grades->build($period, $class, studentId: $student->id);
            $row = $report['rows']->sole();
            if (! $row['complete']) {
                throw ValidationException::withMessages(['visible' => 'Lengkapi nilai semua mata pelajaran sebelum menerbitkan rapor '.$student->full_name.'.']);
            }
            $school = SchoolProfile::query()->first();
            $snapshot = ReportCardDocument::make(
                $period, $class, $school, $report['subjects'], $row, $complements->forStudents($period, collect([$student->id]))->get($student->id),
            );
            StudentReportPublication::query()->updateOrCreate($key, [
                'school_class_id' => $class->id,
                'snapshot' => $snapshot,
                'published_at' => now(),
                'published_by_user_id' => $request->user()->id,
            ]);
        }, 3);

        return back()->with('status', $data['visible'] ? 'Rapor diterbitkan untuk siswa.' : 'Rapor disembunyikan dari siswa.');
    }

    public function index(Request $request): Response
    {
        $publications = $this->visibleToStudent($request)->with('assessmentPeriod.academicYear')
            ->latest('published_at')->paginate(15, ['id', 'assessment_period_id', 'published_at']);

        return response()->view('reports.student.index', compact('publications'))->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $publication): Response
    {
        $published = $this->visibleToStudent($request)->with(['assessmentPeriod', 'schoolClass'])->findOrFail($publication);
        $report = $published->snapshot + [
            'semester' => $published->assessmentPeriod->semester === \App\Enums\Semester::Odd ? 'Ganjil' : 'Genap',
            'phase' => ReportCardDocument::phase((int) $published->schoolClass->grade_level),
        ];
        $school = SchoolProfile::query()->first();

        return response()->view('reports.student.show', [
            'report' => $report,
            'school' => $school,
            'letterhead' => ReportCardDocument::letterhead($school),
            'schoolLogo' => SchoolProfile::logoUrl($school),
            'footers' => [ReportCardDocument::printFooter($report['class'], $report['name'], $report['student_number'])],
        ])->header('Cache-Control', 'private, no-store');
    }

    private function visibleToStudent(Request $request): Builder
    {
        $student = $request->user()->student;
        abort_unless($student?->is_active, 403);

        return StudentReportPublication::query()->where('student_id', $student->id)->whereNotNull('published_at');
    }
}
