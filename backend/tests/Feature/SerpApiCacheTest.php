<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Research\SerpApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Each SerpApi search is billed: the same search within a few days comes from the cache. */
class SerpApiCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_same_search_is_paid_for_once(): void
    {
        $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        Http::fake(['serpapi.com/*' => Http::response(['organic_results' => [['title' => 'Pearl shop']]])]);
        $api = new SerpApi(Store::first(), 'secret-key');

        $this->assertSame('Pearl shop', $api->google('pearl necklace wholesale', 'US', 'en')['organic_results'][0]['title']);
        $api->google('pearl necklace wholesale', 'US', 'en');
        Http::assertSentCount(1);

        $api->google('silver rings wholesale', 'US', 'en');   // another search
        Http::assertSentCount(2);

        $this->travel(SerpApi::CACHE_DAYS['google'] + 1)->days();   // stale: asked again
        $api->google('pearl necklace wholesale', 'US', 'en');
        Http::assertSentCount(3);
    }
}
