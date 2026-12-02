<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\TyresController;
use App\Models\Brand;
use App\Models\Size;
use App\Models\Tyre;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Mockery;
use Tests\TestCase;

/**
 * Tyre spreadsheet import: the new columns (wet_grip, noise_db, load_index,
 * run_flat) are read, and older 11-column spreadsheets still work.
 */
class TyreImportExtrasTest extends TestCase
{
    use RefreshDatabase;

    private function import(string $csv): array
    {
        $path = tempnam(sys_get_temp_dir(), 'tyres').'.csv';
        file_put_contents($path, $csv);
        $file = new UploadedFile($path, 'tyres.csv', 'text/csv', null, true);

        $admin = Mockery::mock(User::class)->makePartial();
        $admin->shouldReceive('hasPermission')->with('tyres')->andReturn(true);

        $request = Request::create('/api/admin/tyres/import', 'POST', [], [], ['file' => $file]);
        $request->setUserResolver(fn () => $admin);

        $response = $this->app->make(TyresController::class)->import($request);

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Brand::query()->firstOrCreate(['name' => 'Michelin']);
        Size::query()->firstOrCreate(['width' => 205, 'profile' => 55, 'rim' => 16], ['label' => '205/55 R16']);
    }

    public function test_new_spreadsheet_columns_are_imported(): void
    {
        [$status] = $this->import(
            "brand,model,size,season,tyre_type,fuel_efficiency,speed_rating,price,stock,description,status,wet_grip,noise_db,load_index,run_flat\n".
            "Michelin,Primacy 4,205/55 R16,,,,,95.00,10,,active,b,70,91,yes\n"
        );

        $this->assertSame(200, $status);
        $tyre = Tyre::query()->where('model', 'Primacy 4')->firstOrFail();
        $this->assertSame('B', $tyre->wet_grip);
        $this->assertSame(70, $tyre->noise_db);
        $this->assertSame('91', $tyre->load_index);
        $this->assertTrue($tyre->run_flat);
    }

    public function test_old_eleven_column_spreadsheet_still_imports_and_keeps_existing_extras(): void
    {
        $this->import(
            "brand,model,size,season,tyre_type,fuel_efficiency,speed_rating,price,stock,description,status,wet_grip,noise_db,load_index,run_flat\n".
            "Michelin,Primacy 4,205/55 R16,,,,,95.00,10,,active,A,69,91,no\n"
        );

        [$status, $body] = $this->import(
            "brand,model,size,season,tyre_type,fuel_efficiency,speed_rating,price,stock,description,status\n".
            "Michelin,Primacy 4,205/55 R16,,,,,99.00,8,,active\n"
        );

        $this->assertSame(200, $status);
        $this->assertSame(1, $body['data']['updated'] ?? null);
        $tyre = Tyre::query()->where('model', 'Primacy 4')->firstOrFail();
        $this->assertSame('99.00', (string) $tyre->price);
        $this->assertSame('A', $tyre->wet_grip); // untouched by the old-format file
        $this->assertSame(69, $tyre->noise_db);
    }

    public function test_bad_extra_values_are_ignored_not_saved(): void
    {
        $this->import(
            "brand,model,size,season,tyre_type,fuel_efficiency,speed_rating,price,stock,description,status,wet_grip,noise_db,load_index,run_flat\n".
            "Michelin,Primacy 4,205/55 R16,,,,,95.00,10,,active,Z,500,abc,maybe\n"
        );

        $tyre = Tyre::query()->where('model', 'Primacy 4')->firstOrFail();
        $this->assertNull($tyre->wet_grip);
        $this->assertNull($tyre->noise_db);
        $this->assertNull($tyre->load_index);
        $this->assertFalse($tyre->run_flat);
    }
}
