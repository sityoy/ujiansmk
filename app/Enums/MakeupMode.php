<?php

namespace App\Enums;

enum MakeupMode: string
{
    case Subject = 'subject';
    case Required = 'required';

    public function label(): string
    {
        return match ($this) {
            self::Subject => 'Susulan Khusus',
            self::Required => 'Wajib Susulan',
        };
    }
}
