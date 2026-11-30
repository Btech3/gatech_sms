<?php

namespace App\Models;

use Database\Factories\InstructorFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Instructor extends Model
{
    /** @use HasFactory<InstructorFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'staff_id',
        'first_name',
        'last_name',
        'email',
        'phone',
        'qualifications',
        'specialisation',
        'employment_type',
        'start_date',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'qualifications' => 'array',
            'start_date' => 'date',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
