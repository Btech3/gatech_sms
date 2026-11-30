<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ClassEnrollment extends Model
{
    /** @use HasFactory<\Database\Factories\ClassEnrollmentFactory> */
    use HasFactory;

    protected $fillable = [
        'class_id',
        'student_id',
        'status',
        'reason',
        'effective_on',
        'withdrawn_by',
    ];

    protected function casts(): array
    {
        return ['effective_on' => 'date'];
    }

    public function academicClass(): BelongsTo
    {
        return $this->belongsTo(AcademicClass::class, 'class_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function history(): HasMany
    {
        return $this->hasMany(ClassEnrollmentHistory::class);
    }
}
