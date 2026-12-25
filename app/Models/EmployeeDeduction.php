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
 * Task 74: a deduction applied to an employee, with its reason and value.
 *
 * Task 126: it is editable after being entered — value, reason and date — and every change is
 * written in the activity log, so what the employee saw in their notification stays readable. The
 * deducted employee cannot be changed: moving a deduction from one person to another is a deletion
 * and a new entry.
 *
 * It can be deleted too: a deduction is an independent item with no invoice or commission row built
 * on it, so cancelling it with a reversing entry used to double the lines in a statement the
 * employee themselves reads. The deletion is `SoftDeletes`, so it disappears from every view and
 * total while its trace remains for review.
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

    /** The reason is read with every deduction (label, notification and report). */
    protected $with = ['reason'];

    protected $casts = [
        'amount' => 'decimal:2',
        'deducted_at' => 'datetime',
    ];

    /** Task 126: old and new for the changed fields alone — the deduction's edit log. */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('incentives');
    }

    /**
     * The deductions falling within a date range — the counterpart of
     * `IncentivePlan::inPeriodRange`, except that a deduction has an actual date, so it is compared
     * directly.
     *
     * @param  Builder<self>  $query
     */
    public function scopeDeductedBetween(Builder $query, ?CarbonInterface $from, ?CarbonInterface $to): void
    {
        $query
            ->when($from, fn (Builder $q) => $q->where('deducted_at', '>=', $from))
            ->when($to, fn (Builder $q) => $q->where('deducted_at', '<=', $to));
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

    /** Task 253. @return BelongsTo<DeductionReason, $this> */
    public function reason(): BelongsTo
    {
        return $this->belongsTo(DeductionReason::class, 'deduction_reason_id');
    }

    /** @return BelongsTo<User, $this> */
    public function deductedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deducted_by');
    }

    /** The reason as read: its name and explanation (old deductions may lack an explanation). */
    public function reasonLabel(): string
    {
        return $this->reason_note
            ? $this->reason->name.' — '.$this->reason_note
            : $this->reason->name;
    }
}
