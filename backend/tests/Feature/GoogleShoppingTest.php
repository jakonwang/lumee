<?php

namespace Tests\Feature;

use App\Content\BrandKit;
use App\Models\Store;
use App\Storefront\GoogleAttributes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** What Google Merchant Center and free listings ask for: jewelry attributes in the feed, shipping and returns on the page. */
class GoogleShoppingTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function product(array $data): array
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json'])
            ->postJson('/api/admin/products', ['inventory' => 20, 'status' => 'active', ...$data])->assertCreated()->json('data');
    }

    public function test_jewelry_categories_and_colors_are_read_from_type_title_and_options(): void
    {
        $this->assertSame(194, GoogleAttributes::category('Earrings', 'Pearl Huggies'));
        $this->assertSame(194, GoogleAttributes::category(null, 'Gold Earring Stack'));            // "earring" is not a ring
        $this->assertSame(200, GoogleAttributes::category(null, 'Stackable Silver Ring'));
        $this->assertSame(196, GoogleAttributes::category(null, '925 Silver Pendant with Garnet'));
        $this->assertSame(191, GoogleAttributes::category('手链', 'Charm'));
        $this->assertNull(GoogleAttributes::category('Scarves', 'Silk Scarf'));                    // not jewelry: nothing sent
        $this->assertSame('Rose Gold', GoogleAttributes::color(['Color' => 'Rose Gold'], 'Hoops'));
        $this->assertSame('Silver', GoogleAttributes::color([], '925 Silver Hoops'));
        $this->assertNull(GoogleAttributes::color(['Size' => '7'], 'Hoops'));
    }

    public function test_the_feed_and_the_product_page_carry_what_google_asks_for(): void
    {
        BrandKit::for(Store::find($this->a['store_id']))->save(['audience' => 'Women 25–40 who stack everyday jewelry']);
        $p = $this->product(['title' => 'Freshwater Pearl Huggie Earrings in Gold', 'product_type' => 'Earrings', 'price' => 40,
            'description' => '<p>Everyday pearls.</p><ul><li>Material: 925 silver</li></ul>']);

        $xml = simplexml_load_string($this->get(self::HOST.'/feeds/google.xml')->assertOk()->getContent());
        $g = $xml->channel->item[0]->children('http://base.google.com/ns/1.0');
        $this->assertSame('194', (string) $g->google_product_category);
        $this->assertSame(['adult', 'female', 'Gold'], [(string) $g->age_group, (string) $g->gender, (string) $g->color]);
        $this->assertSame('Everyday pearls. Material: 925 silver', (string) $g->description);   // no "pearls.Material"
        // Shipping per country, as on the page: Merchant Center holds items back for "missing shipping information" without it
        $ship = $g->shipping[0]->children('http://base.google.com/ns/1.0');
        $this->assertSame(['US', '9.90 USD', '0', '3', '7', '12'], [(string) $ship->country, (string) $ship->price,
            (string) $ship->min_handling_time, (string) $ship->max_handling_time, (string) $ship->min_transit_time, (string) $ship->max_transit_time]);

        // The page's structured data: condition, shipping to the US (the $9.90 standard rate under $99) and 30-day returns
        $html = $this->get(self::HOST.'/products/'.$p['handle'])->assertOk()->getContent();
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
        $offer = json_decode(html_entity_decode($m[1]), true)['offers'][0];
        $this->assertSame('https://schema.org/NewCondition', $offer['itemCondition']);
        $ship = $offer['shippingDetails'][0];
        $this->assertSame(['9.90', 'USD', 'US'], [$ship['shippingRate']['value'], $ship['shippingRate']['currency'], $ship['shippingDestination']['addressCountry']]);
        $this->assertSame([7, 12], [$ship['deliveryTime']['transitTime']['minValue'], $ship['deliveryTime']['transitTime']['maxValue']]);
        $this->assertSame(30, $offer['hasMerchantReturnPolicy']['merchantReturnDays']);
        $this->assertSame('https://schema.org/MerchantReturnFiniteReturnWindow', $offer['hasMerchantReturnPolicy']['returnPolicyCategory']);

        // Over $99 the free standard rate applies
        $big = $this->product(['title' => 'Gold Necklace Set', 'price' => 120]);
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $this->get(self::HOST.'/products/'.$big['handle'])->getContent(), $m);
        $this->assertSame('0.00', json_decode(html_entity_decode($m[1]), true)['offers'][0]['shippingDetails'][0]['shippingRate']['value']);
        $items = simplexml_load_string($this->get(self::HOST.'/feeds/google.xml')->getContent())->channel->item;
        $this->assertSame('0.00 USD', (string) $items[1]->children('http://base.google.com/ns/1.0')->shipping->children('http://base.google.com/ns/1.0')->price);
    }
}
