<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\EmployeeDeductionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * تاسك 74: حسمٌ مطبَّق على موظف بسببه وقيمته.
 *
 * تاسك 126: يُعدَّل بعد الإدراج — قيمةً وسبباً وتاريخاً، وكلُّ تغييرٍ مكتوبٌ في
 * سجلّ النشاط فيبقى ما رآه الموظف في إشعاره مقروءاً. والموظف المحسوم عليه لا
 * يُغيَّر: نقلُ الحسم من ذمّةٍ إلى أخرى حذفٌ وتسجيلٌ جديد.
 *
 * ويُحذف كذلك: الحسم بندٌ مستقلّ لا تُبنى عليه فاتورةٌ ولا صفُّ عمولة، فإلغاؤه
 * بقيدٍ معاكس كان يُضاعف السطور في كشفٍ يقرؤه الموظف نفسه. والحذف `SoftDeletes`،
 * فيختفي من كل عرضٍ ومجموع ويبقى أثره للمراجعة.
 */
class EmployeeDeduction extends Model
{
    /** @use HasFactory<EmployeeDeductionFactory> */
    use HasFactory;

    use LogsActivity;
    use SoftDeletes;

    protected $fillable = [
        'user_id',
        'branch_id',
        'amount',
        'deduction_reason_id',
        'reason_note',
        'deducted_by',
        'deducted_at',
        'notes',
    ];

    /** السبب يُقرأ مع كل حسم (التسمية والإشعار والتقرير). */
    protected $with = ['reason'];

    protected $casts = [
        'amount' => 'decimal:2',
        'deducted_at' => 'datetime',
    ];

    /** تاسك 126: القديم والجديد للحقول المتغيّرة وحدها — سجلّ تعديلات الحسم. */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('incentives');
    }

    /**
     * الخصومات الواقعة داخل مدى تاريخين — نظير `IncentivePlan::inPeriodRange`،
     * إلا أن للحسم تاريخاً فعلياً فيُقارَن به مباشرة.
     *
     * @param  Builder<self>  $query
     */
    public function scopeDeductedBetween(Builder $query, ?CarbonInterface $from, ?CarbonInterface $to): void
    {
        $query
            ->when($from, fn(Builder $q) => $q->where('deducted_at', '>=', $from))
            ->when($to, fn(Builder $q) => $q->where('deducted_at', '<=', $to));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** تاسك 253. @return BelongsTo<DeductionReason, $this> */
    public function reason(): BelongsTo
    {
        return $this->belongsTo(DeductionReason::class, 'deduction_reason_id');
    }

    /** @return BelongsTo<User, $this> */
    public function deductedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deducted_by');
    }

    /** السبب كما يُقرأ: اسمه، ونصّ «أخرى» حين كُتب. */
    public function reasonLabel(): string
    {
        return $this->reason->requires_note && $this->reason_note
            ? $this->reason->name . ' — ' . $this->reason_note
            : $this->reason->name;
    }
}
