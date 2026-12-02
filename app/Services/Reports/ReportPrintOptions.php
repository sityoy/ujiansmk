<?php

namespace App\Services\Reports;

use Illuminate\Validation\Rule;

class ReportPrintOptions
{
    public const PAPER = [
        'a4' => ['A4', 210, 297],
        'f4' => ['F4', 210, 330],
    ];

    public const SIGNATURES = [
        'names' => 'Nama pejabat dan ruang tanda tangan',
        'manual' => 'Ruang tanda tangan dengan nama kosong',
        'none' => 'Sembunyikan bagian tanda tangan',
    ];

    public const MARGINS = [
        'margin_left' => 'Kiri',
        'margin_right' => 'Kanan',
        'margin_top' => 'Atas',
        'margin_bottom' => 'Bawah',
    ];

    public const DEFAULTS = [
        'paper' => 'a4', 'margin_top' => 20, 'margin_right' => 20, 'margin_bottom' => 10, 'margin_left' => 20,
        'first_page' => 1, 'signature' => 'names', 'principal_position' => 'below', 'show_homeroom' => 1,
    ];

    public static function rules(): array
    {
        return [
            'paper' => ['nullable', Rule::in(array_keys(self::PAPER))],
            ...array_fill_keys(array_keys(self::MARGINS), ['nullable', 'integer', 'between:8,30']),
            'first_page' => ['nullable', 'integer', 'between:1,999'],
            'signature' => ['nullable', Rule::in(array_keys(self::SIGNATURES))],
            'principal_position' => ['nullable', Rule::in(['below', 'side'])],
            'show_homeroom' => ['nullable', 'boolean'],
        ];
    }

    public static function resolve(array $options = []): array
    {
        return array_filter(array_intersect_key($options, self::DEFAULTS), fn ($option) => $option !== null) + self::DEFAULTS;
    }
}
