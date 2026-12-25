<?php

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * What a service invoice will draw from stock, summed **by product** rather than by line: a product
 * consumed by two services on the same invoice has its need summed first, otherwise the shortage
 * would pass undetected because each line alone looks covered.
 *
 * A pure read — it writes no movement and blocks no approval by itself; approval shows it and asks
 * for confirmation, and the POS shows it as guidance.
 *
 * @phpstan-type RequirementRow array{productId: int, name: string, unitName: ?string, required: float, available: float, shortage: float}
 */
class MaterialsRequirement
{
    /** @param Collection<int, array<string, mixed>> $rows */
    public function __construct(public readonly Collection $rows) {}

    public static function empty(): self
    {
        return new self(collect());
    }

    public function hasShortage(): bool
    {
        return $this->rows->contains(fn (array $row) => $row['shortage'] > 0);
    }

    /** @return Collection<int, array<string, mixed>> */
    public function shortages(): Collection
    {
        return $this->rows->filter(fn (array $row) => $row['shortage'] > 0)->values();
    }

    /**
     * The shortage message as read in the dialog: the material's name, what is required and what is
     * available for each one short.
     */
    public function message(): string
    {
        $parts = $this->shortages()
            ->map(fn (array $row) => sprintf(
                '%s (مطلوب %s، المتاح %s)',
                $row['name'],
                Quantity::format($row['required']),
                Quantity::format($row['available']),
            ))
            ->all();

        return 'المخزون لا يكفي خامات هذه الفاتورة: '.implode('، ', $parts).'.';
    }

    /** @return list<array<string, mixed>> */
    public function toArray(): array
    {
        return $this->rows->values()->all();
    }
}
