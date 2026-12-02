<?php

namespace App\Services;

use App\Models\ApiSetting;
use Illuminate\Support\Facades\Cache;
use Throwable;

class DvlaTyreLookupService
{
    private const DVLA_URL = 'https://driver-vehicle-licensing.api.gov.uk/vehicle-enquiry/v1/vehicles';

    /** How long a full registration lookup (DVLA + tyre sizes) is reused. */
    private const VRM_CACHE_DAYS = 7;

    /** How long AI tyre sizes for a given make/model/year/engine are reused. */
    private const SIZES_CACHE_DAYS = 90;

    private function cacheGet(string $key): mixed
    {
        try {
            return Cache::get($key);
        } catch (Throwable) {
            return null;
        }
    }

    private function cachePut(string $key, mixed $value, int $days): void
    {
        try {
            Cache::put($key, $value, now()->addDays($days));
        } catch (Throwable) {
            // Caching is only a speed-up; never fail a lookup because of it.
        }
    }

    /**
     * @return array{
     *     dvla_success: bool,
     *     dvla_http_code: int,
     *     dvla_error: string|null,
     *     vehicle: array<string, mixed>|null,
     *     tyre: array<string, mixed>|null,
     *     tyre_error: array<string, mixed>|null
     * }
     */
    public function lookupByVrm(string $vrm): array
    {
        $vrm = strtoupper(preg_replace('/\s+/', '', trim($vrm)));

        $empty = [
            'dvla_success' => false,
            'dvla_http_code' => 0,
            'dvla_error' => 'Enter a valid registration (VRM).',
            'vehicle' => null,
            'tyre' => null,
            'tyre_error' => null,
        ];

        if ($vrm === '') {
            return $empty;
        }

        $dvlaSetting = ApiSetting::query()->where('key_name', 'dvla')->first();
        if (! $dvlaSetting || trim((string) $dvlaSetting->value) === '') {
            return [
                'dvla_success' => false,
                'dvla_http_code' => 0,
                'dvla_error' => 'DVLA API key is not configured. Add it under API Settings.',
                'vehicle' => null,
                'tyre' => null,
                'tyre_error' => null,
            ];
        }

        if (! $dvlaSetting->is_enabled) {
            return [
                'dvla_success' => false,
                'dvla_http_code' => 0,
                'dvla_error' => 'DVLA integration is disabled in API Settings.',
                'vehicle' => null,
                'tyre' => null,
                'tyre_error' => null,
            ];
        }

        $vrmCacheKey = 'vrm-lookup:v1:'.$vrm;
        $cached = $this->cacheGet($vrmCacheKey);
        if (is_array($cached) && ($cached['dvla_success'] ?? false) === true) {
            return $cached;
        }

        $result = $this->lookupByVrmUncached($dvlaSetting, $vrm);

        // Only reuse complete answers; errors and missing sizes are retried next time.
        if ($result['dvla_success'] && is_array($result['tyre'])) {
            $this->cachePut($vrmCacheKey, $result, self::VRM_CACHE_DAYS);
        }

        return $result;
    }

