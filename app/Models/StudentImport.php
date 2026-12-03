<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StudentImport extends Model
{
    protected $fillable = [
        'campus_id',
        'created_by',
        'original_filename',
        'status',
        'row_count',
        'valid_count',
        'duplicate_count',
        'invalid_count',
        'preview_data',
        'result_data',
        'expires_at',
        'confirmed_at',
    ];

    protected function casts(): array
    {
        return [
            'preview_data' => 'encrypted:array',
            'result_data' => 'encrypted:array',
            'expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
        ];
    }
}
