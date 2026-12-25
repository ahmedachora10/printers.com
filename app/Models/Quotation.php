<?php

namespace App\Models;

use App\Enums\InvoiceStatusEnum;
use App\Enums\InvoiceTypeEnum;
use App\Enums\QuotationStatusEnum;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * A quotation independent of invoices. It enters no sales, commission or points, and converts to an
 * invoice through the POS's ordinary save path.
 *
 * `data` is a snapshot of the invoice calculator: {attributes, lines, helpers, shipments,
 * agent_ids}.
 */
class Quotation extends Model
{
    use LogsActivity, SoftDeletes;

    protected $fillable = [
        'quotation_number',
        'type',
        'branch_id',
        'user_id',
        'customer_id',
        'status',
        'data',
        'total_amount',
        'rejection_reason',
        'invoice_id',
        'invoice_number',
    ];

    protected $casts = [
        'type' => InvoiceTypeEnum::class,
        'status' => QuotationStatusEnum::class,
        'data' => 'array',
        'total_amount' => 'decimal:2',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['status', 'total_amount', 'rejection_reason', 'invoice_number'])->useLogName('sales');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** Called inside the transaction. */
    public static function nextNumber(int $branchId): string
    {
        $seq = self::withTrashed()->where('branch_id', $branchId)->lockForUpdate()->count() + 1;

        return sprintf('QT-%03d-%05d', $branchId, $seq);
    }

    /**
     * An unsaved invoice built from the snapshot, so the existing edit and print screens show it
     * like any invoice — with no second editor or sheet.
     */
    public function toInvoice(): ServiceInvoice|ProductInvoice
    {
        $isService = $this->type === InvoiceTypeEnum::SERVICE;
        $invoice = $isService ? new ServiceInvoice : new ProductInvoice;
        $lineClass = $isService ? ServiceInvoiceLine::class : ProductInvoiceLine::class;

        $invoice->forceFill([
            ...$this->data['attributes'],
            'invoice_number' => $this->quotation_number,
            'branch_id' => $this->branch_id,
            'user_id' => $this->user_id,
            'status' => InvoiceStatusEnum::DUE,
            'created_at' => $this->created_at,
        ]);

        $rows = $this->data['lines'];
        $invoice->setRelation('lines', $this->hydrate($lineClass, array_map(fn ($row) => Arr::except($row, 'agents'), $rows)));

        // Task 251: the line's commission owners in the snapshot are rows, not columns — a relation
        // as on the invoice.
        if ($isService) {
            $invoice->lines->each(fn ($line, $i) => $line->setRelation('lineAgents', $this->hydrate(ServiceInvoiceLineAgent::class, $rows[$i]['agents'] ?? [])));
        }
        $invoice->setRelation('customer', $this->customer);
        $invoice->setRelation('user', $this->user);
        $invoice->setRelation('branch', $this->branch);
        $invoice->setRelation('paymentMethod', null);
        $invoice->setRelation('payments', new Collection);
        $invoice->setRelation('media', new Collection);

        if ($isService) {
            $invoice->setRelation('helpers', $this->hydrate(ServiceInvoiceHelper::class, $this->data['helpers'] ?? []));
            $invoice->setRelation('shipments', $this->hydrate(ServiceInvoiceShipment::class, $this->data['shipments'] ?? []));
            $invoice->setRelation('invoiceAgents', $this->hydrate(
                ServiceInvoiceAgent::class,
                array_map(fn ($id) => ['agent_id' => $id], $this->data['agent_ids'] ?? []),
            ));
        }

        return $invoice;
    }

    /**
     * Task 122 — a quotation prints on the invoice's own sheet (invoices/print): A4 by default, or
     * thermal with format=thermal. `$invoice` is printProps() of the invoice hydrated by
     * toInvoice(). It carries the branch's tax number within the company data as the client asked —
     * but not the ZATCA code: a quotation is not a tax invoice.
     *
     * @param  array<string, mixed>  $invoice
     * @return array<string, mixed>
     */
    public function printPage(array $invoice, ?string $format): array
    {
        return [
            'invoice' => [
                ...$invoice,
                'type' => $this->type->value,
                'status' => 'quotation',
                'statusLabel' => $this->status->label(),
                'branch' => Branch::printIdentity($this->branch),
            ],
            'format' => $format === 'thermal' ? 'thermal' : 'a4',
            'zatcaQr' => null,
            'lineImages' => ProductMaster::lineImages($this->toInvoice()->lines),
        ];
    }

    /**
     * Locks the quotation and stamps it "converted" inside the invoice creation transaction. Only
     * an approved quotation of the same type and branch is converted — so there is no converting
     * twice.
     */
    public static function markConverted(int $id, ServiceInvoice|ProductInvoice $invoice): void
    {
        $quotation = self::query()->lockForUpdate()->findOrFail($id);
        $type = $invoice instanceof ServiceInvoice ? InvoiceTypeEnum::SERVICE : InvoiceTypeEnum::PRODUCT;

        throw_if(
            $quotation->status !== QuotationStatusEnum::APPROVED
                || $quotation->type !== $type
                || $quotation->branch_id !== $invoice->branch_id,
            ValidationException::withMessages(['quotation_id' => 'عرض السعر غير معتمد من العميل أو حُوِّل إلى فاتورة من قبل.']),
        );

        $quotation->update([
            'status' => QuotationStatusEnum::CONVERTED,
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
        ]);
    }

    /**
     * @param  class-string<Model>  $class
     * @param  list<array<string, mixed>>  $rows
     */
    private function hydrate(string $class, array $rows): Collection
    {
        return new Collection(array_map(fn (array $row) => (new $class)->forceFill($row), $rows));
    }
}
