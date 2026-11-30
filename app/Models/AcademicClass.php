<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AcademicClass extends Model
{
    /** @use HasFactory<\Database\Factories\AcademicClassFactory> */
    use HasFactory;

    protected $table = 'classes';

    protected $fillable = [
        'campus_id',
        'course_id',
        'intake_id',
        'room_id',
        'code',
        'name',
        'delivery_mode',
        'starts_on',
        'ends_on',
        'capacity',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'capacity' => 'integer',
        ];
    }

    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function intake(): BelongsTo
    {
        return $this->belongsTo(Intake::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function instructors(): BelongsToMany
    {
        return $this->belongsToMany(Instructor::class, 'class_instructors', 'class_id', 'instructor_id')
            ->withPivot(['role', 'effective_from', 'effective_to'])
            ->withTimestamps();
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(ClassEnrollment::class, 'class_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(ScheduledSession::class, 'class_id');
    }
}
