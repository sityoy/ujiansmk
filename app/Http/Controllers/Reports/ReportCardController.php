<?php

namespace App\Http\Controllers\Reports;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AssessmentPeriod;
use App\Models\SchoolClass;
use App\Models\SchoolProfile;
use App\Models\Student;
use App\Models\StudentReportProfile;
use App\Models\StudentReportPublication;
use App\Services\Reports\ExamReportGrades;
use App\Services\Reports\MidtermReportAccess;
use App\Services\Reports\ReportCardComplements;
use App\Services\Reports\ReportCardDocument;
use App\Services\Reports\ReportLedger;
use App\Services\Reports\ReportPrintOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportCardController extends Controller
{
    public function __construct(private MidtermReportAccess $access) {}

    public function settings(Request $request, AssessmentPeriod $assessmentPeriod, SchoolClass $schoolClass, ReportLedger $ledger): Response|RedirectResponse
    {
        $this->authorizeClass($request, $assessmentPeriod, $schoolClass);
        $input = $request->validate([
            'document' => 'nullable|in:grades,complement,ledger',
            'class_id' => 'nullable|integer|min:1',
            'student_id' => 'nullable|integer|min:1',
            ...ReportPrintOptions::rules(),
        ]);
        $document = $input['document'] ?? 'grades';
        $user = $request->user();
        $classes = SchoolClass::query()->where('academic_year_id', $assessmentPeriod->academic_year_id)
            ->when($document !== 'complement', fn (Builder $query) => $query
                ->whereHas('assessmentSubjects', fn (Builder $subjects) => $subjects->where('assessment_period_id', $assessmentPeriod->id)))
            ->when($user->role === UserRole::Teacher, fn (Builder $query) => $query->where('homeroom_teacher_user_id', $user->id))
            ->get()->sortBy('name', SORT_NATURAL)->values();

        $classId = (int) ($input['class_id'] ?? $schoolClass->id);
        if ($classId !== $schoolClass->id) {
            abort_unless($classes->contains('id', $classId), 404);

            return redirect()->route('reports.exam-report.print-settings', [
                $assessmentPeriod, $classId, 'document' => $document,
                ...array_intersect_key($input, ReportPrintOptions::DEFAULTS),
            ]);
        }

        $students = $schoolClass->students()->when($document === 'grades', fn (Builder $query) => $query->where('is_active', true))
            ->orderBy('full_name')->orderBy('id')->get(['id', 'full_name', 'student_number']);
        $studentId = (int) ($input['student_id'] ?? 0);
        abort_if($studentId && ! $students->contains('id', $studentId), 404);

        return response()->view('reports.exam-report.print-settings', [
            'period' => $assessmentPeriod, 'class' => $schoolClass, 'classes' => $classes,
            'students' => $students, 'studentId' => $studentId, 'document' => $document,
            'options' => ReportPrintOptions::resolve($input),
            'ledgerPeriods' => $document === 'ledger' ? $ledger->periods($schoolClass) : collect(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function print(
        Request $request,
        AssessmentPeriod $assessmentPeriod,
        SchoolClass $schoolClass,
        ExamReportGrades $grades,
        ReportCardComplements $complements,
        ?Student $student = null,
    ): Response {
        $this->authorizeClass($request, $assessmentPeriod, $schoolClass);
        $input = $request->validate([
            'document' => 'nullable|in:grades,complement',
            'student_id' => 'nullable|integer|min:1',
            ...ReportPrintOptions::rules(),
        ]);
        $document = $input['document'] ?? 'grades';
        $studentId = $student?->id ?? (isset($input['student_id']) ? (int) $input['student_id'] : null);
        $school = SchoolProfile::query()->first();

        $data = [
            'period' => $assessmentPeriod, 'class' => $schoolClass, 'school' => $school,
            'document' => $document, 'options' => ReportPrintOptions::resolve($input), 'studentId' => $studentId,
            'schoolLogo' => SchoolProfile::logoUrl($school),
        ];
        if ($document === 'complement') {
            $students = $schoolClass->students()->when($studentId, fn (Builder $query) => $query->whereKey($studentId))
                ->with('reportProfile')->orderBy('full_name')->orderBy('id')->get();
            abort_if($studentId && $students->isEmpty(), 404);
            $data['students'] = $students;
            $data['footers'] = $students->map(fn (Student $student) => ReportCardDocument::printFooter($schoolClass->name, $student->full_name, $student->student_number));
        } else {
            $report = $grades->build($assessmentPeriod, $schoolClass->load('homeroomTeacher'), studentId: $studentId);
            $details = $complements->forStudents($assessmentPeriod, $report['rows']->pluck('student.id'));
            $data['reports'] = $report['rows']->map(fn (array $row) => ReportCardDocument::make(
                $assessmentPeriod, $schoolClass, $school, $report['subjects'], $row, $details->get($row['student']->id),
            ));
            $data['letterhead'] = ReportCardDocument::letterhead($school);
            $data['footers'] = $data['reports']->map(fn (array $row) => ReportCardDocument::printFooter($row['class'], $row['name'], $row['student_number']));
        }

        return response()->view('reports.exam-report.print', $data)->header('Cache-Control', 'private, no-store');
    }

    public function ledger(Request $request, AssessmentPeriod $assessmentPeriod, SchoolClass $schoolClass, ReportLedger $ledger): BinaryFileResponse
    {
        $this->authorizeClass($request, $assessmentPeriod, $schoolClass);
        $range = $request->validate(['range' => 'nullable|in:semester,all'])['range'] ?? 'semester';
        $periods = $ledger->periods($schoolClass);
        abort_unless($periods->contains('id', $assessmentPeriod->id), 404);
        if ($range === 'semester') {
            $periods = $periods->where('id', $assessmentPeriod->id);
        }

        $suffix = $range === 'all' ? 'semua-semester' : Str::slug($assessmentPeriod->code);
        $filename = 'leger-rapor-'.Str::slug($schoolClass->name.'-'.$assessmentPeriod->academicYear->name).'-'.$suffix.'.xlsx';

        return response()->download($ledger->export($schoolClass, $periods), $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ])->setPrivate()->deleteFileAfterSend();
    }

    public function students(Request $request, AssessmentPeriod $assessmentPeriod, SchoolClass $schoolClass): Response
    {
        $this->authorizeClass($request, $assessmentPeriod, $schoolClass);
        $search = $request->validate(['q' => 'nullable|string|max:100'])['q'] ?? '';
        $students = $schoolClass->students()->withExists('reportProfile')
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $match) => $match
                ->whereLike('full_name', '%'.$search.'%')->orWhereLike('student_number', '%'.$search.'%')->orWhereLike('nisn', '%'.$search.'%')))
            ->orderBy('full_name')->orderBy('id')->paginateForDisplay()->withQueryString();

        return response()->view('reports.exam-report.students', [
            'period' => $assessmentPeriod, 'class' => $schoolClass, 'students' => $students, 'search' => $search,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function archive(Request $request, AssessmentPeriod $assessmentPeriod, SchoolClass $schoolClass, Student $student): Response
    {
        $this->authorizeClass($request, $assessmentPeriod, $schoolClass);
        abort_unless($student->school_class_id === $schoolClass->id, 404);
        $user = $request->user();
        $reports = StudentReportPublication::query()->where('student_id', $student->id)->whereNotNull('published_at')
            ->when($user->role === UserRole::Teacher, fn (Builder $query) => $query
                ->whereHas('schoolClass', fn (Builder $class) => $class->where('homeroom_teacher_user_id', $user->id)))
            ->with('assessmentPeriod')->get()
            ->sortBy(fn (StudentReportPublication $report) => [$report->assessmentPeriod->starts_on, $report->assessment_period_id]);

        return response()->view('reports.exam-report.archive', [
            'period' => $assessmentPeriod, 'class' => $schoolClass, 'student' => $student, 'reports' => $reports,
            'school' => SchoolProfile::query()->first(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function profile(Request $request, AssessmentPeriod $assessmentPeriod, SchoolClass $schoolClass, Student $student): Response
    {
        $this->authorizeClass($request, $assessmentPeriod, $schoolClass);
        abort_unless($student->school_class_id === $schoolClass->id, 404);

        return response()->view('reports.exam-report.profile', [
            'period' => $assessmentPeriod, 'class' => $schoolClass, 'student' => $student,
            'canEdit' => $this->access->canRecordAttendance($request->user(), $schoolClass),
            'details' => $student->reportProfile?->details ?? [],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function updateProfile(Request $request, AssessmentPeriod $assessmentPeriod, SchoolClass $schoolClass, Student $student): RedirectResponse
    {
        $this->authorizeClass($request, $assessmentPeriod, $schoolClass);
        abort_unless($this->access->canRecordAttendance($request->user(), $schoolClass), 403);
        $details = $request->validate(StudentReportProfile::detailRules())['details'];

        DB::transaction(function () use ($request, $assessmentPeriod, $schoolClass, $student, $details): void {
            $class = SchoolClass::query()->lockForUpdate()->findOrFail($schoolClass->id);
            abort_unless($class->academic_year_id === $assessmentPeriod->academic_year_id, 404);
            abort_unless($this->access->canRecordAttendance($request->user(), $class), 403);
            $student = $class->students()->lockForUpdate()->findOrFail($student->id);
            $profile = $student->reportProfile()->firstOrNew();
            $profile->details = $details + ($profile->details ?? []);
            $profile->save();
        }, 3);

        return redirect()->route('reports.exam-report.profile', [$assessmentPeriod, $schoolClass, $student])
            ->with('status', 'Data pelengkap rapor siswa disimpan.');
    }

    private function authorizeClass(Request $request, AssessmentPeriod $period, SchoolClass $class): void
    {
        abort_unless($this->access->canPrint($request->user(), $class), 403);
        abort_unless($period->academic_year_id === $class->academic_year_id, 404);
    }
}
