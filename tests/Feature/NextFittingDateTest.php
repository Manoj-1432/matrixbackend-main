<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Slot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * "Fit from" on the tyre list = first date with a slot that can really be
 * booked online (same rules as the booking calendar).
 */
class NextFittingDateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Saturday 28 Nov 2026, 2pm UK time
        Carbon::setTestNow(Carbon::parse('2026-11-28 14:00:00', 'Europe/London'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function slot(string $day, string $start = '10:00:00'): Slot
    {
        return Slot::query()->create([
            'day' => $day, 'start_time' => $start, 'end_time' => '11:00:00', 'max_bookings' => 1, 'status' => 'active',
        ]);
    }

    private function nextDate(): ?string
    {
        return $this->getJson('/api/public/checkout-config')->assertOk()->json('data.next_fitting_date');
    }

    public function test_skips_days_without_slots(): void
    {
        $this->slot('monday'); // no Sunday slots

        $this->assertSame('2026-11-30', $this->nextDate()); // Monday, not Sunday
    }

    public function test_skips_slots_less_than_24_hours_away(): void
    {
        $this->slot('sunday', '10:00:00'); // tomorrow 10am = only 20h away
        $this->slot('sunday', '15:00:00'); // tomorrow 3pm = 25h away → bookable

        $this->assertSame('2026-11-29', $this->nextDate());
    }

    public function test_only_too_soon_slot_means_next_week(): void
    {
        $this->slot('sunday', '10:00:00'); // too soon tomorrow, fine the Sunday after

        $this->assertSame('2026-12-06', $this->nextDate());
    }

    public function test_skips_slots_already_booked_and_paid(): void
    {
        $monday = $this->slot('monday');
        $this->slot('tuesday');
        Order::query()->create([
            'slot_id' => $monday->id, 'fitting_date' => '2026-11-30', 'service_type' => 'Tyre Fitting',
            'amount' => 100, 'status' => 'pending', 'payment_status' => 'paid', 'paid_at' => now(),
        ]);

        $this->assertSame('2026-12-01', $this->nextDate()); // Tuesday
    }

    public function test_no_slots_at_all_gives_null(): void
    {
        $this->assertNull($this->nextDate());
    }
}
