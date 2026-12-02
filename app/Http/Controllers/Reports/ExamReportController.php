<?php

namespace App\Http\Controllers\Reports;

use App\Enums\AssessmentType;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AssessmentPeriod;
use App\Models\AssessmentSubject;
use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\SchoolProfile;
use App\Models\Student;
use App\Services\Reports\ExamReportGrades;
use App\Services\Reports\ExamReportObjectives;
use App\Services\Reports\MidtermReportAccess;
use App\Services\Reports\MidtermReportService;
use App\Services\Reports\ReportCardComplements;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ExamReportController extends Controller
{
    public function __construct(
        private ExamReportGrades $grades,
        private MidtermReportAccess $access,
        private ExamReportObjectives $objectives,
    ) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'type' => ['nullable', Rule::enum(AssessmentType::class)],
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
        ]);
        $type = $filters['type'] ?? AssessmentType::ASAS->value;
        $year = (int) ($filters['academic_year_id'] ?? 0);
        $user = $request->user();
        $scope = fn (Builder $query) => $query->when($user->role === UserRole::Teacher, fn (Builder $subjects) => $subjects
            ->where(fn (Builder $allowed) => $allowed->where('teacher_user_id', $user->id)
                ->orWhereHas('schoolClass', fn (Builder $class) => $class->where('homeroom_teacher_user_id', $user->id))
                ->orWhereHas('schoolClass.students.extracurriculars', fn (Builder $activity) => $activity
                    ->where('coach_user_id', $user->id)->whereColumn('extracurriculars.academic_year_id', 'school_classes.academic_year_id'))));
        $periods = AssessmentPeriod::query()->where('type', $type)
            ->when($year, fn (Builder $query) => $query->where('academic_year_id', $year))
            ->whereHas('assessmentSubjects', $scope)
            ->with(['academicYear', 'assessmentSubjects' => fn ($query) => $scope($query->getQuery())->with('schoolClass')])
            ->orderByDesc('starts_on')->paginateForDisplay()->withQueryString();

        return view('reports.exam-report.index', [
            'periods' => $periods, 'type' => $type, 'types' => AssessmentType::cases(), 'controls' => $this->grades->controls(),
            'years' => AcademicYear::query()->orderByDesc('name')->get(['id', 'name']), 'year' => $year,
        ]);
    }

    public function show(Request $request, AssessmentPeriod $assessmentPeriod, SchoolClass $schoolClass): Response
    {
        $user = $request->user();
        $canPrint = $this->access->canPrint($user, $schoolClass);
        $teacherId = $canPrint ? null : $user->id;
        $subjectId = $request->validate(['component' => 'nullable|integer|min:1'])['component'] ?? null;
        $report = $this->grades->build($assessmentPeriod, $schoolClass, $teacherId, $subjectId);
        $subjectOptions = $assessmentPeriod->assessmentSubjects()->where('school_class_id', $schoolClass->id)
            ->when($teacherId, fn ($subjects) => $subjects->where('teacher_user_id', $teacherId))
            ->with('subject')->get()->sortBy('subject.name');

        return response()->view('reports.exam-report.show', [
            ...$report, 'subjectOptions' => $subjectOptions, 'subjectId' => $subjectId,
            'learningObjectives' => $subjectId ? $this->objectives->catalog($report['subjects']->first()) : [],
            'canPrint' => $canPrint, 'canConfigure' => $this->grades->canConfigure($user),
            'entryEnabled' => (bool) $this->grades->controls()->get($assessmentPeriod->type->value),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function print(Request $request, AssessmentPeriod $assessmentPeriod, SchoolClass $schoolClass, ReportCardComplements $complements, ?Student $student = null): Response
    {
        abort_unless($this->access->canPrint($request->user(), $schoolClass), 403);
        $report = $this->grades->build($assessmentPeriod, $schoolClass, studentId: $student?->id);
        $school = SchoolProfile::query()->first();

        return response()->view('reports.exam-report.print', [
            ...$report, 'school' => $school, 'letterhead' => SchoolProfile::letterheadData($school),
            'complements' => $complements->forStudents($assessmentPeriod, $report['rows']->pluck('student.id')),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function updateControls(Request $request): RedirectResponse
    {
        abort_unless($request->user()->role === UserRole::SuperAdmin, 403);
        $types = $request->validate([
            'types' => ['required', 'array:ats,aas,aat,uub,other'],
            'types.*' => 'boolean',
        ])['types'];
        DB::transaction(function () use ($types): void {
            foreach (AssessmentType::cases() as $type) {
                if (array_key_exists($type->value, $types)) {
                    DB::table('exam_report_controls')->where('assessment_type', $type->value)
                        ->update(['grade_entry_enabled' => $types[$type->value]]);
                }
            }
        }, 3);

        return back()->with('status', 'Akses pengisian nilai rapor diperbarui.');
    }

    public function updateGroup(Request $request, AssessmentSubject $assessmentSubject): RedirectResponse
    {
        abort_unless($this->grades->canConfigure($request->user()), 403);
        $data = $request->validate(['report_group' => 'nullable|string|max:100']);
        AssessmentSubject::query()->where('assessment_period_id', $assessmentSubject->assessment_period_id)
            ->where('subject_id', $assessmentSubject->subject_id)
            ->update(['report_group' => $data['report_group'] ?? null]);

        return back()->with('status', 'Kelompok mata pelajaran disimpan untuk semua kelas pada periode ini.');
    }

    public function updateObjective(
        Request $request,
        AssessmentSubject $assessmentSubject,
        MidtermReportEntryController $ats,
        MidtermReportService $reports,
    ): RedirectResponse {
        abort_unless($this->access->canManageLearningObjective($request->user(), $assessmentSubject), 403);
        if ($assessmentSubject->assessmentPeriod->type === AssessmentType::ATS) {
            return $ats->updateLearningObjective($request, $assessmentSubject, $this->access, $reports);
        }

        $data = $request->validate(['learning_objective' => 'required|string|max:12000']);
        DB::transaction(function () use ($request, $assessmentSubject, $data): void {
            $period = AssessmentPeriod::query()->lockForUpdate()->findOrFail($assessmentSubject->assessment_period_id);
            $locked = AssessmentSubject::query()->where('assessment_period_id', $period->id)->lockForUpdate()->findOrFail($assessmentSubject->id);
            abort_unless($this->access->canManageLearningObjective($request->user(), $locked), 403);
            $this->objectives->save($locked->setRelation('assessmentPeriod', $period), $data['learning_objective']);
        }, 3);

        return back()->with('status', 'Tujuan pembelajaran disimpan.');
    }

    public function updateGrade(Request $request, AssessmentSubject $assessmentSubject, Student $student): RedirectResponse
    {
        $data = $request->validate([
            'action' => 'required|in:adjust,restore',
            'score' => 'exclude_if:action,restore|required|numeric|between:0,100',
            'description' => 'exclude_if:action,restore|nullable|string|max:1500',
            'competencies_present' => 'exclude_if:action,restore|sometimes|boolean',
            'optimal_objectives' => 'exclude_if:action,restore|sometimes|list|max:30',
            'optimal_objectives.*' => ['string', 'distinct', 'regex:/^[a-f0-9]{64}$/'],
            'support_objectives' => 'exclude_if:action,restore|sometimes|list|max:30',
            'support_objectives.*' => ['string', 'distinct', 'regex:/^[a-f0-9]{64}$/'],
            'reason' => 'required|string|max:500',
        ]);
        $this->grades->adjust($assessmentSubject, $student, $request->user(), $data);

        return back()->with('status', 'Nilai rapor disimpan.');
    }

    public function history(Request $request, AssessmentSubject $assessmentSubject, Student $student): Response
    {
        $assessmentSubject->loadMissing(['schoolClass', 'subject']);
        abort_unless($student->school_class_id === $assessmentSubject->school_class_id, 404);
        abort_unless($this->access->canPrint($request->user(), $assessmentSubject->schoolClass)
            || $this->access->canManageLearningObjective($request->user(), $assessmentSubject), 403);
        $changes = DB::table('exam_report_grade_changes')
            ->where('assessment_subject_id', $assessmentSubject->id)->where('student_id', $student->id)
            ->orderByDesc('id')->paginate(20);

        return response()->view('reports.exam-report.history', compact('assessmentSubject', 'student', 'changes'))
            ->header('Cache-Control', 'private, no-store');
    }
}
