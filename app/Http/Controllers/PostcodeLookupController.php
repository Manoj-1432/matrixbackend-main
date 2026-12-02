<?php

namespace App\Http\Controllers;

use App\Http\Concerns\ApiResponse;
use App\Models\ApiSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Checkout "Find address".
 *
 * GET /api/public/postcode-lookup/{postcode}
 *
 * - With an Ideal Postcodes key (Admin → API Settings → postcode_lookup):
 *   every address at the postcode (Royal Mail data), so the customer picks
 *   their house from a list.
 * - Always: checks the postcode exists, formats it (CV22SB → CV2 2SB) and
 *   returns the town, using the free postcodes.io service.
 */
class PostcodeLookupController extends Controller
{
    use ApiResponse;

    private const IDEAL_POSTCODES_URL = 'https://api.ideal-postcodes.co.uk/v1/postcodes/';

    private const POSTCODES_IO_URL = 'https://api.postcodes.io/postcodes/';

    // UK postcode (outward + inward), spaces removed
    private const UK_POSTCODE = '/^[A-Z]{1,2}\d[A-Z\d]?\d[A-Z]{2}$/';

    public function lookup(string $postcode): JsonResponse
    {
        $compact = strtoupper(preg_replace('/\s+/', '', $postcode) ?? '');
        if (! preg_match(self::UK_POSTCODE, $compact)) {
            return $this->jsonError('Please enter a valid UK postcode, e.g. CV2 2SB.', null, 422, [
                'postcode' => ['Please enter a valid UK postcode.'],
            ]);
        }
        $formatted = substr($compact, 0, -3).' '.substr($compact, -3);

        $key = $this->lookupKey();
        $addresses = [];
        $town = null;

        if ($key) {
            $found = $this->idealPostcodes($compact, $key);
            if ($found === false) {
                return $this->jsonError("We couldn't find that postcode. Please check it, or type your address below.", null, 404, [
                    'postcode' => ['Postcode not found.'],
                ]);
            }
            $addresses = $found ?? [];
            $town = $addresses[0]['town'] ?? null;
        }

        if ($town === null) {
            $info = $this->postcodesIo($compact);
            if ($info === false && ! $key) {
                return $this->jsonError("We couldn't find that postcode. Please check it, or type your address below.", null, 404, [
                    'postcode' => ['Postcode not found.'],
                ]);
            }
            $town = is_array($info) ? $info['town'] : null;
        }

        return $this->jsonSuccess([
            'postcode' => $formatted,
            'town' => $town,
            'addresses' => $addresses,
            'address_list_available' => $key !== null,
        ]);
    }

    /** The Ideal Postcodes key, if one is saved and switched on. */
    private function lookupKey(): ?string
    {
        $setting = ApiSetting::query()->where('key_name', 'postcode_lookup')->first();
        $value = trim((string) ($setting?->value ?? ''));

        return ($setting?->is_enabled && $value !== '') ? $value : null;
    }

    /**
     * Every address at the postcode.
     *
     * @return list<array{line1: string, town: string, postcode: string, label: string}>|false|null
     *         false = postcode not found; null = service unavailable (fall back)
     */
    private function idealPostcodes(string $compact, string $key): array|false|null
    {
        $cacheKey = 'postcode-addresses:v1:'.$compact;
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::timeout(10)->get(self::IDEAL_POSTCODES_URL.urlencode($compact), ['api_key' => $key]);
        } catch (\Throwable $e) {
            Log::warning('Postcode address lookup failed', ['error' => $e->getMessage()]);

            return null;
        }

        if ($response->status() === 404) {
            return false;
        }
        if (! $response->ok()) {
            Log::warning('Postcode address lookup returned an error', ['status' => $response->status()]);

            return null;
        }

        $addresses = [];
        foreach ((array) $response->json('result', []) as $row) {
            $line1 = implode(', ', array_values(array_filter([
                trim((string) ($row['line_1'] ?? '')),
                trim((string) ($row['line_2'] ?? '')),
                trim((string) ($row['line_3'] ?? '')),
            ], fn ($v) => $v !== '')));
            if ($line1 === '') {
                continue;
            }
            $town = ucwords(strtolower(trim((string) ($row['post_town'] ?? ''))));
            $pc = trim((string) ($row['postcode'] ?? ''));
            $addresses[] = [
                'line1' => $line1,
                'town' => $town,
                'postcode' => $pc,
                'label' => implode(', ', array_filter([$line1, $town, $pc])),
            ];
        }

        Cache::put($cacheKey, $addresses, now()->addDay());

        return $addresses;
    }

    /**
     * Free postcode check + town.
     *
     * @return array{town: string|null}|false|null  false = not found; null = unavailable
     */
    private function postcodesIo(string $compact): array|false|null
    {
        $cacheKey = 'postcode-town:v2:'.$compact;
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::timeout(8)->get(self::POSTCODES_IO_URL.urlencode($compact));
        } catch (\Throwable) {
            return null;
        }

        if ($response->status() === 404) {
            return false;
        }
        if (! $response->ok()) {
            return null;
        }

        $result = (array) $response->json('result', []);
        $town = $result['admin_district'] ?? null;
        // Council names like "Nuneaton and Bedworth" aren't a postal town — leave
        // the town for the customer to type rather than fill in something odd.
        if (! is_string($town) || $town === '' || str_contains(strtolower($town), ' and ')) {
            $town = null;
        }
        $info = ['town' => $town];
        Cache::put($cacheKey, $info, now()->addDays(7));

        return $info;
    }
}