    /**
     * @return array{
     *     dvla_success: bool,
     *     dvla_http_code: int,
     *     dvla_error: string|null,
     *     vehicle: array<string, mixed>|null,
     *     tyre: array<string, mixed>|null,
     *     tyre_error: array<string, mixed>|null
     * }
     */
    private function lookupByVrmUncached(ApiSetting $dvlaSetting, string $vrm): array
    {
        $dvlaKey = $dvlaSetting->value;
        $dvlaResult = $this->callDvla($dvlaKey, $vrm);

        if (! $dvlaResult['ok']) {
            return [
                'dvla_success' => false,
                'dvla_http_code' => $dvlaResult['http_code'],
                'dvla_error' => $dvlaResult['error'],
                'vehicle' => is_array($dvlaResult['body'] ?? null) ? $dvlaResult['body'] : null,
                'tyre' => null,
                'tyre_error' => null,
            ];
        }

        $vehicle = $dvlaResult['body'];
        if (! is_array($vehicle)) {
            return [
                'dvla_success' => false,
                'dvla_http_code' => $dvlaResult['http_code'],
                'dvla_error' => 'DVLA response was not valid JSON.',
                'vehicle' => null,
                'tyre' => null,
                'tyre_error' => null,
            ];
        }
        $vehicle = $this->normalizeVehiclePayload($vehicle);

        $tyre      = null;
        $tyreError = null;

        $make     = ucfirst(strtolower(trim((string) ($vehicle['make'] ?? ''))));
        $model    = trim((string) ($vehicle['model'] ?? ''));
        $year     = (int) ($vehicle['yearOfManufacture'] ?? 0);
        $engineCc = (int) ($vehicle['engineCapacity'] ?? 0);
        $fuelType = strtolower(trim((string) ($vehicle['fuelType'] ?? '')));

        $openaiSetting = ApiSetting::query()->where('key_name', 'openai')->first();
        $openaiKey = ($openaiSetting && $openaiSetting->is_enabled)
            ? trim((string) $openaiSetting->value)
            : '';

        // Pass engine cc and fuel type into vehicle so the prompt can use them
        $vehicle['engineCapacity'] = $engineCc;
        $vehicle['fuelType']       = $fuelType;

        if ($openaiKey !== '') {
            // Cars with the same make, model, year, engine and fuel share tyre sizes,
            // so only ask the AI once per combination.
            $sizesCacheKey = 'tyre-sizes:v1:'.md5(strtolower(implode('|', [$make, $model, $year, $engineCc, $fuelType])));
            $cachedSizes = $this->cacheGet($sizesCacheKey);

            if (is_array($cachedSizes) && ! empty($cachedSizes['likely_sizes'])) {
                $tyre = $cachedSizes;
            } else {
                $tyreCall = $this->callOpenAiForTyres($openaiKey, $vehicle);
                if ($tyreCall['ok']) {
                    $tyre = $tyreCall['data'];
                    if (! empty($tyre['likely_sizes'])) {
                        $this->cachePut($sizesCacheKey, $tyre, self::SIZES_CACHE_DAYS);
                    }
                } else {
                    $tyreError = $tyreCall;
                }
            }
        }

        if ($tyre === null && $tyreError === null) {
            $tyreError = ['skipped' => true, 'error' => 'Enable OpenAI in Admin → API Settings to get tyre size recommendations.'];
        }

        return [
            'dvla_success' => true,
            'dvla_http_code' => $dvlaResult['http_code'],
            'dvla_error' => null,
            'vehicle' => $vehicle,
            'tyre' => $tyre,
            'tyre_error' => $tyreError,
        ];
    }

    /**
     * @return array{ok: bool, http_code: int, error?: string, body?: mixed}
     */
    private function callDvla(string $apiKey, string $registrationNumber): array
    {
        $payload = json_encode(['registrationNumber' => $registrationNumber], JSON_THROW_ON_ERROR);

        $ch = curl_init(self::DVLA_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => [
                'x-api-key: '.$apiKey,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_TIMEOUT => 15,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            return ['ok' => false, 'http_code' => 500, 'error' => 'DVLA request failed: '.$curlError];
        }

        $decoded = json_decode($response, true);
        if ($httpCode < 200 || $httpCode >= 300) {
            return [
                'ok' => false,
                'http_code' => $httpCode,
                'error' => 'DVLA request rejected (HTTP '.$httpCode.'). Check your API key in Admin → API Settings.',
                'body' => $decoded ?? $response,
            ];
        }

        return ['ok' => true, 'http_code' => $httpCode, 'body' => $decoded];
    }

    /**
     * Ensure commonly-used frontend fields are present even when provider
     * payload naming differs across sources/environments.
     *
     * @param  array<string, mixed>  $vehicle
     * @return array<string, mixed>
     */
    private function normalizeVehiclePayload(array $vehicle): array
    {
        // DVLA commonly omits `model`; some integrations expose adjacent keys.
        if (! isset($vehicle['model']) || trim((string) $vehicle['model']) === '') {
            $candidates = [
                $vehicle['vehicleModel'] ?? null,
                $vehicle['modelVariant'] ?? null,
                $vehicle['variant'] ?? null,
                $vehicle['derivative'] ?? null,
            ];

            foreach ($candidates as $candidate) {
                $value = trim((string) $candidate);
                if ($value !== '') {
                    $vehicle['model'] = $value;
                    break;
                }
            }
        }

        return $vehicle;
    }

    /**
     * @return array{ok: bool, data?: array<string, mixed>, error?: string}
     * @deprecated VDIM is US-only; kept in case US makes are added in future
     */
    private function callVdimApi(string $apiKey, string $make, string $model, int $year): array
    {
        $headers = ["x-api-key: {$apiKey}", 'Accept: application/json'];

        // Step 1: get available trims
        $trimParams = http_build_query(array_filter([
            'year'  => $year,
            'make'  => $make,
            'model' => $model ?: null,
        ]));
        $trimUrl = 'https://tire.vdim.app/api/v1/trims?' . $trimParams;
        $ch = curl_init($trimUrl);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 10]);
        $trimRaw  = curl_exec($ch);
        $trimCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $trim = null;
        if ($trimRaw !== false && $trimCode === 200) {
            $trimData = json_decode((string) $trimRaw, true);
            // Response may be an array of trim strings, or objects with a "trim" key
            if (is_array($trimData)) {
                $first = $trimData[0] ?? null;
                if (is_string($first) && $first !== '') {
                    $trim = $first;
                } elseif (is_array($first)) {
                    $trim = $first['trim'] ?? $first['name'] ?? null;
                }
                // unwrap nested data key
                if ($trim === null && isset($trimData['data'][0])) {
                    $t = $trimData['data'][0];
                    $trim = is_string($t) ? $t : ($t['trim'] ?? $t['name'] ?? null);
                }
            }
        }

