<?php

namespace App\Support;

use App\Enums\SessionKind;
use App\Enums\SessionStatus;
use App\Models\AcademicYear;
use App\Models\AssessmentPeriod;
use App\Models\AssessmentSubject;
use App\Models\ExamSession;
use App\Models\SchoolClass;
use App\Models\Subject;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

final class ExamSessionFilters
{
    public const SECTIONS = [
        'regular' => 'Reguler',
        'subject' => 'Susulan Khusus',
        'required' => 'Wajib Susulan',
        'unclassified' => 'Susulan belum ditentukan',
    ];

    public const WEEKDAYS = [1 => 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];

    public static function rules(): array
    {
        return [
            'academic_year_id' => 'nullable|integer|min:1',
            'session_period_id' => 'nullable|integer|min:1',
            'session_class_id' => 'nullable|integer|min:1',
            'session_subject_id' => 'nullable|integer|min:1',
            'session_id' => 'nullable|integer|min:1',
            'session_kind' => ['nullable', Rule::enum(SessionKind::class)],
            'schedule_section' => ['nullable', Rule::in(array_keys(self::SECTIONS))],
            'session_search' => 'nullable|string|max:255',
            'date' => 'nullable|date_format:Y-m-d',
            'month' => 'nullable|integer|between:1,12',
            'year' => 'nullable|integer|between:2000,2200',
            'weekday' => 'nullable|integer|between:1,7',
            'status' => ['nullable', Rule::enum(SessionStatus::class)],
        ];
    }

    public static function subjects(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['academic_year_id'] ?? null, fn (Builder $q, $year) => $q
                ->whereHas('assessmentPeriod', fn (Builder $period) => $period->where('academic_year_id', $year)))
            ->when($filters['session_period_id'] ?? null, fn (Builder $q, $period) => $q->where('assessment_period_id', $period))
            ->when($filters['session_class_id'] ?? null, fn (Builder $q, $class) => $q->where('school_class_id', $class))
            ->when($filters['session_subject_id'] ?? null, fn (Builder $q, $subject) => $q->where('subject_id', $subject))
            ->when(trim($filters['session_search'] ?? ''), fn (Builder $q, $search) => $q
                ->whereHas('subject', fn (Builder $subject) => $subject->where(fn (Builder $matches) => $matches
                    ->where('name', 'like', '%'.$search.'%')->orWhere('code', 'like', '%'.$search.'%'))));
    }

    public static function sessions(Builder $query, array $filters): Builder
    {
        $section = $filters['schedule_section'] ?? null;
        $subjectFilters = Arr::only($filters, ['academic_year_id', 'session_period_id', 'session_class_id', 'session_subject_id', 'session_search']);
        $query->when(array_filter($subjectFilters), fn (Builder $q) => $q
            ->whereHas('assessmentSubject', fn (Builder $subject) => self::subjects($subject, $subjectFilters)))
            ->when($filters['session_id'] ?? null, fn (Builder $q, $id) => $q->whereKey($id))
            ->when($section, fn (Builder $q) => $q
                ->where('exam_sessions.kind', $section === 'regular' ? SessionKind::Regular : SessionKind::Makeup)
                ->when(in_array($section, ['subject', 'required'], true), fn (Builder $q) => $q->where('exam_sessions.makeup_mode', $section))
                ->when($section === 'unclassified', fn (Builder $q) => $q->whereNull('exam_sessions.makeup_mode')),
                fn (Builder $q) => $q->when($filters['session_kind'] ?? null, fn (Builder $q, $kind) => $q->where('exam_sessions.kind', $kind)))
            ->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->where('exam_sessions.status', $status));

        if (isset($filters['date'])) {
            $day = Carbon::createFromFormat('!Y-m-d', $filters['date'], ExamSchedule::TIMEZONE);

            return $query->where('exam_sessions.starts_at', '>=', $day)
                ->where('exam_sessions.starts_at', '<', $day->copy()->addDay());
        }
        if (isset($filters['year'])) {
            $start = Carbon::create((int) $filters['year'], (int) ($filters['month'] ?? 1), 1, 0, 0, 0, ExamSchedule::TIMEZONE);
            $end = isset($filters['month']) ? $start->copy()->addMonth() : $start->copy()->addYear();
            $query->where('exam_sessions.starts_at', '>=', $start)->where('exam_sessions.starts_at', '<', $end);
        } elseif (isset($filters['month'])) {
            $query->whereMonth('exam_sessions.starts_at', $filters['month']);
        }
        if (isset($filters['weekday'])) {
            $weekday = match ($query->getModel()->getConnection()->getDriverName()) {
                'sqlite' => "(CAST(strftime('%w', exam_sessions.starts_at) AS INTEGER) + 6) % 7 + 1",
                'pgsql' => 'EXTRACT(ISODOW FROM exam_sessions.starts_at)',
                'sqlsrv' => "((DATEDIFF(day, '19000101', exam_sessions.starts_at) % 7 + 7) % 7) + 1",
                default => 'WEEKDAY(exam_sessions.starts_at) + 1',
            };
            $query->whereRaw("($weekday) = ?", [(int) $filters['weekday']]);
        }

        return $query;
    }

    public static function options(array $filters, Builder $allowedSessions): array
    {
        $yearId = $filters['academic_year_id'] ?? null;
        $scope = fn (Builder $q) => $q->when($yearId, fn (Builder $items) => $items->where('academic_year_id', $yearId));
        $specificSession = $allowedSessions->clone();
        $visibleSubjects = self::subjects(AssessmentSubject::query(), Arr::except($filters, ['session_subject_id']))
            ->whereIn('id', $allowedSessions->clone()->select('assessment_subject_id'))->select('subject_id');
        self::sessions($specificSession, Arr::except($filters, ['session_id']))->select('exam_sessions.id');

        return [
            'years' => AcademicYear::query()->orderByDesc('starts_on')->get(['id', 'name']),
            'periods' => $scope(AssessmentPeriod::query())->with('academicYear:id,name')->orderByDesc('starts_on')->get(),
            'classes' => $scope(SchoolClass::query())->with('academicYear:id,name')->orderBy('name')->get(),
            'subjects' => Subject::query()->whereIn('id', $visibleSubjects)->orderBy('name')->get(['id', 'name', 'code']),
            'sessions' => ExamSession::query()->whereIn('id', $specificSession)
                ->with(['assessmentSubject.subject:id,name', 'assessmentSubject.schoolClass:id,name'])
                ->latest('starts_at')->limit(150)->get(),
        ];
    }
}
