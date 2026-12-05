<?php

namespace App\Support;

use App\Enums\AssignmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\SessionKind;
use App\Enums\SessionStatus;
use Carbon\CarbonInterface;

final class ExamParticipantStatus
{
    public const LABELS = [
        'scheduled' => 'Belum Mengerjakan',
        'in_progress' => 'Sedang Mengerjakan',
        'started' => 'Sedang Mengerjakan',
        'submitted' => 'Selesai Mengerjakan',
        'completed' => 'Selesai Mengerjakan',
        'makeup_required' => 'Wajib Mengikuti Ujian Susulan',
        'makeup_completed' => 'Selesai Mengikuti Ujian Susulan',
        'locked' => 'Terkunci (perlu pengawas)',
        'absent' => 'Tidak hadir ujian',
        'terminated' => 'Dihentikan',
        'cancelled' => 'Dibatalkan',
    ];

    public static function key(AssignmentStatus $assignment, ?AttemptStatus $attempt, bool $locked,
        SessionKind $kind, SessionStatus $session, CarbonInterface $start, CarbonInterface $end): string
    {
        $status = $attempt?->value ?? $assignment->value;
        if ($status === 'in_progress' && $locked) {
            return 'locked';
        }
        if (in_array($status, ['submitted', 'completed'], true) && $kind === SessionKind::Makeup) {
            return 'makeup_completed';
        }
        if (in_array($status, ['scheduled', 'absent'], true) && ($kind === SessionKind::Makeup
            || $assignment === AssignmentStatus::Absent
            || ($session !== SessionStatus::Draft && now()->gte($start) && ($session === SessionStatus::Closed || now()->gte($end))))) {
            return 'makeup_required';
        }

        return $status;
    }
}
