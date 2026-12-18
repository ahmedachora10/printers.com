<?php

namespace App\Models;

use App\Models\Concerns\ScopedToBranches;
use Database\Factories\ProductCategoryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProductCategory extends Model
{
    /** @use HasFactory<ProductCategoryFactory> */
    use HasFactory;

    /** تاسك 237: فرعٌ أو عدّة فروع، وبلا فروع = عامة يراها كل فرع. */
    use ScopedToBranches;

    public $timestamps = false;

    protected $fillable = [
        'name',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'category_id');
    }

    /**
     * تاسك 262(ب): الفروع التي أُوقفت فيها الفئة — لا تُعرض عند إضافة منتج جديد فيها.
     *
     * @return BelongsToMany<Branch, $this>
     */
    public function stoppedBranches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'product_category_stops');
    }

    /**
     * خيارات نموذج المنتج: النشطة ({@see activeOptionsFor}) ومعها فروع إيقافها — كلّها لمدير النظام
     * (يصفّي بالفروع المختارة)، وفرعه وحده لمدير الفرع.
     *
     * @return Collection<int, array{id: int, name: string, branchIds: list<int>, stoppedBranchIds: list<int>}>
     */
    public static function productFormOptionsFor(?int $branchId): Collection
    {
        $stops = DB::table('product_category_stops')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get()
            ->groupBy('product_category_id');

        return static::activeOptionsFor($branchId)->map(fn (array $option) => [
            ...$option,
            'stoppedBranchIds' => $stops->get($option['id'], collect())->map(fn ($stop) => (int) $stop->branch_id)->all(),
        ]);
    }

    /** @return list<int> */
    public function usedInBranchIds(): array
    {
        return array_map('intval', $this->products()->distinct()->pluck('branch_id')->all());
    }

    /**
     * فلاتر الشاشة — تقرؤها الشاشة والتصدير معاً.
     *
     * @param  Builder<$this>  $query
     * @param  array<string, mixed>  $filters
     */
    public function scopeFilteredBy(Builder $query, array $filters): void
    {
        $query
            ->when(filled($filters['search'] ?? null), fn ($q) => $q->where('name', 'like', '%'.$filters['search'].'%'))
            ->when(filled($filters['status'] ?? null), fn ($q) => $q->where('is_active', (bool) $filters['status']));
    }
}
