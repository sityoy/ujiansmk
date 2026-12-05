<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\AssessmentPeriod;
use App\Models\DailyCheckin;
use App\Models\ExamSession;
use App\Models\Student;
use App\Services\Exams\CoreQuestionBank;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request, CoreQuestionBank $banks): View|RedirectResponse
    {
        if ($request->user()->role->value === 'student') {
            return redirect()->route('student.exams.index');
        }

        return view('dashboard', [
            'user' => $request->user(),
            'questionDeadlines' => $request->user()->role === UserRole::Teacher ? $banks->teacherDeadlines($request->user()->id) : collect(),
            'statistics' => [
                'students' => Student::query()->where('is_active', true)->count(),
                'assessmentPeriods' => AssessmentPeriod::query()->count(),
                'examSessions' => ExamSession::query()->count(),
                'checkinsToday' => DailyCheckin::query()
                    ->whereDate('attendance_date', now()->toDateString())
                    ->count(),
            ],
        ]);
    }
}
