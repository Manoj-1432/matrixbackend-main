<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    /** @var list<string> */
    public const PAID_PAYMENT_STATUSES = ['paid', 'succeeded', 'completed', 'captured', 'no_payment_required'];

    protected $fillable = [
        'user_id',
        'slot_id',
        'fitting_date',
        'vehicle_registration',
        'vehicle_make',
        'vehicle_model',
        'vehicle_year',
        'service_type',
        'tyre_brand',
        'tyre_model',
        'tyre_size',
        'tyre_quantity',
        'amount',
        'delivery_charge',
        'delivery_distance_miles',
        'payment_provider',
        'payment_status',
        'stripe_mode',
        'stripe_checkout_session_id',
        'stripe_payment_intent_id',
        'paid_at',
        'status',
        'notes',
        'customer_comment',
        'is_new_user',
        'new_user_password_encrypted',
        'confirmation_email_sent_at',
        'battery_check',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'delivery_charge' => 'decimal:2',
        'delivery_distance_miles' => 'decimal:2',
        'paid_at' => 'datetime',
        'fitting_date' => 'date',
        'vehicle_year' => 'integer',
        'is_new_user' => 'boolean',
        'confirmation_email_sent_at' => 'datetime',
        'battery_check' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function slot(): BelongsTo
    {
        return $this->belongsTo(Slot::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    private static ?bool $itemsTableExists = null;

    /**
     * Whether the order_items table exists. If the database update that adds it
     * hasn't run yet, orders keep working with the single tyre on the order.
     */
    public static function hasItemsTable(): bool
    {
        return self::$itemsTableExists ??= \Illuminate\Support\Facades\Schema::hasTable('order_items');
    }

    /** Relations to eager-load for listing orders (skips items if the table is missing). */
    public static function withItemsIfAvailable(array $relations): array
    {
        return self::hasItemsTable() ? [...$relations, 'items'] : $relations;
    }

    /**
     * The tyres in this order, one entry per tyre type. Orders made before
     * multi-tyre support have no item rows, so they're built from the single
     * tyre stored on the order itself (price taken from the order notes).
     *
     * @return list<array{tyre_id: int|null, tyre_brand: string|null, tyre_model: string|null, tyre_size: string|null, quantity: int, unit_price: float|null, line_total: float|null, label: string}>
     */
    public function tyreLines(): array
    {
        $items = match (true) {
            $this->relationLoaded('items') => $this->items,
            self::hasItemsTable() => $this->items()->orderBy('id')->get(),
            default => collect(),
        };

        if ($items->isNotEmpty()) {
            return $items->map(fn (OrderItem $i) => [
                'tyre_id' => $i->tyre_id,
                'tyre_brand' => $i->tyre_brand,
                'tyre_model' => $i->tyre_model,
                'tyre_size' => $i->tyre_size,
                'quantity' => (int) $i->quantity,
                'unit_price' => (float) $i->unit_price,
                'line_total' => (float) $i->line_total,
                'label' => self::tyreLabel($i->tyre_brand, $i->tyre_model, $i->tyre_size),
            ])->values()->all();
        }

        if (! $this->tyre_brand && ! $this->tyre_model && ! $this->tyre_size) {
            return [];
        }

        $quantity = max(1, (int) ($this->tyre_quantity ?? 1));
        $lineTotal = null;
        if (preg_match('/^Subtotal:\s*([0-9.]+)/m', (string) $this->notes, $m)) {
            $lineTotal = round((float) $m[1], 2);
        }

        return [[
            'tyre_id' => null,
            'tyre_brand' => $this->tyre_brand,
            'tyre_model' => $this->tyre_model,
            'tyre_size' => $this->tyre_size,
            'quantity' => $quantity,
            'unit_price' => $lineTotal !== null ? round($lineTotal / $quantity, 2) : null,
            'line_total' => $lineTotal,
            'label' => self::tyreLabel($this->tyre_brand, $this->tyre_model, $this->tyre_size),
        ]];
    }

    /** Total number of tyres across all lines. */
    public function totalTyreQuantity(): int
    {
        return array_sum(array_column($this->tyreLines(), 'quantity'));
    }

    public static function tyreLabel(?string $brand, ?string $model, ?string $size): string
    {
        $name = trim(($brand ?? '').' '.($model ?? ''));

        return $size ? trim("{$name} ({$size})") : $name;
    }

    /**
     * Matches CheckoutController::isOrderPaid semantics for list filtering.
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeConsideredPaid(Builder $query): Builder
    {
        $statuses = self::PAID_PAYMENT_STATUSES;
        $placeholders = implode(',', array_fill(0, count($statuses), '?'));

        return $query->where(function (Builder $q) use ($statuses, $placeholders): void {
            $q->whereNotNull('paid_at')
                ->orWhereRaw('LOWER(COALESCE(payment_status, "")) IN ('.$placeholders.')', $statuses)
                ->orWhere('status', 'completed');
        });
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeConsideredUnpaid(Builder $query): Builder
    {
        $statuses = self::PAID_PAYMENT_STATUSES;
        $placeholders = implode(',', array_fill(0, count($statuses), '?'));

        return $query->where(function (Builder $q) use ($statuses, $placeholders): void {
            $q->whereNull('paid_at')
                ->where(function (Builder $q2) use ($statuses, $placeholders): void {
                    $q2->whereNull('payment_status')
                        ->orWhereRaw('LOWER(TRIM(payment_status)) NOT IN ('.$placeholders.')', $statuses);
                })
                ->where('status', '!=', 'completed');
        });
    }

    /**
     * Paid orders that reserve a fitting slot on the public calendar.
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeBlocksFittingSlot(Builder $query): Builder
    {
        return $query
            ->whereNotNull('slot_id')
            ->whereNotNull('fitting_date')
            ->consideredPaid();
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeForFittingSlotOnDate(Builder $query, int $slotId, string $fittingDate): Builder
    {
        return $query
            ->where('slot_id', $slotId)
            ->whereDate('fitting_date', $fittingDate);
    }

    public static function fittingSlotTakenByAnotherPaidOrder(int $slotId, string $fittingDate, ?int $ignoreOrderId = null): bool
    {
        $query = static::query()
            ->forFittingSlotOnDate($slotId, $fittingDate)
            ->blocksFittingSlot();

        if ($ignoreOrderId !== null) {
            $query->where('id', '!=', $ignoreOrderId);
        }

        return $query->exists();
    }
}
