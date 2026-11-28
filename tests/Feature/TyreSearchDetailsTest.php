<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Size;
use App\Models\Tyre;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The tyre search returns the extra details used by the tyre listing
 * (wet grip, noise, load index, run-flat).
 */
class TyreSearchDetailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_size_search_includes_eu_label_and_extra_details(): void
    {
        $brand = Brand::query()->firstOrCreate(['name' => 'Michelin']);
        $size = Size::query()->firstOrCreate(['width' => 205, 'profile' => 55, 'rim' => 16], ['label' => '205/55 R16']);
        Tyre::query()->create([
            'brand_id' => $brand->id,
            'model' => 'Primacy 4',
            'size_id' => $size->id,
            'price' => 95,
            'stock' => 10,
            'status' => true,
            'wet_grip' => 'A',
            'noise_db' => 69,
            'load_index' => '91',
            'run_flat' => true,
        ]);

        $response = $this->postJson('/api/vehicle/lookup', ['tyre_size' => '205/55R16']);

        $response->assertOk()
            ->assertJsonPath('data.tyres.0.wet_grip', 'A')
            ->assertJsonPath('data.tyres.0.noise_db', 69)
            ->assertJsonPath('data.tyres.0.load_index', '91')
            ->assertJsonPath('data.tyres.0.run_flat', true);
    }

    public function test_tyres_without_extra_details_still_work(): void
    {
        $brand = Brand::query()->firstOrCreate(['name' => 'Pirelli']);
        $size = Size::query()->firstOrCreate(['width' => 225, 'profile' => 45, 'rim' => 17], ['label' => '225/45 R17']);
        Tyre::query()->create([
            'brand_id' => $brand->id,
            'model' => 'P7',
            'size_id' => $size->id,
            'price' => 120,
            'stock' => 5,
            'status' => true,
        ]);

        $this->postJson('/api/vehicle/lookup', ['tyre_size' => '225/45R17'])
            ->assertOk()
            ->assertJsonPath('data.tyres.0.wet_grip', null)
            ->assertJsonPath('data.tyres.0.noise_db', null)
            ->assertJsonPath('data.tyres.0.run_flat', false);
    }
}
