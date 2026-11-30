<?php

namespace App\Http\Controllers;

use App\Enums\SessionStatus;
use App\Models\AcademicYear;
use App\Models\ExamAssignment;
use App\Models\ExamSession;
use App\Models\SchoolProfile;
use App\Support\ExamSchedule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;

class ParticipantMonitorLinkController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $filters = $request->validate(['academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id']]);
        $year = isset($filters['academic_year_id'])
            ? AcademicYear::findOrFail($filters['academic_year_id'])
            : AcademicYear::query()->orderByDesc('is_active')->orderByDesc('starts_on')->first();

        if (! $year) {
            return redirect()->to(route('operations.index').'#tautan-pemantauan')
                ->withErrors(['academic_year_id' => 'Tambahkan tahun ajaran sebelum membuat tautan pemantauan.']);
        }

        $expiresAt = now(ExamSchedule::TIMEZONE)->addDays(7);

        return redirect()->to(route('operations.index', $filters).'#tautan-pemantauan')->with('participantMonitorLink', [
            'url' => URL::temporarySignedRoute('participant-monitor.show', $expiresAt, ['academicYear' => $year]),
            'year' => $year->name,
            'expires' => $expiresAt->format('d/m/Y H:i').' WIB',
        ]);
    }

    public function show(Request $request, AcademicYear $academicYear): Response
    {
        $validator = Validator::make($request->query(), [
            'subject_id' => ['nullable', 'integer', 'min:1'],
            'class_id' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:100'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        abort_if($validator->fails(), 422, 'Filter pemantauan tidak valid.');
        $filters = $validator->validated();

        $sessions = ExamSession::query()
            ->whereIn('exam_sessions.status', [SessionStatus::Published, SessionStatus::Active, SessionStatus::Closed])
            ->whereHas('assessmentSubject.assessmentPeriod', fn (Builder $periods) => $periods->where('academic_year_id', $academicYear->id));

        $options = (clone $sessions)->toBase()
            ->join('assessment_subjects', 'assessment_subjects.id', '=', 'exam_sessions.assessment_subject_id')
            ->join('subjects', 'subjects.id', '=', 'assessment_subjects.subject_id')
            ->join('school_classes', 'school_classes.id', '=', 'assessment_subjects.school_class_id')
            ->distinct()->get(['subjects.id as subject_id', 'subjects.name as subject_name', 'school_classes.id as class_id', 'school_classes.name as class_name']);

        $participants = ExamAssignment::query()->visibleInRoster()
            ->whereIn('exam_assignments.exam_session_id', $sessions->select('exam_sessions.id'))
            ->join('students', 'students.id', '=', 'exam_assignments.student_id')
            ->join('exam_sessions', 'exam_sessions.id', '=', 'exam_assignments.exam_session_id')
            ->join('assessment_subjects', 'assessment_subjects.id', '=', 'exam_sessions.assessment_subject_id')
            ->join('school_classes', 'school_classes.id', '=', 'assessment_subjects.school_class_id')
            ->join('subjects', 'subjects.id', '=', 'assessment_subjects.subject_id')
            ->leftJoin('exam_attempts as monitor_attempt', 'monitor_attempt.exam_assignment_id', '=', 'exam_assignments.id')
            ->when($filters['date'] ?? null, fn (Builder $query, $date) => $query->whereDate('exam_sessions.starts_at', $date))
            ->when($filters['subject_id'] ?? null, fn (Builder $query, $id) => $query->where('subjects.id', $id))
            ->when($filters['class_id'] ?? null, fn (Builder $query, $id) => $query->where('school_classes.id', $id))
            ->when(isset($filters['q']), fn (Builder $query) => $query->where('students.full_name', 'like', '%'.$filters['q'].'%'))
            ->orderByDesc('exam_sessions.starts_at')->orderBy('school_classes.name')
            ->orderBy('students.full_name')->orderBy('exam_assignments.id')
            ->toBase()->paginate(30, [
                'students.full_name as participant_name', 'school_classes.name as class_name', 'subjects.name as subject_name',
                'exam_sessions.starts_at', 'exam_assignments.status as assignment_status', 'monitor_attempt.status as attempt_status',
            ]);

        $link = $request->only('expires', 'signature');
        $path = route('participant-monitor.show', $academicYear);
        $participants->appends($link + $filters);

        return response()->view('operations.shared-monitor', [
            'year' => $academicYear,
            'school' => SchoolProfile::query()->first(),
            'participants' => $participants,
            'subjects' => $options->unique('subject_id')->sortBy('subject_name', SORT_NATURAL | SORT_FLAG_CASE)->pluck('subject_name', 'subject_id'),
            'classes' => $options->unique('class_id')->sortBy('class_name', SORT_NATURAL | SORT_FLAG_CASE)->pluck('class_name', 'class_id'),
            'filters' => $filters,
            'path' => $path,
            'link' => $link,
            'refreshedAt' => now(ExamSchedule::TIMEZONE)->format('H:i:s'),
        ])->withHeaders([
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
