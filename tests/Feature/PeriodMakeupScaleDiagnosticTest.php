<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AcademicYear;
use App\Models\AssessmentPeriod;
use App\Models\Campus;
use App\Models\ExamAssignment;
use App\Models\ExamSession;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PeriodMakeupScaleDiagnosticTest extends TestCase
{
    use RefreshDatabase;

    public function test_period_makeup_can_schedule_129_components_using_mysql(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->withoutVite();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-07 19:45:00', 'Asia/Jakarta'));
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $year = AcademicYear::create([
            'name' => '2026/2027', 'starts_on' => '2026-07-01', 'ends_on' => '2027-06-30', 'is_active' => true,
        ]);
        $period = AssessmentPeriod::create([
            'academic_year_id' => $year->id, 'code' => 'ASAS-GANJIL-UJI', 'name' => 'Uji skala Wajib Susulan',
            'type' => 'aas', 'semester' => 'odd', 'status' => 'active', 'starts_on' => '2026-11-30', 'ends_on' => '2026-12-09',
        ]);
        $campus = Campus::create([
            'name' => 'Kampus Uji', 'latitude' => -6.2, 'longitude' => 106.8,
            'radius_meters' => 100, 'max_accuracy_meters' => 50, 'is_active' => true,
        ]);
        $subjects = collect(range(1, 15))->map(fn (int $index) => Subject::create([
            'code' => 'MP-'.$index, 'name' => 'Mata pelajaran '.$index, 'is_active' => true,
        ]));
        $groups = $subjects->map(fn () => (string) Str::uuid());

        foreach (range(1, 9) as $index) {
            $class = SchoolClass::create(['academic_year_id' => $year->id, 'name' => 'X-'.$index, 'grade_level' => 10]);
            $students = User::factory()->count($index === 9 ? 23 : 24)->create(['role' => UserRole::Student])
                ->map(fn (User $user) => Student::create([
                    'user_id' => $user->id, 'school_class_id' => $class->id, 'student_number' => (string) $user->id,
                    'full_name' => $user->name, 'is_active' => true,
                ]));
            $students->each(fn (Student $student) => $student->examPeriods()->attach($period));
            foreach ($subjects->take($index <= 3 ? 15 : 14) as $slot => $subject) {
                $component = $period->assessmentSubjects()->create(['school_class_id' => $class->id, 'subject_id' => $subject->id]);
                $session = $component->examSessions()->create([
                    'campus_id' => $campus->id, 'kind' => 'regular', 'status' => 'closed',
                    'starts_at' => '2026-12-06 08:00:00', 'ends_at' => '2026-12-06 09:15:00',
                    'duration_minutes' => 75, 'schedule_group_id' => $groups[$slot],
                ]);
                ExamAssignment::query()->insert($students->skip(1)->values()->map(fn (Student $student, int $offset) => [
                    'assessment_subject_id' => $component->id, 'exam_session_id' => $session->id, 'student_id' => $student->id,
                    'status' => $offset === 0 ? 'absent' : 'completed', 'assigned_at' => $session->starts_at,
                    'created_at' => now(), 'updated_at' => now(),
                ])->all());
            }
        }

        $route = route('scheduling.periods.makeup', $period);
        $input = [
            'makeup_mode' => 'required', 'campus_id' => $campus->id,
            'makeup_starts_on' => '2026-12-08', 'makeup_ends_on' => '2026-12-08',
            'makeup_start_time' => '08:00', 'makeup_end_time' => '14:00', 'makeup_status' => 'published',
        ];
        $this->actingAs($admin)->post($route, $input)->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.message', '258 penugasan peserta dijadwalkan. 129 sesi susulan baru dibuat.');
        $this->assertSame(129, ExamSession::query()->where('kind', 'makeup')->count());
        $this->post($route, $input)->assertSessionHasNoErrors();
        $this->assertSame(129, ExamSession::query()->where('kind', 'makeup')->count());
    }
}
