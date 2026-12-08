<?php

namespace Tests\Feature;

use App\Enums\AssignmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\ExamQuestionType;
use App\Enums\GradingStatus;
use App\Enums\PeriodStatus;
use App\Enums\UserRole;
use App\Models\AcademicYear;
use App\Models\AssessmentPeriod;
use App\Models\AssessmentSubject;
use App\Models\Campus;
use App\Models\ExamAssignment;
use App\Models\ExamAttempt;
use App\Models\ExamSession;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class ExamResultsByClassTest extends TestCase
{
    use RefreshDatabase;

    public function test_class_reports_and_workbooks_use_only_the_selected_period_and_class(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin, 'must_change_password' => false]);
        $year = AcademicYear::create(['name' => '2026/2027', 'starts_on' => '2026-07-01', 'ends_on' => '2027-06-30', 'is_active' => true]);
        $first = SchoolClass::create(['academic_year_id' => $year->id, 'name' => 'X-1', 'grade_level' => 10]);
        $second = SchoolClass::create(['academic_year_id' => $year->id, 'name' => 'X-2', 'grade_level' => 10]);
        $period = $this->createAssessmentPeriod($year, 'ujian-a', 'Periode Terpilih', 1);
        $other = $this->createAssessmentPeriod($year, 'ujian-b', 'Periode Lain', 2);
        $empty = $this->createAssessmentPeriod($year, 'ujian-c', 'Periode Tanpa Mapel', 3);
        $math = Subject::create(['name' => 'Matematika', 'code' => 'MTK', 'is_active' => true]);
        $onlyOtherPeriod = Subject::create(['name' => 'Mapel Periode Lain', 'code' => 'MPB', 'is_active' => true]);
        $session = $this->createExamSession($period, $first, $math);
        $secondSession = $this->createExamSession($period, $second, $math);
        $otherSession = $this->createExamSession($other, $first, $onlyOtherPeriod);

        $included = $this->createReportStudent($first, '00101', 'Peserta Periode A', $period);
        $excluded = $this->createReportStudent($first, '00102', 'Peserta Periode B', $other);
        $legacy = $this->createReportStudent($first, '00103', 'Peserta Historis', null);
        $secondStudent = $this->createReportStudent($second, '00104', 'Peserta Kelas Kedua', $period);
        $pending = $this->createReportStudent($first, '00105', 'Peserta Menunggu Koreksi', $period);

        $this->recordExamAttempt($session, $included, 78.91);
        $this->recordExamAttempt($session, $excluded, 93.82);
        $this->recordExamAttempt($otherSession, $included, 92.73);
        $this->recordExamAttempt($session, $legacy, 70.64);
        $this->recordExamAttempt($secondSession, $secondStudent, 82.55);
        $this->recordExamAttempt($session, $pending, 91.46, GradingStatus::Pending);

        $this->actingAs($admin)->get(route('reports.exam-results.index'))->assertOk()
            ->assertSee('Cetak semua kelas')->assertSee('Unduh Excel per kelas')->assertDontSee('Periode Tanpa Mapel');
        $this->get(route('reports.exam-results.print', [$period, $first]))->assertOk()
            ->assertSee('Peserta Periode A')->assertSee('Peserta Historis')->assertSee('78,91')
            ->assertDontSee('Peserta Periode B')->assertDontSee('Peserta Kelas Kedua')
            ->assertDontSee('Mapel Periode Lain')->assertDontSee('91,46');
        $this->get(route('reports.exam-results.print', [$period, $first, 'subject_id' => $onlyOtherPeriod->id]))->assertNotFound();
        $this->get(route('reports.exam-results.print-all', [$empty]))->assertNotFound();
        $this->get(route('reports.exam-results.print-all', [$period]))->assertOk()
            ->assertSee('aria-label="Kelas X-1"', false)->assertSee('aria-label="Kelas X-2"', false)
            ->assertSee('Wali Kelas')->assertSee('78,91')->assertSee('82,55')->assertSee('Peserta Kelas Kedua')
            ->assertDontSee('91,46')->assertDontSee('Peserta Periode B')->assertDontSee('Mapel Periode Lain');
        $this->get(route('reports.exam-results.print-all', [$period, 'subject_id' => $onlyOtherPeriod->id]))->assertNotFound();

        $download = $this->get(route('reports.exam-results.download', [$period]))->assertOk()
            ->assertDownload('hasil-ujian-ujian-a-semua-kelas.zip');
        $path = $download->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        try {
            $this->assertTrue($zip->open($path));
            $this->assertSame(2, $zip->numFiles);
            foreach ([[$first, 'x-1', 'Peserta Periode A', 'Peserta Kelas Kedua'], [$second, 'x-2', 'Peserta Kelas Kedua', 'Peserta Periode A']] as [$class, $slug, $expected, $otherClass]) {
                $workbook = $zip->getFromName("hasil-ujian-ujian-a-$slug-{$class->id}.xlsx");
                $this->assertIsString($workbook);
                $file = tempnam(sys_get_temp_dir(), 'exam_result_test_');
                file_put_contents($file, $workbook);
                $spreadsheet = new ZipArchive;
                try {
                    $this->assertTrue($spreadsheet->open($file));
                    $xml = $spreadsheet->getFromName('xl/worksheets/sheet1.xml');
                    $this->assertStringContainsString($expected, $xml);
                    $this->assertStringNotContainsString($otherClass, $xml);
                    $this->assertStringNotContainsString('Peserta Periode B', $xml);
                    $this->assertStringNotContainsString('Mapel Periode Lain', $xml);
                    $spreadsheet->close();
                } finally {
                    @unlink($file);
                }
            }
            $zip->close();
        } finally {
            @unlink($path);
        }

        $principal = User::factory()->create(['role' => UserRole::Principal, 'must_change_password' => false]);
        $this->actingAs($principal)->get(route('reports.exam-results.print-all', [$period]))->assertOk();
        $teacher = User::factory()->create(['role' => UserRole::Teacher, 'must_change_password' => false]);
        $this->actingAs($teacher)->get(route('reports.exam-results.download', [$period]))->assertForbidden();
        $proctor = User::factory()->create(['role' => UserRole::Proctor, 'must_change_password' => false]);
        $this->actingAs($proctor)->get(route('reports.exam-results.print-all', [$period]))->assertForbidden();
    }

    public function test_grading_staff_filter_by_subject_and_return_to_it_after_saving(): void
    {
        $this->withoutVite();
        $year = AcademicYear::create(['name' => '2026/2027', 'starts_on' => '2026-07-01', 'ends_on' => '2027-06-30', 'is_active' => true]);
        $class = SchoolClass::create(['academic_year_id' => $year->id, 'name' => 'X-1', 'grade_level' => 10]);
        $period = $this->createAssessmentPeriod($year, 'ujian-koreksi', 'Periode Koreksi', 1);
        $math = Subject::create(['name' => 'Matematika', 'code' => 'MTK', 'is_active' => true]);
        $language = Subject::create(['name' => 'Bahasa Indonesia', 'code' => 'BHS', 'is_active' => true]);
        $mathSession = $this->createExamSession($period, $class, $math);
        $languageSession = $this->createExamSession($period, $class, $language);
        $student = $this->createReportStudent($class, '1001', 'Peserta Matematika', $period);
        $other = $this->createReportStudent($class, '1002', 'Peserta Bahasa', $period);
        $attempt = $this->recordExamAttempt($mathSession, $student, 0, GradingStatus::Pending);
        $this->recordExamAttempt($languageSession, $other, 0, GradingStatus::Pending);
        $question = $mathSession->assessmentSubject->questions()->create([
            'position' => 1, 'question_type' => ExamQuestionType::ShortAnswer,
            'question_text' => 'Tuliskan hasil pengurangan 1 dengan 1.', 'points' => 10,
        ]);
        $attempt->answers()->create(['exam_question_id' => $question->id, 'answer' => '0']);
        $filters = ['assessment_period_id' => $period->id, 'school_class_id' => $class->id, 'subject_id' => $math->id,
            'page' => 1, 'per_page' => 15];
        $detail = route('grading.show', [$attempt, ...$filters]);
        $save = route('grading.update', [$attempt, ...$filters]);
        $back = route('grading.index', $filters).'#daftar-koreksi';

        foreach ([UserRole::SuperAdmin, UserRole::Committee, UserRole::Principal] as $role) {
            $grader = User::factory()->create(['role' => $role, 'must_change_password' => false]);
            $this->actingAs($grader)->get(route('grading.index', $filters))->assertOk()
                ->assertSee('name="subject_id"', false)->assertSee($detail)
                ->assertSee('Peserta Matematika')->assertDontSee('Peserta Bahasa');
            $this->get($detail)->assertOk()->assertSee($save)->assertSee($back)
                ->assertDontSee('Tidak dijawab / dikerjakan manual di luar sistem');
            $this->put($save, ['scores' => [$question->id => 8]])->assertRedirect($back)->assertSessionHasNoErrors();
            $this->assertSame($grader->id, $attempt->answers()->where('exam_question_id', $question->id)->sole()->graded_by_user_id);
        }
        $this->get(route('grading.index', ['subject_id' => $math->id, 'page' => 9]))
            ->assertRedirect(route('grading.index', ['subject_id' => $math->id, 'page' => 1, 'per_page' => 10]).'#daftar-koreksi');
        $this->actingAs($student->user)->get($detail)->assertForbidden();
    }

    public function test_class_picker_keeps_the_period_and_uses_each_roles_access(): void
    {
        $this->withoutVite();
        $teacher = User::factory()->create(['role' => UserRole::Teacher, 'must_change_password' => false]);
        $year = AcademicYear::create(['name' => '2026/2027', 'starts_on' => '2026-07-01', 'ends_on' => '2027-06-30', 'is_active' => true]);
        $period = $this->createAssessmentPeriod($year, 'ujian-a', 'Periode Terpilih', 1);
        $otherPeriod = $this->createAssessmentPeriod($year, 'ujian-b', 'Periode Lain', 2);
        $class = fn (string $name) => SchoolClass::create(['academic_year_id' => $year->id, 'name' => $name, 'grade_level' => 10]);
        $first = $class('X-1');
        $second = $class('X-2');
        $third = $class('X-3');
        $draft = $class('X-4');
        $outside = $class('X-5');
        $math = Subject::create(['name' => 'Matematika', 'code' => 'MTK', 'is_active' => true]);
        $language = Subject::create(['name' => 'Bahasa', 'code' => 'BHS', 'is_active' => true]);
        foreach ([$first, $second] as $room) {
            $room->update(['homeroom_teacher_user_id' => $teacher->id]);
            $this->createExamSession($period, $room, $math)->assessmentSubject->update(['teacher_user_id' => $teacher->id]);
        }
        $this->createExamSession($period, $third, $language);
        $this->createExamSession($period, $draft, $math)->update(['status' => 'draft']);
        $this->createExamSession($otherPeriod, $outside, $math);

        $print = fn (SchoolClass $room, array $filters = []) => route('reports.exam-results.print', [$period, $room, ...$filters]);
        $hasClasses = fn (array $ids) => fn ($classes) => $classes->pluck('id')->all() === $ids;
        foreach ([UserRole::SuperAdmin, UserRole::Committee, UserRole::Principal] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role, 'must_change_password' => false]));
            $this->get($print($first))->assertOk()->assertSee('name="class_id"', false)
                ->assertViewHas('classOptions', $hasClasses([$first->id, $second->id, $third->id, $draft->id]));
            $this->get($print($first, ['class_id' => $second->id, 'subject_id' => $math->id]))
                ->assertRedirect($print($second, ['subject_id' => $math->id]));
            $this->get($print($first, ['class_id' => $third->id, 'subject_id' => $math->id]))
                ->assertRedirect($print($third));
            $this->get($print($first, ['class_id' => $outside->id]))->assertNotFound();
        }

        $this->actingAs($teacher)->get($print($first))->assertOk()
            ->assertViewHas('classOptions', $hasClasses([$first->id, $second->id]));
        $this->get($print($first, ['class_id' => $second->id]))->assertRedirect($print($second));
        $this->get($print($first, ['class_id' => $third->id]))->assertForbidden();

        $proctor = User::factory()->create(['role' => UserRole::Proctor, 'must_change_password' => false]);
        $this->actingAs($proctor)->get(route('reports.exam-results.index'))->assertOk()->assertDontSee('Cetak semua kelas');
        $this->get($print($first))->assertOk()->assertViewHas('classOptions', $hasClasses([$first->id, $second->id, $third->id]));
        $this->get($print($first, ['class_id' => $draft->id]))->assertForbidden();
        $this->get($print($draft))->assertForbidden();
        $this->get(route('reports.exam-results.download', [$period]))->assertForbidden();

        $student = User::factory()->create(['role' => UserRole::Student]);
        $this->actingAs($student)->get($print($first))->assertForbidden();
    }

    private function createAssessmentPeriod(AcademicYear $year, string $code, string $name, int $sequence): AssessmentPeriod
    {
        return AssessmentPeriod::create([
            'academic_year_id' => $year->id, 'code' => $code, 'name' => $name, 'type' => 'aas',
            'semester' => 'odd', 'sequence_no' => $sequence, 'status' => PeriodStatus::Closed,
            'starts_on' => '2026-12-01', 'ends_on' => '2026-12-07',
        ]);
    }

    private function createExamSession(AssessmentPeriod $period, SchoolClass $class, Subject $subject): ExamSession
    {
        $component = AssessmentSubject::create([
            'assessment_period_id' => $period->id, 'school_class_id' => $class->id, 'subject_id' => $subject->id,
        ]);

        $campus = Campus::firstOrCreate(['name' => 'Kampus Uji'], [
            'latitude' => -6.2, 'longitude' => 106.8, 'radius_meters' => 100, 'max_accuracy_meters' => 50, 'is_active' => true,
        ]);

        return ExamSession::create([
            'assessment_subject_id' => $component->id, 'campus_id' => $campus->id, 'room_name' => 'Ruang ujian', 'kind' => 'regular',
            'status' => 'closed', 'starts_at' => '2026-12-05 08:00:00', 'ends_at' => '2026-12-05 09:00:00',
            'duration_minutes' => 60,
        ]);
    }

    private function createReportStudent(SchoolClass $class, string $number, string $name, ?AssessmentPeriod $period): Student
    {
        $user = User::factory()->create(['role' => UserRole::Student, 'must_change_password' => false]);
        $student = Student::create([
            'user_id' => $user->id, 'school_class_id' => $class->id, 'student_number' => $number,
            'full_name' => $name, 'is_active' => true,
        ]);

        if ($period !== null) {
            $student->forceFill(['exam_period_restricted' => true])->save();
            $student->examPeriods()->attach($period);
        }

        return $student;
    }

    private function recordExamAttempt(ExamSession $session, Student $student, float $score, GradingStatus $grading = GradingStatus::Automatic): ExamAttempt
    {
        $assignment = ExamAssignment::create([
            'assessment_subject_id' => $session->assessment_subject_id, 'student_id' => $student->id,
            'exam_session_id' => $session->id, 'status' => AssignmentStatus::Completed, 'assigned_at' => $session->starts_at,
        ]);

        return ExamAttempt::create([
            'exam_assignment_id' => $assignment->id, 'status' => AttemptStatus::Submitted, 'started_at' => $session->starts_at,
            'submitted_at' => $session->ends_at, 'device_session_hash' => str_repeat('b', 64), 'score' => $score, 'grading_status' => $grading,
        ]);
    }
}
