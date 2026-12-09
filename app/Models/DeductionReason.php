<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * تاسك 253: سبب حسم — قائمة عامة تضيف إليها الإدارة من نافذة الحسم نفسها.
 */
class DeductionReason extends Model
{
    protected $fillable = ['name', 'requires_note'];

    protected $casts = [
        'requires_note' => 'boolean',
    ];
}
