<?php

namespace App\Enums;

use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;

enum InvoiceTypeEnum: string
{
    case PRODUCT = 'product';
    case SERVICE = 'service';

    /** @return class-string<ProductInvoice|ServiceInvoice> */
    public function modelClass(): string
    {
        return match ($this) {
            self::PRODUCT => ProductInvoice::class,
            self::SERVICE => ServiceInvoice::class,
        };
    }

    public function table(): string
    {
        return match ($this) {
            self::PRODUCT => 'product_invoices',
            self::SERVICE => 'service_invoices',
        };
    }

    /** @param  string|null  $lineMix  products sold as services in a service invoice: 'all' its lines, 'some', or null (Task 280) */
    public function label(?string $lineMix = null): string
    {
        return match (true) {
            $this === self::PRODUCT, $lineMix === 'all' => 'فاتورة منتجات',
            $lineMix === 'some' => 'فاتورة خدمات ومنتجات',
            default => 'فاتورة خدمات',
        };
    }

    /** @return array<int, string> */
    public static function all(): array
    {
        return array_map(fn ($case) => $case->value, self::cases());
    }
}
