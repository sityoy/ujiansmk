<?php

namespace Tests\Feature;

use App\Enums\AssessmentType;
use App\Enums\AssignmentStatus;
use App\Enums\AttemptStatus;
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
use App\Models\ExamAttemptReset;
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

    public function test_makeup_recovers_missing_subject_assignments_using_the_selected_period_roster(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $this->actingAs($admin);
        $year = AcademicYear::create([
            'name' => '2026/2027', 'starts_on' => '2026-07-01', 'ends_on' => '2027-06-30', 'is_active' => true,
        ]);
        $class = SchoolClass::create(['academic_year_id' => $year->id, 'name' => 'X-1', 'grade_level' => 10]);
        $subject = Subject::create(['code' => 'INF', 'name' => 'Informatika', 'is_active' => true]);
        $other = Subject::create(['code' => 'MAT', 'name' => 'Matematika', 'is_active' => true]);
        $campus = Campus::create([
            'name' => 'Sekolah', 'latitude' => -6.2, 'longitude' => 106.8,
            'radius_meters' => 100, 'max_accuracy_meters' => 50, 'is_active' => true,
        ]);
        $teacher = User::factory()->create(['role' => UserRole::Teacher]);
        $source = $this->sessionForPeriod('A', $year, $class, $subject, $campus, $teacher);
        $otherPeriod = $this->sessionForPeriod('B', $year, $class, $subject, $campus, $teacher)
            ->assessmentSubject->assessmentPeriod;
        $period = $source->assessmentSubject->assessmentPeriod;
        $otherComponent = $source->assessmentSubject->replicate()->fill(['subject_id' => $other->id]);
        $otherComponent->save();
        $otherSource = $source->replicate()->fill(['assessment_subject_id' => $otherComponent->id]);
        $otherSource->save();
        $emptySubject = Subject::create(['code' => 'ENG', 'name' => 'Bahasa Inggris', 'is_active' => true]);
        $emptyComponent = $source->assessmentSubject->replicate()->fill(['subject_id' => $emptySubject->id]);
        $emptyComponent->save();
        $emptySource = $source->replicate()->fill(['assessment_subject_id' => $emptyComponent->id]);
        $emptySource->save();

        $late = $this->student($class, '301', 'Terdaftar setelah ujian');
        $legacy = $this->student($class, '302', 'Terdaftar lewat mapel lain');
        $outside = $this->student($class, '303', 'Hanya periode B');
        $unregistered = $this->student($class, '304', 'Siswa tanpa periode');
        $finished = $this->student($class, '305', 'Sudah mengumpulkan');
        $restarted = $this->student($class, '306', 'Pernah mulai lalu direset');
        foreach ([$late, $outside, $finished, $restarted] as $student) {
            $student->forceFill(['exam_period_restricted' => true])->save();
            $student->examPeriods()->attach($student->is($outside) ? $otherPeriod->id : $period->id);
        }
        $this->assign($legacy, $otherSource);
        $this->assign($outside, $otherSource);
        $completed = $this->assign($finished, $source);
        $completed->update(['status' => AssignmentStatus::Completed]);
        $previous = $completed->attempt()->create([
            'status' => AttemptStatus::Submitted, 'started_at' => $source->starts_at,
            'submitted_at' => $source->ends_at, 'score' => 82, 'device_session_hash' => str_repeat('a', 64),
        ]);
        $resetAssignment = $this->assign($restarted, $source);
        $resetAssignment->attemptResets()->create([
            'original_attempt_id' => $previous->id + 1000,
            'performed_by_user_id' => $admin->id,
            'reason' => 'Reset sebelumnya', 'snapshot' => ['status' => 'in_progress'],
        ]);

        $this->get(route('academic.index', ['room_period_id' => $period->id]))
            ->assertOk()->assertViewHas('students', fn ($students) =>
                $students->getCollection()->modelKeys() === [$restarted->id, $finished->id, $legacy->id, $late->id]);
        $this->get(route('academic.index', ['room_period_id' => $otherPeriod->id]))
            ->assertOk()->assertViewHas('students', fn ($students) => $students->getCollection()->modelKeys() === [$outside->id]);

        $outsideUser = User::factory()->create(['role' => UserRole::Student, 'must_change_password' => false]);
        $outside->update(['user_id' => $outsideUser->id]);
        $this->actingAs($outsideUser)->get(route('student.exams.index'))->assertOk()->assertDontSee('Matematika');
        $this->post(route('student.exams.start', $outside->examAssignments()->sole()))
            ->assertSessionHasErrors('exam');
        $this->actingAs($admin);

        $this->travelTo($source->ends_at->copy()->addMinute());
        $day = now()->addDay()->toDateString();
        $route = route('scheduling.periods.makeup', $period);
        $input = [
            'campus_id' => $campus->id, 'makeup_starts_on' => $day, 'makeup_ends_on' => $day,
            'makeup_start_time' => '08:00', 'makeup_status' => 'published',
            'makeup_subject_ids' => [$subject->id, $emptySubject->id],
        ];
        $this->post($route, $input + ['makeup_mode' => 'required', 'makeup_end_time' => '08:10'])
            ->assertSessionHasNoErrors()->assertSessionHas('period_makeup_result.message',
                fn ($message) => str_contains($message, 'Masih ada 6 penugasan'));
        $this->assertFalse($late->examAssignments()->exists());

        $this->post($route, $input + ['makeup_mode' => 'required', 'makeup_end_time' => '12:00'])
            ->assertSessionHasNoErrors();
        foreach ([$late, $legacy] as $student) {
            $this->assertSame('required', $student->examAssignments()
                ->where('assessment_subject_id', $source->assessment_subject_id)->sole()->examSession->makeup_mode->value);
        }
        $this->assertSame(4, $emptyComponent->assignments()->count());
        $this->assertSame($source->id, $resetAssignment->fresh()->exam_session_id);
        $this->assertSame($previous->id, $completed->attempt()->sole()->id);
        $this->assertSame(1, $outside->examAssignments()->count());
        $this->assertFalse($unregistered->examAssignments()->exists());

        $retake = $input + ['makeup_mode' => 'subject', 'makeup_end_time' => '12:00'];
        $this->post($route, $retake)->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.subjects.'.$subject->id.'.participants', 4)
            ->assertSessionHas('period_makeup_result.subjects.'.$emptySubject->id.'.participants', 4);
        foreach ([$late, $legacy, $finished, $restarted] as $student) {
            $assignment = $student->examAssignments()->where('assessment_subject_id', $source->assessment_subject_id)->sole();
            $this->assertSame('subject', $assignment->examSession->makeup_mode->value);
            $this->assertNull($assignment->attempt);
        }
        $this->assertSame(1, $source->assessmentSubject->assignments()->pluck('exam_session_id')->unique()->count());
        $this->assertSame('82.00', $completed->attemptResets()->sole()->snapshot['score']);
        $this->post($route, $retake)->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.subjects.'.$subject->id.'.already_scheduled', 4);
        $this->assertSame(4, $emptyComponent->assignments()->count());
        $this->assertSame(4, $source->assessmentSubject->assignments()->count());
    }

    public function test_makeup_recovers_eligible_student_when_another_student_has_a_detached_attempt(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $this->actingAs($admin);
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
        $source = $this->sessionForPeriod('A', $year, $class, $subject, $campus, $teacher);
        $period = $source->assessmentSubject->assessmentPeriod;
        $archived = $this->student($class, '401', 'Pernah mulai di jadwal yang dihapus');
        $eligible = $this->student($class, '402', 'Belum pernah mulai');
        foreach ([$archived, $eligible] as $student) {
            $student->forceFill(['exam_period_restricted' => true])->save();
            $student->examPeriods()->attach($period->id);
        }
        ExamAttemptReset::create([
            'exam_assignment_id' => null, 'original_attempt_id' => 1000,
            'performed_by_user_id' => $admin->id, 'reason' => 'Jadwal lama dihapus',
            'snapshot' => ['deleted_schedule' => [
                'assessment_subject_id' => (int) $source->assessment_subject_id,
                'student_id' => $archived->id,
            ]],
        ]);

        $this->travelTo($source->ends_at->copy()->addMinute());
        $day = now()->addDay()->toDateString();
        $route = route('scheduling.periods.makeup', $period);
        $input = [
            'campus_id' => $campus->id, 'makeup_mode' => 'required',
            'makeup_starts_on' => $day, 'makeup_ends_on' => $day,
            'makeup_start_time' => '08:00', 'makeup_end_time' => '14:00', 'makeup_status' => 'published',
        ];

        $this->post($route, $input)->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.message', '1 penugasan peserta dijadwalkan. 1 sesi susulan baru dibuat.');

        $this->assertFalse($archived->examAssignments()->exists());
        $assignment = $eligible->examAssignments()->sole();
        $this->assertSame(SessionKind::Makeup, $assignment->examSession->kind);
        $this->assertSame($source->id, $assignment->examSession->source_session_id);
        $this->post($route, $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($assignment->is($eligible->examAssignments()->sole()));
    }

    public function test_student_periods_can_be_replaced_without_losing_exam_history(): void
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
        $option = $sessionA->assessmentSubject->replicate()->fill([
            'subject_id' => Subject::create(['code' => 'BIO', 'name' => 'Biologi', 'is_active' => true])->id,
        ]);
        $option->save();
        $unusedSession = $sessionA->replicate()->fill(['assessment_subject_id' => $option->id]);
        $unusedSession->save();
        $student = $this->student($class, '313', 'Peserta Edit Periode');
        $unused = $this->assign($student, $unusedSession);
        $worked = $this->assign($student, $sessionA);
        $attempt = $worked->attempt()->create([
            'status' => AttemptStatus::InProgress, 'started_at' => now(), 'device_session_hash' => str_repeat('a', 64),
        ]);

        $this->get(route('academic.students.periods.edit', $student))->assertOk()
            ->assertSee('Edit periode ujian siswa')
            ->assertViewHas('registeredPeriodIds', [$periodA->id]);
        $update = route('academic.students.periods.update', $student);
        $input = ['apply_periods' => '1', 'assessment_period_ids' => [$periodB->id]];
        $this->patch($update, $input)->assertSessionHasErrors('assessment_period_ids');
        $this->assertModelExists($unused);

        $attempt->update(['status' => AttemptStatus::Submitted, 'score' => 83, 'submitted_at' => now()]);
        $worked->update(['status' => AssignmentStatus::Completed]);
        $this->patch($update, $input)->assertSessionHasNoErrors();
        $this->assertSame([$periodB->id], $student->examPeriods()->pluck('assessment_periods.id')->all());
        $this->assertModelMissing($unused);
        $this->assertSame('83.00', $attempt->fresh()->score);
        $this->assertSame($sessionB->id, $student->examAssignments()->whereKeyNot($worked->id)->sole()->exam_session_id);
        $this->get(route('academic.index', ['room_period_id' => $periodA->id]))->assertOk()
            ->assertViewHas('students', fn ($students) => $students->total() === 0);
        $this->get(route('academic.index', ['room_period_id' => $periodB->id]))->assertOk()
            ->assertViewHas('students', fn ($students) => $students->getCollection()->modelKeys() === [$student->id]);

        $this->patch($update, ['apply_periods' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($student->fresh()->exam_period_restricted);
        $this->assertFalse($student->examPeriods()->exists());
        $this->assertSame([$worked->id], $student->examAssignments()->pluck('id')->all());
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
