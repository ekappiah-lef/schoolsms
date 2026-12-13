<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The HOD's approval of a class section's marks for an exam (every subject, every student). */
class ClassMarkApproval extends Model
{
    protected $fillable = ['exam_id', 'my_class_id', 'section_id', 'year', 'status', 'submitted_by', 'submitted_at', 'reviewed_by', 'reviewed_at', 'returned', 'history'];

    protected $casts = ['returned' => 'array', 'history' => 'array', 'submitted_at' => 'datetime', 'reviewed_at' => 'datetime'];
}
