<?php

namespace Tests\Feature;

use App\LeadFinder\Sources\GooglePlacesSource;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/** Google Maps (Places) lead search: results cached by request body, platform key capped per store per day. */
class GooglePlacesCacheTest extends TestCase
{
    /** Fake Places API: one place per query (id derived from the query); "paged" queries return a second page token. */
    private function fakePlaces(bool $failSecondPage = false): void
    {
        Http::fake(['places.googleapis.com/*' => function (Request $r) use ($failSecondPage) {
            $body = $r->data();
            if (isset($body['pageToken'])) {
                return $failSecondPage
                    ? Http::response(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'Invalid page token']], 400)
                    : Http::response(['places' => [$this->place('p2-'.md5($body['textQuery']))]]);
            }
            $json = ['places' => [$this->place('p1-'.md5($body['textQuery']))]];
            if (str_contains($body['textQuery'], 'paged')) {
                $json['nextPageToken'] = 'tok-1';
            }

            return Http::response($json);
        }]);
    }

    private function place(string $id): array
    {
        return [
            'id' => $id,
            'displayName' => ['text' => 'Shop '.$id],
            'formattedAddress' => '1 Main St, Berlin',
            'addressComponents' => [['longText' => 'Germany', 'shortText' => 'DE', 'types' => ['country']], ['longText' => 'Berlin', 'shortText' => 'Berlin', 'types' => ['locality']]],
            'internationalPhoneNumber' => '+49 30 123456',
            'websiteUri' => 'https://example.com',
        ];
    }

    public function test_same_search_is_served_from_cache(): void
    {
        $this->fakePlaces();
        $src = new GooglePlacesSource('key-a', 1);

        $first = $src->search('boutique', ['jewelry store'], 'DE', ['Berlin'], 50);
        $second = $src->search('boutique', ['jewelry store'], 'DE', ['Berlin'], 50);

        Http::assertSentCount(1);
        $this->assertCount(1, $first);
        $this->assertSame($first, $second);
        $this->assertNull($first[0]['category']);
        $this->assertSame('+49 30 123456', $first[0]['phone']);
    }

    public function test_the_cache_is_per_key_and_short_lived(): void
    {
        $this->fakePlaces();

        // Google's terms: Places content is only kept in a temporary cache, never shared between keys
        (new GooglePlacesSource('key-a', 1))->search('boutique', ['jewelry store'], 'DE', ['Berlin'], 50);
        $rows = (new GooglePlacesSource('key-b', 2))->search('boutique', ['jewelry store'], 'DE', ['Berlin'], 50);
        Http::assertSentCount(2);
        $this->assertCount(1, $rows);

        (new GooglePlacesSource('key-a', 1))->search('boutique', ['jewelry store'], 'DE', ['Berlin'], 50);
        Http::assertSentCount(2);   // same key, same day: cached
        $this->travel(GooglePlacesSource::CACHE_HOURS + 1)->hours();
        (new GooglePlacesSource('key-a', 1))->search('boutique', ['jewelry store'], 'DE', ['Berlin'], 50);
        Http::assertSentCount(3);   // a day later: asked again
    }

    public function test_platform_key_daily_quota_stops_requests(): void
    {
        config(['services.google_places.daily_requests' => 2]);
        $this->fakePlaces();
        $src = new GooglePlacesSource('platform', 7, true);

        $rows = $src->search('boutique', ['rings', 'necklaces', 'earrings'], 'DE', ['Berlin'], 50);

        Http::assertSentCount(2);
        $this->assertCount(2, $rows);
        $this->assertTrue($src->quotaReached);

        // cached queries stay free even with the quota used up
        $again = $src->search('boutique', ['rings'], 'DE', ['Berlin'], 50);
        $this->assertCount(1, $again);
        Http::assertSentCount(2);

        // another store has its own quota
        (new GooglePlacesSource('platform', 8, true))->search('boutique', ['earrings'], 'DE', ['Berlin'], 50);
        Http::assertSentCount(3);

        $this->travel(1)->days();
        $next = $src->search('boutique', ['bracelets'], 'DE', ['Berlin'], 50);
        $this->assertCount(1, $next);
        $this->assertFalse($src->quotaReached);
        Http::assertSentCount(4);
    }

    public function test_own_key_has_no_daily_quota(): void
    {
        config(['services.google_places.daily_requests' => 1]);
        $this->fakePlaces();
        $src = new GooglePlacesSource('own', 7, false);

        $rows = $src->search('boutique', ['rings', 'necklaces', 'earrings'], 'DE', ['Berlin'], 50);

        Http::assertSentCount(3);
        $this->assertCount(3, $rows);
        $this->assertFalse($src->quotaReached);
    }

    public function test_quota_exhausted_with_no_results_throws_clear_message(): void
    {
        config(['services.google_places.daily_requests' => 1]);
        $this->fakePlaces();
        $src = new GooglePlacesSource('platform', 7, true);
        $src->search('boutique', ['rings'], 'DE', ['Berlin'], 50);

        try {
            $src->search('boutique', ['necklaces'], 'DE', ['Berlin'], 50);
            $this->fail('Expected the daily quota to stop the search');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('今天的 Google 地图查询次数已用完', $e->getMessage());
            $this->assertStringContainsString('每店每日 1 次', $e->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_expired_page_token_stops_paging_without_failing(): void
    {
        $this->fakePlaces(failSecondPage: true);

        $rows = (new GooglePlacesSource('own', 7))->search('boutique', ['paged shops'], 'DE', ['Berlin'], 50);

        Http::assertSentCount(2);
        $this->assertCount(1, $rows);
        $this->assertStringStartsWith('p1-', $rows[0]['source_id']);
    }

    public function test_other_errors_still_fail(): void
    {
        Http::fake(['places.googleapis.com/*' => Http::response(['error' => ['message' => 'API key not valid']], 400)]);

        $this->expectExceptionMessage('Google 地图接口报错：API key not valid');
        (new GooglePlacesSource('bad', 7))->search('boutique', ['rings'], 'DE', ['Berlin'], 50);
    }
}
