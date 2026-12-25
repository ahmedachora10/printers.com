<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Task 253: a deduction reason — a general list management adds to from the deduction dialog
 * itself.
 */
class DeductionReason extends Model
{
    protected $fillable = ['name'];
}
