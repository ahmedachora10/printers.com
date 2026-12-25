<?php

namespace App\Models;

use App\Enums\ExpenseSourceEnum;
use Closure;
use Database\Factories\ExpenseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Expense extends Model implements HasMedia
{
    /** @use HasFactory<ExpenseFactory> */
    use HasFactory, InteractsWithMedia, LogsActivity, SoftDeletes;

    /** Task 112 — the expense's proof documents on the private disk (several files since Task 187). */
    public const ATTACHMENT = 'attachment';

    protected $fillable = [
        'expense_category_id',
        'branch_id',
        'delivery_provider_id',
        'user_id',
        'requested_by',
        'qty',
        'unit_price',
        'total',
        'paid_from',
        'bank_account_id',
        'supplier_name',
        'receipt_reference',
        'comment',
        'date',
    ];

    protected $casts = [
        'qty' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'total' => 'decimal:2',
        'paid_from' => ExpenseSourceEnum::class,
        'date' => 'date',
        'approved_at' => 'datetime',
        'accepted_at' => 'datetime',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        // Task 113: old and new for the changed fields alone — the edit log of an approved expense.
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('expenses');
    }

    /** Task 113 — approved_* are deliberately outside fillable: the edit form does not write them. */
    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }

    /** Task 157 — an employee request the accountant has not accepted yet: not counted in any total. */
    public function isPendingRequest(): bool
    {
        return $this->requested_by !== null && $this->accepted_at === null;
    }

    /**
     * Task 157 — the "counts" condition: an ordinary expense or an accepted request. Works on
     * Eloquent and DB::table alike (`->where(Expense::counted())`), so every expense total goes
     * through it.
     */
    public static function counted(): Closure
    {
        return fn ($q) => $q->whereNull('expenses.requested_by')->orWhereNotNull('expenses.accepted_at');
    }

    /** @return BelongsTo<User, $this> */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::ATTACHMENT)
            ->useDisk('local')
            ->acceptsMimeTypes(ServiceInvoice::RECEIPT_MIME_TYPES);
    }

    /** @return Collection<int, Media> */
    public function attachments(): Collection
    {
        return $this->getMedia(self::ATTACHMENT);
    }

    /**
     * Task 187 — the linked invoices and each one's share of the expense (`pivot->amount`).
     *
     * @return BelongsToMany<ServiceInvoice, $this>
     */
    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(ServiceInvoice::class, 'expense_service_invoice')->withPivot('amount');
    }

    /**
     * Writes the invoice links as sent: a single invoice takes the whole amount, and more than one
     * take their shares (their sum is checked in ExpenseLinkRules).
     *
     * @param  array<int, array{id: int|string, amount?: numeric-string|float|null}>  $links
     */
    public function syncInvoices(array $links): void
    {
        $this->invoices()->sync(collect($links)->mapWithKeys(fn (array $link) => [
            (int) $link['id'] => ['amount' => count($links) === 1 ? $this->total : $link['amount']],
        ])->all());
    }

    /** @return BelongsTo<BankAccount, $this> */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class)->withTrashed();
    }

    /** @return BelongsTo<ExpenseCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
