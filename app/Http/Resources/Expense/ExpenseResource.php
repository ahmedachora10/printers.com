<?php

namespace App\Http\Resources\Expense;

use App\Enums\ExpenseSourceEnum;
use App\Models\BankAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ServiceInvoice;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * @mixin Expense
 */
class ExpenseResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $history = $this->isApproved() && $this->relationLoaded('activities')
            ? $this->activities
                ->where('event', 'updated')
                ->filter(fn ($activity) => $activity->created_at->gte($this->approved_at))
                ->sortByDesc('id')
                ->values()
            : collect();

        return [
            'id' => $this->id,
            'branchId' => $this->branch_id,
            'expenseCategoryId' => $this->expense_category_id,
            'categoryName' => $this->category?->name,
            'qty' => (float) $this->qty,
            'unitPrice' => (float) $this->unit_price,
            'total' => (float) $this->total,
            'paidFrom' => $this->paid_from->value,
            // Task 187: the account the transfer came from — old ones have none.
            'bankAccountId' => $this->bank_account_id,
            'bankAccountName' => $this->bankAccount?->label(),
            'supplierName' => $this->supplier_name,
            // Task 198: non-null = a delivery settlement expense — its driver can be changed and
            // its link is fixed.
            'deliveryProviderId' => $this->delivery_provider_id,
            'receiptReference' => $this->receipt_reference,
            'comment' => $this->comment,
            // Task 112/187: attachments through an authorized route rather than a public link, and
            // linked invoices with their shares.
            'attachments' => self::attachmentLinks($this->resource),
            'invoices' => $this->invoices->map(fn (ServiceInvoice $invoice) => [
                'id' => $invoice->id,
                'invoiceNumber' => $invoice->invoice_number,
                'amount' => (float) $invoice->pivot->amount,
            ])->values()->all(),
            'date' => $this->date->format('Y-m-d'),
            'dateLabel' => $this->date->format('d/m/Y'),
            'userName' => $this->user?->name,
            // Task 113: approval, and what the policy allows this user on this row.
            'approvedAt' => $this->approved_at?->format('d/m/Y H:i'),
            'approvedByName' => $this->approvedBy?->name,
            // Task 157: an employee request — awaits the accountant's acceptance before it counts.
            'requestedByName' => $this->requestedBy?->name,
            'pendingRequest' => $this->isPendingRequest(),
            'canAccept' => $request->user()->can('accept', $this->resource),
            'canApprove' => $request->user()->can('approve', $this->resource),
            'canUnapprove' => $request->user()->can('unapprove', $this->resource),
            'canUpdate' => $request->user()->can('update', $this->resource),
            'canDelete' => $request->user()->can('delete', $this->resource),
            // Post-approval edits: old ⇒ new for the changed fields, by whom and when.
            'history' => $history->isEmpty() ? [] : $this->readableHistory($history),
            'createdAt' => $this->created_at?->format('d/m/Y H:i'),
        ];
    }

    /**
     * Also read by "linked expenses" on the invoice (InvoiceResource).
     *
     * @return list<array{id: int, name: string, url: string}>
     */
    public static function attachmentLinks(Expense $expense): array
    {
        return $expense->attachments()->map(fn ($media) => [
            'id' => $media->id,
            'name' => $media->file_name,
            'url' => route('expenses.attachment', [$expense->id, $media->id]),
        ])->values()->all();
    }

    /**
     * The post-approval log with readable values: the category's name and invoice's number instead
     * of their ids, and the payment source and date in display format.
     *
     * ponytail: three queries per row that has a log — rare (approved then edited) on a page of 15;
     * batch at page level if it becomes common.
     *
     * @return list<array<string, mixed>>
     */
    private function readableHistory(Collection $history): array
    {
        $values = $history->flatMap(fn ($a) => [$a->properties['old'] ?? [], $a->properties['attributes'] ?? []]);
        $categories = ExpenseCategory::whereKey($values->pluck('expense_category_id')->filter()->unique())->pluck('name', 'id');
        $accounts = BankAccount::withTrashed()->whereKey($values->pluck('bank_account_id')->filter()->unique())->get()->keyBy('id');
        $invoices = ServiceInvoice::whereKey($values->pluck('service_invoice_id')->filter()->unique())->pluck('invoice_number', 'id');

        // Task 198: a driver change shows in "supplier" (the name) — the id is a repetition
        // meaningless to the reader.
        $readable = fn (array $fields) => collect($fields)->except('delivery_provider_id')->map(fn ($value, $field) => match (true) {
            $value === null => null,
            $field === 'expense_category_id' => $categories[$value] ?? $value,
            // Before Task 187 the link was a single column, so the old log carries it.
            $field === 'service_invoice_id' => $invoices[$value] ?? $value,
            $field === 'bank_account_id' => $accounts->get($value)?->label() ?? $value,
            $field === 'paid_from' => ExpenseSourceEnum::tryFrom($value)?->label() ?? $value,
            $field === 'date' => Carbon::parse($value)->format('d/m/Y'),
            default => $value,
        })->all();

        return $history->map(fn ($activity) => [
            'id' => $activity->id,
            'byName' => $activity->causer?->name,
            'at' => $activity->created_at->format('d/m/Y H:i'),
            'old' => $readable($activity->properties['old'] ?? []),
            'new' => $readable($activity->properties['attributes'] ?? []),
        ])->all();
    }
}
