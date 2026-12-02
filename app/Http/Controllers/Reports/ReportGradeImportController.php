<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\AssessmentSubject;
use App\Services\Reports\ExamReportGrades;
use App\Services\Reports\ReportGradeWorkbook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportGradeImportController extends Controller
{
    public function __construct(private ExamReportGrades $grades) {}

    public function template(Request $request, AssessmentSubject $assessmentSubject, ReportGradeWorkbook $workbook): BinaryFileResponse
    {
        $this->authorizeImport($request, $assessmentSubject);

        return response()->download($workbook->template($assessmentSubject), 'template-nilai-rapor.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ])->setPrivate()->deleteFileAfterSend();
    }

    public function preview(Request $request, AssessmentSubject $assessmentSubject, ReportGradeWorkbook $workbook): Response
    {
        $this->authorizeImport($request, $assessmentSubject);
        $file = $request->validate(['file' => 'required|file|mimes:xlsx|extensions:xlsx|max:1024'])['file'];
        $rows = $workbook->preview($assessmentSubject, $file);
        $token = Str::random(40);
        $request->session()->put($this->sessionKey($assessmentSubject), [
            'token' => $token,
            'user' => $request->user()->id,
            'expires_at' => now()->addMinutes(20)->timestamp,
            'grades' => array_map(fn ($row) => array_intersect_key($row, array_flip(['score', 'previous', 'adjusted'])), $rows),
        ]);

        return response()->view('reports.exam-report.import-preview', [
            'component' => $assessmentSubject->loadMissing('subject', 'schoolClass', 'assessmentPeriod'),
            'rows' => $rows, 'token' => $token,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, AssessmentSubject $assessmentSubject): RedirectResponse
    {
        $entry = fn () => redirect()->route('reports.exam-report.show', $this->context($assessmentSubject, 'entry'));
        try {
            $this->authorizeImport($request, $assessmentSubject);
            $data = Validator::make($request->all(), ['token' => 'required|string|size:40', 'reason' => 'required|string|max:500'])->validate();
            $key = $this->sessionKey($assessmentSubject);
            $preview = $request->session()->get($key);
            if ($preview === null || $preview['user'] !== $request->user()->id || $preview['expires_at'] <= now()->timestamp
                || ! hash_equals($preview['token'], $data['token'])) {
                throw ValidationException::withMessages(['file' => 'Pratinjau telah berakhir. Unggah kembali file Excel.']);
            }
            $request->session()->forget($key);
            $saved = $this->grades->adjustBatch($assessmentSubject, $request->user(), $preview['grades'], $data['reason']);
        } catch (ValidationException $error) {
            return $entry()->withErrors($error->errors());
        }

        return redirect()->route('reports.exam-report.show', $this->context($assessmentSubject, 'saved'))
            ->with('status', $saved.' nilai rapor berhasil disimpan.');
    }

    private function context(AssessmentSubject $component, string $section): array
    {
        return [$component->assessment_period_id, $component->school_class_id, 'section' => $section, 'component' => $component->id];
    }

    private function authorizeImport(Request $request, AssessmentSubject $component): void
    {
        abort_unless($this->grades->canAdjust($request->user(), $component), 403);
        $component->loadMissing('assessmentPeriod', 'schoolClass');
        abort_unless($component->schoolClass->academic_year_id === $component->assessmentPeriod->academic_year_id, 404);
        if (! $this->grades->controls()->get($component->assessmentPeriod->type->value)) {
            throw ValidationException::withMessages(['file' => 'Pengisian nilai rapor sedang ditutup oleh Super Admin.']);
        }
    }

    private function sessionKey(AssessmentSubject $component): string
    {
        return 'report_grade_import.'.$component->id;
    }
}
