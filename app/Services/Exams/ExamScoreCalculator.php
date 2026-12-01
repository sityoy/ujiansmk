<?php

namespace App\Services\Exams;

use App\Enums\ExamQuestionType;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ExamScoreCalculator
{
    public const COMBINED_WRITTEN = 'combined_written';

    public const MULTIPLE_CHOICE_POINTS = 2.0;

    public function maximumPoints(iterable $questions): float
    {
        $maximum = 0.0;
        foreach ($questions as $question) {
            $type = data_get($question, 'question_type');
            $maximum += in_array($type, [ExamQuestionType::MultipleChoice, ExamQuestionType::MultipleChoice->value], true)
                ? self::MULTIPLE_CHOICE_POINTS : (float) data_get($question, 'points');
        }

        return round($maximum, 2);
    }

    public function assertBudget(Collection $current, array $incoming, ?int $replacing = null, string $field = 'points'): void
    {
        $before = $this->maximumPoints($current);
        $kept = $replacing === null ? $current : $current->reject(fn ($question) => $question->id === $replacing);
        $after = round($this->maximumPoints($kept) + $this->maximumPoints($incoming), 2);
        if ($after > 100 && ($replacing === null || $after > $before)) {
            throw ValidationException::withMessages([
                $field => 'Total bobot menjadi '.number_format($after, 2, ',', '.').' poin. Maksimal 100 poin per bank soal.',
            ]);
        }
    }

    public function manualLimit(Collection $questions): float
    {
        $pg = $questions->filter(fn ($question) => $question->question_type === ExamQuestionType::MultipleChoice);
        $written = $questions->diff($pg);
        $available = max(0, 100 - $this->maximumPoints($pg));

        return $written->isEmpty() ? $available : min($available, $this->maximumPoints($written));
    }

    public function multipleChoiceWeight(int $questionCount): float
    {
        return $questionCount > 0 ? self::MULTIPLE_CHOICE_POINTS : 0.0;
    }

    public function multipleChoicePoints(?string $answer, ?string $key): float
    {
        if ($answer === null || blank($key)) {
            return 0.0;
        }

        $keys = str_split($key);
        $correct = count(array_intersect($keys, str_split($answer)));

        return round(self::MULTIPLE_CHOICE_POINTS * $correct / count($keys), 2);
    }

    public function multipleChoiceScore(float $points): float
    {
        return round(max(0, min(100, $points)), 2);
    }

    public function multipleChoiceComponentScore(Collection $questions, Collection $answers): float
    {
        $points = $questions->sum(function ($question) use ($answers): float {
            $answer = $answers->get($question->id);
            $awarded = $answer?->points_awarded ?? ($answer?->is_correct ? self::MULTIPLE_CHOICE_POINTS : 0.0);

            return max(0, min(self::MULTIPLE_CHOICE_POINTS, (float) $awarded));
        });

        return $this->multipleChoiceScore($points);
    }

    public function manualComponentScore(Collection $questions, Collection $answers, bool $legacy = false): float
    {
        return $this->writtenGroupScore(
            $questions->filter(fn ($question): bool => $question->question_type->requiresManualGrading()),
            $answers,
            $legacy,
        );
    }

    public function writtenGroupIsGraded(Collection $questions, Collection $answers): bool
    {
        return $questions->every(fn ($question): bool => $answers->get($question->id)?->points_awarded !== null);
    }

    public function componentScores(
        Collection $questions,
        Collection $answers,
        ?float $manualScore,
        ?float $finalScore,
        bool $legacy = false,
    ): array {
        $groups = $questions->groupBy(fn ($question): string => $question->question_type->value);
        $scores = [];
        foreach ($groups as $type => $group) {
            $scores[$type] = match ($type) {
                ExamQuestionType::MultipleChoice->value => $this->multipleChoiceComponentScore($group, $answers),
                default => $this->writtenGroupIsGraded($group, $answers) ? $this->writtenGroupScore($group, $answers, $legacy) : null,
            };
        }

        if ($answers->isEmpty() && $manualScore === null && $finalScore !== null
            && array_keys($scores) === [ExamQuestionType::MultipleChoice->value]) {
            return [ExamQuestionType::MultipleChoice->value => $finalScore];
        }

        $written = $groups->keys()->reject(fn (string $type): bool => $type === ExamQuestionType::MultipleChoice->value);
        if ($manualScore !== null) {
            if ($written->count() <= 1) {
                $scores[$written->first() ?? ExamQuestionType::Essay->value] = $manualScore;
            } elseif (! $written->every(fn (string $type): bool => $scores[$type] !== null)
                || abs($this->manualComponentScore($questions, $answers, $legacy) - $manualScore) >= 0.005) {
                // A direct combined score does not say how the points were split.
                $scores[self::COMBINED_WRITTEN] = $manualScore;
            }
        }

        return $scores;
    }

    private function writtenGroupScore(Collection $questions, Collection $answers, bool $legacy): float
    {
        $maximum = (float) $questions->sum(fn ($question): float => (float) $question->points);
        if ($maximum <= 0) {
            return 0.0;
        }

        $earned = (float) $questions->sum(function ($question) use ($answers): float {
            $awarded = (float) ($answers->get($question->id)?->points_awarded ?? 0);

            return max(0, min($awarded, (float) $question->points));
        });

        return $this->multipleChoiceScore($legacy ? ($earned / $maximum) * 100 : $earned);
    }

    public function score(Collection $questions, Collection $answers, ?float $manualScore = null): float
    {
        $multipleChoice = $questions->filter(
            fn ($question): bool => $question->question_type === ExamQuestionType::MultipleChoice,
        );
        return $this->multipleChoiceScore(
            $this->multipleChoiceComponentScore($multipleChoice, $answers)
            + ($manualScore ?? $this->manualComponentScore($questions, $answers))
        );
    }
}
