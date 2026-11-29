<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Order;
use App\Models\Role;
use App\Models\Setting;
use App\Models\Size;
use App\Models\Slot;
use App\Models\Tyre;
use App\Services\DeliveryChargeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

/** Free battery check tick box at checkout, switched on/off in Admin → Settings. */
class BatteryCheckOptionTest extends TestCase
{
    use RefreshDatabase;

    private function book(bool $wantsBatteryCheck): Order
    {
        Role::query()->firstOrCreate(['name' => Role::USER]);
        $delivery = Mockery::mock(DeliveryChargeService::class);
        $delivery->shouldReceive('quoteForPostcode')->andReturn(['delivery_charge' => 0, 'distance_miles' => 3, 'out_of_range' => false]);
        $this->app->instance(DeliveryChargeService::class, $delivery);

        $slot = Slot::query()->firstOrCreate(
            ['day' => 'monday', 'start_time' => '09:00:00', 'end_time' => '10:00:00'],
            ['max_bookings' => 1, 'status' => 'active'],
        );
        $tyre = Tyre::query()->create([
            'brand_id' => Brand::query()->firstOrCreate(['name' => 'Michelin'])->id,
            'model' => 'Primacy 4',
            'size_id' => Size::query()->firstOrCreate(['width' => 205, 'profile' => 55, 'rim' => 16], ['label' => '205/55 R16'])->id,
            'price' => 95, 'stock' => 10, 'status' => true,
        ]);

        $this->postJson('/api/public/checkout', [
            'first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane@example.com', 'phone' => '07000000000',
            'address' => '1 Test Street', 'city' => 'Coventry', 'postcode' => 'CV1 1AA',
            'slot_id' => $slot->id, 'fitting_date' => Carbon::now()->next(Carbon::MONDAY)->format('Y-m-d'),
            'items' => [['tyre_id' => $tyre->id, 'quantity' => 2]],
            'include_battery_check' => $wantsBatteryCheck,
        ])->assertCreated();

        return Order::query()->latest('id')->firstOrFail();
    }

    public function test_option_starts_switched_on_and_is_saved_on_the_order(): void
    {
        $this->getJson('/api/public/checkout-config')->assertJsonPath('data.battery_check_enabled', true);

        $order = $this->book(true);

        $this->assertTrue($order->battery_check);
        $this->assertStringContainsString('Free battery check: yes', (string) $order->notes);

        // Free: the total is the same as the same booking without it
        $without = $this->book(false);
        $this->assertSame((float) $without->amount, (float) $order->amount);
    }

    public function test_switched_off_option_is_hidden_and_ignored(): void
    {
        Setting::query()->updateOrCreate(['key' => 'battery_check_enabled'], ['value' => '0']);

        $this->getJson('/api/public/checkout-config')->assertJsonPath('data.battery_check_enabled', false);
        $this->assertFalse($this->book(true)->battery_check);
    }

    public function test_customer_can_leave_it_unticked(): void
    {
        $this->assertFalse($this->book(false)->battery_check);
    }
}
