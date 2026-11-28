<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One tyre type within an order (brand/model/size, quantity and price at the
 * time of booking). Prices are copied so later price changes don't alter
 * past orders.
 */
class OrderItem extends Model
{
    protected $fillable = [
        'order_id',
        'tyre_id',
        'tyre_brand',
        'tyre_model',
        'tyre_size',
        'quantity',
        'unit_price',
        'line_total',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_price' => 'decimal:2',
        'line_total' => 'decimal:2',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function tyre(): BelongsTo
    {
        return $this->belongsTo(Tyre::class);
    }
}
