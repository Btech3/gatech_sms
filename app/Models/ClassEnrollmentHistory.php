<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClassEnrollmentHistory extends Model
{
    protected $table = 'class_enrollment_history';

    protected $fillable = [
        'class_enrollment_id',
        'action',
        'from_status',
        'to_status',
        'reason',
        'changed_by',
    ];

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(ClassEnrollment::class, 'class_enrollment_id');
    }
    //
}
