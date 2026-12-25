<?php

namespace App\Enums;

use Carbon\CarbonInterface;

/**
 * The status of the work delivery date relative to today. `forInvoice()` is its only derivation —
 * used by both the resources and the invoice list so the logic does not fork.
 */
enum DeliveryStatusEnum: string
{
    case DELIVERED = 'delivered';
    case OVERDUE = 'overdue';
    case TODAY = 'today';
    case UPCOMING = 'upcoming';

    public function label(): string
    {
        return match ($this) {
            self::DELIVERED => 'تم تسليم العمل',
            self::OVERDUE => 'متأخر عن موعده',
            self::TODAY => 'تسليم اليوم',
            self::UPCOMING => 'قادم',
        };
    }

    /**
     * An invoice's delivery status: null if it is cancelled or returned — it no longer has work
     * awaiting delivery — or if no date was set and it was not delivered yet.
     *
     * Actual delivery (`delivered_at`) takes precedence over the expected date: an invoice
     * delivered late reads "work delivered", not "overdue", and one delivered without a scheduled
     * date carries the status as well.
     */
    public static function forInvoice(
        ?CarbonInterface $deliveredAt,
        ?CarbonInterface $deliveryAt,
        ?InvoiceStatusEnum $status,
    ): ?self {
        if ($status === InvoiceStatusEnum::CANCELLED || $status === InvoiceStatusEnum::RETURNED) {
            return null;
        }

        if ($deliveredAt !== null) {
            return self::DELIVERED;
        }

        if ($deliveryAt === null) {
            return null;
        }

        return match (true) {
            $deliveryAt->isToday() => self::TODAY,
            $deliveryAt->isPast() => self::OVERDUE,
            default => self::UPCOMING,
        };
    }

    /** @return array<int, string> */
    public static function all(): array
    {
        return array_map(fn ($case) => $case->value, self::cases());
    }
}
