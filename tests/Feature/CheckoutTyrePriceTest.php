<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Order;
use App\Models\Role;
use App\Models\Size;
use App\Models\Slot;
use App\Models\Tyre;
use App\Services\DeliveryChargeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

/**
 * The checkout must charge the tyre price stored in our database, never a price
 * sent by the browser (which a customer could edit in the web address).
 */
class CheckoutTyrePriceTest extends TestCase
{
    use RefreshDatabase;

    private Slot $slot;

    protected function setUp(): void
    {
        parent::setUp();

        Role::query()->create(['name' => Role::USER]);

        // No real distance lookups in tests: free delivery, in range
        $delivery = Mockery::mock(DeliveryChargeService::class);
        $delivery->shouldReceive('quoteForPostcode')->andReturn([
            'delivery_charge' => 0,
            'distance_miles' => 3,
            'out_of_range' => false,
        ]);
        $this->app->instance(DeliveryChargeService::class, $delivery);

        $this->slot = Slot::query()->create([
            'day' => 'monday',
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'max_bookings' => 1,
            'status' => 'active',
        ]);
    }

    private function makeTyre(float $price, bool $active = true): Tyre
    {
        $brand = Brand::query()->firstOrCreate(['name' => 'Michelin']);
        $size = Size::query()->firstOrCreate(
            ['width' => 205, 'profile' => 55, 'rim' => 16],
            ['label' => '205/55 R16'],
        );

        return Tyre::query()->create([
            'brand_id' => $brand->id,
            'model' => 'Primacy 4',
            'size_id' => $size->id,
            'price' => $price,
            'stock' => 10,
            'status' => $active,
        ]);
    }

    private function checkout(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/public/checkout', array_merge([
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane@example.com',
            'phone' => '07000000000',
            'address' => '1 Test Street',
            'city' => 'Coventry',
            'postcode' => 'CV1 1AA',
            'slot_id' => $this->slot->id,
            'fitting_date' => Carbon::now()->next(Carbon::MONDAY)->format('Y-m-d'),
            'tyre_quantity' => 2,
        ], $overrides));
    }

    public function test_price_from_browser_is_ignored_and_database_price_is_charged(): void
    {
        $tyre = $this->makeTyre(95.00);

        $response = $this->checkout([
            'tyre_id' => $tyre->id,
            'tyre_unit_price' => 1.00,       // tampered
            'tyre_price' => 1.00,            // tampered
            'tyre_brand' => 'Fake',          // tampered
            'tyre_model' => 'Cheap',         // tampered
            'tyre_size' => '1/1 R1',         // tampered
        ]);

        $response->assertCreated();
        $order = Order::query()->latest('id')->firstOrFail();

        $this->assertSame('Michelin', $order->tyre_brand);
        $this->assertSame('Primacy 4', $order->tyre_model);
        $this->assertSame('205/55 R16', $order->tyre_size);
        $this->assertSame(2, (int) $order->tyre_quantity);
        // 2 x £95 — at least the tyres must be charged at the real price
        $this->assertGreaterThanOrEqual(190.00, (float) $order->amount);
    }

    public function test_checkout_without_a_tyre_is_rejected(): void
    {
        $this->checkout([
            'tyre_brand' => 'Michelin',
            'tyre_model' => 'Primacy 4',
            'tyre_size' => '205/55 R16',
            'tyre_unit_price' => 1.00,
        ])->assertStatus(422)->assertJsonValidationErrors(['tyre_id'], 'errors');

        $this->assertSame(0, Order::query()->count());
    }

    public function test_inactive_or_unknown_tyre_is_rejected(): void
    {
        $inactive = $this->makeTyre(95.00, active: false);

        $this->checkout(['tyre_id' => $inactive->id])->assertStatus(422);
        $this->checkout(['tyre_id' => 999999])->assertStatus(422);

        $this->assertSame(0, Order::query()->count());
    }
}
