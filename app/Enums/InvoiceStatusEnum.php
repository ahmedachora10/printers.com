<?php

namespace App\Enums;

enum InvoiceStatusEnum: string
{
    case PAID = 'paid';
    case PARTIALLY_PAID = 'partially_paid';
    case DUE = 'due';
    case CANCELLED = 'cancelled';
    case RETURNED = 'returned';

    public function label(): string
    {
        return match ($this) {
            self::PAID => 'مدفوعة',
            self::PARTIALLY_PAID => 'مدفوعة جزئياً',
            self::DUE => 'غير مسددة',
            self::CANCELLED => 'ملغاة',
            self::RETURNED => 'مرتجع',
        };
    }

    /**
     * An invoice that still accepts a new payment: due or partially paid. Fully paid, cancelled and
     * returned ones take no collection.
     */
    public function acceptsPayment(): bool
    {
        return $this === self::DUE || $this === self::PARTIALLY_PAID;
    }

    public function isPaid(): bool
    {
        return $this === self::PAID;
    }

    /**
     * Does the invoice print as a tax document (not a quotation)? A deposit counts as payment: once
     * any payment is received it becomes a tax invoice carrying the branch's tax number and the
     * ZATCA code for its full value. A due one with nothing received stays a quotation.
     *
     * This is the only derivation on the server; its counterpart in the UI is invoiceDocument().
     */
    public function isTaxDocument(): bool
    {
        return $this === self::PAID || $this === self::PARTIALLY_PAID;
    }

    /** @return array<int, string> */
    public static function all(): array
    {
        return array_map(fn ($case) => $case->value, self::cases());
    }

    /**
     * The statuses approved by the accountant, the only ones counted as sales in the reports: paid
     * and partially paid. A due invoice was created by the employee and approved by no one yet, so
     * it does not enter sales even though it stands — including it on creation used to show sales
     * in the daily report the accountant had not confirmed. Cancelled and returned ones are out
     * anyway (see excludedFromRevenue).
     *
     * It is deliberately the same set as isTaxDocument(): what prints as a tax invoice is what
     * counts as a sale, and receiving the deposit is the moment of approval in both cases.
     *
     * @return array<int, string>
     */
    public static function approved(): array
    {
        return [self::PAID->value, self::PARTIALLY_PAID->value];
    }

    /**
     * The statuses that count neither as sales nor as collections: a cancelled one never became a
     * sale, and a returned one was approved then given back, voiding its effect. One source for all
     * reports so the rule does not fork again — forgetting "returned" is what inflated the daily
     * report.
     *
     * @return array<int, string>
     */
    public static function excludedFromRevenue(): array
    {
        return [self::CANCELLED->value, self::RETURNED->value];
    }
}
