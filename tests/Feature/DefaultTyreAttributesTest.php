<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A fresh database gets starter options for the admin tyre form dropdowns,
 * so Season / Tyre Type / Fuel Efficiency / Speed Rating are never empty.
 */
class DefaultTyreAttributesTest extends TestCase
{
    use RefreshDatabase;

    public function test_starter_options_exist_after_migrations(): void
    {
        $this->assertEqualsCanonicalizing(['Summer', 'Winter', 'All Season'], DB::table('seasons')->pluck('name')->all());
        $this->assertEqualsCanonicalizing(['Car', 'Van', '4x4 / SUV'], DB::table('tyre_types')->pluck('name')->all());
        $this->assertEqualsCanonicalizing(['A', 'B', 'C', 'D', 'E'], DB::table('fuel_efficiencies')->pluck('rating')->all());
        $this->assertSame(240, (int) DB::table('speed_ratings')->where('rating', 'V')->value('max_speed'));
    }
}