        if ($trim === null) {
            return ['ok' => false, 'error' => "VDIM trims endpoint returned no trims (HTTP {$trimCode})"];
        }

        // Step 2: get tyre dimensions for that trim
        $dimParams = http_build_query(array_filter([
            'year'  => $year,
            'make'  => $make,
            'model' => $model ?: null,
            'trim'  => $trim,
        ]));
        $dimUrl = 'https://tire.vdim.app/api/v1/tire_dimensions?' . $dimParams;
        $ch = curl_init($dimUrl);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 10]);
        $raw      = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $httpCode < 200 || $httpCode >= 300) {
            return ['ok' => false, 'error' => "VDIM tire_dimensions returned HTTP {$httpCode}"];
        }

        $decoded = json_decode((string) $raw, true);
        if (! is_array($decoded)) {
            return ['ok' => false, 'error' => 'VDIM API returned invalid JSON'];
        }

        $sizes = $this->parseSizesFromVdim($decoded);
        if (empty($sizes)) {
            return ['ok' => false, 'error' => 'No tyre sizes found in VDIM response'];
        }

        return ['ok' => true, 'data' => [
            'likely_sizes'                   => $sizes,
            'notes'                          => ["Source: Virtual Dimension ({$trim})"],
            'recommended_pressure_psi_front' => 0,
            'recommended_pressure_psi_rear'  => 0,
        ]];
    }

    /** @param array<string, mixed> $data @return string[] */
    private function parseSizesFromVdim(array $data): array
    {
        $sizes = [];
        $items = $data['dimensions'] ?? $data['data'] ?? $data['fitments'] ?? $data['results'] ?? $data;
        if (! is_array($items)) return [];

        $sizeKeys = ['front_tire', 'rear_tire', 'tire', 'tyre', 'size', 'tire_size'];

        if (isset($items[0]) && is_array($items[0])) {
            foreach ($items as $item) {
                foreach ($sizeKeys as $key) {
                    if (isset($item[$key]) && is_string($item[$key]) && $item[$key] !== '') {
                        $sizes[] = $this->normalizeTireSize($item[$key]);
                    }
                }
                foreach (['front', 'rear'] as $pos) {
                    if (is_array($item[$pos] ?? null)) {
                        foreach ($sizeKeys as $key) {
                            if (isset($item[$pos][$key]) && is_string($item[$pos][$key])) {
                                $sizes[] = $this->normalizeTireSize($item[$pos][$key]);
                            }
                        }
                    }
                }
            }
        } else {
            foreach ($sizeKeys as $key) {
                if (isset($items[$key]) && is_string($items[$key]) && $items[$key] !== '') {
                    $sizes[] = $this->normalizeTireSize($items[$key]);
                }
            }
        }

        return array_values(array_unique(array_filter($sizes)));
    }

    private function normalizeTireSize(string $size): string
    {
        $size = strtoupper(trim($size));
        return preg_replace('/(\d)R(\d)/i', '$1 R$2', $size) ?? $size;
    }

    private function identifyModelWithOpenAi(string $apiKey, string $make, int $year, int $engineCc, string $fuelType): string
    {
        $desc = "{$make}, year {$year}";
        if ($engineCc > 0) $desc .= ", engine {$engineCc}cc";
        if ($fuelType !== '') $desc .= ", fuel {$fuelType}";

        $payload = [
            'model'       => 'gpt-4o-mini',
            'messages'    => [
                ['role' => 'system', 'content' => 'You are a UK automotive expert. Reply with only the model name, nothing else.'],
                ['role' => 'user', 'content' => "Most likely UK model name for: {$desc}? Reply with just the model (e.g. Corsa, Astra, Focus)."],
            ],
            'max_tokens'  => 20,
            'temperature' => 0.1,
        ];

        $ch = curl_init('https://api.openai.com/v1/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => ["Authorization: Bearer {$apiKey}", 'Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 15,
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);

        if ($raw === false) return '';
        $decoded = json_decode((string) $raw, true);
        $model   = trim((string) ($decoded['choices'][0]['message']['content'] ?? ''));
        return preg_replace('/[^a-zA-Z0-9\s\-]/', '', $model);
    }

    /**
     * @param  array<string, mixed>  $vehicleData
     * @return array{ok: true, data: array<string, mixed>}|array{ok: false, error: string, httpCode?: int, details?: mixed, raw?: string}
     */
    private function callOpenAiForTyres(string $openAiKey, array $vehicleData): array
    {
        $make     = ucfirst(strtolower(trim((string) ($vehicleData['make'] ?? ''))));
        $model    = trim((string) ($vehicleData['model'] ?? ''));
        $year     = (int) ($vehicleData['yearOfManufacture'] ?? 0);
        $engineCc = (int) ($vehicleData['engineCapacity'] ?? 0);
        $fuelType = strtolower(trim((string) ($vehicleData['fuelType'] ?? '')));

        $vehicleDesc = "{$make}";
        if ($model !== '') $vehicleDesc .= " {$model}";
        if ($year > 0)     $vehicleDesc .= " ({$year})";
        if ($engineCc > 0) $vehicleDesc .= ", {$engineCc}cc";
        if ($fuelType !== '') $vehicleDesc .= " {$fuelType}";

        $prompt = "UK-registered vehicle: {$vehicleDesc}.\n"
            ."Using the engine size to identify the specific trim/variant, return the OEM factory-fitted tyre sizes for the UK market.\n"
            ."Return up to 3 most common sizes (different trims may have different sizes).\n"
            ."Format each size exactly like: 185/65 R15 (width/profile Rrim, with space before R).\n"
            ."Return ONLY valid JSON, no markdown:\n"
            ."{\"likely_sizes\":[\"185/65 R15\"],\"notes\":[\"Source: OEM spec\"],\"recommended_pressure_psi_front\":32,\"recommended_pressure_psi_rear\":30}";

        $payload = [
            'model' => 'gpt-4o-mini',
            'messages' => [
                ['role' => 'system', 'content' => 'You are an expert automotive tyre specialist. Reply with valid JSON only, no markdown.'],
                ['role' => 'user', 'content' => $prompt],
            ],
            'temperature' => 0.1,
            // Short, strict JSON answer: the reply is ~60 tokens, so cap it and skip markdown.
            'response_format' => ['type' => 'json_object'],
            'max_tokens' => 200,
        ];

        $ch = curl_init('https://api.openai.com/v1/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer '.$openAiKey,
                'Content-Type: application/json',
            ],
            CURLOPT_TIMEOUT => 25,
        ]);

        $raw = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            return ['ok' => false, 'error' => 'Workatmo Tyre API request failed: '.$curlError];
        }

        $decoded = json_decode($raw, true);
        if ($httpCode < 200 || $httpCode >= 300) {
            $message = 'Workatmo Tyre API request failed';
            if (is_array($decoded) && isset($decoded['error']) && is_array($decoded['error']) && isset($decoded['error']['message'])) {
                $providerMessage = trim((string) $decoded['error']['message']);
                if ($providerMessage !== '') {
                    $message = $providerMessage;
                }
            }
            return [
                'ok' => false,
                'error' => $message,
                'httpCode' => $httpCode,
                'details' => $decoded,
            ];
        }

        $content = $decoded['choices'][0]['message']['content'] ?? '';
        $cleanContent = trim((string) $content);
        if (str_starts_with($cleanContent, '```')) {
            $cleanContent = preg_replace('/^```[a-zA-Z0-9]*\s*/', '', $cleanContent);
            $cleanContent = preg_replace('/\s*```$/', '', (string) $cleanContent);
            $cleanContent = trim($cleanContent);
        }

        $tyreJson = json_decode($cleanContent, true);
        if (! is_array($tyreJson)) {
            return [
                'ok' => false,
                'error' => 'Workatmo Tyre API response was not valid JSON.',
                'raw' => $content,
            ];
        }

        return ['ok' => true, 'data' => $tyreJson];
    }
}
