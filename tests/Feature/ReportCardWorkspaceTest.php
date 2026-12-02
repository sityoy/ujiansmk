<?php

namespace Tests\Feature;

use App\Enums\AssessmentType;
use App\Enums\Semester;
use App\Enums\UserRole;
use App\Models\AcademicYear;
use App\Models\AssessmentPeriod;
use App\Models\AssessmentSubject;
use App\Models\Extracurricular;
use App\Models\SchoolClass;
use App\Models\SchoolProfile;
use App\Models\Subject;
use App\Models\User;
use App\Services\Students\StudentSpreadsheetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use ZipArchive;

class ReportCardWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_ledger_exports_adjusted_and_zero_scores_as_numbers_and_uses_separate_period_sheets(): void
    {
        [$year, $period, $class, $student, $component, $teacher, $wali] = $this->context();
        $even = $this->period($year, Semester::Even);
        $otherComponent = $this->makeComponent($even, $class, $component->subject, $teacher);

        $this->actingAs($teacher)->put(route('reports.exam-report.grade.update', [$component, $student]), [
            'action' => 'adjust', 'score' => 94.25, 'reason' => 'Perbaikan nilai akhir',
        ])->assertSessionHasNoErrors();
        $this->put(route('reports.exam-report.grade.update', [$otherComponent, $student]), [
            'action' => 'adjust', 'score' => 0, 'reason' => 'Nilai terverifikasi',
        ])->assertSessionHasNoErrors();
        $url = route('reports.exam-report.ledger', [$period, $class]);
        $this->get($url)->assertForbidden();

        $this->actingAs($wali);
        $zip = $this->workbook($this->get($url));
        $this->assertStringContainsString('1 Ganjil ASAS', $zip->getFromName('xl/workbook.xml'));
        $this->assertFalse($zip->getFromName('xl/worksheets/sheet2.xml'));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('2026/2027 Ganjil', $sheet);
        $this->assertStringContainsString('<t xml:space="preserve">0015342768</t>', $sheet);
        $this->assertStringContainsString('<c r="E3" s="2" t="n"><v>94.25</v></c>', $sheet);
        $this->assertStringContainsString('<c r="H3" s="2" t="n"><v>1</v></c>', $sheet);
        $zip->close();

        $zip = $this->workbook($this->get($url.'?range=all'));
        $this->assertStringContainsString('2 Genap ASAS', $zip->getFromName('xl/workbook.xml'));
        $this->assertStringContainsString('<c r="E3" s="2" t="n"><v>0</v></c>', $zip->getFromName('xl/worksheets/sheet2.xml'));
        $zip->close();
    }

    public function test_student_data_and_print_options_are_scoped_and_do_not_change_master_data(): void
    {
        $this->withoutVite();
        [$year, $period, $class, $student, $component, $teacher, $wali] = $this->context();
        $secondClass = SchoolClass::create(['academic_year_id' => $year->id, 'name' => 'XI AKL', 'grade_level' => 11]);
        $other = $secondClass->students()->create(['student_number' => '0098', 'full_name' => 'Siswa Kelas Lain', 'is_active' => true]);
        SchoolProfile::create(['name' => 'SMK Contoh Rapor', 'npsn' => '12345678', 'principal_name' => 'Kepala Sekolah Uji']);
        $route = route('reports.exam-report.profile', [$period, $class, $student]);
        $update = route('reports.exam-report.profile.update', [$period, $class, $student]);

        $this->actingAs($teacher)->get($route)->assertForbidden();
        $this->put($update, ['details' => ['birth_place' => 'Bandung']])->assertForbidden();
        $this->actingAs($wali)->put($update, ['details' => [
            'birth_place' => 'Bandung', 'birth_date' => '2010-05-06', 'parent_address' => 'Alamat Uji Tersimpan',
        ]])->assertRedirect($route);
        $this->assertSame('Siswa Uji Rapor', $student->fresh()->full_name);
        $this->assertStringNotContainsString('Alamat Uji Tersimpan', DB::table('student_report_profiles')->sole()->details);
        $this->get($route)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertSee('Alamat Uji Tersimpan');
        $this->get(route('reports.exam-report.profile', [$period, $class, $other]))->assertNotFound();

        $this->get(route('reports.exam-report.print-settings', [$period, $class, 'document' => 'complement', 'class_id' => $secondClass->id]))->assertNotFound();
        $this->get(route('reports.exam-report.print-settings', [$period, $class, 'document' => 'complement']))
            ->assertOk()->assertSee('Margin kiri (mm)')->assertSee('Halaman pertama')->assertDontSee($other->full_name);
        $this->get(route('reports.exam-report.print', [
            $period, $class, 'document' => 'complement', 'student_id' => $student->id,
            'paper' => 'f4', 'margin_left' => 22, 'margin_right' => 18, 'first_page' => 7,
        ]))->assertOk()->assertSee('size: 210mm 330mm', false)->assertSee('margin: 20mm 18mm 10mm 22mm', false)
            ->assertSee('Pelengkap Rapor')->assertSee('Identitas Sekolah')->assertSee('6 Mei 2010')
            ->assertSee('Siswa keluar')->assertSee('Siswa masuk')->assertDontSee($other->full_name);

        $this->put(route('reports.midterm.attendance.update', [$period, $class]), ['attendance' => [
            $student->id => [
                'sick_days' => 0, 'excused_days' => 1, 'unexcused_days' => 0,
                'co_curricular' => 'Proyek komunikasi digital', 'promotion_note' => 'Naik ke kelas XI',
                'parent_feedback' => 'Tanggapan uji orang tua',
            ],
        ]])->assertSessionHasNoErrors();
        $this->get(route('reports.exam-report.print', [
            $period, $class, $student, 'principal_position' => 'side', 'show_homeroom' => '0',
        ]))->assertOk()->assertSee('Laporan Hasil Belajar')->assertSee('Proyek komunikasi digital')->assertSee('Naik ke kelas XI')
            ->assertSee('Tanggapan uji orang tua')->assertSee('Kepala Sekolah Uji')->assertDontSee($wali->name);
    }

    public function test_teacher_and_coach_menus_and_objective_import_follow_assignments(): void
    {
        $this->withoutVite();
        [$year, $period, $class, $student, $component, $teacher] = $this->context();
        $coach = User::factory()->create(['role' => UserRole::Teacher]);
        $otherComponent = $this->makeComponent($period, $class, Subject::create(['code' => 'OTHER', 'name' => 'Mapel Guru Lain']), $coach);
        $coachOnly = User::factory()->create(['role' => UserRole::Teacher]);
        $activity = Extracurricular::create(['name' => 'Ekskul Uji', 'academic_year_id' => $year->id, 'coach_user_id' => $coachOnly->id, 'is_active' => true]);
        $activity->participants()->attach($student);
        $nonParticipant = $class->students()->create(['student_number' => '0099', 'full_name' => 'Siswa Bukan Peserta Ekskul', 'is_active' => true]);

        $index = route('reports.exam-report.index', ['academic_year_id' => $year->id, 'semester' => 'odd']);
        $tp = route('reports.exam-report.show', [$period, $class, 'section' => 'objectives']);
        $template = route('reports.exam-report.objective.template', $component);
        $this->actingAs($teacher)->get($index)->assertOk()->assertSee('Input Nilai')->assertSee('Cek Penilaian')
            ->assertDontSee('Pelengkap Rapor')->assertDontSee('Nilai Ekskul');
        $this->get($tp)->assertOk()->assertSee('Impor TP')->assertSee('Tambah / edit TP')->assertDontSee('Mapel Guru Lain');
        $this->get($tp.'&component='.$otherComponent->id)->assertNotFound();
        $this->get($template)->assertDownload('template-tujuan-pembelajaran.xlsx');

        $path = app(StudentSpreadsheetService::class)->createWorkbook(['Tujuan Pembelajaran'], [
            ['Analisis data terstruktur.'], ['Menjelaskan hasil dengan jelas.'],
        ], 'TP');
        try {
            $file = new UploadedFile($path, 'tp.xlsx', test: true);
            $this->put(route('reports.exam-report.objective.update', $component), ['tp_file' => $file])->assertSessionHasNoErrors();
        } finally {
            unlink($path);
        }
        $this->get($tp)->assertOk()->assertSee('Analisis data terstruktur')->assertSee('Menjelaskan hasil dengan jelas');
        $this->get(route('reports.exam-report.show', [$period, $class, 'section' => 'status']))
            ->assertOk()->assertSee('Belum lengkap')->assertDontSee('Mapel Guru Lain');

        $this->actingAs($coachOnly)->get($index.'&section=activities')->assertOk()->assertSee('Nilai Ekskul')->assertDontSee('Input Nilai');
        $this->get($template)->assertForbidden();
        $this->get(route('reports.exam-report.complements', [$period, $class]))->assertOk()->assertSee($student->full_name)
            ->assertDontSee($nonParticipant->full_name)->assertDontSee('Publikasi rapor siswa');
    }

    private function context(): array
    {
        $year = AcademicYear::create(['name' => '2026/2027', 'starts_on' => '2026-07-01', 'ends_on' => '2027-06-30', 'is_active' => true]);
        $teacher = User::factory()->create(['role' => UserRole::Teacher]);
        $wali = User::factory()->create(['name' => 'Nama Wali Kelas Uji', 'role' => UserRole::Teacher]);
        $class = SchoolClass::create(['academic_year_id' => $year->id, 'name' => 'X AKL 1', 'grade_level' => 10, 'homeroom_teacher_user_id' => $wali->id]);
        $student = $class->students()->create(['student_number' => '0037', 'nisn' => '0015342768', 'full_name' => 'Siswa Uji Rapor', 'is_active' => true]);
        $period = $this->period($year, Semester::Odd);
        $subject = Subject::create(['code' => 'INF', 'name' => 'Informatika', 'is_active' => true]);
        $component = $this->makeComponent($period, $class, $subject, $teacher);

        return [$year, $period, $class, $student, $component, $teacher, $wali];
    }

    private function period(AcademicYear $year, Semester $semester): AssessmentPeriod
    {
        $odd = $semester === Semester::Odd;

        return AssessmentPeriod::create([
            'academic_year_id' => $year->id, 'code' => $odd ? 'ASAS-GANJIL' : 'ASAS-GENAP',
            'name' => $odd ? 'Asesmen Ganjil' : 'Asesmen Genap', 'type' => AssessmentType::ASAS, 'semester' => $semester,
            'starts_on' => $odd ? '2026-11-30' : '2027-06-07', 'ends_on' => $odd ? '2026-12-10' : '2027-06-12',
        ]);
    }

    private function makeComponent(AssessmentPeriod $period, SchoolClass $class, Subject $subject, User $teacher): AssessmentSubject
    {
        return AssessmentSubject::create([
            'assessment_period_id' => $period->id, 'school_class_id' => $class->id,
            'subject_id' => $subject->id, 'teacher_user_id' => $teacher->id,
        ]);
    }

    private function workbook(TestResponse $response): ZipArchive
    {
        $response->assertOk()->assertDownload()->assertHeader('Cache-Control', 'no-store, private');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));

        return $zip;
    }
}
