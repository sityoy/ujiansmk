<?php

namespace App\Services\Exams;

use App\Enums\AssignmentStatus;
use App\Enums\AssessmentType;
use App\Enums\AttemptStatus;
use App\Enums\CheckinStatus;
use App\Enums\ExamQuestionType;
use App\Enums\GradingStatus;
use App\Enums\SessionStatus;
use App\Models\AssessmentSubject;
use App\Models\DailyCheckin;
use App\Models\ExamAnswer;
use App\Models\ExamAssignment;
use App\Models\ExamAttempt;
use App\Models\ExamQuestion;
use App\Models\ExamSession;
use App\Services\Attendance\AttendanceAvailability;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExamAttemptService
{
    public function __construct(private readonly CoreQuestionBank $questionBanks) {}

    public function start(
        ExamAssignment $assignment,
        DailyCheckin $checkin,
        string $deviceSessionHash,
        ?string $ipAddress,
        ?string $userAgent,
    ): ExamAttempt {
        return DB::transaction(function () use ($assignment, $checkin, $deviceSessionHash, $ipAddress, $userAgent): ExamAttempt {
            // Use the same parent locks as question editing and session changes.
            AssessmentSubject::query()->lockForUpdate()->findOrFail($assignment->assessment_subject_id);
            ExamSession::query()->lockForUpdate()->findOrFail($assignment->exam_session_id);
            $assignment = ExamAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            $checkin = $checkin->fresh();
            if (! $checkin) {
                throw ValidationException::withMessages(['attendance' => 'Data absensi tidak ditemukan. Hubungi pengawas.']);
            }

            return $this->startLocked($assignment, $checkin, $deviceSessionHash, $ipAddress, $userAgent);
        });
    }

    private function startLocked(
        ExamAssignment $assignment,
        DailyCheckin $checkin,
        string $deviceSessionHash,
        ?string $ipAddress,
        ?string $userAgent,
    ): ExamAttempt {
        $assignment->loadMissing(['examSession', 'assessmentSubject.assessmentPeriod']);
        $session = $assignment->examSession;
        if ($session->assessment_subject_id !== $assignment->assessment_subject_id) {
            throw ValidationException::withMessages([
                'exam' => 'Sesi ujian tidak sesuai dengan periode dan mapel penugasan siswa.',
            ]);
        }

        if (! $assignment->student()->allowedInExamPeriod($assignment->assessmentSubject->assessment_period_id)->exists()) {
            throw ValidationException::withMessages(['exam' => 'Siswa belum terdaftar pada periode ujian ini.']);
        }

        $existing = $assignment->attempt;

        if ($existing) {
            $this->assertDevice($existing, $deviceSessionHash);

            return $existing;
        }

        if ($reason = app(AttendanceAvailability::class)->reason($assignment, $checkin)) {
            throw ValidationException::withMessages(['exam' => $reason]);
        }

        if (! in_array($assignment->status, [AssignmentStatus::Scheduled, AssignmentStatus::Started], true)) {
            throw ValidationException::withMessages(['exam' => 'Penugasan ujian tidak dapat dimulai.']);
        }

        if (! in_array($session->status, [SessionStatus::Published, SessionStatus::Active], true)) {
            throw ValidationException::withMessages(['exam' => 'Sesi ujian belum diterbitkan atau sudah ditutup.']);
        }

        if (now()->lt($session->starts_at)) {
            throw ValidationException::withMessages(['exam' => 'Ujian belum memasuki waktu mulai.']);
        }

        if (now()->gte($session->ends_at)) {
            throw ValidationException::withMessages(['exam' => 'Waktu masuk ujian telah berakhir.']);
        }

        if (
            $checkin->student_id !== $assignment->student_id
            || $checkin->campus_id !== $session->campus_id
            || $checkin->status !== CheckinStatus::Verified
            || ! $checkin->attendance_date->isToday()
        ) {
            throw ValidationException::withMessages(['attendance' => 'Absensi terverifikasi di lokasi ujian wajib dilakukan terlebih dahulu.']);
        }

        $component = $assignment->assessmentSubject;
        if (! $this->questionBanks->copyToNewAttempt($component)) {
            throw ValidationException::withMessages(['exam' => 'Soal belum tersedia. Hubungi panitia ujian.']);
        }
        if ($component->assessmentPeriod->type === AssessmentType::ATS
            && $component->questions()->where('question_type', ExamQuestionType::MultipleChoice->value)->exists()) {
            throw ValidationException::withMessages([
                'exam' => 'Bank soal ATS masih memiliki pilihan ganda. ATS hanya boleh memakai isian singkat dan esai.',
            ]);
        }

        $attempt = ExamAttempt::create([
            'exam_assignment_id' => $assignment->id,
            'daily_checkin_id' => $checkin->id,
            'status' => AttemptStatus::InProgress,
            'security_enabled' => true,
            'violation_limit' => app(ExamSecuritySettings::class)->limit(),
            'started_at' => now(),
            'last_seen_at' => now(),
            'device_session_hash' => $deviceSessionHash,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
        ]);
        $assignment->update(['status' => AssignmentStatus::Started]);

        return $attempt->refresh();
    }

    public function saveAnswer(ExamAttempt $attempt, ExamQuestion $question, string $answer): ?ExamAnswer
    {
        $saved = DB::transaction(function () use ($attempt, $question, $answer): ExamAnswer|false|null {
            $attempt = ExamAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

            if ($attempt->status === AttemptStatus::InProgress && $this->isExpired($attempt)) {
                $this->submit($attempt);

                return false;
            }

            return $this->saveAnswerLocked($attempt, $question, $answer);
        });

        // Throw after committing the automatic submission, not inside its transaction.
        if ($saved === false) {
            throw ValidationException::withMessages(['exam' => 'Waktu ujian telah berakhir dan jawaban dikumpulkan otomatis.']);
        }

        return $saved;
    }

    private function saveAnswerLocked(ExamAttempt $attempt, ExamQuestion $question, string $answer): ?ExamAnswer
    {
        if ($attempt->status !== AttemptStatus::InProgress) {
            throw ValidationException::withMessages(['exam' => 'Ujian sudah tidak menerima jawaban.']);
        }

        if ($attempt->security_locked_at) {
            throw ValidationException::withMessages(['security' => 'Ujian terkunci karena batas pelanggaran tercapai. Hubungi pengawas.']);
        }

        $attempt->loadMissing('assignment');
        if ($question->assessment_subject_id !== $attempt->assignment->assessment_subject_id) {
            throw ValidationException::withMessages(['answer' => 'Soal tidak termasuk dalam ujian ini.']);
        }

        $answer = trim($answer);
        $choice = $question->question_type === ExamQuestionType::MultipleChoice;
        $lookup = ['exam_attempt_id' => $attempt->id, 'exam_question_id' => $question->id];

        if ($answer === '' && (! $choice || MultipleChoiceAnswers::allowsMultiple($question->correct_answer))) {
            ExamAnswer::query()->where($lookup)->delete();
            $attempt->update(['last_seen_at' => now()]);

            return null;
        }

        if ($choice) {
            $limit = MultipleChoiceAnswers::selectionLimit($question->correct_answer);
            if (strlen($answer) > $limit) {
                throw ValidationException::withMessages(['answer' => MultipleChoiceAnswers::limitMessage($limit)]);
            }

            $answer = MultipleChoiceAnswers::normalize($answer, $question->options ?? [], $limit);
            if ($answer === null) {
                throw ValidationException::withMessages(['answer' => 'Pilihan jawaban tidak tersedia untuk soal ini.']);
            }
        } elseif (mb_strlen($answer) > 10000) {
            throw ValidationException::withMessages(['answer' => 'Jawaban maksimal 10.000 karakter.']);
        }

        $correct = $choice ? $answer === $question->correct_answer : null;
        $saved = ExamAnswer::query()->updateOrCreate(
            $lookup,
            [
                'answer' => $answer,
                'is_correct' => $correct,
                'points_awarded' => $choice
                    ? app(ExamScoreCalculator::class)->multipleChoicePoints($answer, $question->correct_answer) : null,
                'graded_by_user_id' => null,
                'graded_at' => null,
                'answered_at' => now(),
            ],
        );

        $attempt->update(['last_seen_at' => now()]);

        return $saved;
    }

    public function submit(ExamAttempt $attempt, bool $requireComplete = false): ExamAttempt
    {
        return DB::transaction(function () use ($attempt, $requireComplete): ExamAttempt {
            $lockedAttempt = ExamAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

            if ($lockedAttempt->status !== AttemptStatus::InProgress) {
                return $lockedAttempt;
            }

            $lockedAttempt->load(['assignment.assessmentSubject.questions:id,assessment_subject_id,question_type,question_context_id,options,correct_answer,points', 'answers']);
            $questions = $lockedAttempt->assignment->assessmentSubject->questions;
            $answers = $lockedAttempt->answers->keyBy('exam_question_id');
            $requireValidResponses = $requireComplete && ! $this->isExpired($lockedAttempt);
            if ($requireValidResponses) {
                $unanswered = $questions->filter(fn (ExamQuestion $question): bool => blank($answers->get($question->id)?->answer));
                if ($unanswered->isNotEmpty()) {
                    $numbers = StudentQuestionSections::numbersFor($questions, $unanswered->modelKeys());
                    throw ValidationException::withMessages(['submission' => StudentQuestionSections::unansweredMessage($numbers)]);
                }
            }

            $automaticQuestions = $questions->filter(
                fn (ExamQuestion $question): bool => $question->question_type === ExamQuestionType::MultipleChoice,
            );
            $calculator = app(ExamScoreCalculator::class);
            $correct = 0;
            foreach ($automaticQuestions as $question) {
                $response = $answers->get($question->id);
                if (! $response) {
                    continue;
                }

                $limit = MultipleChoiceAnswers::selectionLimit($question->correct_answer);
                if ($requireValidResponses && strlen($response->answer ?? '') > $limit) {
                    throw ValidationException::withMessages([
                        'submission' => 'Periksa soal pilihan ganda yang melebihi batas jumlah pilihan. Kurangi pilihan sebelum mengumpulkan.',
                    ]);
                }

                // A response saved before the scoring update can still be waiting to be submitted.
                $normalized = MultipleChoiceAnswers::normalize($response->answer ?? '', $question->options ?? [], $limit);
                $fullCredit = $normalized !== null && $normalized === $question->correct_answer;
                $response->fill([
                    'is_correct' => $fullCredit,
                    'points_awarded' => $calculator->multipleChoicePoints($normalized, $question->correct_answer),
                ]);
                if ($response->isDirty()) {
                    $response->save();
                }
                $correct += (int) $fullCredit;
            }

            $requiresManualGrading = $automaticQuestions->count() < $questions->count();
            $calculatedScore = $calculator->score($questions, $answers);

            $lockedAttempt->update([
                'status' => AttemptStatus::Submitted,
                'submitted_at' => now(),
                'last_seen_at' => now(),
                'uses_point_sum' => true,
                'score' => $requiresManualGrading
                    ? null
                    : $calculatedScore,
                'grading_status' => $requiresManualGrading ? GradingStatus::Pending : GradingStatus::Automatic,
                'graded_at' => $requiresManualGrading ? null : now(),
                'correct_answers' => $correct,
                'incorrect_answers' => max(0, $automaticQuestions->count() - $correct),
            ]);
            $lockedAttempt->assignment->update(['status' => AssignmentStatus::Completed]);

            return $lockedAttempt->refresh();
        });
    }

    public function deadline(ExamAttempt $attempt): Carbon
    {
        $attempt->loadMissing('assignment.examSession');
        $session = $attempt->assignment->examSession;
        $personalDeadline = $attempt->started_at->copy()->addMinutes($session->duration_minutes);

        return $personalDeadline->lt($session->ends_at) ? $personalDeadline : $session->ends_at->copy();
    }

    public function isExpired(ExamAttempt $attempt): bool
    {
        $attempt->loadMissing('assignment.examSession');

        return $attempt->assignment->examSession->status === SessionStatus::Closed
            || now()->gte($this->deadline($attempt));
    }

    public function assertDevice(ExamAttempt $attempt, string $deviceSessionHash): void
    {
        if (! hash_equals($attempt->device_session_hash, $deviceSessionHash)) {
            throw ValidationException::withMessages([
                'device' => 'Ujian sudah dibuka pada sesi perangkat lain. Hubungi pengawas untuk pemeriksaan.',
            ]);
        }
    }
}
