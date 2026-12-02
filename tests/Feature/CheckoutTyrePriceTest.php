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

    private function makeOtherTyre(float $price): Tyre
    {
        $brand = Brand::query()->firstOrCreate(['name' => 'Pirelli']);
        $size = Size::query()->firstOrCreate(
            ['width' => 225, 'profile' => 45, 'rim' => 17],
            ['label' => '225/45 R17'],
        );

        return Tyre::query()->create([
            'brand_id' => $brand->id,
            'model' => 'P7',
            'size_id' => $size->id,
            'price' => $price,
            'stock' => 10,
            'status' => true,
        ]);
    }

    public function test_order_can_include_several_tyre_types_each_priced_from_database(): void
    {
        $front = $this->makeTyre(95.00);
        $rear = $this->makeOtherTyre(120.00);

        $response = $this->checkout([
            'tyre_quantity' => null,
            'items' => [
                ['tyre_id' => $front->id, 'quantity' => 2],
                ['tyre_id' => $rear->id, 'quantity' => 2],
            ],
            'tyre_unit_price' => 1.00, // tampered, ignored
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.summary.subtotal', 430)   // 2x95 + 2x120
            ->assertJsonPath('data.summary.quantity', 4)
            ->assertJsonCount(2, 'data.summary.items');

        $order = Order::query()->latest('id')->firstOrFail();
        $lines = $order->tyreLines();

        $this->assertCount(2, $lines);
        $this->assertSame('Michelin Primacy 4 (205/55 R16)', $lines[0]['label']);
        $this->assertSame(2, $lines[0]['quantity']);
        $this->assertSame(190.0, $lines[0]['line_total']);
        $this->assertSame('Pirelli P7 (225/45 R17)', $lines[1]['label']);
        $this->assertSame(240.0, $lines[1]['line_total']);
        $this->assertSame(4, (int) $order->tyre_quantity);
        $this->assertStringContainsString('Pirelli P7', $order->service_type);
        $this->assertGreaterThanOrEqual(430.0, (float) $order->amount);
    }

    public function test_same_tyre_listed_twice_is_merged_into_one_line(): void
    {
        $tyre = $this->makeTyre(95.00);

        $this->checkout([
            'tyre_quantity' => null,
            'items' => [
                ['tyre_id' => $tyre->id, 'quantity' => 1],
                ['tyre_id' => $tyre->id, 'quantity' => 2],
            ],
        ])->assertCreated()->assertJsonPath('data.summary.subtotal', 285);

        $order = Order::query()->latest('id')->firstOrFail();
        $this->assertCount(1, $order->tyreLines());
        $this->assertSame(3, $order->tyreLines()[0]['quantity']);
    }

    public function test_any_unavailable_tyre_in_the_list_rejects_the_whole_booking(): void
    {
        $ok = $this->makeTyre(95.00);
        $gone = $this->makeOtherTyre(120.00);
        $gone->update(['status' => false]);

        $this->checkout([
            'tyre_quantity' => null,
            'items' => [
                ['tyre_id' => $ok->id, 'quantity' => 2],
                ['tyre_id' => $gone->id, 'quantity' => 2],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['tyre_id'], 'errors');

        $this->assertSame(0, Order::query()->count());
    }

    public function test_older_orders_without_item_rows_still_list_their_tyre(): void
    {
        $order = Order::query()->create([
            'service_type' => 'Tyre Fitting',
            'tyre_brand' => 'Michelin',
            'tyre_model' => 'Primacy 4',
            'tyre_size' => '205/55 R16',
            'tyre_quantity' => 2,
            'amount' => 200,
            'status' => 'pending',
            'notes' => "Fitting address:\nX\nSubtotal: 190\nTotal: 200",
        ]);

        $lines = $order->tyreLines();
        $this->assertCount(1, $lines);
        $this->assertSame('Michelin Primacy 4 (205/55 R16)', $lines[0]['label']);
        $this->assertSame(2, $lines[0]['quantity']);
        $this->assertSame(95.0, $lines[0]['unit_price']);
        $this->assertSame(190.0, $lines[0]['line_total']);
    }

    public function test_inactive_or_unknown_tyre_is_rejected(): void
    {
        $inactive = $this->makeTyre(95.00, active: false);

        $this->checkout(['tyre_id' => $inactive->id])->assertStatus(422);
        $this->checkout(['tyre_id' => 999999])->assertStatus(422);

        $this->assertSame(0, Order::query()->count());
    }
}
