<?php

namespace App\LeadFinder\Sources;

use App\LeadFinder\LeadProfiles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google Maps business listings through the official Places API (New) Text Search.
 * Best worldwide coverage of phone numbers, websites and ratings. Billed per request by Google.
 *
 * Responses are cached for CACHE_HOURS per API key and request body, so running the same search again the same day
 * costs nothing. Kept short and never shared between keys: Google's Maps Platform terms don't allow keeping Places
 * content (phone, website, ratings) beyond a temporary cache. With the platform key (store has no key of its own) each
 * store gets services.google_places.daily_requests real requests per day; the store's own key has no cap.
 * The field mask decides the billing tier: website/phone/rating are what make the leads useful,
 * so they stay in it (which tier they land in has not been verified).
 */
class GooglePlacesSource
{
    public const CACHE_HOURS = 24;

    private const URL = 'https://places.googleapis.com/v1/places:searchText';

    private const FIELDS = 'places.id,places.displayName,places.formattedAddress,places.addressComponents,places.location,places.internationalPhoneNumber,places.nationalPhoneNumber,'
        .'places.websiteUri,places.rating,places.userRatingCount,places.primaryTypeDisplayName,places.businessStatus,nextPageToken';

    /** True when the last search stopped early because the platform key's daily quota ran out. */
    public bool $quotaReached = false;

    public function __construct(private string $key, private ?int $storeId = null, private bool $platformKey = false) {}

    public function search(string $profile, array $keywords, string $country, array $cities, int $limit, ?callable $progress = null): array
    {
        $this->quotaReached = false;
        $countryName = LeadProfiles::countries()[$country]['en'] ?? $country;
        $areas = $cities ?: [null];
        $out = [];
        foreach ($areas as $city) {
            foreach ($keywords as $kw) {
                if (count($out) >= $limit) {
                    break 2;
                }
                $token = null;
                for ($page = 0; $page < 3 && count($out) < $limit; $page++) {
                    $body = ['textQuery' => $kw.' in '.($city ? "$city, " : '').$countryName, 'pageSize' => 20, 'regionCode' => $country];
                    if ($token) {
                        $body['pageToken'] = $token;
                    }
                    $json = $this->request($body);
                    if ($json === null) {
                        // A page token from a cached first page may have expired: keep what we have.
                        break;
                    }
                    if ($this->quotaReached) {
                        break 3;
                    }
                    foreach ($json['places'] ?? [] as $pl) {
                        if (($pl['businessStatus'] ?? 'OPERATIONAL') === 'CLOSED_PERMANENTLY') {
                            continue;
                        }
                        $n = $this->normalize($pl, $country, $city);
                        if ($n['country'] === $country) {
                            $out[$n['source_id']] = $n;
                        }
                    }
                    $progress && $progress(count($out));
                    $token = $json['nextPageToken'] ?? null;
                    if (! $token) {
                        break;
                    }
                }
            }
        }

        if ($this->quotaReached && ! $out) {
            throw new RuntimeException('今天的 Google 地图查询次数已用完（平台 Key 每店每日 '.$this->dailyLimit().' 次），明天再试，或在「获客设置」填写自己的 Google Key');
        }

        return array_slice(array_values($out), 0, $limit);
    }

    /**
     * One Text Search call, served from cache when the same body was asked recently.
     * Returns null when a page-token request is rejected (expired token); sets quotaReached
     * (and returns []) when the platform key's daily quota is used up.
     */
    private function request(array $body): ?array
    {
        $cacheKey = 'places:'.substr(sha1($this->key), 0, 12).':'.md5(json_encode([$body, self::FIELDS]));
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        if ($this->platformKey) {
            // Count first, then check: two searches of the same store at once can't both pass the last request
            $quotaKey = 'places:quota:'.$this->storeId.':'.today()->toDateString();
            Cache::add($quotaKey, 0, now()->endOfDay());
            if ((int) Cache::increment($quotaKey) > $this->dailyLimit()) {
                Cache::decrement($quotaKey);
                $this->quotaReached = true;

                return [];
            }
        }

        $r = Http::timeout(20)->withHeaders(['X-Goog-Api-Key' => $this->key, 'X-Goog-FieldMask' => self::FIELDS])->post(self::URL, $body);
        if (! $r->successful()) {
            if ($this->platformKey) {
                Cache::decrement($quotaKey);   // a refused request doesn't use up the store's quota
            }
            if (isset($body['pageToken']) && ($r->status() === 400 || $r->json('error.status') === 'INVALID_ARGUMENT')) {
                return null;
            }
            $msg = $r->json('error.message') ?? ('HTTP '.$r->status());
            throw new RuntimeException('Google 地图接口报错：'.$msg);
        }
        $json = $r->json() ?? [];
        Cache::put($cacheKey, $json, now()->addHours(self::CACHE_HOURS));

        return $json;
    }

    private function dailyLimit(): int
    {
        return (int) config('services.google_places.daily_requests', 300);
    }

    private function normalize(array $pl, string $country, ?string $city): array
    {
        $comp = fn (string $type) => collect($pl['addressComponents'] ?? [])->first(fn ($c) => in_array($type, $c['types'] ?? [], true));

        return [
            'source' => 'google',
            'source_id' => $pl['id'],
            'name' => mb_substr($pl['displayName']['text'] ?? '—', 0, 200),
            'category' => $pl['primaryTypeDisplayName']['text'] ?? null,
            'country' => strtoupper($comp('country')['shortText'] ?? $country),
            'city' => $comp('locality')['longText'] ?? $comp('administrative_area_level_2')['longText'] ?? $city,
            'address' => $pl['formattedAddress'] ?? null,
            'lat' => $pl['location']['latitude'] ?? null,
            'lng' => $pl['location']['longitude'] ?? null,
            'phone' => $pl['internationalPhoneNumber'] ?? $pl['nationalPhoneNumber'] ?? null,
            'website' => $pl['websiteUri'] ?? null,
            'emails' => [],
            'socials' => [],
            'rating' => $pl['rating'] ?? null,
            'reviews_count' => $pl['userRatingCount'] ?? null,
        ];
    }
}
