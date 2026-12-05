<?php

namespace App\Support;

use Carbon\CarbonInterface;

final class ExamSchedule
{
    public const TIMEZONE = 'Asia/Jakarta';

    public static function window(?CarbonInterface $startsAt, ?CarbonInterface $endsAt): string
    {
        $start = $startsAt?->copy()->timezone(self::TIMEZONE)->locale('id');
        $end = $endsAt?->copy()->timezone(self::TIMEZONE)->locale('id');
        $format = 'dddd, D MMMM YYYY [·] HH.mm';

        if ($start && $end) {
            $ends = $end->isoFormat($start->isSameDay($end) ? 'HH.mm' : $format);

            return $start->isoFormat($format).'–'.$ends.' WIB';
        }
        if ($start) {
            return 'Mulai '.$start->isoFormat($format).' WIB';
        }
        if ($end) {
            return 'Sampai '.$end->isoFormat($format).' WIB';
        }

        return 'Jadwal akses belum ditetapkan';
    }
}
