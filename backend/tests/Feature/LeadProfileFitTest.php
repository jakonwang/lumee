<?php

namespace Tests\Feature;

use App\LeadFinder\LeadProfiles;
use App\LeadFinder\LeadScorer;
use App\LeadFinder\LeadSettings;
use App\Models\Lead;
use App\Models\LeadSearch;
use App\Models\Store;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A jewelry store's lead searches look for boutiques and jewelry buyers, never phone repair shops. */
class LeadProfileFitTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    public function test_the_default_profile_follows_what_the_store_sells(): void
    {
        $store = Store::findOrFail($this->a['store_id']);
        $this->assertSame('jewelry', LeadSettings::industry($store));   // empty catalog: the platform's jewelry preset

        foreach (['Pearl Drop Earrings', 'Gold Huggie Hoops', 'Freshwater Pearl Necklace'] as $title) {
            $this->as()->postJson('/api/admin/products', ['title' => $title, 'status' => 'active', 'price' => 30, 'inventory' => 5])->assertCreated();
        }
        $this->assertSame('jewelry', LeadSettings::industry($store->fresh()));
        $this->as()->getJson('/api/admin/lead-finder/meta')->assertOk()->assertJsonPath('default_industry', 'jewelry')
            ->assertJsonPath('profiles.0.key', 'jewelry');
        $this->assertContains('jewelry boutique', LeadProfiles::keywordsFor('jewelry', 'US'));
        $this->assertContains('bisutería mayoreo', LeadProfiles::keywordsFor('jewelry', 'MX'));
    }

    public function test_phone_and_repair_shops_are_off_topic_for_jewelry(): void
    {
        $this->assertTrue(LeadProfiles::offTopic('jewelry', 'iFix Cell Phone Repair'));
        $this->assertTrue(LeadProfiles::offTopic('jewelry', 'Accesorios Lupita', 'mobile_phone_accessories'));
        $this->assertTrue(LeadProfiles::offTopic('jewelry', 'Reparación de Celulares Centro'));
        $this->assertTrue(LeadProfiles::offTopic('jewelry', 'GSM Shop Berlin'));
        $this->assertFalse(LeadProfiles::offTopic('jewelry', 'Luna Jewelry Boutique', 'jewelry'));
        $this->assertFalse(LeadProfiles::offTopic('jewelry', 'Bisutería Fina Rosa', 'fashion_accessories'));
        $this->assertFalse(LeadProfiles::offTopic('jewelry', 'Petals Gift Shop', 'gift'));
        // Phone presets keep their repair shops
        $this->assertFalse(LeadProfiles::offTopic('phone_film', 'iFix Cell Phone Repair'));
    }

    public function test_a_boutique_outscores_a_phone_shop_on_a_jewelry_search(): void
    {
        app(CurrentStore::class)->set(Store::findOrFail($this->a['store_id']));
        $search = LeadSearch::create(['name' => 's', 'industry' => 'jewelry', 'keywords' => ['jewelry boutique'], 'country' => 'US', 'cities' => [], 'source' => 'osm', 'status' => 'done']);
        $lead = fn (string $name, string $category, string $summary) => Lead::create(['name' => $name, 'category' => $category, 'summary' => $summary, 'source' => 'osm',
            'source_id' => uniqid(), 'lead_search_id' => $search->id, 'country' => 'US', 'website' => 'https://example.com', 'phone' => '+1 555 0100']);
        $boutique = $lead('Luna Boutique', 'jewelry', 'Handpicked earrings, necklaces and gifts');
        $phones = $lead('Wireless Plus', 'mobile phone', 'Cell phone repair and accessories');

        $scorer = new LeadScorer;
        $this->assertGreaterThan($scorer->score($phones)['score'] + 20, $scorer->score($boutique)['score']);
    }
}
