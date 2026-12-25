<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Task 257: the employee's salary from its effective month until the next change. One row per
 * month: a second change in the same month is a correction that replaces it.
 *
 * @property int $user_id
 * @property string $salary
 * @property string $effective_from Y-m-d, the first of the month — a string rather than a cast date, so it keeps matching the UNIQUE on SQLite as on MySQL.
 */
class SalaryChange extends Model
{
    protected $fillable = ['user_id', 'salary', 'effective_from'];

    protected function casts(): array
    {
        return [
            'salary' => 'decimal:2',
        ];
    }
}
