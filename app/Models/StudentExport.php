<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StudentExport extends Model
{
    protected $fillable = [
        'created_by',
        'filters',
        'columns',
        'format',
        'status',
        'storage_path',
        'row_count',
        'expires_at',
        'completed_at',
        'failure_reason',
    ];

    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'columns' => 'array',
            'row_count' => 'integer',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
