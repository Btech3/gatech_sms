<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourseVersion extends Model
{
    protected $fillable = [
        'version',
        'changed_by',
        'before_values',
        'after_values',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'before_values' => 'array',
            'after_values' => 'array',
        ];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
