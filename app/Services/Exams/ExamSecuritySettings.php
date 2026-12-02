<?php

namespace App\Services\Exams;

use Illuminate\Support\Facades\DB;

class ExamSecuritySettings
{
    public const DEFAULT_LIMIT = 3;
    public const MAX_LIMIT = 255;

    public function limit(): int
    {
        return (int) (DB::table('exam_security_settings')->where('id', 1)->value('violation_limit') ?? self::DEFAULT_LIMIT);
    }

    public function setLimit(int $limit): void
    {
        DB::table('exam_security_settings')->where('id', 1)->update(['violation_limit' => $limit]);
    }
}
