<?php

namespace App\Services\Reports;

use App\Enums\AssessmentType;
use App\Models\AssessmentSubject;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExamReportObjectives
{
    public function __construct(private readonly MidtermReportService $midterm) {}

    public function catalog(AssessmentSubject $component): array
    {
        $component->loadMissing('assessmentPeriod', 'schoolClass');
        if ($component->assessmentPeriod->type === AssessmentType::ATS) {
            return $this->midterm->objectives($component->learning_objective);
        }

        $scope = $this->scope($component);
        $stored = DB::table('exam_report_objective_catalogs')->where($scope)->value('objectives');
        if ($stored !== null) {
            return $this->midterm->objectives($stored);
        }

        // Surface TP entered before shared catalogs were introduced.
        return AssessmentSubject::query()
            ->where('assessment_period_id', $scope['assessment_period_id'])
            ->where('subject_id', $scope['subject_id'])
            ->whereHas('schoolClass', fn (Builder $class) => $class->where('grade_level', $scope['grade_level']))
            ->whereNotNull('learning_objective')->orderBy('id')->pluck('learning_objective')
            ->flatMap($this->midterm->objectives(...))->uniqueStrict()->values()->all();
    }

    public function save(AssessmentSubject $component, string $input): void
    {
        $objectives = $this->midterm->objectives($input);
        if ($objectives === []) {
            throw ValidationException::withMessages(['learning_objective' => 'Isi minimal satu tujuan pembelajaran yang jelas.']);
        }

        $scope = $this->scope($component);
        $catalog = DB::table('exam_report_objective_catalogs');
        $existing = $catalog->where($scope)->first();
        DB::table('exam_report_objective_catalogs')->updateOrInsert($scope, [
            'objectives' => implode("\n", $objectives),
            'created_at' => $existing?->created_at ?? now(),
            'updated_at' => now(),
        ]);
    }

    public function choices(array $catalog, array $saved = []): Collection
    {
        return collect([...$catalog, ...$saved])->uniqueStrict()
            ->mapWithKeys(fn (string $objective): array => [hash('sha256', $objective) => $objective]);
    }

    public function evaluate(AssessmentSubject $component, array $input, array $savedOptimal, array $savedSupport): array
    {
        $catalog = $this->catalog($component);
        $options = $this->choices($catalog, [...$savedOptimal, ...$savedSupport]);
        $optimal = $input['optimal_objectives'] ?? [];
        $support = $input['support_objectives'] ?? [];
        if (array_intersect($optimal, $support) !== []) {
            throw ValidationException::withMessages(['support_objectives' => 'Satu TP hanya boleh dipilih pada satu kategori capaian.']);
        }
        if (array_diff([...$optimal, ...$support], $options->keys()->all()) !== []) {
            throw ValidationException::withMessages(['optimal_objectives' => 'Daftar TP berubah. Muat ulang halaman, lalu pilih kembali capaian siswa.']);
        }

        return [
            $options->only($optimal)->values()->all(),
            $options->only($support)->values()->all(),
        ];
    }

    public function description(array $optimal, array $support): ?string
    {
        $parts = [];
        if ($optimal !== []) {
            $parts[] = 'Mencapai kompetensi secara optimal dalam '.$this->join($optimal).'.';
        }
        if ($support !== []) {
            $parts[] = 'Perlu pendampingan dalam '.$this->join($support).'.';
        }

        return $parts === [] ? null : implode(' ', $parts);
    }

    private function join(array $objectives): string
    {
        return collect($objectives)->map(
            fn (string $item) => mb_strtolower(mb_substr($item, 0, 1)).mb_substr($item, 1)
        )->join(', ', ' dan ');
    }

    private function scope(AssessmentSubject $component): array
    {
        $component->loadMissing('assessmentPeriod', 'schoolClass');

        return [
            'assessment_period_id' => $component->assessment_period_id,
            'subject_id' => $component->subject_id,
            'grade_level' => (int) $component->schoolClass->grade_level,
        ];
    }
}
