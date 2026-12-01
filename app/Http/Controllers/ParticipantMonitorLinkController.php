<?php

namespace App\Http\Controllers;

use App\Enums\SessionStatus;
use App\Models\AcademicYear;
use App\Models\ExamAssignment;
use App\Models\ExamAttemptReset;
use App\Models\SecurityIncident;
use App\Models\ExamSession;
use App\Models\SchoolProfile;
use App\Services\Exams\ExamSecurityService;
use App\Support\ExamSchedule;
use App\Support\TablePagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;

class ParticipantMonitorLinkController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $filters = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'history' => ['sometimes', 'accepted'],
        ]);
        $year = isset($filters['academic_year_id'])
            ? AcademicYear::findOrFail($filters['academic_year_id'])
            : AcademicYear::query()->orderByDesc('is_active')->orderByDesc('starts_on')->first();

        if (! $year) {
            return redirect()->to(route('operations.index').'#tautan-pemantauan')
                ->withErrors(['academic_year_id' => 'Tambahkan tahun ajaran sebelum membuat tautan pemantauan.']);
        }

        $expiresAt = now(ExamSchedule::TIMEZONE)->addDays(7);

        return redirect()->to(route('operations.index', Arr::only($filters, ['academic_year_id'])).'#tautan-pemantauan')->with('participantMonitorLink', [
            'url' => URL::temporarySignedRoute('participant-monitor.show', $expiresAt, ['academicYear' => $year, ...Arr::only($filters, ['history'])]),
            'year' => $year->name,
            'includes_history' => isset($filters['history']),
            'expires' => $expiresAt->format('d/m/Y H:i').' WIB',
        ]);
    }

    public function show(Request $request, AcademicYear $academicYear): Response
    {
        $validator = Validator::make($request->query(), [
            'subject_id' => ['nullable', 'integer', 'min:1'],
            'class_id' => ['nullable', 'integer', 'min:1'],
            'class_scope' => ['nullable', 'string', 'max:30', 'regex:/^(?:grade:(?:[1-9]|1[0-2])|class:[1-9][0-9]{0,17})$/'],
            'room' => ['nullable', 'string', 'max:100'],
            'q' => ['nullable', 'string', 'max:100'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        abort_if($validator->fails(), 422, 'Filter pemantauan tidak valid.');
        $filters = $validator->validated();
        $classId = $filters['class_id'] ?? null;
        $grade = null;
        if (isset($filters['class_scope'])) {
            [$scope, $id] = explode(':', $filters['class_scope'], 2);
            $classId = $scope === 'class' ? (int) $id : null;
            $grade = $scope === 'grade' ? (int) $id : null;
        }
        $classScope = $classId ? 'class:'.$classId : ($grade ? 'grade:'.$grade : '');
        $includeHistory = $request->query('history') === '1';

        $sessions = ExamSession::query()
            ->whereIn('exam_sessions.status', [SessionStatus::Published, SessionStatus::Active, SessionStatus::Closed])
            ->whereHas('assessmentSubject.assessmentPeriod', fn (Builder $periods) => $periods->where('academic_year_id', $academicYear->id));

        $options = (clone $sessions)->toBase()
            ->join('assessment_subjects', 'assessment_subjects.id', '=', 'exam_sessions.assessment_subject_id')
            ->join('subjects', 'subjects.id', '=', 'assessment_subjects.subject_id')
            ->join('school_classes', 'school_classes.id', '=', 'assessment_subjects.school_class_id')
            ->selectRaw('DATE(exam_sessions.starts_at) as schedule_day')
            ->distinct()->addSelect('subjects.id as subject_id', 'subjects.name as subject_name',
                'school_classes.id as class_id', 'school_classes.name as class_name', 'school_classes.grade_level')
            ->get();
        $date = $filters['date'] ?? null;
        $dateOptions = $options->pluck('schedule_day')->unique()->sort()->mapWithKeys(
            fn (string $day) => [$day => Carbon::parse($day)->locale('id')->isoFormat('dddd, D MMMM YYYY')],
        );
        if ($date && ! isset($dateOptions[$date])) {
            $dateOptions[$date] = Carbon::parse($date)->locale('id')->isoFormat('dddd, D MMMM YYYY');
        }
        $dayOptions = $date ? $options->where('schedule_day', $date) : $options;
        $subjectOptions = $dayOptions->filter(fn ($option) => (! $classId || (int) $option->class_id === (int) $classId)
            && (! $grade || (int) $option->grade_level === (int) $grade));
        $roomName = "COALESCE(NULLIF(TRIM(monitor_room.room_name), ''), NULLIF(TRIM(exam_sessions.room_name), ''), NULLIF(TRIM(students.room_name), ''))";
        $columns = [
            'students.full_name as participant_name', 'school_classes.name as class_name', 'subjects.name as subject_name',
            'exam_sessions.starts_at', 'exam_sessions.ends_at', 'exam_assignments.status as assignment_status',
            'monitor_attempt.status as attempt_status',
        ];
        if ($includeHistory) {
            array_push($columns, 'exam_assignments.id as assignment_id', 'monitor_attempt.id as attempt_id',
                'exam_assignments.assigned_at', 'monitor_attempt.started_at', 'monitor_attempt.submitted_at',
                'monitor_attempt.violation_count', 'monitor_attempt.security_locked_at', 'monitor_attempt.security_enabled');
        }

        $roster = ExamAssignment::query()->visibleInRoster()
            ->whereIn('exam_assignments.exam_session_id', $sessions->select('exam_sessions.id'))
            ->join('students', 'students.id', '=', 'exam_assignments.student_id')
            ->join('exam_sessions', 'exam_sessions.id', '=', 'exam_assignments.exam_session_id')
            ->join('assessment_subjects', 'assessment_subjects.id', '=', 'exam_sessions.assessment_subject_id')
            ->join('school_classes', 'school_classes.id', '=', 'assessment_subjects.school_class_id')
            ->join('subjects', 'subjects.id', '=', 'assessment_subjects.subject_id')
            ->leftJoin('student_exam_rooms as monitor_room', fn ($join) => $join
                ->on('monitor_room.student_id', '=', 'exam_assignments.student_id')
                ->on('monitor_room.assessment_period_id', '=', 'assessment_subjects.assessment_period_id'))
            ->when($date, fn (Builder $query, string $day) => $query
                ->where('exam_sessions.starts_at', '>=', $day.' 00:00:00')
                ->where('exam_sessions.starts_at', '<', Carbon::parse($day)->addDay()->toDateTimeString()))
            ->when($filters['subject_id'] ?? null, fn (Builder $query, $id) => $query->where('subjects.id', $id))
            ->when($classId, fn (Builder $query, $id) => $query->where('school_classes.id', $id))
            ->when($grade, fn (Builder $query, $level) => $query->where('school_classes.grade_level', $level));
        $rooms = (clone $roster)->toBase()->whereRaw("{$roomName} IS NOT NULL")
            ->selectRaw("{$roomName} as room_name")->distinct()->get()->pluck('room_name');

        $participants = $roster
            ->leftJoin('exam_attempts as monitor_attempt', 'monitor_attempt.exam_assignment_id', '=', 'exam_assignments.id')
            ->when(isset($filters['room']), fn (Builder $query) => $query->whereRaw("{$roomName} = ?", [$filters['room']]))
            ->when(isset($filters['q']), fn (Builder $query) => $query->where('students.full_name', 'like', '%'.$filters['q'].'%'))
            ->orderByDesc('exam_sessions.starts_at')->orderBy('school_classes.name')
            ->orderBy('students.full_name')->orderBy('exam_assignments.id')
            ->select($columns)->selectRaw("{$roomName} as room_name")->paginateForDisplay()->fragment('participant-list');

        $link = $request->only('expires', 'history', 'signature');
        $path = route('participant-monitor.show', $academicYear);

        return response()->view('operations.shared-monitor', [
            'year' => $academicYear,
            'school' => SchoolProfile::query()->first(),
            'participants' => $participants,
            'pageSizes' => TablePagination::OPTIONS,
            'pageSize' => TablePagination::selected(),
            'subjects' => $subjectOptions->unique('subject_id')->sortBy('subject_name', SORT_NATURAL | SORT_FLAG_CASE)->pluck('subject_name', 'subject_id'),
            'selectedSubject' => $options->firstWhere('subject_id', $filters['subject_id'] ?? null)?->subject_name,
            'classes' => $options->unique('class_id')->sortBy('class_name', SORT_NATURAL | SORT_FLAG_CASE)->groupBy('grade_level')->sortKeys(),
            'dates' => $dateOptions,
            'rooms' => $rooms->when(isset($filters['room']), fn (Collection $rooms) => $rooms->push($filters['room']))
                ->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE),
            'classScope' => $classScope,
            'includeHistory' => $includeHistory,
            'history' => $includeHistory ? $this->incidentHistory($participants->getCollection()) : [],
            'violationLimit' => ExamSecurityService::LIMIT,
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

    private function incidentHistory(Collection $participants): array
    {
        $categories = [...ExamSecurityService::CLIENT_CATEGORIES, 'supervisor_resume', 'supervisor_reset', 'supervisor_submit', 'supervisor_restart'];
        $active = SecurityIncident::query()->whereIntegerInRaw('exam_attempt_id', $participants->pluck('attempt_id')->filter()->all())
            ->whereIn('category', $categories)->orderBy('occurred_at')->orderBy('id')
            ->get(['exam_attempt_id', 'category', 'occurred_at', 'details'])->groupBy('exam_attempt_id');
        $archived = ExamAttemptReset::query()->whereIntegerInRaw('exam_assignment_id', $participants->pluck('assignment_id')->all())
            ->select('exam_assignment_id', 'created_at')->addSelect('snapshot->security_incidents as incidents')
            ->withCasts(['incidents' => 'array'])->orderBy('id')->get()->groupBy('exam_assignment_id');

        return $participants->mapWithKeys(function ($participant) use ($active, $archived, $categories): array {
            $incidents = collect($archived->get($participant->assignment_id, []))->flatMap(fn (ExamAttemptReset $reset) => [
                ...($reset->incidents ?? []),
                ['category' => 'supervisor_restart', 'occurred_at' => $reset->created_at],
            ])->concat($active->get($participant->attempt_id, []));
            $public = $incidents->filter(fn ($entry) => in_array(data_get($entry, 'category'), $categories, true))
                ->map(function ($entry): array {
                    $counted = data_get($entry, 'details.counted');

                    return [
                        'category' => data_get($entry, 'category'),
                        'occurred_at' => data_get($entry, 'occurred_at'),
                        'details' => is_bool($counted) ? ['counted' => $counted] : [],
                    ];
                });

            return [$participant->assignment_id => $public];
        })->all();
    }
}
