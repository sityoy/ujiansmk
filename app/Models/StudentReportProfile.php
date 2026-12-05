<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['student_id', 'details'])]
#[Hidden(['details'])]
class StudentReportProfile extends Model
{
    protected $primaryKey = 'student_id';

    public $incrementing = false;

    public const FIELDS = [
        'Identitas dan penerimaan' => [
            'birth_place' => ['Tempat lahir', 'text', 90],
            'birth_date' => ['Tanggal lahir', 'date', null],
            'gender' => ['Jenis kelamin', 'text', 30],
            'religion' => ['Agama', 'text', 40],
            'family_status' => ['Status dalam keluarga', 'text', 60],
            'birth_order' => ['Anak ke', 'number', 50],
            'address' => ['Alamat siswa', 'textarea', 220],
            'phone' => ['Nomor telepon rumah', 'tel', 30],
            'previous_school' => ['Sekolah asal', 'text', 100],
            'entry_class' => ['Diterima di kelas', 'text', 45],
            'entry_date' => ['Tanggal diterima', 'date', null],
        ],
        'Orang tua' => [
            'father_name' => ['Nama ayah', 'text', 100],
            'mother_name' => ['Nama ibu', 'text', 100],
            'parent_address' => ['Alamat orang tua', 'textarea', 220],
            'parent_phone' => ['Nomor telepon orang tua', 'tel', 30],
            'father_job' => ['Pekerjaan ayah', 'text', 80],
            'mother_job' => ['Pekerjaan ibu', 'text', 80],
        ],
        'Wali siswa' => [
            'guardian_name' => ['Nama wali', 'text', 100],
            'guardian_address' => ['Alamat wali', 'textarea', 220],
            'guardian_phone' => ['Nomor telepon wali', 'tel', 30],
            'guardian_job' => ['Pekerjaan wali', 'text', 80],
        ],
    ];

    protected function casts(): array
    {
        return ['details' => 'encrypted:array'];
    }

    public static function detailRules(): array
    {
        $fields = array_merge(...array_values(self::FIELDS));
        $rules = ['details' => ['present', 'array:'.implode(',', array_keys($fields))]];

        foreach ($fields as $key => [, $type, $limit]) {
            $rules['details.'.$key] = match ($type) {
                'date' => ['nullable', 'date_format:Y-m-d'],
                'number' => ['nullable', 'integer', 'min:1', 'max:'.$limit],
                default => ['nullable', 'string', 'max:'.$limit],
            };
        }

        return $rules;
    }
}
