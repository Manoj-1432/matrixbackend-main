<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\TyresController;
use App\Models\Brand;
use App\Models\Order;
use App\Models\Role;
use App\Models\Size;
use App\Models\Slot;
use App\Models\Tyre;
use App\Models\User;
use App\Services\DeliveryChargeService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * If the live database hasn't had the latest updates applied (no order_items
 * table, no extra tyre columns), bookings and tyre saving must still work.
 */
class WorksWithoutPendingMigrationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Simulate a database without the newest updates
        Schema::dropIfExists('order_items');
        Schema::table('tyres', function (Blueprint $table) {
            $table->dropColumn(['wet_grip', 'noise_db', 'load_index', 'run_flat']);
        });
        $this->resetSchemaChecks();
    }

    protected function tearDown(): void
    {
        $this->resetSchemaChecks();
        parent::tearDown();
    }

    private function resetSchemaChecks(): void
    {
        foreach ([[Order::class, 'itemsTableExists'], [Tyre::class, 'extraColumnsExist']] as [$class, $prop]) {
            $r = new \ReflectionProperty($class, $prop);
            $r->setValue(null, null);
        }
    }

    private function tyre(float $price): Tyre
    {
        return Tyre::query()->create([
            'brand_id' => Brand::query()->firstOrCreate(['name' => 'Michelin'])->id,
            'model' => 'Primacy 4',
            'size_id' => Size::query()->firstOrCreate(['width' => 205, 'profile' => 55, 'rim' => 16], ['label' => '205/55 R16'])->id,
            'price' => $price,
            'stock' => 10,
            'status' => true,
        ]);
    }

    public function test_booking_still_works_without_order_items_table(): void
    {
        Role::query()->create(['name' => Role::USER]);
        $delivery = Mockery::mock(DeliveryChargeService::class);
        $delivery->shouldReceive('quoteForPostcode')->andReturn(['delivery_charge' => 0, 'distance_miles' => 3, 'out_of_range' => false]);
        $this->app->instance(DeliveryChargeService::class, $delivery);
        $slot = Slot::query()->create(['day' => 'monday', 'start_time' => '09:00:00', 'end_time' => '10:00:00', 'max_bookings' => 1, 'status' => 'active']);
        $tyre = $this->tyre(95);

        $response = $this->postJson('/api/public/checkout', [
            'first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane@example.com', 'phone' => '07000000000',
            'address' => '1 Test Street', 'city' => 'Coventry', 'postcode' => 'CV1 1AA',
            'slot_id' => $slot->id, 'fitting_date' => Carbon::now()->next(Carbon::MONDAY)->format('Y-m-d'),
            'items' => [['tyre_id' => $tyre->id, 'quantity' => 2]],
        ]);

        $response->assertCreated();
        $order = Order::query()->latest('id')->firstOrFail();
        $this->assertSame('Primacy 4', $order->tyre_model);
        $this->assertSame(2, (int) $order->tyre_quantity);
        $this->assertCount(1, $order->tyreLines()); // falls back to the order's own tyre
        $this->getJson("/api/public/orders/{$order->id}")->assertOk();
    }

    public function test_admin_can_still_save_a_tyre_without_extra_columns(): void
    {
        $admin = Mockery::mock(User::class)->makePartial();
        $admin->shouldReceive('hasPermission')->with('tyres')->andReturn(true);

        $request = Request::create('/api/admin/tyres', 'POST', [
            'brand_id' => Brand::query()->firstOrCreate(['name' => 'Michelin'])->id,
            'model' => 'Pilot Sport 5',
            'size_id' => Size::query()->firstOrCreate(['width' => 205, 'profile' => 55, 'rim' => 16], ['label' => '205/55 R16'])->id,
            'price' => 120, 'stock' => 4, 'wet_grip' => 'A', 'noise_db' => 70, 'run_flat' => '1',
        ]);
        $request->setUserResolver(fn () => $admin);

        $response = $this->app->make(TyresController::class)->store($request);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $this->assertTrue(Tyre::query()->where('model', 'Pilot Sport 5')->exists());
    }
}
