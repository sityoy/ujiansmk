<?php

namespace App\Http\Controllers\Settings;

use App\Services\Exams\ExamSecuritySettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ExamSecuritySettingsController
{
    public function edit(ExamSecuritySettings $settings): View
    {
        return view('operations.security-settings', ['limit' => $settings->limit(), 'maxLimit' => ExamSecuritySettings::MAX_LIMIT]);
    }

    public function update(Request $request, ExamSecuritySettings $settings): RedirectResponse
    {
        $data = $request->validate(
            ['violation_limit' => ['required', 'integer', 'between:1,'.ExamSecuritySettings::MAX_LIMIT]],
            [],
            ['violation_limit' => 'batas pelanggaran'],
        );
        $settings->setLimit((int) $data['violation_limit']);

        return redirect()->route('operations.security-settings.edit')
            ->with('status', 'Batas pelanggaran disimpan untuk percobaan ujian baru.');
    }
}
