<?php

namespace Tests\Feature;

use App\Enums\AssessmentType;
use App\Enums\AssignmentStatus;
use App\Enums\CheckinMethod;
use App\Enums\CheckinStatus;
use App\Enums\PeriodStatus;
use App\Enums\Semester;
use App\Enums\SessionKind;
use App\Enums\SessionStatus;
use App\Enums\UserRole;
use App\Models\AcademicYear;
use App\Models\AssessmentPeriod;
use App\Models\AssessmentSubject;
use App\Models\Campus;
use App\Models\DailyCheckin;
use App\Models\ExamAssignment;
use App\Models\ExamSession;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\Exams\ExamAttemptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StudentRosterPeriodTest extends TestCase
{
    use RefreshDatabase;

    public function test_roster_uses_exam_assignments_in_the_selected_period(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->create(['role' => UserRole::SuperAdmin]));
        $year = AcademicYear::create([
            'name' => '2026/2027', 'starts_on' => '2026-07-01', 'ends_on' => '2027-06-30', 'is_active' => true,
        ]);
        $class = SchoolClass::create(['academic_year_id' => $year->id, 'name' => 'X-1', 'grade_level' => 10]);
        $subject = Subject::create(['code' => 'INF', 'name' => 'Informatika', 'is_active' => true]);
        $campus = Campus::create([
            'name' => 'Sekolah', 'latitude' => -6.2, 'longitude' => 106.8,
            'radius_meters' => 100, 'max_accuracy_meters' => 50, 'is_active' => true,
        ]);
        $teacher = User::factory()->create(['role' => UserRole::Teacher]);
        $sessionA = $this->sessionForPeriod('A', $year, $class, $subject, $campus, $teacher);
        $sessionB = $this->sessionForPeriod('B', $year, $class, $subject, $campus, $teacher);
        $studentA = $this->student($class, '101', 'Siswa A');
        $studentB = $this->student($class, '102', 'Siswa B');
        $studentBoth = $this->student($class, '103', 'Siswa Dua Periode');
        $studentWrongSession = $this->student($class, '104', 'Siswa Sesi Salah');
        $studentCancelled = $this->student($class, '105', 'Siswa Dibatalkan');

        $this->assign($studentA, $sessionA);
        $this->assign($studentB, $sessionB);
        $this->assign($studentBoth, $sessionA);
        $this->assign($studentBoth, $sessionB);
        $this->assign($studentCancelled, $sessionB)->update(['status' => AssignmentStatus::Cancelled]);
        $assignment = $this->assign($studentWrongSession, $sessionA);
        $assignment->update(['exam_session_id' => $sessionB->id]);

        $this->get(route('academic.index', ['room_period_id' => $sessionA->assessmentSubject->assessment_period_id]))
            ->assertOk()->assertViewHas('students', fn ($students): bool =>
                $students->getCollection()->modelKeys() === [$studentA->id, $studentBoth->id]);
        $this->get(route('academic.index', ['room_period_id' => $sessionB->assessmentSubject->assessment_period_id]))
            ->assertOk()->assertViewHas('students', fn ($students): bool =>
                $students->getCollection()->modelKeys() === [$studentB->id, $studentBoth->id]);
        $this->get(route('academic.index'))->assertOk()
            ->assertViewHas('students', fn ($students): bool => $students->total() === 5);

        $checkin = DailyCheckin::create([
            'student_id' => $studentWrongSession->id, 'campus_id' => $campus->id,
            'attendance_date' => now()->toDateString(), 'method' => CheckinMethod::Manual,
            'status' => CheckinStatus::Verified, 'verified_at' => now(),
            'latitude' => -6.2, 'longitude' => 106.8, 'accuracy_meters' => 5, 'distance_meters' => 0,
        ]);
        try {
            app(ExamAttemptService::class)->start($assignment, $checkin, str_repeat('a', 64), null, null);
            $this->fail('Ujian dengan sesi dari periode berbeda berhasil dimulai.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['Sesi ujian tidak sesuai dengan periode dan mapel penugasan siswa.'],
                $exception->errors()['exam'],
            );
        }
        $this->assertDatabaseCount('exam_attempts', 0);
    }

    public function test_new_and_existing_students_can_register_for_one_period_without_leaking_to_another(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->create(['role' => UserRole::SuperAdmin]));
        $year = AcademicYear::create([
            'name' => '2026/2027', 'starts_on' => '2026-07-01', 'ends_on' => '2027-06-30', 'is_active' => true,
        ]);
        $class = SchoolClass::create(['academic_year_id' => $year->id, 'name' => 'X-1', 'grade_level' => 10]);
        $subject = Subject::create(['code' => 'INF', 'name' => 'Informatika', 'is_active' => true]);
        $campus = Campus::create([
            'name' => 'Sekolah', 'latitude' => -6.2, 'longitude' => 106.8,
            'radius_meters' => 100, 'max_accuracy_meters' => 50, 'is_active' => true,
        ]);
        $teacher = User::factory()->create(['role' => UserRole::Teacher]);
        $sessionA = $this->sessionForPeriod('A', $year, $class, $subject, $campus, $teacher);
        $sessionB = $this->sessionForPeriod('B', $year, $class, $subject, $campus, $teacher);
        $sessionB->update(['starts_at' => now()->addHours(3), 'ends_at' => now()->addHours(4)]);
        $periodA = $sessionA->assessmentSubject->assessmentPeriod;
        $periodB = $sessionB->assessmentSubject->assessmentPeriod;
        $emptyPeriod = AssessmentPeriod::create([
            'academic_year_id' => $year->id, 'code' => 'PERSIAPAN', 'name' => 'Persiapan',
            'type' => AssessmentType::ASAS, 'semester' => Semester::Odd, 'status' => PeriodStatus::Published,
            'starts_on' => '2026-11-01', 'ends_on' => '2026-11-30',
        ]);

        $this->post(route('academic.students.store'), [
            'school_class_id' => $class->id, 'assessment_period_id' => $periodA->id,
            'student_number' => '201', 'full_name' => 'Peserta Periode A',
        ])->assertSessionHasNoErrors();
        $student = Student::query()->where('student_number', '201')->firstOrFail();
        $this->assertSame([$periodA->id], $student->examPeriods()->pluck('assessment_periods.id')->all());
        $this->assertSame([$sessionA->id], $student->examAssignments()->pluck('exam_session_id')->all());
        $this->post(route('scheduling.assign-class', [$sessionB->assessmentSubject, $sessionB]))
            ->assertSessionHasNoErrors();
        $this->assertSame([$sessionA->id], $student->examAssignments()->pluck('exam_session_id')->all());

        $registration = ['participant_number' => '201', 'assessment_period_id' => $emptyPeriod->id];
        $this->post(route('academic.students.enroll'), $registration)->assertSessionHasNoErrors();
        $this->post(route('academic.students.enroll'), $registration)->assertSessionHasNoErrors();
        $this->get(route('academic.index', ['room_period_id' => $emptyPeriod->id]))
            ->assertOk()->assertViewHas('students', fn ($students): bool =>
                $students->getCollection()->modelKeys() === [$student->id]);
        $this->assertDatabaseCount('students', 1);
        $this->assertDatabaseCount('exam_period_students', 2);
        $this->assertSame([$sessionA->id], $student->examAssignments()->pluck('exam_session_id')->all());
    }

    public function test_logout_signals_success_to_sis_mobile(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::SuperAdmin]))
            ->withHeader('User-Agent', 'Android WebView SISMobile/1.3.0')
            ->post(route('logout'))->assertRedirect(route('login', ['sis_mobile_logout' => '1']));
        $this->assertGuest();
    }

    public function test_browser_logout_still_redirects_to_regular_login(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::SuperAdmin]))
            ->withHeader('User-Agent', 'Browser')
            ->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    private function sessionForPeriod(string $label, AcademicYear $year, SchoolClass $class, Subject $subject, Campus $campus, User $teacher): ExamSession
    {
        $period = AssessmentPeriod::create([
            'academic_year_id' => $year->id, 'code' => 'PERIODE-'.$label, 'name' => 'Periode '.$label,
            'type' => AssessmentType::ASAS, 'semester' => Semester::Odd, 'status' => PeriodStatus::Published,
            'starts_on' => '2026-11-01', 'ends_on' => '2026-11-30',
        ]);
        $component = AssessmentSubject::create([
            'assessment_period_id' => $period->id, 'subject_id' => $subject->id,
            'school_class_id' => $class->id, 'teacher_user_id' => $teacher->id,
        ]);

        return ExamSession::create([
            'assessment_subject_id' => $component->id, 'campus_id' => $campus->id,
            'kind' => SessionKind::Regular, 'status' => SessionStatus::Published,
            'starts_at' => now()->subMinutes(10), 'ends_at' => now()->addHour(), 'duration_minutes' => 70,
        ]);
    }

    private function student(SchoolClass $class, string $number, string $name): Student
    {
        return Student::create([
            'school_class_id' => $class->id, 'student_number' => $number, 'full_name' => $name, 'is_active' => true,
        ]);
    }

    private function assign(Student $student, ExamSession $session): ExamAssignment
    {
        return ExamAssignment::create([
            'assessment_subject_id' => $session->assessment_subject_id, 'student_id' => $student->id,
            'exam_session_id' => $session->id, 'status' => AssignmentStatus::Scheduled, 'assigned_at' => now(),
        ]);
    }
}
