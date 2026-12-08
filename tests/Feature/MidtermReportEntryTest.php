<?php

namespace Tests\Feature;

use App\Enums\AssessmentType;
use App\Enums\ExtracurricularRating;
use App\Enums\Semester;
use App\Enums\UserRole;
use App\Models\AcademicYear;
use App\Models\AssessmentPeriod;
use App\Models\AssessmentSubject;
use App\Models\Extracurricular;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentReportPublication;
use App\Models\Subject;
use App\Models\User;
use App\Models\Campus;
use App\Models\ExamAssignment;
use App\Models\ExamAttempt;
use App\Models\ExamSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MidtermReportEntryTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_teacher_sets_objectives_score_and_learning_outcomes(): void
    {
        [$period, $class, $student, $subject] = $this->makeContext();
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $teacher = User::factory()->create(['role' => UserRole::Teacher]);
        $subject->update(['teacher_user_id' => $teacher->id]);

        $this->actingAs($teacher)->put(route('reports.midterm.learning-objective.update', $subject), [
            'learning_objective' => "Menganalisis informasi dalam teks laporan.\n\nMenyajikan hasil analisis secara runtut.",
        ])->assertSessionHasNoErrors();

        $this->actingAs($teacher)->put(route('reports.midterm.subject-results.update', $subject), [
            'results' => [
                $student->id => [
                    'score' => 88,
                    'achieved_objectives' => ['Menganalisis informasi dalam teks laporan'],
                    'improvement_objectives' => ['Menyajikan hasil analisis secara runtut'],
                    'description' => 'Deskripsi manual tidak boleh digunakan.',
                ],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('assessment_subjects', [
            'id' => $subject->id,
            'learning_objective' => "Menganalisis informasi dalam teks laporan.\nMenyajikan hasil analisis secara runtut.",
        ]);
        $this->assertDatabaseHas('midterm_subject_results', [
            'assessment_subject_id' => $subject->id,
            'student_id' => $student->id,
            'score' => 88,
            'recorded_by_user_id' => $teacher->id,
        ]);
        $result = $subject->midtermResults()->firstOrFail();
        $this->assertStringContainsString('sangat baik', $result->description);
        $this->assertStringContainsString('Perlu meningkatkan', $result->description);
        $this->assertStringNotContainsString('Deskripsi manual', $result->description);
        $this->assertSame(['Menganalisis informasi dalam teks laporan'], $result->achieved_objectives);
        $this->assertSame(['Menyajikan hasil analisis secara runtut'], $result->improvement_objectives);

        $this->actingAs($teacher)->put(route('reports.midterm.learning-objective.update', $subject), [
            'learning_objective' => 'Menyusun teks laporan yang logis.',
        ])->assertSessionHasNoErrors();
        $this->assertStringContainsString('menyusun teks laporan', $result->fresh()->description);

        $otherTeacher = User::factory()->create(['role' => UserRole::Teacher]);
        $this->actingAs($otherTeacher)->put(route('reports.midterm.subject-results.update', $subject), [
            'results' => [$student->id => ['score' => 10]],
        ])->assertForbidden();
        $this->actingAs($teacher)->put(route('reports.midterm.learning-objective.update', $subject), [
            'learning_objective' => 'Guru mata pelajaran boleh mengubah TP.',
        ])->assertSessionHasNoErrors();
        $this->actingAs($admin)->put(route('reports.midterm.learning-objective.update', $subject), [
            'learning_objective' => 'Panitia atau admin tidak mengubah materi TP.',
        ])->assertForbidden();
        $committee = User::factory()->create(['role' => UserRole::Committee]);
        $this->actingAs($committee)->put(route('reports.midterm.learning-objective.update', $subject), [
            'learning_objective' => 'Panitia juga tidak mengubah materi TP.',
        ])->assertForbidden();
    }

    public function test_subject_teacher_cannot_print_report_unless_assigned_as_homeroom_teacher(): void
    {
        $this->withoutVite();
        [$period, $class, $student, $subject] = $this->makeContext();
        $teacher = User::factory()->create(['role' => UserRole::Teacher]);
        $subject->update([
            'teacher_user_id' => $teacher->id,
            'learning_objective' => "Menganalisis informasi.\nMenyajikan hasil analisis.",
        ]);

        $this->actingAs($teacher)
            ->get(route('reports.midterm.show', [$period, $class]))
            ->assertRedirect(route('reports.midterm.edit', [$period, $class]));
        $this->get(route('reports.midterm.edit', [$period, $class]))
            ->assertOk()
            ->assertSee('Tujuan Pembelajaran (dasar capaian)')
            ->assertSee('data-objective-choice', false)
            ->assertSee('Satu TP hanya dapat dipilih pada salah satu kolom.')
            ->assertDontSee('Pengaturan Cetak');
        $this->get(route('reports.midterm.print', [$period, $class, $student]))->assertForbidden();

        $class->update(['homeroom_teacher_user_id' => $teacher->id]);
        $this->get(route('reports.midterm.print', [$period, $class, $student]))->assertOk();
    }

    public function test_admin_can_set_report_identity_and_print_layout(): void
    {
        [$period, $class] = $this->makeContext();
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);

        $this->actingAs($admin)->put(route('reports.midterm.settings.update', [$period, $class]), [
            'report_place' => 'Jakarta',
            'report_date' => '2026-09-18',
            'report_paper_size' => 'f4',
            'report_margin_top_mm' => 8,
            'report_margin_right_mm' => 9,
            'report_margin_bottom_mm' => 10,
            'report_margin_left_mm' => 11,
            'report_scale_percent' => 85,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('assessment_periods', [
            'id' => $period->id,
            'report_place' => 'Jakarta',
            'report_paper_size' => 'f4',
            'report_margin_top_mm' => 8,
            'report_margin_right_mm' => 9,
            'report_margin_bottom_mm' => 10,
            'report_margin_left_mm' => 11,
            'report_scale_percent' => 85,
        ]);
        $this->assertSame('2026-09-18', $period->fresh()->report_date->format('Y-m-d'));
    }

    public function test_homeroom_teacher_can_record_attendance_but_other_teacher_cannot(): void
    {
        [$period, $class, $student] = $this->makeContext();
        $homeroom = User::factory()->create(['role' => UserRole::Teacher]);
        $class->update(['homeroom_teacher_user_id' => $homeroom->id]);
        $payload = ['attendance' => [
            $student->id => [
                'sick_days' => 2,
                'excused_days' => 1,
                'unexcused_days' => 0,
                'notes' => 'Pertahankan kedisiplinan dan semangat belajar.',
            ],
        ]];

        $this->actingAs($homeroom)
            ->put(route('reports.midterm.attendance.update', [$period, $class]), $payload)
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('midterm_attendance_summaries', [
            'assessment_period_id' => $period->id,
            'student_id' => $student->id,
            'sick_days' => 2,
            'excused_days' => 1,
            'unexcused_days' => 0,
            'recorded_by_user_id' => $homeroom->id,
        ]);

        $otherTeacher = User::factory()->create(['role' => UserRole::Teacher]);
        $this->actingAs($otherTeacher)
            ->put(route('reports.midterm.attendance.update', [$period, $class]), $payload)
            ->assertForbidden();
    }

    public function test_admin_assigns_participant_and_coach_records_extracurricular_grade(): void
    {
        [$period, $class, $student] = $this->makeContext();
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $coach = User::factory()->create(['role' => UserRole::Teacher]);

        $this->actingAs($admin)->post(route('reports.midterm.extracurriculars.store', [$period, $class]), [
            'name' => 'Badminton',
            'coach_user_id' => $coach->id,
        ])->assertSessionHasNoErrors();
        $activity = Extracurricular::query()->firstOrFail();
        $this->put(route('reports.midterm.extracurriculars.participants', [$period, $class, $activity]), [
            'participant_ids' => [$student->id],
        ])->assertSessionHasNoErrors();

        $this->actingAs($coach)->put(route('reports.midterm.extracurriculars.grades', [$period, $class, $activity]), [
            'ratings' => [$student->id => ExtracurricularRating::VeryGood->value],
            'descriptions' => [$student->id => 'Keterangan manual tidak boleh digunakan.'],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('extracurricular_grades', [
            'assessment_period_id' => $period->id,
            'extracurricular_id' => $activity->id,
            'student_id' => $student->id,
            'rating' => ExtracurricularRating::VeryGood->value,
            'graded_by_user_id' => $coach->id,
        ]);
        $description = $activity->grades()->firstOrFail()->description;
        $this->assertStringContainsString('sangat baik', $description);
        $this->assertStringNotContainsString('Keterangan manual', $description);
    }

    public function test_midterm_print_contains_description_extracurricular_and_attendance(): void
    {
        $this->withoutVite();
        [$period, $class, $student, $subject] = $this->makeContext();
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $homeroom = User::factory()->create(['role' => UserRole::Teacher, 'name' => 'Wali Kelas Contoh']);
        $class->update(['homeroom_teacher_user_id' => $homeroom->id]);
        $period->update([
            'report_place' => 'Jakarta Barat',
            'report_date' => '2026-09-18',
            'report_paper_size' => 'f4',
            'report_margin_top_mm' => 8,
            'report_margin_right_mm' => 9,
            'report_margin_bottom_mm' => 10,
            'report_margin_left_mm' => 11,
            'report_scale_percent' => 85,
        ]);
        $subject->update(['learning_objective' => 'Memahami teks laporan.']);
        $subject->midtermResults()->create([
            'student_id' => $student->id,
            'score' => 90,
            'description' => 'Menguasai teks laporan dengan sangat baik.',
            'recorded_by_user_id' => $admin->id,
        ]);
        $activity = Extracurricular::create([
            'academic_year_id' => $period->academic_year_id,
            'name' => 'Pramuka',
            'coach_user_id' => $homeroom->id,
        ]);
        $activity->participants()->attach($student);
        $activity->grades()->create([
            'assessment_period_id' => $period->id,
            'student_id' => $student->id,
            'rating' => ExtracurricularRating::Good,
            'description' => 'Aktif dan disiplin mengikuti latihan.',
            'graded_by_user_id' => $homeroom->id,
        ]);
        $period->attendanceSummaries()->create([
            'student_id' => $student->id,
            'sick_days' => 1,
            'excused_days' => 2,
            'unexcused_days' => 0,
            'notes' => 'Pertahankan prestasi belajar.',
            'recorded_by_user_id' => $homeroom->id,
        ]);

        $this->actingAs($admin)
            ->get(route('reports.midterm.show', [$period, $class]))
            ->assertOk()
            ->assertSee('Pengaturan Hasil Cetak')
            ->assertSee('Ukuran Kertas')
            ->assertSee('Margin Kiri (mm)')
            ->assertSee('Posisi Tanda Tangan KS')
            ->assertSee('Pilih Kelas');

        $this->actingAs($admin)
            ->get(route('reports.midterm.print', [$period, $class, $student]))
            ->assertOk()
            ->assertSee('Laporan Hasil Belajar')
            ->assertSee('Capaian Kompetensi')
            ->assertSee('Fase')
            ->assertSee('Menguasai teks laporan dengan sangat baik.')
            ->assertSee('Pramuka')
            ->assertSee('Aktif dan disiplin mengikuti latihan.')
            ->assertSee('Pertahankan prestasi belajar.')
            ->assertSee('Wali Kelas Contoh')
            ->assertSee('Jakarta Barat, 18 September 2026')
            ->assertSee('size: 215.9mm 330.2mm', false)
            ->assertSee('margin: 8mm 9mm 10mm 11mm', false)
            ->assertSee('zoom: 0.85', false)
            ->assertDontSee('<strong>TP:</strong>', false);
    }

    public function test_asas_report_preserves_exam_scores_access_and_grade_history(): void
    {
        $this->withoutVite();
        [$period, $class, $student, $subject] = $this->makeContext();
        $period->update(['type' => AssessmentType::ASAS]);
        $teacher = User::factory()->create(['role' => UserRole::Teacher]);
        $homeroom = User::factory()->create(['role' => UserRole::Teacher]);
        $principal = User::factory()->create(['role' => UserRole::Principal]);
        $committee = User::factory()->create(['role' => UserRole::Committee]);
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $subject->update(['teacher_user_id' => $teacher->id]);
        $class->update(['homeroom_teacher_user_id' => $homeroom->id]);
        $campus = Campus::create([
            'name' => 'Sekolah Uji', 'latitude' => -6.20, 'longitude' => 106.81,
            'radius_meters' => 100, 'max_accuracy_meters' => 50, 'is_active' => true,
        ]);
        $session = ExamSession::create([
            'assessment_subject_id' => $subject->id, 'campus_id' => $campus->id, 'kind' => 'regular',
            'status' => 'closed', 'starts_at' => '2026-09-05 08:00:00', 'ends_at' => '2026-09-05 09:00:00', 'duration_minutes' => 60,
        ]);
        $assignment = ExamAssignment::create([
            'assessment_subject_id' => $subject->id, 'student_id' => $student->id, 'exam_session_id' => $session->id,
            'status' => 'completed', 'assigned_at' => $session->starts_at,
        ]);
        $attempt = ExamAttempt::create([
            'exam_assignment_id' => $assignment->id, 'status' => 'submitted',
            'started_at' => $session->starts_at, 'submitted_at' => $session->ends_at,
            'device_session_hash' => hash('sha256', 'test-asas'), 'score' => 79,
        ]);
        $url = route('reports.exam-report.show', [$period, $class, 'component' => $subject->id]);
        $print = route('reports.exam-report.print', [$period, $class, $student]);
        $edit = route('reports.exam-report.grade.update', [$subject, $student]);
        $payload = ['action' => 'adjust', 'score' => 86.5, 'description' => 'Hasil tindak lanjut', 'reason' => 'Perbaikan nilai rapor'];
        $this->actingAs($teacher)->get(route('reports.exam-report.index'))->assertOk()->assertSee('Nilai Rapor ASAS');
        $this->get($url)->assertOk()->assertSee('79,00');
        $this->get($print)->assertForbidden();
        $this->put(route('reports.exam-report.objective.update', $subject), ['learning_objective' => 'Menganalisis teks.'])
            ->assertSessionHasNoErrors();
        $this->put($edit, $payload)->assertSessionHasNoErrors();
        $this->assertSame('79.00', $attempt->fresh()->score);

        $this->actingAs($principal)->put(route('reports.exam-report.group.update', $subject), ['report_group' => 'Kelompok Umum'])
            ->assertSessionHasNoErrors();
        $this->get($print)->assertOk()->assertSee('Kelompok Umum')->assertSee('86,50')->assertSee('Hasil tindak lanjut');
        $this->actingAs($homeroom)->get(route('reports.exam-report.print', [$period, $class]))
            ->assertOk()->assertSee($student->full_name)->assertSee('86,50')->assertDontSee('79,00');
        $this->put($edit, $payload)->assertForbidden();
        $this->get(route('reports.exam-report.grade.history', [$subject, $student]))->assertOk()->assertSee('Perbaikan nilai rapor');

        $controls = route('reports.exam-report.controls.update');
        $this->actingAs($committee)->put($controls, ['types' => ['aas' => '0']])->assertForbidden();
        $this->actingAs($admin)->put($controls, ['types' => ['aas' => '0']])->assertSessionHasNoErrors();
        $this->actingAs($teacher)->put($edit, [...$payload, 'score' => 91])->assertSessionHasErrors('score');
        $this->actingAs($homeroom)->get($print)->assertOk()->assertSee('86,50');
        $this->actingAs($admin)->put($controls, ['types' => ['aas' => '1']])->assertSessionHasNoErrors();
        $this->actingAs($teacher)->put($edit, ['action' => 'restore', 'reason' => 'Kembalikan hasil koreksi'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('exam_report_grades', 0);
        $this->assertDatabaseCount('exam_report_grade_changes', 2);
        $this->assertSame('79.00', $attempt->fresh()->score);
    }

    public function test_exam_report_uses_a_shared_tp_catalog_and_prints_only_the_students_selected_outcomes(): void
    {
        $this->withoutVite();
        [$period, $class, $student, $component] = $this->makeContext();
        $period->update(['type' => AssessmentType::ASAS]);
        $teacher = User::factory()->create(['role' => UserRole::Teacher]);
        $otherTeacher = User::factory()->create(['role' => UserRole::Teacher]);
        $class->update(['homeroom_teacher_user_id' => $teacher->id]);
        $component->update(['teacher_user_id' => $teacher->id, 'learning_objective' => 'Menilai teks laporan.']);
        $parallel = SchoolClass::create([
            'academic_year_id' => $period->academic_year_id, 'name' => 'X-2', 'grade_level' => 10,
        ]);
        $sibling = AssessmentSubject::create([
            'assessment_period_id' => $period->id, 'subject_id' => $component->subject_id,
            'school_class_id' => $parallel->id, 'teacher_user_id' => $otherTeacher->id,
            'learning_objective' => 'Membahas sumber bacaan.',
        ]);

        $editTp = route('reports.exam-report.objective.update', $component);
        $parallelReport = route('reports.exam-report.show', [$period, $parallel, 'component' => $sibling->id]);
        $this->actingAs($otherTeacher)->get($parallelReport)->assertOk()->assertSee('Menilai teks laporan')->assertSee('Membahas sumber bacaan');
        $this->put($editTp, ['learning_objective' => 'TP pihak lain'])->assertForbidden();

        $this->actingAs($teacher)->put($editTp, [
            'learning_objective' => "Menganalisis teks laporan.\nMenyajikan kesimpulan.\nMengenali jenis teks.",
        ])->assertSessionHasNoErrors();
        $this->actingAs($otherTeacher)->get($parallelReport)->assertOk()->assertSee('Menganalisis teks laporan');

        $scoreRoute = route('reports.exam-report.grade.update', [$component, $student]);
        $print = route('reports.exam-report.print', [$period, $class, $student]);
        $optimal = hash('sha256', 'Menganalisis teks laporan');
        $support = hash('sha256', 'Menyajikan kesimpulan');
        $payload = [
            'action' => 'adjust', 'score' => 84,
            'competencies_present' => '1', 'optimal_objectives' => [$optimal], 'support_objectives' => [$support],
            'reason' => 'Penilaian guru mapel',
        ];
        $this->actingAs($teacher)->put($scoreRoute, array_replace($payload, ['support_objectives' => [$optimal]]))
            ->assertSessionHasErrors('support_objectives');
        $this->put($scoreRoute, array_replace($payload, ['optimal_objectives' => [hash('sha256', 'TP tidak tersedia')]]))
            ->assertSessionHasErrors('optimal_objectives');
        $this->put($scoreRoute, $payload)->assertSessionHasNoErrors();
        $this->get($print)->assertOk()->assertSee('84,00')
            ->assertSee('Mencapai kompetensi secara optimal dalam menganalisis teks laporan.')
            ->assertSee('Perlu pendampingan dalam menyajikan kesimpulan.')
            ->assertDontSee('Mengenali jenis teks');
        $this->get(route('reports.exam-report.grade.history', [$component, $student]))
            ->assertOk()->assertSee('Penilaian guru mapel')->assertSee('pendampingan dalam menyajikan kesimpulan');

        $this->put($editTp, ['learning_objective' => 'Mengulas struktur teks.'])->assertSessionHasNoErrors();
        $this->get($print)->assertOk()->assertSee('pendampingan dalam menyajikan kesimpulan')->assertDontSee('Mengulas struktur teks');
        $this->get(route('reports.exam-report.show', [$period, $class, 'component' => $component->id]))
            ->assertOk()->assertSee('TP arsip');
    }

    public function test_rapor_reuses_class_data_and_publishes_only_a_snapshot_to_the_owning_student(): void
    {
        $this->withoutVite();
        [$period, $class, $student, $component] = $this->makeContext();
        $period->update(['type' => AssessmentType::ASAS]);
        $teacher = User::factory()->create(['role' => UserRole::Teacher]);
        $coach = User::factory()->create(['role' => UserRole::Teacher]);
        $homeroom = User::factory()->create(['role' => UserRole::Teacher]);
        $studentUser = User::factory()->create(['role' => UserRole::Student]);
        $otherUser = User::factory()->create(['role' => UserRole::Student]);
        $student->update(['user_id' => $studentUser->id]);
        $other = $class->students()->create(['user_id' => $otherUser->id, 'student_number' => 'S-002', 'full_name' => 'Siswa Lain', 'is_active' => true]);
        $class->update(['homeroom_teacher_user_id' => $homeroom->id]);
        $component->update(['teacher_user_id' => $teacher->id]);
        $activity = Extracurricular::create(['academic_year_id' => $period->academic_year_id, 'name' => 'Pramuka', 'coach_user_id' => $coach->id, 'is_active' => true]);
        $activity->participants()->attach($student);
        $edit = route('reports.exam-report.complements', [$period, $class]);
        $publish = route('reports.exam-report.publication.update', [$period, $class, $student]);
        $grade = route('reports.exam-report.grade.update', [$component, $student]);

        $this->actingAs($coach)->get(route('reports.exam-report.index', ['academic_year_id' => $period->academic_year_id]))
            ->assertOk()->assertSee($edit, false)->assertDontSee('Nilai dan TP');
        $this->get($edit)->assertOk()->assertSee('Pramuka')->assertDontSee('Terbitkan untuk siswa');
        $this->put(route('reports.midterm.extracurriculars.grades', [$period, $class, $activity]), [
            'ratings' => [$student->id => ExtracurricularRating::Good->value],
        ])->assertSessionHasNoErrors();

        $this->actingAs($teacher)->put($publish, ['visible' => 1])->assertForbidden();
        $this->actingAs($homeroom)->get($edit)->assertOk()->assertSee('Publikasi rapor siswa');
        $this->put($publish, ['visible' => 1])->assertSessionHasErrors('visible');
        $this->put(route('reports.midterm.attendance.update', [$period, $class]), [
            'attendance' => [$student->id => ['sick_days' => 2, 'excused_days' => 1, 'unexcused_days' => 0, 'notes' => 'Catatan wali kelas siswa']],
        ])->assertSessionHasNoErrors();
        $this->actingAs($teacher)->put($grade, ['action' => 'adjust', 'score' => 88, 'reason' => 'Nilai rapor', 'description' => 'Capaian tersimpan'])
            ->assertSessionHasNoErrors();
        $this->actingAs($studentUser)->get(route('student.reports.index'))->assertOk()->assertSee('Belum ada rapor');

        $this->actingAs($homeroom)->put($publish, ['visible' => 1])->assertSessionHasNoErrors();
        $this->get(route('reports.exam-report.print', [$period, $class, $student]))
            ->assertOk()->assertSee('Catatan wali kelas siswa')->assertSee('Pramuka')->assertDontSee($other->full_name);
        $publication = StudentReportPublication::query()->sole();
        $studentReport = route('student.reports.show', $publication);
        $archive = route('reports.exam-report.archive', [$period, $class, $student]);
        $this->get($archive)->assertOk()->assertSee('88,00')->assertSee('Riwayat nilai rapor');
        $this->actingAs($teacher)->get($archive)->assertForbidden();
        $this->actingAs($otherUser)->get($studentReport)->assertNotFound();
        $this->actingAs($studentUser)->get($studentReport)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('88,00')->assertSee('Catatan wali kelas siswa')->assertSee('Pramuka');

        $this->actingAs($teacher)->put($grade, ['action' => 'adjust', 'score' => 95, 'reason' => 'Revisi berikutnya'])->assertSessionHasNoErrors();
        $this->actingAs($homeroom)->get($archive)->assertOk()->assertSee('88,00')->assertDontSee('95,00');
        $this->actingAs($studentUser)->get($studentReport)->assertOk()->assertSee('88,00')->assertDontSee('95,00');
        $this->actingAs($homeroom)->put($publish, ['visible' => 0])->assertSessionHasNoErrors();
        $this->actingAs($studentUser)->get($studentReport)->assertNotFound();
        $this->actingAs($homeroom)->put($publish, ['visible' => 1])->assertSessionHasNoErrors();
        $this->actingAs($studentUser)->get($studentReport)->assertOk()->assertSee('95,00');
    }

    private function makeContext(): array
    {
        $academicYear = AcademicYear::create([
            'name' => '2026/2027',
            'starts_on' => '2026-07-01',
            'ends_on' => '2027-06-30',
            'is_active' => true,
        ]);
        $class = SchoolClass::create([
            'academic_year_id' => $academicYear->id,
            'name' => 'X-1',
            'grade_level' => 10,
        ]);
        $period = AssessmentPeriod::create([
            'academic_year_id' => $academicYear->id,
            'code' => 'ATS-GANJIL-2026',
            'name' => 'ATS Ganjil 2026/2027',
            'type' => AssessmentType::ATS,
            'semester' => Semester::Odd,
            'starts_on' => '2026-09-01',
            'ends_on' => '2026-09-10',
        ]);
        $student = Student::create([
            'school_class_id' => $class->id,
            'student_number' => 'S-001',
            'nisn' => '1234567890',
            'full_name' => 'Peserta Contoh',
            'is_active' => true,
        ]);
        $masterSubject = Subject::create(['code' => 'BIN', 'name' => 'Bahasa Indonesia', 'is_active' => true]);
        $subject = AssessmentSubject::create([
            'assessment_period_id' => $period->id,
            'subject_id' => $masterSubject->id,
            'school_class_id' => $class->id,
        ]);

        return [$period, $class, $student, $subject];
    }
}
