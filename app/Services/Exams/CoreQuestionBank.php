<?php

namespace App\Services\Exams;

use App\Models\AssessmentSubject;
use App\Models\ExamQuestion;
use App\Models\ExamSession;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Validation\ValidationException;

class CoreQuestionBank
{
    public function readableComponent(AssessmentSubject $component): AssessmentSubject
    {
        return $component->questions()->exists() ? $component : ($this->findSource($component) ?? $component);
    }

    public function firstScheduledStart(Builder|array $components, bool $forWrite = false): ?CarbonInterface
    {
        $sessions = ExamSession::query()->setsQuestionDeadline()
            ->whereIn('assessment_subject_id', $components instanceof Builder ? $components->select('assessment_subjects.id') : $components);

        return $sessions->when($forWrite, fn (Builder $query) => $query->sharedLock())
            ->orderBy('starts_at')->first(['starts_at'])?->starts_at;
    }

    public function teacherDeadlines(int $teacherId): SupportCollection
    {
        return AssessmentSubject::query()->where('teacher_user_id', $teacherId)
            ->whereHas('assessmentPeriod.academicYear', fn (Builder $year) => $year->where('is_active', true))
            ->with(['assessmentPeriod', 'schoolClass', 'subject'])
            ->withFirstScheduledExam()
            ->get()
            ->groupBy(fn (AssessmentSubject $component) => $component->questionBankGroupingKey())
            ->map(function (Collection $members): array {
                $bank = $members->first();
                $date = $bank->assessmentPeriod->coreQuestionDeadline($members->min('first_scheduled_exam_at'));

                return ['bank' => $bank, 'deadline' => $date, 'closed' => $date?->lte(now())];
            })
            ->filter(fn (array $entry) => $entry['deadline'] !== null)
            ->sortBy('deadline')
            ->values();
    }

    public function synchronize(Collection $group, string $errorKey = 'question'): void
    {
        if ($group->count() < 2) {
            return;
        }

        $group->load(['questions' => fn ($questions) => $questions->lockForUpdate()]);
        $source = $group->first(fn (AssessmentSubject $component): bool => $component->questions->isNotEmpty());
        if (! $source) {
            return;
        }

        $signature = $this->signature($source);
        foreach ($group as $component) {
            if ($component->questions->isNotEmpty() && $this->signature($component) !== $signature) {
                throw ValidationException::withMessages([
                    $errorKey => 'Isi bank soal antarrombel pada guru ini berbeda. Periksa penugasan guru dan soal setiap rombel sebelum menggabungkan atau mengubahnya.',
                ]);
            }
        }

        foreach ($group as $component) {
            if ($component->questions->isEmpty() && ! $component->assignments()->whereHas('attempt')->exists()) {
                $this->copy($source, $component);
            }
        }
    }

    public function copyToNewAttempt(AssessmentSubject $component): bool
    {
        if ($component->questions()->exists()) {
            return true;
        }

        $source = $this->findSource($component);
        if (! $source || $source->questions->isEmpty()) {
            return false;
        }

        $this->copy($source, $component);

        return true;
    }

    private function findSource(AssessmentSubject $component): ?AssessmentSubject
    {
        return $component->questionBankGroup()->whereHas('questions')->withCount('questions')
            ->orderByDesc('questions_count')->orderBy('id')->first();
    }

    private function copy(AssessmentSubject $source, AssessmentSubject $destination): void
    {
        foreach ($source->questions as $question) {
            $destination->questions()->save($question->replicate());
        }
    }

    private function signature(AssessmentSubject $component): array
    {
        return $component->questions->map(fn (ExamQuestion $question): array => $question->only([
            'position', 'question_type', 'text_format', 'statement', 'question_text', 'question_image_path', 'question_image_caption', 'question_context_id',
            'options', 'option_file_paths', 'option_file_captions', 'correct_answer', 'points',
        ]))->all();
    }
}
