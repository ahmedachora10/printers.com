<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockTransferLine extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'stock_transfer_id',
        'product_master_id',
        'from_product_id',
        'to_product_id',
        'requested_qty',
        'shipped_qty',
        'received_qty',
        'lost_qty',
        'unit_cost',
        'note',
    ];

    protected $casts = [
        'requested_qty' => 'float',
        'shipped_qty' => 'float',
        'received_qty' => 'float',
        'lost_qty' => 'float',
        'unit_cost' => 'decimal:2',
    ];

    /** @return BelongsTo<ProductMaster, $this> */
    public function master(): BelongsTo
    {
        return $this->belongsTo(ProductMaster::class, 'product_master_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function fromProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'from_product_id');
    }
}
