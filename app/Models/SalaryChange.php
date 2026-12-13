<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * تاسك 257: راتب الموظف من شهر سريانه حتى التغيير التالي. صفٌّ واحد لكل شهر:
 * تغييرٌ ثانٍ في الشهر نفسه تصحيحٌ يستبدله.
 *
 * @property int $user_id
 * @property string $salary
 * @property string $effective_from Y-m-d، أول الشهر — نصٌّ لا تاريخ مُحوَّل، فيبقى
 *                                  مطابقاً لـ UNIQUE على SQLite كما على MySQL.
 * @property int|null $created_by
 */
class SalaryChange extends Model
{
    protected $fillable = ['user_id', 'salary', 'effective_from', 'created_by'];

    protected function casts(): array
    {
        return [
            'salary' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
