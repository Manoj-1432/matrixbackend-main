<?php

namespace Tests\Feature;

use App\Models\ApiSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Checkout "Find address": postcode → list of addresses (or town only without a key). */
class PostcodeLookupTest extends TestCase
{
    use RefreshDatabase;

    private function withKey(): void
    {
        ApiSetting::query()->updateOrCreate(['key_name' => 'postcode_lookup'], [
            'label' => 'Postcode Lookup', 'description' => 'test', 'icon_type' => 'maps',
            'value' => 'test-key', 'is_enabled' => true,
        ]);
    }

    public function test_lists_every_address_for_the_postcode_when_a_key_is_set(): void
    {
        $this->withKey();
        Http::fake([
            'api.ideal-postcodes.co.uk/*' => Http::response(['result' => [
                ['line_1' => '1 Flora Road', 'line_2' => '', 'line_3' => '', 'post_town' => 'COVENTRY', 'postcode' => 'CV2 2SB'],
                ['line_1' => 'Flat 2', 'line_2' => '3 Flora Road', 'line_3' => '', 'post_town' => 'COVENTRY', 'postcode' => 'CV2 2SB'],
            ]]),
        ]);

        $this->getJson('/api/public/postcode-lookup/cv22sb')
            ->assertOk()
            ->assertJsonPath('data.postcode', 'CV2 2SB')
            ->assertJsonPath('data.town', 'Coventry')
            ->assertJsonPath('data.address_list_available', true)
            ->assertJsonPath('data.addresses.0.line1', '1 Flora Road')
            ->assertJsonPath('data.addresses.1.line1', 'Flat 2, 3 Flora Road')
            ->assertJsonPath('data.addresses.1.label', 'Flat 2, 3 Flora Road, Coventry, CV2 2SB');

        Http::assertSent(fn ($r) => str_contains($r->url(), 'CV22SB') && str_contains($r->url(), 'api_key=test-key'));
    }

    public function test_without_a_key_it_still_checks_the_postcode_and_fills_the_town(): void
    {
        Http::fake([
            'api.postcodes.io/*' => Http::response(['result' => ['admin_district' => 'Coventry', 'postcode' => 'CV2 2SB']]),
        ]);

        $this->getJson('/api/public/postcode-lookup/CV2%202SB')
            ->assertOk()
            ->assertJsonPath('data.postcode', 'CV2 2SB')
            ->assertJsonPath('data.town', 'Coventry')
            ->assertJsonPath('data.address_list_available', false)
            ->assertJsonCount(0, 'data.addresses');
    }

    public function test_combined_council_name_is_not_used_as_the_town(): void
    {
        Http::fake(['api.postcodes.io/*' => Http::response(['result' => ['admin_district' => 'Nuneaton and Bedworth']])]);

        $this->getJson('/api/public/postcode-lookup/CV79EN')
            ->assertOk()
            ->assertJsonPath('data.postcode', 'CV7 9EN')
            ->assertJsonPath('data.town', null);
    }

    public function test_unknown_postcode_gives_a_clear_message(): void
    {
        Http::fake(['api.postcodes.io/*' => Http::response(['status' => 404, 'error' => 'Postcode not found'], 404)]);

        $this->getJson('/api/public/postcode-lookup/ZZ99ZZ')->assertStatus(404);
    }

    public function test_rejects_something_that_is_not_a_postcode(): void
    {
        Http::fake();
        $this->getJson('/api/public/postcode-lookup/hello')->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_switched_off_key_is_not_used(): void
    {
        $this->withKey();
        ApiSetting::query()->where('key_name', 'postcode_lookup')->update(['is_enabled' => false]);
        Http::fake(['api.postcodes.io/*' => Http::response(['result' => ['admin_district' => 'Coventry']])]);

        $this->getJson('/api/public/postcode-lookup/CV22SB')->assertOk()->assertJsonPath('data.address_list_available', false);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'ideal-postcodes'));
    }
}
