<?php

namespace App\Services\Exams;

use Illuminate\Support\Facades\DB;

class ExamSecuritySettings
{
    public const DEFAULT_LIMIT = 3;
    public const DEFAULT_RESET_LIMIT = 3;
    public const MAX_LIMIT = 255;

    public function limit(): int
    {
        return (int) (DB::table('exam_security_settings')->where('id', 1)->value('violation_limit') ?? self::DEFAULT_LIMIT);
    }

    public function resetLimit(): int
    {
        return (int) (DB::table('exam_security_settings')->where('id', 1)->value('reset_limit') ?? self::DEFAULT_RESET_LIMIT);
    }

    public function setLimit(int $limit, ?int $resetLimit = null): void
    {
        $settings = ['violation_limit' => $limit];
        if ($resetLimit !== null) {
            $settings['reset_limit'] = $resetLimit;
        }
        DB::table('exam_security_settings')->where('id', 1)->update($settings);
    }
}
