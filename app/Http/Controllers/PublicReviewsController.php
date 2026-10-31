<?php

namespace App\Http\Controllers;

use App\Http\Concerns\ApiResponse;
use App\Models\ApiSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class PublicReviewsController extends Controller
{
    use ApiResponse;

    private const PLACES = [
        'mobile' => 'ChIJlXLWRoslv6gROprctmA7iOs', // Matrix Mobile Tyres
        'shop'   => 'ChIJ323me3ZNd0gRiaHLpZgOo6c',  // Matrix Tyres and Autos (shop)
    ];

    private const CACHE_TTL = 21600; // 6 hours

    public function index(Request $request): JsonResponse
    {
        $type    = in_array($request->query('type'), ['mobile', 'shop']) ? $request->query('type') : 'mobile';
        $placeId = self::PLACES[$type];
        $cacheKey = 'google_place_reviews_' . $type;

        $data = Cache::remember($cacheKey, self::CACHE_TTL, function () use ($placeId) {
            return $this->fetchFromGoogle($placeId);
        });

        return $this->jsonSuccess($data);
    }

    private function fetchFromGoogle(string $placeId): array
    {
        $apiKey = ApiSetting::query()
            ->where('key_name', 'google_maps')
            ->value('value');

        if (empty($apiKey)) {
            return $this->fallback($placeId);
        }

        try {
            $res = Http::timeout(8)->get('https://maps.googleapis.com/maps/api/place/details/json', [
                'place_id' => $placeId,
                'fields'   => 'name,rating,user_ratings_total,reviews',
                'key'      => $apiKey,
                'language' => 'en',
            ]);

            if (! $res->successful()) {
                return $this->fallback($placeId);
            }

            $body   = $res->json();
            $result = $body['result'] ?? [];

            if (empty($result)) {
                return $this->fallback($placeId);
            }

            $reviews = collect($result['reviews'] ?? [])
                ->filter(fn ($r) => ! empty($r['text']))
                ->sortByDesc('rating')
                ->values()
                ->map(fn ($r) => [
                    'author'    => $r['author_name'] ?? 'Google Reviewer',
                    'rating'    => (int) ($r['rating'] ?? 5),
                    'text'      => $r['text'],
                    'time'      => $r['relative_time_description'] ?? '',
                    'photo_url' => $r['profile_photo_url'] ?? null,
                ])
                ->toArray();

            return [
                'place_name'    => $result['name'] ?? 'Matrix Mobile Tyres',
                'rating'        => round((float) ($result['rating'] ?? 5), 1),
                'total_ratings' => (int) ($result['user_ratings_total'] ?? 0),
                'reviews'       => $reviews,
                'place_url'     => 'https://search.google.com/local/reviews?placeid=' . $placeId,
            ];
        } catch (\Throwable) {
            return $this->fallback($placeId);
        }
    }

    private function fallback(string $placeId): array
    {
        return [
            'place_name'    => 'Matrix Mobile Tyres',
            'rating'        => 5.0,
            'total_ratings' => 0,
            'reviews'       => [],
            'place_url'     => 'https://search.google.com/local/reviews?placeid=' . $placeId,
        ];
    }
}
