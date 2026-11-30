<?php

namespace App\Models;

use Database\Factories\CourseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Course extends Model
{
    /** @use HasFactory<CourseFactory> */
    use HasFactory;

    protected $fillable = [
        'department_id',
        'category_id',
        'code',
        'name',
        'description',
        'status',
        'delivery_mode',
        'default_capacity',
        'duration_months',
        'duration_unit',
        'version',
        'fee_amount',
        'currency',
        'prerequisites',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'duration_months' => 'integer',
            'default_capacity' => 'integer',
            'version' => 'integer',
            'fee_amount' => 'decimal:2',
            'prerequisites' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function intakes(): HasMany
    {
        return $this->hasMany(Intake::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(CourseCategory::class, 'category_id');
    }

    public function classes(): HasMany
    {
        return $this->hasMany(AcademicClass::class, 'course_id');
    }
}
