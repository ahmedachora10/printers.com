<?php

namespace App\Actions\BranchService;

use App\Models\BranchService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bulk edit of branch services, like the products' (BulkUpdateProductsAction): preview and approval
 * go through the same computation, and rows the action does not change are left out. Any row that
 * would break a single edit's rule rejects the whole batch.
 */
class BulkUpdateBranchServicesAction
{
    public function __construct(private readonly UpdateBranchServiceAction $update) {}

    /**
     * @param  Collection<int, BranchService>  $services
     * @param  array<string, mixed>  $data
     * @return list<array{name: string, before: string, after: string}>
     */
    public function handle(Collection $services, array $data, bool $commit): array
    {
        $services->loadMissing('serviceTemplate');

        return DB::transaction(fn () => $services->toBase()
            ->map(fn (BranchService $service) => $this->change($service, $data, $commit))
            ->filter()->values()->all());
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, before: string, after: string}|null null when nothing changes
     */
    private function change(BranchService $service, array $data, bool $commit): ?array
    {
        [$field, $value] = match ($data['action']) {
            'price' => [$data['field'], $this->price($service, $data)],
            'commission' => ['base_commission_pct', (float) $data['amount']],
            'discount' => ['max_discount_pct', (float) $data['amount']],
            'activate', 'deactivate' => ['is_active', $data['action'] === 'activate'],
        };

        $before = $this->show($field, $service->{$field});
        $after = $this->show($field, $value);

        if ($before === $after) {
            return null;
        }

        // Task 116: disabling from above is final — the same rule as UpdateBranchServiceRequest.
        if ($value === true && $service->serviceTemplate?->is_active === false) {
            $this->reject($service, 'action', 'معطَّلة من الإدارة على مستوى النظام، فلا تُفعَّل في الفرع.');
        }

        if ($commit) {
            $this->update->handle($service, [$field => $value]);
        }

        return ['name' => (string) $service->serviceTemplate?->name, 'before' => $before, 'after' => $after];
    }

    /**
     * The new price, or the current one when the action does not apply: a meter price on a per-piece
     * service, or an increase on an open limit.
     *
     * @param  array<string, mixed>  $data
     */
    private function price(BranchService $service, array $data): ?float
    {
        $field = $data['field'];
        $current = $service->{$field} === null ? null : (float) $service->{$field};
        $isLimit = $field !== 'price_per_sqm';
        $amount = (float) $data['amount'];

        if (! $isLimit && ! $service->pricing_type?->isMeasured()) {
            return $current;
        }

        if ($data['mode'] === 'set') {
            $value = round($amount, 2);
        } else {
            // Zero reads as "open" too, as everywhere else.
            if (! $current) {
                return $current;
            }

            $value = round($data['mode'] === 'percent' ? $current * (1 + $amount / 100) : $current + $amount, 2);

            // Not clamped: a limit reaching zero would silently open the price.
            if ($value <= 0) {
                $this->reject($service, 'amount', 'التخفيض يُنزل السعر إلى الصفر أو دونه.');
            }
        }

        if (! $isLimit) {
            return $value;
        }

        $value = $value > 0 ? $value : null;
        $this->assertSellable($service, [...$service->only(['min_selling_price', 'max_selling_price']), $field => $value]);

        return $value;
    }

    /**
     * The single edit's limits: the floor does not exceed the cap, and every price tier without
     * limits of its own stays within them.
     *
     * @param  array{min_selling_price: mixed, max_selling_price: mixed}  $limits
     */
    private function assertSellable(BranchService $service, array $limits): void
    {
        $min = (float) $limits['min_selling_price'];
        $max = (float) $limits['max_selling_price'] ?: INF;

        if ($min > $max) {
            $this->reject($service, 'amount', 'أقل سعر للبيع لا يجوز أن يتجاوز أعلى سعر.');
        }

        foreach ($service->price_tiers ?? [] as $tier) {
            if ($tier['price'] < ($tier['min_price'] ?? $min) || $tier['price'] > ($tier['max_price'] ?? $max)) {
                $this->reject($service, 'amount', 'سعر إحدى شرائح الكميات سيصبح خارج حدّي السعر.');
            }
        }
    }

    private function reject(BranchService $service, string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => "«{$service->serviceTemplate?->name}»: {$message}"]);
    }

    private function show(string $field, mixed $value): string
    {
        return match ($field) {
            'is_active' => $value ? 'نشطة' : 'غير نشطة',
            'base_commission_pct', 'max_discount_pct' => (float) $value.'%',
            'price_per_sqm' => (string) (float) $value,
            default => (float) $value > 0 ? (string) (float) $value : 'مفتوح',
        };
    }
}
