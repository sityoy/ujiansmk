<?php

namespace Tests\Feature;

use App\Enums\AssessmentType;
use App\Enums\AssignmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\ExamQuestionType;
use App\Enums\PeriodStatus;
use App\Enums\Semester;
use App\Enums\MakeupMode;
use App\Enums\SessionKind;
use App\Enums\SessionStatus;
use App\Enums\UserRole;
use App\Models\AcademicYear;
use App\Models\AssessmentPeriod;
use App\Models\AssessmentSubject;
use App\Models\Campus;
use App\Models\ExamAssignment;
use App\Models\ExamAttempt;
use App\Models\ExamAttemptReset;
use App\Models\ExamSession;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GroupedSchedulingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(7, 0));
    }

    public function test_operations_weekday_and_activity_class_filters_apply_to_pages_and_refresh(): void
    {
        [$components, $campus] = $this->makeComponents();
        $this->post(route('scheduling.sessions.store'), [
            ...$this->scheduleData($components[0], $campus),
            'starts_at' => '2026-11-16T08:00', 'ends_at' => '2026-11-16T09:15',
        ])->assertSessionHasNoErrors();
        $this->post(route('scheduling.sessions.store'), [
            ...$this->scheduleData($components[3], $campus), 'scope' => 'class',
            'starts_at' => '2026-11-17T08:00', 'ends_at' => '2026-11-17T09:15',
        ])->assertSessionHasNoErrors();

        $this->get(route('operations.index', ['weekday' => 1, 'activity_refresh' => 60]))
            ->assertOk()->assertSee('Aktivitas pengerjaan terbaru')->assertSee('Rekap Semua Kelas')
            ->assertSee('Rekap peserta per kelas')->assertSee('Total semua kelas')
            ->assertSee('Peserta X-1')->assertSee('Peserta X-3')->assertSee('Belum mulai')
            ->assertDontSee('Peserta XI-1')
            ->assertViewHas('sessions', fn ($sessions) => $sessions->total() === 1)
            ->assertViewHas('activity', fn ($activity) => $activity->total() === 3)
            ->assertViewHas('classTotals', fn ($totals) => $totals['total'] === 3 && $totals['scheduled'] === 3);

        $emptyClassId = $components[2]->school_class_id;
        Student::query()->where('school_class_id', $emptyClassId)->update(['is_active' => false]);
        $this->get(route('operations.index', ['weekday' => 1, 'status' => 'published']))
            ->assertOk()->assertViewHas('classRecap', fn ($recap) => $recap->count() === 3
                && $recap->firstWhere('id', $emptyClassId)['statistics']['total'] === 0)
            ->assertViewHas('classTotals', fn ($totals) => $totals['total'] === 2);

        $args = ['weekday' => 1, 'activity_class_id' => $components[1]->school_class_id, 'activity_refresh' => 60];
        $result = $this->getJson(route('operations.activity', $args))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->json('html');
        $this->assertStringContainsString('Peserta X-2', $result);
        $this->assertStringContainsString('data-class-recap-row="'.$components[1]->school_class_id.'"', $result);
        $this->assertStringNotContainsString('data-class-recap-row="'.$components[0]->school_class_id.'"', $result);
        $this->assertStringNotContainsString('Peserta X-1', $result);
        $this->assertStringNotContainsString('Peserta XI-1', $result);
        $this->assertStringContainsString('action="'.route('operations.index').'#aktivitas-pengerjaan"', $result);
        $this->assertStringContainsString('name="activity_refresh" value="60"', $result);
        $this->assertStringNotContainsString('<option value="all"', $result);
        $otherSubject = Subject::create(['code' => 'INF-RKP', 'name' => 'Informatika Rekap', 'is_active' => true]);
        $component = $components[1]->replicate()->fill(['subject_id' => $otherSubject->id]);
        $component->save();
        $this->post(route('scheduling.sessions.store'), [
            ...$this->scheduleData($component, $campus), 'scope' => 'class',
            'starts_at' => '2026-11-16T10:00', 'ends_at' => '2026-11-16T11:15',
        ])->assertSessionHasNoErrors();
        $subjectResult = $this->getJson(route('operations.activity', $args + ['activity_subject_id' => $otherSubject->id]))
            ->assertOk()->json('html');
        $this->assertStringContainsString('Informatika Rekap', $subjectResult);
        $this->assertStringNotContainsString('Administrasi Pajak', $subjectResult);

        $this->actingAs($components[2]->teacher);
        $restricted = $this->getJson(route('operations.activity', $args))->assertOk()->json('html');
        $this->assertStringNotContainsString('Peserta X-2', $restricted);
        $this->assertStringContainsString('Tidak ada peserta', $restricted);
        $this->getJson(route('operations.activity', ['weekday' => 8]))->assertUnprocessable();
        $this->actingAs(User::factory()->create(['role' => UserRole::Student]))
            ->getJson(route('operations.activity'))->assertForbidden();
    }

    public function test_activity_schedule_filters_by_grade_and_includes_active_and_archived_incidents_in_reports(): void
    {
        [$components, $campus] = $this->makeComponents();
        $otherSubject = Subject::create(['code' => 'DAY-INF', 'name' => 'Informatika Hari Berikutnya', 'is_active' => true]);
        $otherComponent = $components[0]->replicate()->fill(['subject_id' => $otherSubject->id]);
        $otherComponent->save();
        foreach ([$components[0], $components[3], $otherComponent] as $i => $component) {
            $this->post(route('scheduling.sessions.store'), [
                ...$this->scheduleData($component, $campus),
                'scope' => $i === 0 ? 'grade' : 'class',
                'starts_at' => $i === 2 ? '2026-11-17 08:00:00' : '2026-11-16 08:00:00',
            ])->assertSessionHasNoErrors();
        }
        $session = $components[0]->examSessions()->sole();
        $assignment = $session->assignments()->sole();
        $assignment->attemptResets()->create([
            'original_attempt_id' => 999,
            'performed_by_user_id' => auth()->id(),
            'reason' => 'Alasan pemeriksaan dari percobaan lama',
            'snapshot' => [
                'answers' => [['answer' => 'ISI JAWABAN RAHASIA']],
                'security_incidents' => [[
                    'category' => 'tab_hidden', 'occurred_at' => '2026-11-16T08:06:00+07:00',
                    'details' => ['counted' => true],
                ]],
            ],
        ]);
        $attempt = $assignment->attempt()->create([
            'status' => AttemptStatus::Submitted, 'started_at' => '2026-11-16 08:12:00',
            'violation_count' => 1, 'device_session_hash' => str_repeat('c', 64),
        ]);
        $attempt->securityIncidents()->create([
            'category' => 'fullscreen_exit', 'severity' => 1, 'occurred_at' => '2026-11-16 08:13:00',
            'details' => ['counted' => true, 'context' => ['viewport_width' => 313, 'viewport_height' => 717]],
        ]);
        $filters = ['activity_date' => '2026-11-16', 'activity_grade_level' => 10];
        $this->get(route('operations.index', $filters))->assertOk()
            ->assertSee('Semua Kelas X')->assertSee('Semua Kelas XI')->assertSee('Selasa, 17 November 2026')
            ->assertViewHas('activitySubjects', fn ($subjects) => $subjects->pluck('id')->all() === [$components[0]->subject_id])
            ->assertViewHas('activity', fn ($activity) => $activity->total() === 3);
        $dayTwo = $this->get(route('operations.index', ['activity_date' => '2026-11-17', 'activity_grade_level' => 10]));
        $dayTwo->assertOk()->assertViewHas('activitySubjects', fn ($subjects) => $subjects->pluck('id')->all() === [$otherSubject->id])
            ->assertViewHas('activity', fn ($activity) => $activity->total() === 1);
        $poll = $this->getJson(route('operations.activity', $filters))->assertOk()->json('html');
        $this->assertStringContainsString('Peserta X-3', $poll);
        $this->assertStringNotContainsString('Peserta XI-1', $poll);

        foreach ([route('operations.activity.recap', $filters), route('operations.sessions.recap', [$session, 'class' => 'all'])] as $report) {
            $this->get($report)->assertOk()->assertSee('Riwayat pengawasan peserta')
                ->assertSeeInOrder(['Berpindah tab/aplikasi', 'Ujian diulang oleh pengawas', 'Keluar layar penuh'])
                ->assertSee('16/11/2026 08:06:00')->assertSee('Alasan pemeriksaan dari percobaan lama')
                ->assertDontSee('ISI JAWABAN RAHASIA')->assertDontSee('Layar 313×717')->assertDontSee('Peserta XI-1');
        }
    }

    public function test_operations_reports_use_the_full_filtered_roster_and_respect_session_access(): void
    {
        [$components, $campus] = $this->makeComponents();
        foreach (range(1, 42) as $number) {
            Student::create([
                'school_class_id' => $components[0]->school_class_id,
                'student_number' => 'RKP-'.$number,
                'nisn' => (string) (1010000000 + $number),
                'full_name' => sprintf('Peserta Rekap %03d Dengan Nama Lengkap Panjang Untuk Pemeriksaan Tata Letak', $number),
                'is_active' => true,
            ]);
        }
        $this->post(route('scheduling.sessions.store'), $this->scheduleData($components[0], $campus))
            ->assertSessionHasNoErrors();
        $session = $components[0]->examSessions()->sole();
        $restrictedSession = $components[2]->examSessions()->sole();
        $otherSubject = Subject::create(['code' => 'INF-RKP', 'name' => 'Informatika Rekap', 'is_active' => true]);
        $otherComponent = $components[3]->replicate()->fill(['subject_id' => $otherSubject->id]);
        $otherComponent->save();
        $this->post(route('scheduling.sessions.store'), [
            ...$this->scheduleData($otherComponent, $campus), 'scope' => 'class',
        ])->assertSessionHasNoErrors();

        $search = ['session_search' => 'ADM', 'activity_q' => 'Peserta Rekap', 'attempts_per_page' => 10];
        $this->get(route('operations.index', $search))
            ->assertOk()->assertSee('Cari Mapel')->assertSee('Unduh Rekap PDF / Gambar')
            ->assertSee('formaction="'.route('operations.activity.recap').'"', false)
            ->assertViewHas('sessions', fn ($sessions) => $sessions->total() === 1)
            ->assertViewHas('activity', fn ($activity) => $activity->total() === 42 && $activity->count() === 10)
            ->assertViewHas('classTotals', fn ($totals) => $totals['total'] === 42);
        $this->get(route('operations.index', ['session_search' => 'Informatika']))
            ->assertOk()->assertSee('Informatika Rekap')->assertDontSee('Administrasi Pajak')
            ->assertViewHas('sessions', fn ($sessions) => $sessions->total() === 1);
        $poll = $this->getJson(route('operations.activity', ['activity_q' => '1010000042'] + $search))->assertOk()->json('html');
        $this->assertStringContainsString('Peserta Rekap 042', $poll);
        $this->assertStringNotContainsString('Peserta Rekap 041', $poll);
        $this->get(route('operations.activity.recap', [
            'activity_q' => 'RKP-42', 'activity_date' => '2026-11-11',
            'activity_class_id' => $components[0]->school_class_id, 'activity_subject_id' => $components[0]->subject_id,
        ] + $search))
            ->assertOk()->assertSee('Peserta Rekap 042')->assertDontSee('Peserta Rekap 041')
            ->assertSee('Rabu, 11 November 2026')->assertSee('X-1 · Administrasi Pajak')
            ->assertViewHas('classTotals', fn ($totals) => $totals['total'] === 1);
        $this->get(route('operations.activity.recap', $search))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('data-print-table-pages', false)->assertSee('Unduh gambar PNG')
            ->assertSee('Peserta Rekap 001')->assertSee('Peserta Rekap 042')
            ->assertDontSee('Informatika Rekap')
            ->assertViewHas('participants', fn ($rows) => $rows->count() === 42);

        $reportContext = ['class' => 'all', 'q' => 'Peserta Rekap', 'status' => 'scheduled', 'per_page' => 10];
        $this->get(route('operations.sessions.show', [$session, ...$reportContext]))->assertOk()
            ->assertSee('formaction="'.route('operations.sessions.recap', $session).'"', false)
            ->assertViewHas('statistics', fn ($totals) => $totals['total'] === 42 && $totals['scheduled'] === 42);
        $this->get(route('operations.sessions.recap', [$session, ...$reportContext]))
            ->assertOk()->assertSee('Administrasi Pajak · Semua Kelas')->assertSee('Rekap peserta per kelas · sesuai filter')
            ->assertSee('Peserta Rekap 042')->assertSee('Belum tercatat')->assertSee('1010000042')
            ->assertDontSee('Peserta X-3')
            ->assertViewHas('classTotals', fn ($totals) => $totals['total'] === 42 && $totals['scheduled'] === 42)
            ->assertViewHas('participants', fn ($rows) => $rows->count() === 42);
        $this->get(route('operations.sessions.recap', [$session, 'status' => 'submitted']))
            ->assertOk()->assertSee('Tidak ada peserta sesuai filter.')
            ->assertViewHas('classTotals', fn ($totals) => $totals['total'] === 0);

        foreach (['RKP-41', 'RKP-42'] as $number) {
            $session->assignments()->whereHas('student', fn ($query) => $query->where('student_number', $number))->sole()
                ->attempt()->create([
                    'status' => AttemptStatus::InProgress, 'started_at' => '2026-11-11 08:10:00',
                    'device_session_hash' => hash('sha256', $number),
                    'security_locked_at' => $number === 'RKP-42' ? '2026-11-11 08:13:00' : null,
                ]);
        }
        $this->get(route('operations.sessions.recap', [$session, 'status' => 'in_progress']))
            ->assertOk()->assertSee('Peserta Rekap 041')->assertDontSee('Peserta Rekap 042')
            ->assertViewHas('classTotals', fn ($totals) => $totals['total'] === 1 && $totals['locked'] === 0);
        $this->get(route('operations.sessions.recap', [$session, 'status' => 'locked']))
            ->assertOk()->assertSee('Peserta Rekap 042')->assertDontSee('Peserta Rekap 041')
            ->assertViewHas('classTotals', fn ($totals) => $totals['total'] === 1 && $totals['locked'] === 1);
        $this->getJson(route('operations.sessions.progress', [$session, ...$reportContext]))
            ->assertOk()->assertJsonPath('statistics.total', 40)->assertJsonPath('statistics.scheduled', 40);

        $activityScope = [
            'activity_date' => '2026-11-11', 'activity_class_id' => $components[0]->school_class_id,
            'activity_subject_id' => $components[0]->subject_id, 'status' => 'published',
        ] + $search;
        $lockedActivity = ['activity_status' => 'locked'] + $activityScope;
        $this->get(route('operations.index', $lockedActivity))
            ->assertOk()->assertSee('Status peserta')->assertSee('name="activity_status"', false)
            ->assertSee('Peserta Rekap 042')->assertDontSee('Peserta Rekap 041')
            ->assertViewHas('classTotals', fn ($totals) => $totals['total'] === 1 && $totals['locked'] === 1);
        $lockedHtml = $this->getJson(route('operations.activity', $lockedActivity))->assertOk()->json('html');
        $this->assertStringContainsString('Peserta Rekap 042', $lockedHtml);
        $this->assertStringContainsString('activity_status=locked', $lockedHtml);
        $this->assertStringNotContainsString('Peserta Rekap 041', $lockedHtml);
        $this->getJson(route('operations.activity', ['activity_status' => 'published']))->assertUnprocessable();

        $pendingActivity = ['activity_status' => 'scheduled', 'attempts_page' => 2] + $activityScope;
        $this->get(route('operations.index', $pendingActivity))
            ->assertOk()->assertViewHas('activity', fn ($activity) => $activity->total() === 40
                && $activity->currentPage() === 2 && str_contains($activity->nextPageUrl(), 'activity_status=scheduled'));
        $this->get(route('operations.activity.recap', $pendingActivity))
            ->assertOk()->assertSee('Status peserta Belum Mengerjakan')
            ->assertSee('Peserta Rekap 001')->assertSee('Peserta Rekap 040')->assertDontSee('Peserta Rekap 042')
            ->assertViewHas('participants', fn ($rows) => $rows->count() === 40);

        $this->actingAs($components[0]->teacher);
        $this->get(route('operations.sessions.recap', [$session, 'class' => 'all']))
            ->assertOk()->assertSee('Peserta X-2')->assertDontSee('Peserta X-3');
        $this->get(route('operations.sessions.recap', $restrictedSession))->assertForbidden();
        $this->get(route('operations.activity.recap', ['activity_class_id' => $components[2]->school_class_id]))
            ->assertOk()->assertDontSee('Peserta X-3');
        $this->actingAs(User::factory()->create(['role' => UserRole::Student]))
            ->get(route('operations.activity.recap'))->assertForbidden();
    }

    public function test_shared_participant_monitor_filters_published_sessions_and_exposes_only_status(): void
    {
        [$components, $campus] = $this->makeComponents();
        $year = $components[0]->assessmentPeriod->academicYear;
        $otherYear = AcademicYear::create([
            'name' => '2027/2028', 'starts_on' => '2027-07-01', 'ends_on' => '2028-06-30', 'is_active' => false,
        ]);

        foreach (range(1, 33) as $number) {
            Student::create([
                'school_class_id' => $components[0]->school_class_id,
                'student_number' => 'PRIVATE-NIS-'.$number,
                'nisn' => (string) (1000000000 + $number),
                'full_name' => sprintf('Peserta Bersama %02d', $number),
                'is_active' => true,
            ]);
        }

        $this->post(route('scheduling.sessions.store'), $this->scheduleData($components[0], $campus))
            ->assertSessionHasNoErrors();
        $session = $components[0]->examSessions()->sole();
        $assignment = $session->assignments()->whereHas('student', fn ($students) => $students->where('full_name', 'Peserta Bersama 33'))->sole();
        $session->update(['room_name' => 'Lab Jadwal']);
        \Illuminate\Support\Facades\DB::table('student_exam_rooms')->insert([
            'assessment_period_id' => $components[0]->assessmentPeriod->id,
            'student_id' => $assignment->student_id,
            'room_name' => 'Lab Komputer 2',
        ]);
        $attempt = ExamAttempt::create([
            'exam_assignment_id' => $assignment->id,
            'status' => AttemptStatus::Submitted,
            'score' => 98.73,
            'started_at' => now(), 'submitted_at' => now()->addMinutes(20),
            'device_session_hash' => str_repeat('a', 64),
            'violation_count' => 3, 'security_enabled' => true,
        ]);

        $attempt->securityIncidents()->create([
            'category' => 'tab_hidden', 'occurred_at' => now(),
            'details' => ['counted' => true, 'context' => ['viewport_width' => 437]],
        ]);
        $assignment->attemptResets()->create([
            'original_attempt_id' => 999, 'performed_by_user_id' => auth()->id(), 'reason' => 'Akses internal operator',
            'snapshot' => ['security_incidents' => [['category' => 'fullscreen_exit', 'occurred_at' => now()->toIso8601String(),
                'details' => ['counted' => false, 'reason' => 'Catatan rahasia']]]],
        ]);

        $otherSubject = Subject::create(['code' => 'PB-INF', 'name' => 'Informatika Bersama', 'is_active' => true]);
        $otherComponent = $components[3]->replicate()->fill(['subject_id' => $otherSubject->id]);
        $otherComponent->save();
        $this->post(route('scheduling.sessions.store'), [
            ...$this->scheduleData($otherComponent, $campus),
            'scope' => 'class', 'starts_at' => '2026-11-12 08:00:00',
        ])->assertSessionHasNoErrors();

        $draftSubject = Subject::create(['code' => 'PB-DRAFT', 'name' => 'Mapel Draf Rahasia', 'is_active' => true]);
        $draft = $components[4]->replicate()->fill(['subject_id' => $draftSubject->id]);
        $draft->save();
        $this->post(route('scheduling.sessions.store'), [
            ...$this->scheduleData($draft, $campus),
            'scope' => 'class', 'status' => 'draft',
        ])->assertSessionHasNoErrors();

        $this->get(route('operations.index'))->assertOk()->assertSee('Buat Tautan + Riwayat')->assertSee('Buat Tautan Status');
        $this->post(route('operations.participant-monitor-links.store'))
            ->assertRedirect(route('operations.index').'#tautan-pemantauan')
            ->assertSessionHas('participantMonitorLink.year', $year->name);
        $link = session('participantMonitorLink.url');
        $this->post(route('operations.participant-monitor-links.store'), ['history' => '1'])->assertRedirect()->assertSessionHas('participantMonitorLink.includes_history', true);
        $historyLink = session('participantMonitorLink.url');

        $this->actingAs($components[0]->teacher)
            ->get(route('operations.index'))->assertOk()->assertDontSee('Buat Tautan');
        $this->post(route('operations.participant-monitor-links.store'))->assertForbidden();
        auth()->logout();

        $this->get(route('participant-monitor.show', $year))->assertForbidden();
        $this->get($link)
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('Informatika Bersama')->assertSee('Berikutnya')->assertSee('Buat Tautan + Riwayat')->assertDontSee('Mapel Draf Rahasia')
            ->assertViewHas('participants', fn ($rows) => $rows->total() === 37 && $rows->count() === 10);

        $next = $this->get($link.'&page=4')->assertOk()->assertSee('Peserta Bersama 33');
        $previous = $next->viewData('participants')->previousPageUrl();
        $this->get($previous)->assertOk();

        $this->get($link.'&subject_id='.$components[0]->subject_id.'&class_id='.$components[0]->school_class_id.'&q=Peserta%20Bersama%2033&date=2026-11-11')
            ->assertOk()->assertSee('Peserta Bersama 33')->assertSee('Dikumpulkan')
            ->assertDontSee('98.73')->assertDontSee('PRIVATE-NIS-33')->assertDontSee('1000000033')->assertDontSee('Insiden')
            ->assertViewHas('participants', fn ($rows) => $rows->total() === 1 && !isset($rows->first()->score));
        $this->get($link.'&subject_id='.$otherSubject->id.'&date=2026-11-11')
            ->assertOk()->assertSee('Tidak ada peserta sesuai filter.');
        $this->get($link.'&room=Lab%20Komputer%202&date=2026-11-11')
            ->assertOk()->assertSee('Lab Jadwal')->assertSee('Lab Komputer 2')
            ->assertSee('Peserta Bersama 33')->assertDontSee('Peserta Bersama 01')
            ->assertViewHas('participants', fn ($rows) => $rows->total() === 1 && $rows->first()->room_name === 'Lab Komputer 2');
        $this->get($link.'&room=Lab%20Jadwal')
            ->assertOk()->assertDontSee('Peserta Bersama 33')->assertSee('Peserta Bersama 01');
        $this->get($link.'&history=1')->assertForbidden();
        $this->get($link.'&class_scope=grade%3A10&date=2026-11-11')
            ->assertOk()->assertSee('Semua Kelas X')->assertSee('Rabu, 11 November 2026')
            ->assertDontSee('Peserta XI-1')->assertDontSee('Berpindah tab/aplikasi')
            ->assertViewHas('participants', fn ($rows) => $rows->total() === 36);
        $withHistory = $this->get($historyLink.'&class_scope=grade%3A10&q=Peserta%20Bersama%2033');
        $withHistory->assertOk()->assertSee('Insiden & riwayat')->assertSee('3/3 pelanggaran aktif')
            ->assertSee('Riwayat penugasan (WIB)')->assertSee('Ditugaskan · 11/11/2026 07:00:00')
            ->assertSee('Mulai mengerjakan · 11/11/2026 07:00:00')->assertSee('Jawaban dikumpulkan · 11/11/2026 07:20:00')
            ->assertSeeInOrder(['Keluar layar penuh', 'Ujian diulang oleh pengawas', 'Berpindah tab/aplikasi'])
            ->assertDontSee('Catatan rahasia')->assertDontSee('Akses internal operator')
            ->assertDontSee('viewport_width')->assertDontSee('PRIVATE-NIS-33')->assertDontSee('98.73');
        $this->get($historyLink.'&q=Peserta%20X-2')->assertOk()->assertSee('Ditugaskan')
            ->assertSee('Belum ada catatan insiden.')->assertDontSee('Mulai mengerjakan');
        $this->get($withHistory->viewData('participants')->url(1))->assertOk()->assertSee('Berpindah tab/aplikasi');
        $this->get($link.'&per_page=15')->assertOk()->assertSee('Data per halaman')
            ->assertSee('Menampilkan 1–15 dari 37')
            ->assertViewHas('participants', fn ($rows) => $rows->count() === 15);
        $historyPage = $this->get($historyLink.'&class_scope=grade%3A10&date=2026-11-11&per_page=20')
            ->assertOk()->assertSee('Menampilkan 1–20 dari 36');
        $this->get($historyPage->viewData('participants')->nextPageUrl())
            ->assertOk()->assertSee('Menampilkan 21–36 dari 36')->assertSee('Berpindah tab/aplikasi')
            ->assertDontSee('Akses internal operator');
        $this->get($historyLink.'&class_scope=grade%3A10&date=2026-11-11&per_page=all&page=8')
            ->assertOk()->assertSee('Menampilkan 1–36 dari 36')->assertSee('Peserta Bersama 01')->assertSee('Peserta X-3')
            ->assertSee('Berpindah tab/aplikasi')->assertDontSee('Peserta XI-1')->assertDontSee('Berikutnya')
            ->assertViewHas('participants', fn ($rows) => $rows->count() === 36 && $rows->currentPage() === 1);
        $this->get($link.'&class_scope=grade%3A99')->assertStatus(422);

        $this->get($link.'&date=invalid')->assertStatus(422);
        $this->get(str_replace('/pemantauan-peserta/'.$year->id, '/pemantauan-peserta/'.$otherYear->id, $link))->assertForbidden();
        $this->travel(8)->days();
        $this->get($link)->assertForbidden();
    }

    public function test_session_navigation_switches_days_subjects_and_grade_rosters_without_crossing_access(): void
    {
        [$components, $campus] = $this->makeComponents();
        foreach ($components->take(4) as $component) {
            $this->post(route('scheduling.sessions.store'), [
                ...$this->scheduleData($component, $campus), 'scope' => 'class',
            ])->assertSessionHasNoErrors();
        }
        $followingShift = $components[0]->examSessions()->sole()->replicate()->fill([
            'starts_at' => '2026-11-11 11:00:00', 'ends_at' => '2026-11-11 12:15:00',
        ]);
        $followingShift->save();
        $shiftStudent = Student::create([
            'school_class_id' => $components[0]->school_class_id,
            'student_number' => 'SHIFT',
            'full_name' => 'Peserta Jam Berikutnya',
            'is_active' => true,
        ]);
        $followingShift->assignments()->save($components[0]->examSessions()->first()->assignments()->sole()
            ->replicate()->fill(['student_id' => $shiftStudent->id]));

        $subject = Subject::create(['code' => 'INF-RKP', 'name' => 'Informatika Kompetensi', 'is_active' => true]);
        $other = $components[1]->replicate()->fill(['subject_id' => $subject->id]);
        $other->save();
        $this->post(route('scheduling.sessions.store'), [
            ...$this->scheduleData($other, $campus), 'scope' => 'class', 'starts_at' => '2026-11-12 09:00:00',
        ])->assertSessionHasNoErrors();
        $otherSession = $other->examSessions()->sole();
        $session = $components[0]->examSessions()->orderBy('starts_at')->firstOrFail();
        $peer = $components[1]->examSessions()->sole();
        $restricted = $components[2]->examSessions()->sole();

        $this->assertFalse($session->scheduleGroup()->whereKey($peer->id)->exists());
        $this->get(route('operations.sessions.show', $session))->assertOk()
            ->assertSee('Pindah Sesi Ujian')->assertSee('Semua Kelas X')->assertSee('Semua Kelas XI')
            ->assertSee('Kamis, 12 November 2026')->assertDontSee('Informatika Kompetensi')
            ->assertSee(route('operations.sessions.show', [$peer]).'#sesi-terpilih');
        $this->get(route('operations.sessions.show', [$session, 'schedule_date' => '2026-11-12', 'schedule_subject' => 'inf-rkp', 'schedule_grade' => 10]))
            ->assertOk()->assertSee('Informatika Kompetensi')
            ->assertSee(route('operations.sessions.show', [$otherSession, 'schedule_date' => '2026-11-12', 'schedule_grade' => 10, 'schedule_subject' => 'inf-rkp']).'#sesi-terpilih')
            ->assertViewHas('scheduleNavigator', fn ($navigation) => $navigation['groups']->count() === 1);
        $this->get(route('operations.sessions.show', [$session, 'schedule_subject' => 'tidak ada']))
            ->assertOk()->assertSee('Tidak ada jadwal ujian sesuai filter di periode ini.');

        $grade = ['class' => 'grade'];
        $this->get(route('operations.sessions.show', [$session, ...$grade]))->assertOk()
            ->assertSee('Administrasi Pajak · Semua Kelas X')->assertSee('Peserta X-2')->assertSee('Peserta X-3')
            ->assertDontSee('Peserta XI-1')->assertDontSee('Peserta Jam Berikutnya')
            ->assertViewHas('statistics', fn ($counts) => $counts['total'] === 3);
        $this->get(route('operations.sessions.recap', [$session, ...$grade]))->assertOk()
            ->assertSee('Administrasi Pajak · Semua Kelas X')->assertViewHas('classTotals', fn ($counts) => $counts['total'] === 3);
        $shiftAssignment = $followingShift->assignments()->sole();
        $visibleAssignment = $peer->assignments()->sole();
        $this->getJson(route('operations.sessions.progress', [$session, ...$grade, 'assignment_ids' => [$visibleAssignment->id, $shiftAssignment->id]]))
            ->assertOk()->assertJsonPath('statistics.total', 3)
            ->assertJsonPath('participants.'.$visibleAssignment->id.'.status', 'scheduled')
            ->assertJsonMissingPath('participants.'.$shiftAssignment->id);

        $this->actingAs($components[0]->teacher);
        $this->get(route('operations.sessions.show', [$session, ...$grade]))->assertOk()
            ->assertSee('Peserta X-2')->assertDontSee('Peserta X-3')
            ->assertDontSee(route('operations.sessions.show', $restricted).'#sesi-terpilih')
            ->assertViewHas('statistics', fn ($counts) => $counts['total'] === 2);
        $this->get(route('operations.sessions.show', $restricted))->assertForbidden();
    }

    public function test_schedule_covers_one_grade_across_teachers_and_keeps_class_rosters(): void
    {
        [$components, $campus] = $this->makeComponents();
        $data = [
            ...$this->scheduleData($components[0], $campus),
            'starts_at' => '2026-11-11T08:00',
            'ends_at' => '2026-11-11T09:15',
            'duration_minutes' => 10,
        ];
        $this->post(route('scheduling.sessions.store'), $data)->assertSessionHasNoErrors();
        $sessions = ExamSession::query()->orderBy('id')->get();
        $this->assertCount(3, $sessions);
        $this->assertSame(1, $sessions->pluck('schedule_group_id')->unique()->count());
        $this->assertNotNull($sessions->first()->schedule_group_id);
        $this->assertDatabaseCount('exam_assignments', 3);
        $this->assertFalse($components[3]->examSessions()->exists());
        $this->assertFalse($components[4]->examSessions()->exists());

        foreach ($sessions as $session) {
            $this->assertSame(75, (int) $session->duration_minutes);
            $this->assertSame('2026-11-11 09:15:00', $session->ends_at->toDateTimeString());
            $assignment = $session->assignments()->with('student')->firstOrFail();
            $this->assertSame($session->assessmentSubject->school_class_id, $assignment->student->school_class_id);
            $this->get(route('operations.sessions.show', $session))
                ->assertOk()->assertSee($assignment->student->full_name);
        }

        $this->get(route('operations.sessions.show', [$sessions[1], 'class' => 'all']))
            ->assertOk()->assertSee('Semua Kelas')->assertSee('Peserta X-1')
            ->assertSee('Peserta X-2')->assertSee('Peserta X-3')->assertDontSee('Peserta XI-1')
            ->assertSee('Total semua kelas')
            ->assertViewHas('classRecap', fn ($classes) => $classes->pluck('name')->all() === ['X-1', 'X-2', 'X-3'])
            ->assertViewHas('statistics', fn ($stats) => $stats['total'] === 3);
        $visible = $sessions[1]->assignments()->sole();
        $this->getJson(route('operations.sessions.progress', [$sessions[0], 'class' => 'all', 'assignment_ids' => [$visible->id]]))
            ->assertOk()->assertJsonPath('statistics.total', 3)
            ->assertJsonPath('class_recap.'.$components[1]->school_class_id.'.scheduled', 1)
            ->assertJsonPath('participants.'.$visible->id.'.status', 'scheduled');

        $this->post(route('scheduling.assign-class', [$components[0], $sessions[0]]))->assertSessionHasNoErrors();
        $this->post(route('scheduling.sessions.store'), $data)->assertSessionHasErrors('starts_at');
        $this->assertDatabaseCount('exam_sessions', 3);
        $this->assertDatabaseCount('exam_assignments', 3);

        $this->patch(route('scheduling.sessions.update', $sessions[0]), [
            ...$data, 'starts_at' => '2026-11-11T10:00', 'ends_at' => '2026-11-11T10:50',
            'rooms' => [$components[0]->id => 'Lab A', $components[1]->id => 'Lab B', $components[2]->id => 'Lab C'],
        ])->assertSessionHasNoErrors();
        foreach ($sessions as $session) {
            $this->assertSame('10:00', $session->fresh()->starts_at->format('H:i'));
            $this->assertSame('10:50', $session->fresh()->ends_at->format('H:i'));
            $this->assertSame(50, (int) $session->fresh()->duration_minutes);
        }
        $this->assertSame(['Lab A', 'Lab B', 'Lab C'], ExamSession::query()->orderBy('id')->pluck('room_name')->all());
        $this->patch(route('scheduling.sessions.update', $sessions[0]), [
            ...$data, 'starts_at' => '2026-11-11T12:00', 'ends_at' => '2026-11-11T12:50',
            'rooms' => [$components[0]->id => 'Lab A', $components[1]->id => 'Lab A', $components[2]->id => 'Lab C'],
        ])->assertSessionHasErrors('rooms');
        $this->assertSame('10:00', $sessions[0]->fresh()->starts_at->format('H:i'));

        $this->get(route('scheduling.index'))->assertOk()
            ->assertViewHas('components', fn ($groups): bool => $groups->total() === 3)
            ->assertSee('Tanggal dan jam selesai')->assertSee('name="ends_at"', false)
            ->assertSee('value="2026-11-11T10:50"', false)->assertSee('50 menit')
            ->assertDontSee('name="duration_minutes"', false)
            ->assertSee('Lihat peserta X-1')->assertSee('Lihat peserta X-2')->assertSee('Lihat peserta X-3');
        $this->get(route('scheduling.index', ['session_class_id' => $components[0]->school_class_id]))
            ->assertOk()->assertViewHas('components', fn ($groups): bool => $groups->total() === 1 && $groups->first()->scheduledClasses->count() === 3);
        $this->get(route('operations.index'))->assertOk()
            ->assertViewHas('sessions', fn ($groups): bool => $groups->total() === 1);

        $this->post(route('scheduling.sessions.store'), $this->scheduleData($components[3], $campus))
            ->assertSessionHasNoErrors();
        $this->post(route('scheduling.sessions.store'), $this->scheduleData($components[4], $campus))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('exam_sessions', 5);
        $this->assertSame(3, ExamSession::query()->distinct()->count('schedule_group_id'));
    }

    public function test_period_dates_and_group_session_dates_can_be_edited_independently(): void
    {
        [$components, $campus] = $this->makeComponents();
        $period = $components[0]->assessmentPeriod;
        $period->update(['starts_on' => '2026-11-30', 'ends_on' => '2026-11-20']);
        $edit = route('scheduling.periods.update', $period);
        $this->get(route('scheduling.index'))->assertOk()
            ->assertSee('Edit periode')->assertSee($edit)->assertSee('30/11/2026–20/11/2026');

        $schedule = [...$this->scheduleData($components[0], $campus), 'starts_at' => '2026-11-30 07:45:00'];
        $this->post(route('scheduling.sessions.store'), $schedule)->assertSessionHasNoErrors();
        $sessions = ExamSession::query()->orderBy('id')->get();
        $this->assertCount(3, $sessions);
        $this->assertDatabaseCount('exam_assignments', 3);
        $this->assertSame('2026-11-30 07:45:00', $sessions->first()->starts_at->toDateTimeString());

        $newDates = ['starts_on' => '2026-12-05', 'ends_on' => '2026-12-06'];
        $this->actingAs(User::factory()->create(['role' => UserRole::Teacher]))
            ->patch($edit, $newDates)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => UserRole::Committee]));
        $this->patch($edit, [...$newDates, 'ends_on' => '2026-12-04'])
            ->assertSessionHasErrorsIn('periodDates', 'ends_on');
        $this->patch($edit, $newDates)->assertSessionHasNoErrors();
        $this->assertSame('2026-12-05', $period->fresh()->starts_on->toDateString());
        $this->assertSame('2026-12-06', $period->fresh()->ends_on->toDateString());
        $this->assertSame(PeriodStatus::Published, $period->fresh()->status);
        $this->assertSame('2026-11-30 07:45:00', $sessions->first()->fresh()->starts_at->toDateTimeString());

        $this->patch(route('scheduling.sessions.update', $sessions->first()), [
            ...$schedule, 'starts_at' => '2026-12-01 07:45:00',
        ])->assertSessionHasNoErrors();
        $this->assertSame(3, ExamSession::query()->where('starts_at', '2026-12-01 07:45:00')->count());
        $this->post(route('scheduling.sessions.store'), [
            ...$schedule,
            'kind' => 'makeup',
            'source_session_id' => $sessions->first()->id,
            'starts_at' => '2026-12-02 07:45:00',
        ])->assertSessionHasNoErrors();
        $this->assertSame(3, ExamSession::query()->where('kind', 'makeup')->where('starts_at', '2026-12-02 07:45:00')->count());
        $this->assertDatabaseCount('exam_assignments', 3);
    }

    public function test_parallel_subject_variants_can_share_a_room_only_with_other_classes_at_the_same_grade(): void
    {
        [$components, $campus] = $this->makeComponents();
        $jenni = Subject::create(['name' => 'Akuntansi Dasar (Jenni)', 'code' => 'AKD-JENNI', 'is_active' => true]);
        $aziz = Subject::create(['name' => 'Akuntansi Dasar (Aziz)', 'code' => 'AKD-AZIZ', 'is_active' => true]);
        $otherVariant = Subject::create(['name' => 'Akuntansi Dasar (Dina)', 'code' => 'AKD-DINA', 'is_active' => true]);
        $components[0]->update(['subject_id' => $jenni->id]);
        $components[1]->update(['subject_id' => $jenni->id]);
        $components[2]->update(['subject_id' => $aziz->id]);
        $components[3]->update(['subject_id' => $otherVariant->id]);
        $components[4]->subject->update(['name' => 'Administrasi Pajak (Dina)']);
        $components[4]->schoolClass->update(['name' => 'X-4', 'grade_level' => 10]);

        $this->post(route('scheduling.sessions.store'), [
            ...$this->scheduleData($components[0], $campus),
            'rooms' => [$components[0]->id => 'Lab A', $components[1]->id => 'Lab B'],
        ])->assertSessionHasNoErrors();

        $parallel = $this->scheduleData($components[2], $campus);
        $this->post(route('scheduling.sessions.store'), [
            ...$parallel, 'room_name' => 'lab a',
        ])->assertSessionHasNoErrors();
        $azizSession = $components[2]->examSessions()->sole();
        $this->assertSame('08:00', $azizSession->starts_at->format('H:i'));
        $this->assertSame($components[2]->school_class_id, $azizSession->assignments()->sole()->student->school_class_id);

        $this->patch(route('scheduling.sessions.update', $azizSession), [
            ...$parallel, 'starts_at' => '2026-11-11 08:15:00', 'room_name' => 'Lab B',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Lab B', $azizSession->fresh()->room_name);

        $sameClass = $components[0]->replicate()->fill(['subject_id' => $aziz->id]);
        $sameClass->save();
        $this->post(route('scheduling.sessions.store'), [
            ...$this->scheduleData($sameClass, $campus), 'scope' => 'class', 'room_name' => 'Lab C',
        ])->assertSessionHasErrors('starts_at');

        foreach ([$components[3], $components[4]] as $blockedComponent) {
            $this->post(route('scheduling.sessions.store'), [
                ...$this->scheduleData($blockedComponent, $campus), 'scope' => 'class', 'room_name' => 'Lab A',
            ])->assertSessionHasErrors('room_name');
        }
        $this->assertDatabaseCount('exam_sessions', 3);
        $this->assertDatabaseCount('exam_assignments', 3);
    }

    public function test_regular_roster_follows_student_status_without_losing_exam_history(): void
    {
        [$components, $campus] = $this->makeComponents();
        $this->post(route('scheduling.sessions.store'), $this->scheduleData($components[0], $campus))
            ->assertSessionHasNoErrors();
        $session = $components[0]->examSessions()->sole();
        $original = $session->assignments()->sole();
        $student = Student::query()->where('student_number', 'INACTIVE')->sole();
        $attempt = ExamAttempt::create([
            'exam_assignment_id' => $original->id, 'status' => AttemptStatus::Submitted,
            'started_at' => now(), 'submitted_at' => now(), 'score' => 80, 'device_session_hash' => str_repeat('a', 64),
        ]);
        $activate = route('academic.students.toggle', $student);
        $this->patch($activate, ['is_active' => '1', 'roster_revision' => 0])->assertSessionHasNoErrors();
        $this->patch($activate, ['is_active' => '1', 'roster_revision' => 0])->assertSessionHasNoErrors();
        $this->assertSame($session->id, $student->examAssignments()->sole()->exam_session_id);
        $this->assertSame(2, $session->assignments()->visibleInRoster()->count());

        $this->patch(route('academic.students.bulk-status'), [
            'scope' => 'selected', 'is_active' => '0', 'roster_revision' => 0, 'inactive_reason' => 'Tidak mengikuti ujian.',
            'student_ids' => [$student->id, $original->student_id],
        ])->assertSessionHasNoErrors();
        $this->assertFalse($student->examAssignments()->exists());
        $this->assertModelExists($attempt);
        $this->assertSame(0, $session->assignments()->visibleInRoster()->count());
        $this->get(route('operations.sessions.show', $session))->assertOk()
            ->assertViewHas('statistics', fn (array $statistics) => $statistics['total'] === 0);

        // Deployment reconciles existing placements, and a repeated sync is safe.
        $student->update(['is_active' => true]);
        $migration = require database_path('migrations/2026_11_28_000200_sync_regular_exam_student_rosters.php');
        $migration->up();
        $this->artisan('exams:sync-student-roster')->assertSuccessful();
        $this->assertSame($session->id, $student->examAssignments()->sole()->exam_session_id);
        $this->assertSame(1, $session->assignments()->visibleInRoster()->count());
        $this->assertSame('80.00', $attempt->fresh()->score);
    }

    public function test_conflict_in_last_class_rolls_back_sessions_and_participants_in_all_classes(): void
    {
        [$components, $campus] = $this->makeComponents();
        $other = Subject::create(['name' => 'Mapel lain', 'code' => 'OTHER', 'is_active' => true]);
        $conflicting = AssessmentSubject::create([
            'assessment_period_id' => $components[2]->assessment_period_id,
            'subject_id' => $other->id, 'school_class_id' => $components[2]->school_class_id,
        ]);
        ExamSession::create([
            ...$this->scheduleData($conflicting, $campus),
            'ends_at' => '2026-11-11 09:15:00',
        ]);

        $this->post(route('scheduling.sessions.store'), $this->scheduleData($components[0], $campus))
            ->assertSessionHasErrors('starts_at');
        $this->assertDatabaseCount('exam_sessions', 1);
        $this->assertDatabaseCount('exam_assignments', 0);
    }

    public function test_unused_regular_schedule_can_be_deleted_and_recreated_for_all_its_classes(): void
    {
        [$components, $campus] = $this->makeComponents();
        $data = $this->scheduleData($components[0], $campus);
        $this->post(route('scheduling.sessions.store'), $data)->assertSessionHasNoErrors();
        $session = $components[1]->examSessions()->sole();
        $this->post(route('scheduling.sessions.store'), $this->scheduleData($components[3], $campus))
            ->assertSessionHasNoErrors();

        $this->delete(route('scheduling.sessions.destroy', $session))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('exam_sessions', 1);
        $this->assertDatabaseCount('exam_assignments', 1);
        $this->assertDatabaseCount('students', 6);
        $this->assertDatabaseCount('assessment_subjects', 5);
        $this->assertSame($components[3]->id, ExamAssignment::query()->sole()->assessment_subject_id);

        $this->post(route('scheduling.sessions.store'), $data)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('exam_sessions', 4);
        $this->assertDatabaseCount('exam_assignments', 4);
    }

    public function test_schedule_deletion_waits_for_individual_resets_and_preserves_their_audit(): void
    {
        [$components, $campus] = $this->makeComponents();
        $data = $this->scheduleData($components[0], $campus);
        $this->post(route('scheduling.sessions.store'), $data)->assertSessionHasNoErrors();
        $sessions = ExamSession::query()->orderBy('id')->get();
        $first = $sessions[0]->assignments()->sole();
        $second = $sessions[2]->assignments()->sole();
        $this->travelTo(now()->setTime(8, 10));
        $firstAttempt = ExamAttempt::create([
            'exam_assignment_id' => $first->id, 'status' => AttemptStatus::InProgress,
            'started_at' => now(), 'device_session_hash' => str_repeat('a', 64),
        ]);
        $secondAttempt = ExamAttempt::create([
            'exam_assignment_id' => $second->id, 'status' => AttemptStatus::Submitted,
            'started_at' => now()->subMinutes(5), 'submitted_at' => now(), 'score' => 80,
            'device_session_hash' => str_repeat('b', 64),
        ]);

        $delete = route('scheduling.sessions.destroy', $sessions[0]);
        $reason = ['reason' => 'Peserta ini perlu mengulang.'];
        $this->get(route('scheduling.index'))->assertOk()->assertSee('2 peserta masih memiliki percobaan ujian')
            ->assertDontSee('>Hapus jadwal</button>', false);
        $this->get(route('operations.sessions.show', $sessions[0]))->assertOk()
            ->assertSee('Reset dan ulang pada peserta ini')->assertDontSee('Reset seluruh ujian peserta');
        $this->delete($delete)->assertSessionHasErrors('session');
        $this->post(route('operations.assignments.reset-attempt', $first), $reason)->assertSessionHasNoErrors();
        $this->assertModelMissing($firstAttempt);
        $this->assertModelExists($secondAttempt);
        $this->delete($delete)->assertSessionHasErrors('session');

        $committee = User::factory()->create(['role' => UserRole::Committee]);
        $this->actingAs($committee);
        $this->post(route('operations.assignments.reset-attempt', $second), $reason)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('exam_attempts', 0);
        $this->get(route('scheduling.index'))->assertOk()->assertSee('>Hapus jadwal</button>', false);
        $this->actingAs($components[0]->teacher)->delete($delete)->assertForbidden();
        $this->actingAs($committee)->delete($delete)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('exam_sessions', 0);
        $this->assertDatabaseCount('exam_assignments', 0);
        $this->assertDatabaseCount('exam_attempt_resets', 2);
        $audit = ExamAttemptReset::query()->where('original_attempt_id', $secondAttempt->id)->sole();
        $this->assertNull($audit->exam_assignment_id);
        $this->assertSame($second->id, $audit->snapshot['deleted_schedule']['assignment_id']);
        $this->assertSame($second->student_id, $audit->snapshot['deleted_schedule']['student_id']);
        $this->assertSame($sessions[2]->id, $audit->snapshot['deleted_schedule']['session_id']);
        $this->assertSame('80.00', $audit->snapshot['score']);
        $this->assertSame($committee->id, $audit->performed_by_user_id);

        $this->post(route('scheduling.sessions.store'), $data)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('exam_sessions', 3);
        $this->assertDatabaseCount('exam_assignments', 3);
    }

    public function test_one_started_class_locks_the_whole_schedule_and_closure_is_shared(): void
    {
        [$components, $campus] = $this->makeComponents();
        $data = $this->scheduleData($components[0], $campus);
        $this->post(route('scheduling.sessions.store'), $data)->assertSessionHasNoErrors();
        $sessions = ExamSession::query()->orderBy('id')->get();
        $assignment = $sessions[2]->assignments()->firstOrFail();
        $attempt = ExamAttempt::create([
            'exam_assignment_id' => $assignment->id,
            'status' => AttemptStatus::InProgress,
            'started_at' => now(), 'device_session_hash' => str_repeat('a', 64),
        ]);
        $this->patch(route('scheduling.sessions.update', $sessions[0]), [
            ...$data, 'starts_at' => '2026-11-11 10:00:00',
        ])->assertSessionHasErrors('session');
        $this->assertSame(['08:00'], ExamSession::query()->get()->pluck('starts_at')->map(fn ($time) => $time->format('H:i'))->unique()->all());

        $this->patch(route('operations.sessions.status', $sessions[0]), ['status' => 'active'])
            ->assertSessionHasNoErrors();
        $this->assertSame(3, ExamSession::query()->where('status', SessionStatus::Active)->count());
        $this->travelTo(now()->setTime(8, 30));
        $this->patch(route('operations.sessions.status', $sessions[1]), ['status' => 'closed'])
            ->assertSessionHasNoErrors();
        $this->assertSame(3, ExamSession::query()->where('status', SessionStatus::Closed)->count());
        $this->assertSame(AttemptStatus::Submitted, $attempt->fresh()->status);
        $this->assertSame(2, ExamAssignment::query()->where('status', 'absent')->count());
        $this->patch(route('operations.sessions.status', $sessions[0]), ['status' => 'active'])
            ->assertSessionHasErrors('status');
        $this->assertSame(3, ExamSession::query()->where('status', SessionStatus::Closed)->count());
        $this->post(route('scheduling.assign-class', [$components[0], $sessions[0]]))
            ->assertSessionHasErrors('session');
    }

    public function test_makeup_sources_and_teacher_access_stay_with_the_correct_class(): void
    {
        [$components, $campus] = $this->makeComponents();
        $this->post(route('scheduling.sessions.store'), $this->scheduleData($components[0], $campus))
            ->assertSessionHasNoErrors();
        $regular = ExamSession::query()->orderBy('id')->get();
        $this->post(route('scheduling.sessions.store'), [
            ...$this->scheduleData($components[0], $campus),
            'kind' => 'makeup', 'starts_at' => '2026-11-12T13:00', 'ends_at' => '2026-11-12T14:10',
            'source_session_id' => $regular[0]->id,
        ])->assertSessionHasNoErrors();
        $makeup = ExamSession::query()->where('kind', 'makeup')->orderBy('id')->get();
        $this->assertCount(3, $makeup);
        $this->delete(route('scheduling.sessions.destroy', $regular[0]))->assertSessionHasErrors('session');
        $this->assertDatabaseCount('exam_sessions', 6);
        foreach ($makeup as $session) {
            $this->assertSame(70, (int) $session->duration_minutes);
            $this->assertSame($session->assessment_subject_id, $session->sourceSession->assessment_subject_id);
            $this->assertSame(0, $session->assignments()->count());
        }
        $assignment = $regular[2]->assignments()->firstOrFail();
        $this->get(route('scheduling.index'))->assertOk()
            ->assertSee('data-makeup-move', false)
            ->assertSee('data-component="'.$assignment->assessment_subject_id.'"', false);

        $groupId = $makeup[0]->schedule_group_id;
        $makeup[0]->update(['schedule_group_id' => null]);
        $this->post(route('scheduling.makeup.move'), [
            'assignment_id' => $assignment->id, 'makeup_session_id' => $makeup[0]->id,
        ])->assertSessionHasErrors('exam_session');
        $this->assertSame($regular[2]->id, $assignment->fresh()->exam_session_id);

        $makeup[0]->update(['schedule_group_id' => $groupId]);
        $this->post(route('scheduling.makeup.move'), [
            'assignment_id' => $assignment->id, 'makeup_session_id' => $makeup[0]->id,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($makeup[2]->id, $assignment->fresh()->exam_session_id);
        $this->assertDatabaseCount('exam_assignments', 3);
        $this->delete(route('scheduling.sessions.destroy', $makeup[0]))->assertSessionHasErrors('session');
        $this->assertDatabaseCount('exam_sessions', 6);

        $this->actingAs($components[0]->teacher)->get(route('operations.sessions.show', $regular[0]))
            ->assertOk()->assertDontSee('href="'.route('operations.sessions.show', $regular[2]).'"', false);
        $this->get(route('operations.sessions.show', [$regular[0], 'class' => 'all']))
            ->assertOk()->assertSee('Peserta X-1')->assertSee('Peserta X-2')->assertDontSee('Peserta X-3');
        $otherAssignment = $makeup[2]->assignments()->sole();
        $this->getJson(route('operations.sessions.progress', [$makeup[0], 'class' => 'all', 'assignment_ids' => [$otherAssignment->id]]))
            ->assertOk()->assertJsonPath('statistics.total', 0)
            ->assertJsonMissingPath('participants.'.$otherAssignment->id);
        $this->get(route('operations.sessions.show', $regular[2]))->assertForbidden();
        $this->patch(route('operations.sessions.status', $regular[0]), ['status' => 'active'])->assertForbidden();
    }

    public function test_makeup_can_share_a_window_and_be_edited_for_all_classes_before_attempts_start(): void
    {
        [$components, $campus] = $this->makeComponents();
        $data = $this->scheduleData($components[0], $campus);
        $this->post(route('scheduling.sessions.store'), $data)->assertSessionHasNoErrors();
        $source = $components[0]->examSessions()->sole();

        $otherSubject = Subject::create(['code' => 'OVERLAP', 'name' => 'Informatika', 'is_active' => true]);
        $otherComponent = $components[0]->replicate()->fill(['subject_id' => $otherSubject->id]);
        $otherComponent->save();
        $this->post(route('scheduling.sessions.store'), [
            ...$this->scheduleData($otherComponent, $campus), 'scope' => 'class', 'room_name' => 'Ruang A',
            'starts_at' => '2026-11-12 09:00:00',
        ])->assertSessionHasNoErrors();
        $otherSession = $otherComponent->examSessions()->sole();
        $otherAssignment = $otherSession->assignments()->sole();

        $makeup = [
            ...$data, 'kind' => 'makeup', 'makeup_mode' => 'required', 'source_session_id' => $source->id,
            'starts_at' => '2026-11-12 09:00:00', 'ends_at' => '2026-11-12 10:15:00',
            'rooms' => [$components[0]->id => 'Ruang A', $components[1]->id => 'Ruang A'],
        ];
        $this->post(route('scheduling.sessions.store'), $makeup)->assertSessionHasNoErrors();
        $target = $source->makeupSessions()->sole();
        $assignment = $source->assignments()->sole();
        $this->assertSame($assignment->student_id, $otherAssignment->student_id);
        $this->post(route('scheduling.makeup.move'), [
            'assignment_id' => $assignment->id, 'makeup_session_id' => $target->id,
        ])->assertSessionHasNoErrors();

        $update = [
            ...$makeup, 'makeup_mode' => 'subject', 'status' => 'active',
            'starts_at' => '2026-11-12 09:15:00', 'ends_at' => '2026-11-12 10:45:00',
        ];
        $route = route('scheduling.sessions.update', $target);
        $this->patch($route, $update)->assertSessionHasNoErrors();
        foreach ($target->scheduleGroup()->get() as $member) {
            $this->assertSame(MakeupMode::Subject, $member->makeup_mode);
            $this->assertSame(SessionStatus::Active, $member->status);
            $this->assertSame('2026-11-12 09:15:00', $member->starts_at->toDateTimeString());
            $this->assertSame(90, (int) $member->duration_minutes);
        }
        $this->assertSame($target->id, $assignment->fresh()->exam_session_id);
        $this->assertSame($otherSession->id, $otherAssignment->fresh()->exam_session_id);
        $this->assertSame('2026-11-12 09:00:00', $otherSession->fresh()->starts_at->toDateTimeString());

        $this->travelTo($target->fresh()->starts_at);
        $attempt = $assignment->attempt()->create([
            'status' => AttemptStatus::InProgress, 'started_at' => now(), 'device_session_hash' => str_repeat('a', 64),
        ]);
        $this->patch($route, [...$update, 'makeup_mode' => 'required'])->assertSessionHasErrors('session');
        $this->assertSame(MakeupMode::Subject, $target->fresh()->makeup_mode);
        $this->assertSame(AttemptStatus::InProgress, $attempt->fresh()->status);
    }

    public function test_required_makeup_excludes_archived_attempts_in_bulk_moves_and_schedule_edits(): void
    {
        [$components, $campus] = $this->makeComponents();
        $data = $this->scheduleData($components[0], $campus);
        $this->post(route('scheduling.sessions.store'), $data)->assertSessionHasNoErrors();
        $source = $components[0]->examSessions()->sole();
        $assignment = $source->assignments()->sole();
        $assignment->attemptResets()->create([
            'original_attempt_id' => 999,
            'performed_by_user_id' => auth()->id(),
            'reason' => 'Percobaan sebelumnya',
            'snapshot' => ['started_at' => '2026-11-11 08:05:00'],
        ]);
        $this->travelTo(now()->setTime(10, 0));

        $this->post(route('scheduling.periods.makeup', $components[0]->assessmentPeriod), [
            'makeup_mode' => 'required',
            'campus_id' => $campus->id, 'makeup_starts_on' => '2026-11-12', 'makeup_ends_on' => '2026-11-12',
            'makeup_start_time' => '08:00', 'makeup_end_time' => '09:15', 'makeup_status' => 'published',
        ])->assertSessionHasNoErrors();
        $this->assertSame($source->id, $assignment->fresh()->exam_session_id);
        $this->assertSame(2, ExamSession::query()->where('makeup_mode', MakeupMode::Required)->count());

        $makeup = [
            ...$data, 'scope' => 'class', 'kind' => 'makeup', 'source_session_id' => $source->id,
            'starts_at' => '2026-11-12 14:00:00',
        ];
        foreach (['required', 'subject'] as $mode) {
            $this->post(route('scheduling.sessions.store'), [...$makeup, 'makeup_mode' => $mode])->assertSessionHasNoErrors();
        }
        $required = $source->makeupSessions()->where('makeup_mode', MakeupMode::Required)->sole();
        $special = $source->makeupSessions()->where('makeup_mode', MakeupMode::Subject)->sole();
        $this->post(route('scheduling.makeup.move'), [
            'assignment_id' => $assignment->id, 'makeup_session_id' => $required->id,
        ])->assertSessionHasErrors('assignment');
        $this->post(route('scheduling.makeup.move'), [
            'assignment_id' => $assignment->id, 'makeup_session_id' => $special->id,
        ])->assertSessionHasNoErrors();
        $this->patch(route('scheduling.sessions.update', $special), [...$makeup, 'makeup_mode' => 'required'])
            ->assertSessionHasErrors('makeup_mode');
        $this->assertSame($special->id, $assignment->fresh()->exam_session_id);

        $requiredEdit = route('scheduling.sessions.update', $required);
        $specialEdit = route('scheduling.sessions.update', $special);
        $this->get(route('scheduling.index', ['schedule_section' => 'subject']))->assertOk()
            ->assertSee($specialEdit)->assertDontSee('action="'.$requiredEdit.'"', false);
        $this->get(route('scheduling.index', ['schedule_section' => 'required']))->assertOk()
            ->assertSee($requiredEdit)->assertDontSee('action="'.$specialEdit.'"', false);
        $this->get(route('scheduling.recap', ['schedule_section' => 'subject']))->assertOk()->assertViewHas('makeupCount', 1);
    }

    public function test_matching_legacy_schedules_are_grouped_without_changing_session_or_roster_ids(): void
    {
        [$components, $campus] = $this->makeComponents();
        foreach ($components->take(3) as $component) {
            $this->post(route('scheduling.sessions.store'), [
                ...$this->scheduleData($component, $campus), 'scope' => 'class',
            ])->assertSessionHasNoErrors();
        }
        $first = ExamSession::query()->firstOrFail();
        $this->post(route('scheduling.assign-class', [$components[0], $first]))->assertSessionHasNoErrors();
        $sessionIds = ExamSession::query()->pluck('id')->all();
        $assignment = ExamAssignment::query()->firstOrFail();
        $migration = require database_path('migrations/2026_11_11_000100_group_exam_schedules_by_grade.php');
        $migration->down();
        $migration->up();

        $this->assertSame($sessionIds, ExamSession::query()->pluck('id')->all());
        $this->assertSame($first->id, $assignment->fresh()->exam_session_id);
        $this->assertSame(1, ExamSession::query()->distinct()->count('schedule_group_id'));
        $this->assertNotNull($first->fresh()->schedule_group_id);
    }

    public function test_period_makeup_places_only_eligible_assignments_in_free_slots_and_can_be_retried(): void
    {
        [$components, $campus] = $this->makeComponents();
        $this->post(route('scheduling.sessions.store'), $this->scheduleData($components[0], $campus))
            ->assertSessionHasNoErrors();
        $this->post(route('scheduling.sessions.store'), $this->scheduleData($components[3], $campus))
            ->assertSessionHasNoErrors();
        $regular = ExamSession::query()->orderBy('id')->get();
        $absent = $regular[0]->assignments()->sole();
        $absent->update(['status' => AssignmentStatus::Absent]);
        $withAttempt = $regular[1]->assignments()->sole();
        $attempt = $withAttempt->attempt()->create([
            'status' => AttemptStatus::Submitted,
            'started_at' => '2026-11-11 08:00:00',
            'device_session_hash' => str_repeat('a', 64),
        ]);
        $inactive = $regular[2]->assignments()->sole();
        $inactive->student->update(['is_active' => false]);
        $scheduled = $regular[3]->assignments()->sole();

        $subject = Subject::create(['code' => 'MK-INF', 'name' => 'Informatika', 'is_active' => true]);
        $futureComponent = $components[0]->replicate()->fill(['subject_id' => $subject->id]);
        $futureComponent->save();
        $this->post(route('scheduling.sessions.store'), [
            ...$this->scheduleData($futureComponent, $campus), 'scope' => 'class',
            'starts_at' => '2026-11-12 08:00:00',
        ])->assertSessionHasNoErrors();
        $futureAssignment = $futureComponent->assignments()->sole();

        $this->travelTo(now()->setTime(10, 0));
        $period = $components[0]->assessmentPeriod;
        $makeupRoute = route('scheduling.periods.makeup', $period);
        $this->get(route('scheduling.index'))->assertOk()
            ->assertSee('Susulan Khusus')->assertSee('Wajib Susulan')->assertSee($makeupRoute);
        $input = [
            'makeup_mode' => 'required',
            'campus_id' => $campus->id, 'makeup_starts_on' => '2026-11-12', 'makeup_ends_on' => '2026-11-13',
            'makeup_start_time' => '08:00', 'makeup_end_time' => '09:15', 'makeup_status' => 'draft',
        ];
        $this->post($makeupRoute, $input)->assertSessionHasNoErrors()
            ->assertRedirect(route('scheduling.index').'#periode-'.$period->id)
            ->assertSessionHas('period_makeup_result.message', '2 penugasan peserta dijadwalkan. 2 sesi susulan baru dibuat.');

        $target = $absent->fresh()->examSession;
        $this->assertSame($regular[0]->id, $target->source_session_id);
        $this->assertSame(SessionKind::Makeup, $target->kind);
        $this->assertSame(SessionStatus::Draft, $target->status);
        $this->assertSame('2026-11-13 08:00:00', $target->starts_at->toDateTimeString());
        $this->assertSame('2026-11-13 09:15:00', $target->ends_at->toDateTimeString());
        $this->assertSame(AssignmentStatus::Scheduled, $absent->fresh()->status);
        $this->assertSame('2026-11-12 08:00:00', $scheduled->fresh()->examSession->starts_at->toDateTimeString());
        $this->assertSame($regular[1]->id, $withAttempt->fresh()->exam_session_id);
        $this->assertSame($attempt->id, $withAttempt->fresh()->attempt->id);
        $this->assertSame($regular[2]->id, $inactive->fresh()->exam_session_id);
        $this->assertSame($futureAssignment->exam_session_id, $futureAssignment->fresh()->exam_session_id);
        $this->assertDatabaseCount('exam_assignments', 5);

        $this->post($makeupRoute, $input)->assertSessionHasNoErrors();
        $this->assertSame(2, ExamSession::query()->where('kind', SessionKind::Makeup)->count());
        $this->assertSame($target->id, $absent->fresh()->exam_session_id);
    }

    public function test_period_makeup_respects_window_and_reuses_a_matching_session(): void
    {
        [$components, $campus] = $this->makeComponents();
        $baseSchedule = [...$this->scheduleData($components[0], $campus), 'scope' => 'class'];
        $this->post(route('scheduling.sessions.store'), $baseSchedule)->assertSessionHasNoErrors();
        $source = $components[0]->examSessions()->sole();
        foreach (['2026-11-12 07:00:00', '2026-11-13 09:00:00'] as $start) {
            $this->post(route('scheduling.sessions.store'), [
                ...$baseSchedule, 'kind' => 'makeup', 'source_session_id' => $source->id, 'starts_at' => $start,
            ])->assertSessionHasNoErrors();
        }
        $assignment = $source->assignments()->sole();
        $this->travelTo(now()->setTime(10, 0));
        $makeupRoute = route('scheduling.periods.makeup', $components[0]->assessmentPeriod);
        $input = [
            'campus_id' => $campus->id, 'makeup_starts_on' => '2026-11-12', 'makeup_ends_on' => '2026-11-12',
            'makeup_start_time' => '08:00', 'makeup_end_time' => '08:45', 'makeup_status' => 'published',
        ];

        $this->actingAs($components[0]->teacher)->post($makeupRoute, $input)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => UserRole::Committee]));
        $this->post($makeupRoute, [...$input, 'makeup_end_time' => '07:00'])
            ->assertSessionHasErrorsIn('periodMakeup', 'makeup_end_time');
        $this->post($makeupRoute, $input)->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.message', fn ($message) => str_contains($message, 'Masih ada 1 penugasan tanpa jam yang cocok'));
        $this->assertSame($source->id, $assignment->fresh()->exam_session_id);

        $this->post($makeupRoute, [
            ...$input, 'makeup_starts_on' => '2026-11-13', 'makeup_ends_on' => '2026-11-13', 'makeup_end_time' => '11:00',
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.message', '1 penugasan peserta dijadwalkan. 0 sesi susulan baru dibuat.');
        $this->assertSame('2026-11-13 09:00:00', $assignment->fresh()->examSession->starts_at->toDateTimeString());
        $this->assertSame(2, ExamSession::query()->where('kind', SessionKind::Makeup)->count());

        $otherSubject = Subject::create(['code' => 'MK-BUSY', 'name' => 'Informatika', 'is_active' => true]);
        $otherComponent = $components[0]->replicate()->fill(['subject_id' => $otherSubject->id]);
        $otherComponent->save();
        $this->post(route('scheduling.sessions.store'), [
            ...$this->scheduleData($otherComponent, $campus), 'scope' => 'class',
            'starts_at' => '2026-11-14 08:00:00',
        ])->assertSessionHasNoErrors();

        $this->travelTo(now()->setDate(2026, 11, 13)->setTime(11, 0));
        $this->post($makeupRoute, [
            ...$input, 'makeup_mode' => 'required',
            'makeup_starts_on' => '2026-11-14', 'makeup_ends_on' => '2026-11-14', 'makeup_end_time' => '09:15',
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.message', '1 penugasan peserta dijadwalkan. 1 sesi susulan baru dibuat.');
        $this->assertSame('2026-11-14 08:00:00', $assignment->fresh()->examSession->starts_at->toDateTimeString());
        $this->assertSame($source->id, $assignment->fresh()->examSession->source_session_id);
    }

    public function test_subject_makeup_can_retake_finished_exams_across_classes_with_an_audit(): void
    {
        [$components, $campus] = $this->makeComponents();
        $period = $components[0]->assessmentPeriod;
        $subjectId = $components[0]->subject_id;
        $makeupRoute = route('scheduling.periods.makeup', $period);
        foreach ([0, 3, 4] as $index) {
            $component = $components[$index];
            $this->post(route('scheduling.sessions.store'), [
                ...$this->scheduleData($component, $campus),
                'starts_at' => $index === 4 ? '2026-11-11 14:00:00' : '2026-11-11 08:00:00',
            ])->assertSessionHasNoErrors();
        }
        $otherSubject = Subject::create(['code' => 'UP-INF', 'name' => 'Informatika', 'is_active' => true]);
        $otherComponent = $components[0]->replicate()->fill(['subject_id' => $otherSubject->id]);
        $otherComponent->save();
        $this->post(route('scheduling.sessions.store'), [
            ...$this->scheduleData($otherComponent, $campus), 'starts_at' => '2026-11-11 10:00:00',
        ])->assertSessionHasNoErrors();
        $other = $otherComponent->assignments()->sole();
        $previousRegular = $components[3]->examSessions()->sole();
        $previousMakeup = $previousRegular->replicate()->fill([
            'kind' => SessionKind::Makeup, 'source_session_id' => $previousRegular->id, 'schedule_group_id' => null,
            'starts_at' => '2026-11-11 10:00:00', 'ends_at' => '2026-11-11 11:15:00',
        ]);
        $previousMakeup->save();
        $repeatingMakeup = $previousRegular->assignments()->sole();
        $repeatingMakeup->update(['exam_session_id' => $previousMakeup->id]);

        $completed = $components[0]->assignments()->sole();
        $completed->forceFill(['security_reset_count' => 2])->save();
        foreach ([[$completed, 82], [$repeatingMakeup, 76]] as [$finished, $score]) {
            $finished->update(['status' => AssignmentStatus::Completed]);
            $finished->attempt()->create([
                'status' => AttemptStatus::Submitted, 'score' => $score,
                'started_at' => '2026-11-11 08:00:00', 'submitted_at' => '2026-11-11 08:55:00',
                'device_session_hash' => str_repeat('a', 64),
            ]);
        }
        $question = $components[0]->questions()->create([
            'question_type' => ExamQuestionType::Essay, 'question_text' => 'Tuliskan penjelasan.', 'position' => 1, 'points' => 10,
        ]);
        $oldAttempt = $completed->attempt()->sole();
        $oldAttempt->answers()->create([
            'exam_question_id' => $question->id, 'answer' => 'Jawaban yang telah diperiksa', 'points_awarded' => 8,
        ]);
        $working = $components[4]->assignments()->sole();
        $working->update(['status' => AssignmentStatus::Started]);
        $workingAttempt = $working->attempt()->create([
            'status' => AttemptStatus::InProgress, 'started_at' => '2026-11-11 14:00:00',
            'device_session_hash' => str_repeat('b', 64),
        ]);

        $this->travelTo(now()->setTime(14, 30));
        $input = [
            'campus_id' => $campus->id, 'makeup_starts_on' => '2026-11-12', 'makeup_ends_on' => '2026-11-12',
            'makeup_start_time' => '08:00', 'makeup_end_time' => '10:00', 'makeup_status' => 'published',
            'makeup_mode' => 'subject',
        ];
        $this->get(route('scheduling.index'))->assertOk()->assertSee('termasuk peserta yang sudah selesai')
            ->assertSee('ADM · Administrasi Pajak');
        $this->post($makeupRoute, $input)->assertSessionHasErrorsIn('periodMakeup', 'makeup_subject_ids');
        $this->post($makeupRoute, [...$input, 'makeup_subject_id' => $subjectId, 'makeup_end_time' => '08:05'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.message', fn ($message) => str_contains($message, 'Masih ada 4 penugasan'));
        $this->assertDatabaseCount('exam_attempt_resets', 0);
        $this->assertSame($oldAttempt->id, $completed->attempt()->sole()->id);

        $input['makeup_subject_id'] = $subjectId;
        $this->post($makeupRoute, $input)->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.message', '4 penugasan peserta dijadwalkan. 4 sesi susulan baru dibuat.')
            ->assertSessionHas('period_makeup_result.subject_ids', [$subjectId]);
        $archived = $completed->attemptResets()->sole();
        $this->assertSame($oldAttempt->id, $archived->original_attempt_id);
        $this->assertSame('82.00', $archived->snapshot['score']);
        $this->assertSame('Jawaban yang telah diperiksa', $archived->snapshot['answers'][0]['answer']);
        $this->assertSame($completed->fresh()->exam_session_id, $archived->snapshot['makeup_session_id']);
        $this->assertSame(2, $completed->fresh()->security_reset_count);
        $this->assertSame(AssignmentStatus::Scheduled, $completed->fresh()->status);
        $this->assertNull($completed->fresh()->attempt);
        $this->assertSame($previousRegular->id, $repeatingMakeup->fresh()->examSession->source_session_id);
        $this->assertSame('76.00', $repeatingMakeup->attemptResets()->sole()->snapshot['score']);
        $this->assertSame($workingAttempt->id, $working->attempt()->sole()->id);
        $this->assertSame($working->exam_session_id, $working->fresh()->exam_session_id);
        $this->assertSame($other->exam_session_id, $other->fresh()->exam_session_id);
        $this->assertDatabaseCount('exam_assignments', 6);
        $this->post($makeupRoute, $input)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('exam_attempt_resets', 2);
        $this->assertSame(5, ExamSession::query()->where('kind', SessionKind::Makeup)->count());
    }

    public function test_special_makeup_archives_expired_work_and_waits_for_a_conflict_free_slot(): void
    {
        [$components, $campus] = $this->makeComponents();
        $component = $components[0];
        $period = $component->assessmentPeriod;
        $this->post(route('scheduling.sessions.store'), $this->scheduleData($component, $campus))
            ->assertSessionHasNoErrors();

        $expired = $component->assignments()->sole();
        $withdrawn = $components[1]->assignments()->sole();
        $absent = $components[2]->assignments()->sole();
        $withdrawn->student->forceFill(['exam_period_restricted' => true])->save();
        $absent->update(['status' => AssignmentStatus::Absent]);

        $question = $component->questions()->create([
            'question_type' => ExamQuestionType::Essay, 'question_text' => 'Jelaskan langkahnya.',
            'position' => 1, 'points' => 10,
        ]);
        $expired->update(['status' => AssignmentStatus::Started]);
        $attempt = $expired->attempt()->create([
            'status' => AttemptStatus::InProgress, 'started_at' => '2026-11-11 08:00:00',
            'device_session_hash' => str_repeat('a', 64), 'violation_count' => 2,
            'security_locked_at' => '2026-11-11 08:40:00',
        ]);
        $attempt->answers()->create(['exam_question_id' => $question->id, 'answer' => 'Pengerjaan lama']);

        $other = Subject::create(['code' => 'RET-BUSY', 'name' => 'Mapel lain', 'is_active' => true]);
        $otherComponent = $component->replicate()->fill(['subject_id' => $other->id]);
        $otherComponent->save();
        $this->post(route('scheduling.sessions.store'), [
            ...$this->scheduleData($otherComponent, $campus), 'scope' => 'class',
            'starts_at' => '2026-11-12 08:00:00', 'ends_at' => '2026-11-12 09:15:00',
        ])->assertSessionHasNoErrors();

        $source = $expired->examSession;
        $pending = $source->replicate()->fill([
            'kind' => SessionKind::Makeup, 'makeup_mode' => MakeupMode::Subject, 'source_session_id' => $source->id,
            'starts_at' => '2026-11-12 08:00:00', 'ends_at' => '2026-11-12 09:15:00',
            'schedule_group_id' => null,
        ]);
        $pending->save();

        $this->travelTo(now()->setTime(10, 0));
        $route = route('scheduling.periods.makeup', $period);
        $input = [
            'campus_id' => $campus->id, 'makeup_mode' => 'subject', 'makeup_subject_ids' => [$component->subject_id],
            'makeup_starts_on' => '2026-11-12', 'makeup_ends_on' => '2026-11-12',
            'makeup_start_time' => '08:00', 'makeup_end_time' => '09:15', 'makeup_status' => 'published',
        ];
        $this->post($route, $input)->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.subjects.'.$component->subject_id.'.remaining', 2);
        $this->assertSame($attempt->id, $expired->attempt()->sole()->id);
        $this->assertSame(0, $pending->assignments()->count());
        $this->assertDatabaseCount('exam_attempt_resets', 0);

        $input['makeup_end_time'] = '10:30';
        $this->post($route, $input)->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.subjects.'.$component->subject_id.'.participants', 2);
        $retake = $expired->fresh();
        $this->assertSame('09:15', $retake->examSession->starts_at->format('H:i'));
        $this->assertSame(MakeupMode::Subject, $retake->examSession->makeup_mode);
        $this->assertSame(AssignmentStatus::Scheduled, $retake->status);
        $this->assertNull($retake->attempt);
        $this->assertSame(MakeupMode::Subject, $absent->fresh()->examSession->makeup_mode);
        $this->assertSame($withdrawn->exam_session_id, $withdrawn->fresh()->exam_session_id);
        $snapshot = $retake->attemptResets()->sole()->snapshot;
        $this->assertSame('in_progress', $snapshot['status']);
        $this->assertSame(2, $snapshot['violation_count']);
        $this->assertSame('Pengerjaan lama', $snapshot['answers'][0]['answer']);

        $this->post($route, $input)->assertSessionHasNoErrors();
        $this->assertSame($retake->exam_session_id, $expired->fresh()->exam_session_id);
        $this->assertDatabaseCount('exam_attempt_resets', 1);

        $this->travelTo($retake->examSession->starts_at->copy()->addMinute());
        $student = User::factory()->create(['role' => UserRole::Student, 'must_change_password' => false]);
        $retake->student->update(['user_id' => $student->id]);
        $this->actingAs($student)->post(route('student.attendance.store', $retake), [
            'latitude' => -6.2, 'longitude' => 106.8, 'accuracy_meters' => 10,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('student.exams.start', $retake))->assertRedirect()->assertSessionHasNoErrors();

        $newAttempt = $retake->attempt()->sole();
        $this->assertNotSame($attempt->id, $newAttempt->id);
        $this->assertSame(AttemptStatus::InProgress, $newAttempt->status);
        $this->assertSame(0, $newAttempt->answers()->count());
        $this->assertSame(0, $newAttempt->violation_count);
        $this->assertNull($newAttempt->security_locked_at);
    }

    public function test_special_makeup_schedules_selected_subjects_in_one_request(): void
    {
        [$components, $campus] = $this->makeComponents();
        $firstComponent = $components[0];
        $period = $firstComponent->assessmentPeriod;
        $informatics = Subject::create(['code' => 'INF', 'name' => 'Informatika', 'is_active' => true]);
        $english = Subject::create(['code' => 'ING', 'name' => 'Bahasa Inggris', 'is_active' => true]);
        $outsidePeriod = Subject::create(['code' => 'BIO', 'name' => 'Biologi', 'is_active' => true]);
        $otherPeriod = $period->replicate()->fill(['code' => 'ASAS-LAIN']);
        $otherPeriod->save();
        $firstComponent->replicate()->fill([
            'assessment_period_id' => $otherPeriod->id, 'subject_id' => $outsidePeriod->id,
        ])->save();

        $secondComponent = $firstComponent->replicate()->fill(['subject_id' => $informatics->id]);
        $secondComponent->save();
        $unselectedComponent = $firstComponent->replicate()->fill(['subject_id' => $english->id]);
        $unselectedComponent->save();
        foreach ([[$firstComponent, '08:00:00'], [$secondComponent, '10:00:00'], [$unselectedComponent, '12:00:00']] as [$component, $time]) {
            $this->post(route('scheduling.sessions.store'), [
                ...$this->scheduleData($component, $campus),
                'starts_at' => '2026-11-11 '.$time,
            ])->assertSessionHasNoErrors();
        }

        $first = $firstComponent->assignments()->sole();
        $second = $secondComponent->assignments()->sole();
        $unselected = $unselectedComponent->assignments()->sole();
        foreach ([$first, $second, $unselected] as $assignment) {
            $assignment->update(['status' => AssignmentStatus::Completed]);
            $assignment->attempt()->create([
                'status' => AttemptStatus::Submitted, 'score' => 85,
                'started_at' => $assignment->examSession->starts_at, 'submitted_at' => $assignment->examSession->ends_at,
                'device_session_hash' => str_repeat('a', 64),
            ]);
        }

        $this->travelTo(now()->setTime(14, 30));
        $makeupRoute = route('scheduling.periods.makeup', $period);
        $input = [
            'campus_id' => $campus->id, 'makeup_starts_on' => '2026-11-12', 'makeup_ends_on' => '2026-11-12',
            'makeup_start_time' => '08:00', 'makeup_end_time' => '12:00', 'makeup_status' => 'published',
            'makeup_mode' => 'subject',
        ];

        $this->get(route('scheduling.index'))->assertOk()
            ->assertSee('name="makeup_subject_ids[]"', false)
            ->assertSee('Centang satu atau beberapa mapel');
        $this->post($makeupRoute, $input + ['makeup_subject_ids' => [$firstComponent->subject_id, $outsidePeriod->id]])
            ->assertSessionHasErrorsIn('periodMakeup', 'makeup_subject_ids.1');
        $this->post($makeupRoute, $input + ['makeup_subject_ids' => [$informatics->id, $informatics->id]])
            ->assertSessionHasErrorsIn('periodMakeup', 'makeup_subject_ids.1');
        $this->assertDatabaseCount('exam_attempt_resets', 0);

        $input['makeup_subject_ids'] = [$firstComponent->subject_id, $informatics->id];
        $this->post($makeupRoute, $input)->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.subject_ids', $input['makeup_subject_ids'])
            ->assertSessionHas('period_makeup_result.message', '4 penugasan peserta dijadwalkan. 4 sesi susulan baru dibuat.');

        $firstMakeup = $first->fresh()->examSession;
        $secondMakeup = $second->fresh()->examSession;
        $this->assertSame($firstComponent->id, $firstMakeup->assessment_subject_id);
        $this->assertSame($secondComponent->id, $secondMakeup->assessment_subject_id);
        $this->assertSame('subject', $firstMakeup->makeup_mode->value);
        $this->assertSame('subject', $secondMakeup->makeup_mode->value);
        $this->assertTrue($secondMakeup->starts_at->greaterThanOrEqualTo($firstMakeup->ends_at));
        $this->assertSame('85.00', $first->attemptResets()->sole()->snapshot['score']);
        $this->assertSame('85.00', $second->attemptResets()->sole()->snapshot['score']);
        $this->assertSame($unselected->exam_session_id, $unselected->fresh()->exam_session_id);
        $this->assertSame(AttemptStatus::Submitted, $unselected->attempt()->sole()->status);

        $this->post($makeupRoute, $input)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('exam_attempt_resets', 2);
        $this->assertSame(4, ExamSession::query()->where('kind', SessionKind::Makeup)->count());
    }

    public function test_special_makeup_reports_each_subject_and_uses_an_early_closed_source(): void
    {
        [$components, $campus] = $this->makeComponents();
        $kik = $components[0];
        $kik->subject->update(['code' => 'KIK', 'name' => 'Kreativitas, Inovasi dan Kewirausahaan']);
        $ekbSubject = Subject::create(['code' => 'EKB', 'name' => 'Ekonomi dan Bisnis', 'is_active' => true]);
        $ekb = $kik->replicate()->fill(['subject_id' => $ekbSubject->id]);
        $ekb->save();
        foreach ([[$kik, '14:00:00'], [$ekb, '16:30:00']] as [$component, $time]) {
            $this->post(route('scheduling.sessions.store'), [
                ...$this->scheduleData($component, $campus),
                'scope' => 'class', 'starts_at' => '2026-11-11 '.$time,
            ])->assertSessionHasNoErrors();
        }

        $this->travelTo(now()->setTime(14, 30));
        $kikSource = $kik->examSessions()->sole();
        $kikSource->update(['status' => SessionStatus::Closed]);
        $ekbSource = $ekb->examSessions()->sole();
        $period = $kik->assessmentPeriod;
        $makeupRoute = route('scheduling.periods.makeup', $period);
        $input = [
            'campus_id' => $campus->id, 'makeup_starts_on' => '2026-11-11', 'makeup_ends_on' => '2026-11-11',
            'makeup_start_time' => '14:35', 'makeup_end_time' => '15:55', 'makeup_status' => 'published',
            'makeup_mode' => 'subject', 'makeup_subject_ids' => [$kik->subject_id, $ekbSubject->id],
        ];

        $this->post($makeupRoute, [...$input, 'makeup_end_time' => '15:00'])->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.subjects.'.$kik->subject_id, [
                'sessions' => 0, 'participants' => 0, 'remaining' => 1, 'ended' => true, 'already_scheduled' => 0,
            ]);
        $this->post($makeupRoute, $input)->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.subjects.'.$kik->subject_id, [
                'sessions' => 1, 'participants' => 1, 'remaining' => 0, 'ended' => true, 'already_scheduled' => 0,
            ])
            ->assertSessionHas('period_makeup_result.subjects.'.$ekbSubject->id, [
                'sessions' => 0, 'participants' => 0, 'remaining' => 0, 'ended' => false, 'already_scheduled' => 0,
            ]);
        $this->get(route('scheduling.index'))->assertOk()
            ->assertSee('Lihat jadwal KIK')
            ->assertSee('Lihat jadwal EKB')
            ->assertSee('Mapel ini belum memiliki sesi asal yang sudah berakhir.');

        $makeup = $kik->assignments()->sole()->examSession;
        $this->assertSame(SessionKind::Makeup, $makeup->kind);
        $this->assertSame('14:35', $makeup->starts_at->format('H:i'));
        $this->assertSame($ekbSource->id, $ekb->assignments()->sole()->exam_session_id);
        $this->get(route('scheduling.index', ['schedule_section' => 'subject', 'session_period_id' => $period->id]))
            ->assertOk()->assertViewHas('components', fn ($items) => $items->count() === 1 && $items->first()->id === $kik->id);
    }

    public function test_special_makeup_restarts_all_finished_assignments_including_older_makeup_sessions(): void
    {
        [$components, $campus] = $this->makeComponents();
        $this->post(route('scheduling.sessions.store'), $this->scheduleData($components[0], $campus))
            ->assertSessionHasNoErrors();
        $assignments = $components->take(3)->map(fn ($component) => $component->assignments()->sole());
        [$regular, $legacy, $archivedOnly] = $assignments->all();
        $legacySource = $legacy->examSession->replicate()->fill([
            'kind' => SessionKind::Makeup, 'status' => SessionStatus::Closed, 'schedule_group_id' => null,
            'starts_at' => '2026-11-11 10:00:00', 'ends_at' => '2026-11-11 11:15:00',
        ]);
        $legacySource->save();
        $legacy->update(['exam_session_id' => $legacySource->id]);
        $this->assertNull($legacySource->source_session_id);

        foreach ([$regular, $legacy] as $assignment) {
            $assignment->update(['status' => AssignmentStatus::Completed]);
            $assignment->attempt()->create([
                'status' => AttemptStatus::Submitted, 'score' => 88,
                'started_at' => '2026-11-11 10:00:00', 'submitted_at' => '2026-11-11 11:00:00',
                'device_session_hash' => str_repeat('a', 64),
            ]);
        }
        $archivedOnly->update(['status' => AssignmentStatus::Completed]);
        $legacyAttempt = $legacy->attempt()->sole();
        $question = $components[1]->questions()->create([
            'question_type' => ExamQuestionType::Essay, 'question_text' => 'Jelaskan jawaban.', 'position' => 1, 'points' => 10,
        ]);
        $legacyAttempt->answers()->create(['exam_question_id' => $question->id, 'answer' => 'Jawaban lama', 'points_awarded' => 8]);

        $this->travelTo(now()->setTime(14, 0));
        $period = $components[0]->assessmentPeriod;
        $subject = $components[0]->subject;
        $route = route('scheduling.periods.makeup', $period);
        $input = [
            'campus_id' => $campus->id, 'makeup_starts_on' => '2026-11-12', 'makeup_ends_on' => '2026-11-12',
            'makeup_start_time' => '08:00', 'makeup_end_time' => '12:00', 'makeup_status' => 'published',
            'makeup_mode' => 'subject', 'makeup_subject_ids' => [$subject->id],
        ];
        $this->post($route, $input)->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.subjects.'.$subject->id.'.participants', 3);

        foreach ($assignments as $assignment) {
            $retake = $assignment->fresh();
            $this->assertSame(AssignmentStatus::Scheduled, $retake->status);
            $this->assertSame(MakeupMode::Subject, $retake->examSession->makeup_mode);
            $this->assertSame($assignment->assessment_subject_id, $retake->examSession->assessment_subject_id);
            $this->assertNull($retake->attempt);
        }
        $target = $legacy->fresh()->examSession;
        $this->assertNull($target->source_session_id);
        $snapshot = $legacy->attemptResets()->sole()->snapshot;
        $this->assertSame('88.00', $snapshot['score']);
        $this->assertSame('Jawaban lama', $snapshot['answers'][0]['answer']);
        $this->assertSame($legacySource->id, $snapshot['source_session_id']);

        $this->post($route, $input)->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.subjects.'.$subject->id.'.already_scheduled', 3);
        $this->assertSame($target->id, $legacy->fresh()->exam_session_id);
        $this->assertDatabaseCount('exam_attempt_resets', 2);
        $this->patch(route('scheduling.sessions.update', $target), [
            'campus_id' => $campus->id, 'kind' => 'makeup', 'makeup_mode' => 'subject', 'status' => 'published',
            'starts_at' => '2026-11-12 10:00:00', 'ends_at' => '2026-11-12 11:15:00',
        ])->assertSessionHasNoErrors();
        $this->assertSame('10:00', $target->fresh()->starts_at->format('H:i'));

        $user = User::factory()->create(['role' => UserRole::Student]);
        $legacy->student->update(['user_id' => $user->id]);
        $this->actingAs($user)
            ->get(route('student.exams.index', ['date' => '2026-11-12']))
            ->assertOk()->assertSee($subject->name)->assertSee('10.00–11.15 WIB')->assertSee('Susulan')
            ->assertSee('data-exam-state="waiting"', false);
    }

    public function test_special_makeup_recovers_rosters_already_waiting_in_other_makeup_modes(): void
    {
        [$components, $campus] = $this->makeComponents();
        $ekb = $components[0];
        $ekb->subject->update(['code' => 'EKB', 'name' => 'Ekonomi Bisnis']);
        $kikSubject = Subject::create(['code' => 'KIK', 'name' => 'Kreativitas, Inovasi dan Kewirausahaan', 'is_active' => true]);
        $kik = $ekb->replicate()->fill(['subject_id' => $kikSubject->id]);
        $kik->save();
        foreach (['tambahan', 'aktif'] as $suffix) {
            Student::create([
                'school_class_id' => $kik->school_class_id, 'student_number' => 'KIK-'.$suffix,
                'full_name' => 'Peserta '.$suffix, 'is_active' => true,
            ]);
        }
        foreach ([[$ekb, '08:00:00'], [$kik, '10:00:00']] as [$component, $time]) {
            $this->post(route('scheduling.sessions.store'), [
                ...$this->scheduleData($component, $campus), 'scope' => 'class', 'starts_at' => '2026-11-11 '.$time,
            ])->assertSessionHasNoErrors();
        }

        $ekbRegular = $ekb->examSessions()->sole();
        $kikRegular = $kik->examSessions()->sole();
        $makeup = function (ExamSession $regular, ?MakeupMode $mode, string $dateTime, bool $linked): ExamSession {
            $start = \Illuminate\Support\Carbon::parse($dateTime);
            $session = $regular->replicate()->fill([
                'schedule_group_id' => null, 'kind' => SessionKind::Makeup, 'makeup_mode' => $mode,
                'source_session_id' => $linked ? $regular->id : null,
                'starts_at' => $start->toDateTimeString(), 'ends_at' => $start->copy()->addMinutes(75)->toDateTimeString(),
            ]);
            $session->save();

            return $session;
        };
        $ekbPending = $makeup($ekbRegular, null, '2026-11-12 11:30:00', false);
        $kikPending = $makeup($kikRegular, null, '2026-11-12 09:30:00', true);
        $kikRequired = $makeup($kikRegular, MakeupMode::Required, '2026-11-12 07:00:00', true);
        $kikRequired->update(['ends_at' => '2026-11-12 14:00:00', 'duration_minutes' => 420]);
        $kikActive = $makeup($kikRegular, null, '2026-11-11 14:00:00', true);
        $ekbRegular->assignments()->update(['exam_session_id' => $ekbPending->id]);
        [$alreadyPlaced, $inRequired, $working] = $kikRegular->assignments()->orderBy('id')->get()->all();
        $alreadyPlaced->update(['exam_session_id' => $kikPending->id]);
        $inRequired->update(['exam_session_id' => $kikRequired->id]);
        $working->update(['exam_session_id' => $kikActive->id, 'status' => AssignmentStatus::Started]);
        $attempt = $working->attempt()->create([
            'status' => AttemptStatus::InProgress, 'started_at' => '2026-11-11 14:00:00',
            'device_session_hash' => str_repeat('a', 64),
        ]);

        $this->travelTo(now()->setTime(14, 30));
        $period = $ekb->assessmentPeriod;
        $route = route('scheduling.periods.makeup', $period);
        $input = [
            'campus_id' => $campus->id, 'makeup_starts_on' => '2026-11-12', 'makeup_ends_on' => '2026-11-12',
            'makeup_start_time' => '08:00', 'makeup_end_time' => '14:00', 'makeup_status' => 'published',
            'makeup_mode' => 'subject', 'makeup_subject_ids' => [$ekb->subject_id, $kik->subject_id],
        ];
        $this->post($route, $input)->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.message', '5 penugasan peserta dijadwalkan. 0 sesi susulan baru dibuat.');
        $this->assertSame(MakeupMode::Subject, $ekbPending->fresh()->makeup_mode);
        $this->assertSame(MakeupMode::Subject, $kikPending->fresh()->makeup_mode);
        $this->assertSame($kikPending->id, $inRequired->fresh()->exam_session_id);
        $this->assertSame(0, $kikRequired->assignments()->count());
        $this->assertSame($kikActive->id, $working->fresh()->exam_session_id);
        $this->assertModelExists($attempt);
        $this->assertDatabaseCount('exam_attempt_resets', 0);
        $this->get(route('scheduling.index', ['schedule_section' => 'subject', 'session_period_id' => $period->id]))
            ->assertOk()->assertViewHas('components', fn ($items) => $items->count() === 2);

        $this->post($route, $input)->assertSessionHasNoErrors()
            ->assertSessionHas('period_makeup_result.subjects.'.$ekb->subject_id.'.already_scheduled', 3)
            ->assertSessionHas('period_makeup_result.subjects.'.$kik->subject_id.'.already_scheduled', 2);
        $this->assertSame(4, ExamSession::query()->where('kind', SessionKind::Makeup)->count());
    }

    public function test_super_admin_can_force_delete_makeup_group_with_audit_after_participants_finish(): void
    {
        [$components, $campus] = $this->makeComponents();
        $this->post(route('scheduling.sessions.store'), $this->scheduleData($components[0], $campus))
            ->assertSessionHasNoErrors();
        $regular = $components->take(3)->map(fn ($component) => $component->examSessions()->sole());
        $makeupGroup = (string) \Illuminate\Support\Str::uuid();
        $makeup = $regular->map(function (ExamSession $source) use ($makeupGroup): ExamSession {
            $session = $source->replicate()->fill([
                'kind' => SessionKind::Makeup, 'source_session_id' => $source->id,
                'schedule_group_id' => $makeupGroup,
                'starts_at' => '2026-11-12 08:00:00', 'ends_at' => '2026-11-12 09:15:00',
            ]);
            $session->save();
            $source->assignments()->update(['exam_session_id' => $session->id]);

            return $session;
        });
        $finished = $makeup[0]->assignments()->sole();
        $working = $makeup[1]->assignments()->sole();
        $absent = $makeup[2]->assignments()->sole();
        $finished->update(['status' => AssignmentStatus::Completed]);
        $old = $finished->attempt()->create([
            'status' => AttemptStatus::Submitted, 'started_at' => '2026-11-12 08:01:00',
            'submitted_at' => '2026-11-12 08:20:00', 'score' => 84, 'device_session_hash' => str_repeat('a', 64),
        ]);
        $question = $components[0]->questions()->create([
            'question_type' => ExamQuestionType::Essay, 'question_text' => 'Ceritakan pengalaman.',
            'position' => 1, 'points' => 10,
        ]);
        $old->answers()->create(['exam_question_id' => $question->id, 'answer' => 'Jawaban yang disimpan']);
        $working->update(['status' => AssignmentStatus::Started]);
        $working->attempt()->create([
            'status' => AttemptStatus::InProgress, 'started_at' => '2026-11-12 08:00:00', 'device_session_hash' => str_repeat('b', 64),
        ]);
        $route = route('scheduling.sessions.force-destroy', $makeup[0]);
        $input = ['confirm_delete' => '1', 'reason' => 'Susulan dijadwalkan kembali oleh panitia'];
        $admin = auth()->user();
        $this->actingAs(User::factory()->create(['role' => UserRole::Committee]))->delete($route, $input)->assertForbidden();
        $this->actingAs($admin)->delete(route('scheduling.sessions.force-destroy', $regular[0]), $input)
            ->assertSessionHasErrors('session');
        $this->delete($route, ['reason' => $input['reason']])->assertSessionHasErrors('confirm_delete');
        $this->travelTo(now()->addDay()->setTime(8, 30));
        $this->delete($route, $input)->assertSessionHasErrors('session');
        $this->assertSame(3, ExamSession::query()->where('schedule_group_id', $makeupGroup)->count());
        $this->assertDatabaseCount('exam_attempt_resets', 0);

        $this->travelTo(now()->setTime(10, 0));
        $this->delete($route, $input)->assertSessionHasNoErrors();
        $this->assertSame(0, ExamSession::query()->where('schedule_group_id', $makeupGroup)->count());
        $this->assertSame($regular[0]->id, $finished->fresh()->exam_session_id);
        $this->assertSame($regular[1]->id, $working->fresh()->exam_session_id);
        $this->assertSame($regular[2]->id, $absent->fresh()->exam_session_id);
        $this->assertSame(AssignmentStatus::Absent, $absent->fresh()->status);
        $this->assertSame([$absent->id], ExamAssignment::query()->awaitingRequiredMakeup()->pluck('id')->all());
        $snapshot = $finished->attemptResets()->sole()->snapshot;
        $this->assertSame('84.00', $snapshot['score']);
        $this->assertSame('Jawaban yang disimpan', $snapshot['answers'][0]['answer']);
        $this->assertSame($makeup[0]->id, $snapshot['deleted_schedule']['session_id']);
    }

    public function test_force_deleted_unlinked_makeup_keeps_detached_history_out_of_required_makeup(): void
    {
        [$components, $campus] = $this->makeComponents();
        $component = $components[4];
        $student = Student::query()->where('school_class_id', $component->school_class_id)->sole();
        $session = ExamSession::create([
            'assessment_subject_id' => $component->id, 'campus_id' => $campus->id,
            'kind' => SessionKind::Makeup, 'status' => SessionStatus::Closed,
            'starts_at' => '2026-11-10 08:00:00', 'ends_at' => '2026-11-10 09:15:00', 'duration_minutes' => 75,
        ]);
        $assignment = $session->assignments()->create([
            'assessment_subject_id' => $component->id, 'student_id' => $student->id,
            'status' => AssignmentStatus::Completed, 'assigned_at' => $session->starts_at,
        ]);
        $attempt = $assignment->attempt()->create([
            'status' => AttemptStatus::Submitted, 'score' => 80,
            'started_at' => $session->starts_at, 'submitted_at' => $session->ends_at,
            'device_session_hash' => str_repeat('c', 64),
        ]);
        $this->delete(route('scheduling.sessions.force-destroy', $session), [
            'confirm_delete' => '1', 'reason' => 'Penataan jadwal susulan lama',
        ])->assertSessionHasNoErrors();
        $this->assertModelMissing($session);
        $this->assertModelMissing($assignment);
        $reset = \App\Models\ExamAttemptReset::query()->where('original_attempt_id', $attempt->id)->sole();
        $this->assertNull($reset->exam_assignment_id);
        $this->assertSame($student->id, $reset->snapshot['deleted_schedule']['student_id']);

        $this->post(route('scheduling.sessions.store'), $this->scheduleData($component, $campus))->assertSessionHasNoErrors();
        $assignedAgain = $component->assignments()->sole();
        $this->assertFalse(ExamAssignment::query()->whereKey($assignedAgain->id)->awaitingRequiredMakeup()->exists());

        $student->examPeriods()->attach($component->assessment_period_id);
        $assignedAgain->delete();
        $this->travelTo(now()->setTime(10, 0));
        $this->post(route('scheduling.periods.makeup', $component->assessmentPeriod), [
            'campus_id' => $campus->id, 'makeup_mode' => 'required',
            'makeup_starts_on' => '2026-11-12', 'makeup_ends_on' => '2026-11-12',
            'makeup_start_time' => '08:00', 'makeup_end_time' => '10:00', 'makeup_status' => 'published',
        ])->assertSessionHasNoErrors();
        $this->assertFalse($component->assignments()->exists());
    }

    public function test_force_edit_required_makeup_reschedules_only_participants_who_never_started(): void
    {
        [$components, $campus] = $this->makeComponents();
        $this->post(route('scheduling.sessions.store'), $this->scheduleData($components[0], $campus))->assertSessionHasNoErrors();
        $this->travelTo(now()->addDay()->setTime(8, 30));
        $groupId = (string) \Illuminate\Support\Str::uuid();
        $makeup = $components->take(3)->map(function (AssessmentSubject $component) use ($groupId): ExamSession {
            $regular = $component->examSessions()->sole();
            $session = $regular->replicate()->fill([
                'kind' => SessionKind::Makeup, 'makeup_mode' => MakeupMode::Required,
                'source_session_id' => $regular->id, 'schedule_group_id' => $groupId,
                'starts_at' => '2026-11-12 08:00:00', 'ends_at' => '2026-11-12 09:15:00',
            ]);
            $session->save();
            $regular->assignments()->update(['exam_session_id' => $session->id]);

            return $session;
        });
        $working = $makeup[0]->assignments()->sole();
        $working->update(['status' => AssignmentStatus::Started]);
        $attempt = $working->attempt()->create([
            'status' => AttemptStatus::InProgress, 'started_at' => now()->subMinutes(10),
            'device_session_hash' => str_repeat('b', 64),
        ]);
        $pending = $makeup[1]->assignments()->sole();
        $absent = $makeup[2]->assignments()->sole();
        $absent->update(['status' => AssignmentStatus::Absent]);

        $url = route('scheduling.sessions.reschedule-required-makeup', $makeup[0]);
        $data = [
            'campus_id' => $campus->id, 'status' => 'published',
            'starts_at' => '2026-11-13T08:00', 'ends_at' => '2026-11-13T09:30',
            'rooms' => [$pending->assessment_subject_id => 'Lab 2'],
        ];
        $admin = auth()->user();
        $this->get(route('scheduling.index', ['session_id' => $makeup[0]->id]))->assertOk()
            ->assertSee('Edit paksa Wajib Susulan')->assertSee($url, false);
        $this->actingAs(User::factory()->create(['role' => UserRole::Committee]))->patch($url, $data)->assertForbidden();
        $this->actingAs($admin)->patch($url, [...$data, 'ends_at' => '2026-11-12T07:00'])->assertSessionHasErrors('ends_at');
        $this->patch($url, $data)->assertSessionHasNoErrors();

        $pending->refresh();
        $absent->refresh();
        $this->assertSame($makeup[0]->id, $working->fresh()->exam_session_id);
        $this->assertSame(AttemptStatus::InProgress, $attempt->fresh()->status);
        $this->assertSame('2026-11-12 09:15', $makeup[0]->fresh()->ends_at->format('Y-m-d H:i'));
        $this->assertNotSame($makeup[1]->id, $pending->exam_session_id);
        $this->assertNotSame($pending->exam_session_id, $absent->exam_session_id);
        $this->assertSame($pending->examSession->schedule_group_id, $absent->examSession->schedule_group_id);
        $this->assertSame($makeup[1]->source_session_id, $pending->examSession->source_session_id);
        $this->assertSame(MakeupMode::Required, $pending->examSession->makeup_mode);
        $this->assertSame('Lab 2', $pending->examSession->room_name);
        $this->assertEquals(90, $pending->examSession->duration_minutes);
        $this->assertSame(AssignmentStatus::Scheduled, $absent->status);
        $this->patch($url, $data)->assertSessionHasErrors('session');
        $this->assertDatabaseCount('exam_assignments', 3);
        $this->assertDatabaseCount('exam_sessions', 8);
    }

    public function test_period_required_makeup_can_be_rescheduled_for_all_subjects_and_later_for_a_new_subject(): void
    {
        [$components, $campus] = $this->makeComponents();
        $first = $components[0];
        $withMakeup = function (AssessmentSubject $component, string $startsAt) use ($campus): ExamSession {
            $this->post(route('scheduling.sessions.store'), [
                ...$this->scheduleData($component, $campus), 'scope' => 'class', 'starts_at' => $startsAt,
            ])->assertSessionHasNoErrors();
            $regular = $component->examSessions()->sole();
            $makeup = $regular->replicate()->fill([
                'kind' => SessionKind::Makeup, 'makeup_mode' => MakeupMode::Required,
                'source_session_id' => $regular->id, 'schedule_group_id' => null, 'room_name' => 'Lab 1',
                'starts_at' => '2026-11-12 08:00:00', 'ends_at' => '2026-11-12 09:15:00',
            ]);
            $makeup->save();
            $regular->assignments()->update(['exam_session_id' => $makeup->id]);

            return $makeup;
        };
        $newSubject = function (string $code) use ($first): AssessmentSubject {
            $subject = Subject::create(['code' => $code, 'name' => $code, 'is_active' => true]);
            $component = $first->replicate()->fill(['subject_id' => $subject->id]);
            $component->save();

            return $component;
        };
        $firstMakeup = $withMakeup($first, '2026-11-11 08:00');
        $secondMakeup = $withMakeup($newSubject('BIO'), '2026-11-11 10:00');
        $firstPending = $firstMakeup->assignments()->sole();
        $secondPending = $secondMakeup->assignments()->sole();
        $otherStudent = Student::create([
            'school_class_id' => $first->school_class_id, 'student_number' => 'WORKING',
            'full_name' => 'Peserta sedang mengerjakan', 'is_active' => true,
        ]);
        $working = $firstMakeup->assignments()->create([
            'assessment_subject_id' => $first->id, 'student_id' => $otherStudent->id,
            'status' => AssignmentStatus::Started, 'assigned_at' => now(),
        ]);
        $this->travelTo(now()->addDay()->setTime(8, 30));
        $attempt = $working->attempt()->create([
            'status' => AttemptStatus::InProgress, 'started_at' => now()->subMinutes(10),
            'device_session_hash' => str_repeat('c', 64),
        ]);

        $route = route('scheduling.periods.required-makeup.update', $first->assessmentPeriod);
        $data = [
            'campus_id' => $campus->id, 'makeup_status' => 'published',
            'makeup_starts_on' => '2026-11-13', 'makeup_ends_on' => '2026-11-13',
            'makeup_start_time' => '08:00', 'makeup_end_time' => '12:00',
        ];
        $this->get(route('scheduling.index'))->assertOk()
            ->assertSee('Semua mapel yang sudah dijadwalkan')->assertSee($route, false);
        $admin = auth()->user();
        $this->actingAs(User::factory()->create(['role' => UserRole::Committee]))->patch($route, $data)->assertForbidden();
        $this->actingAs($admin)->patch($route, [...$data, 'makeup_end_time' => '10:00'])
            ->assertSessionHasErrors(['makeup_end_time'], null, 'requiredMakeupReschedule');
        $this->assertSame($firstMakeup->id, $firstPending->fresh()->exam_session_id);
        $this->assertSame($secondMakeup->id, $secondPending->fresh()->exam_session_id);
        $this->assertDatabaseCount('exam_sessions', 4);

        $this->patch($route, $data)->assertSessionHasNoErrors()
            ->assertSessionHas('required_makeup_reschedule.message', '2 jadwal Wajib Susulan diperbarui untuk 2 penugasan peserta.');
        $this->assertSame($firstMakeup->id, $working->fresh()->exam_session_id);
        $this->assertSame(AttemptStatus::InProgress, $attempt->fresh()->status);
        $this->assertSame('2026-11-12 09:15', $firstMakeup->fresh()->ends_at->format('Y-m-d H:i'));
        $firstTarget = $firstPending->fresh()->examSession;
        $secondTarget = $secondPending->fresh()->examSession;
        $this->assertNotSame($firstMakeup->id, $firstTarget->id);
        $this->assertSame($secondMakeup->id, $secondTarget->id);
        $this->assertSame('2026-11-13 08:00', $firstTarget->starts_at->format('Y-m-d H:i'));
        $this->assertSame('2026-11-13 09:15', $secondTarget->starts_at->format('Y-m-d H:i'));
        $this->assertSame('Lab 1', $firstTarget->room_name);
        $this->patch($route, $data)->assertSessionHasNoErrors()
            ->assertSessionHas('required_makeup_reschedule.message', 'Jadwal Wajib Susulan sudah sesuai dengan pilihan ini.');
        $this->assertDatabaseCount('exam_sessions', 5);

        $third = $newSubject('SEJ');
        $this->post(route('scheduling.sessions.store'), [
            ...$this->scheduleData($third, $campus), 'scope' => 'class', 'starts_at' => '2026-11-11 12:00',
        ])->assertSessionHasNoErrors();
        $this->post(route('scheduling.periods.makeup', $first->assessmentPeriod), [
            ...$data, 'makeup_mode' => 'required', 'makeup_start_time' => '14:00', 'makeup_end_time' => '16:00',
        ])->assertSessionHasNoErrors();
        $thirdMakeup = $third->examSessions()->where('makeup_mode', MakeupMode::Required)->sole();
        $this->assertSame('2026-11-13 14:00', $thirdMakeup->starts_at->format('Y-m-d H:i'));
        $assignmentCount = ExamAssignment::query()->count();
        $this->get(route('scheduling.index'))->assertOk()->assertSee('SEJ · SEJ');
        $this->patch($route, [...$data, 'makeup_subject_id' => $third->subject_id])->assertSessionHasNoErrors();
        $this->assertSame('2026-11-13 10:30', $thirdMakeup->fresh()->starts_at->format('Y-m-d H:i'));
        $this->assertSame($firstTarget->id, $firstPending->fresh()->exam_session_id);
        $this->assertDatabaseCount('exam_assignments', $assignmentCount);
    }

    private function scheduleData(AssessmentSubject $component, Campus $campus): array
    {
        return [
            'assessment_subject_id' => $component->id, 'scope' => 'grade',
            'campus_id' => $campus->id, 'kind' => 'regular', 'status' => 'published',
            'starts_at' => '2026-11-11 08:00:00', 'duration_minutes' => 75,
        ];
    }

    private function makeComponents(): array
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $this->actingAs($admin);
        $teachers = User::factory()->count(2)->create(['role' => UserRole::Teacher]);
        $year = AcademicYear::create([
            'name' => '2026/2027', 'starts_on' => '2026-07-01', 'ends_on' => '2027-06-30', 'is_active' => true,
        ]);
        $period = AssessmentPeriod::create([
            'academic_year_id' => $year->id, 'code' => 'AAS-GROUP', 'name' => 'AAS Ganjil',
            'type' => AssessmentType::ASAS, 'semester' => Semester::Odd, 'status' => PeriodStatus::Published,
            'starts_on' => '2026-11-01', 'ends_on' => '2026-11-30',
        ]);
        $subject = Subject::create(['code' => 'ADM', 'name' => 'Administrasi Pajak', 'is_active' => true]);
        $campus = Campus::create([
            'name' => 'Sekolah', 'latitude' => -6.2, 'longitude' => 106.8,
            'radius_meters' => 100, 'max_accuracy_meters' => 50, 'is_active' => true,
        ]);
        $components = new Collection;
        foreach ([10, 10, 10, 11, 12] as $index => $grade) {
            $class = SchoolClass::create([
                'academic_year_id' => $year->id, 'name' => ['X-1', 'X-2', 'X-3', 'XI-1', 'XII-1'][$index],
                'grade_level' => $grade,
            ]);
            $components->push(AssessmentSubject::create([
                'assessment_period_id' => $period->id, 'subject_id' => $subject->id, 'school_class_id' => $class->id,
                'teacher_user_id' => $teachers[$index === 2 ? 1 : 0]->id,
            ]));
            Student::create([
                'school_class_id' => $class->id, 'student_number' => 'S-'.$index,
                'full_name' => 'Peserta '.$class->name, 'is_active' => true,
            ]);
        }
        Student::create([
            'school_class_id' => $components[0]->school_class_id, 'student_number' => 'INACTIVE',
            'full_name' => 'Siswa nonaktif', 'is_active' => false,
        ]);

        return [$components, $campus];
    }
}
