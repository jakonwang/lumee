<?php

namespace App\Storefront;

use App\Models\Market;
use App\Models\ShippingZone;
use App\Models\Store;
use App\Returns\Returns;
use App\Support\Money;

/**
 * The parts of a product page's schema.org Offer that Google uses for free product listings: condition, shipping
 * (cost and delivery time to the countries the store sells to) and the return policy, from the store's own shipping
 * zones and return settings. https://developers.google.com/search/docs/appearance/structured-data/merchant-listing
 */
class ProductSchema
{
    /** Business days to get an order out, and in transit, when a rate doesn't say */
    public const HANDLING = [0, 3];

    public const TRANSIT = [7, 12];

    private ?array $countries = null;

    private ?array $zones = null;

    public function __construct(private Store $store) {}

    /** Offer fields for one price (minor units, store currency): free shipping thresholds depend on it */
    public function offerExtras(int $price, int $grams = 0): array
    {
        return array_filter([
            'itemCondition' => 'https://schema.org/NewCondition',
            'shippingDetails' => $this->shipping($price, $grams),
            'hasMerchantReturnPolicy' => $this->returns(),
        ]);
    }

    /** Up to 10 countries: the markets' countries, else the countries of the shipping zones, else the US */
    private function countries(): array
    {
        if ($this->countries !== null) {
            return $this->countries;
        }
        // The same lists the page already loaded (hreflang, delivery estimate): no extra queries
        $list = \App\Markets\Storefront::markets($this->store)->flatMap(fn ($m) => (array) $m->countries);
        if ($list->isEmpty()) {
            $list = ShippingZone::forRequest()->flatMap(fn ($z) => (array) $z->countries);
        }

        return $this->countries = $list->map(fn ($c) => strtoupper((string) $c))->filter(fn ($c) => preg_match('/^[A-Z]{2}$/', $c))
            ->unique()->take(10)->values()->all() ?: ['US'];
    }

    private function shipping(int $price, int $grams): ?array
    {
        $this->zones ??= ShippingZone::forRequest()->all();
        $out = [];
        foreach ($this->countries() as $country) {
            $zone = collect($this->zones)->first(fn ($z) => in_array($country, array_map('strtoupper', (array) $z->countries), true))
                ?? collect($this->zones)->first(fn ($z) => $z->isRestOfWorld());
            $rate = $zone?->rates->filter(fn ($r) => $r->appliesTo($price, $grams))->sortBy(fn ($r) => (int) $r->price)->first();
            if (! $rate) {
                continue;   // not shipped there: say nothing rather than something wrong
            }
            $transit = $rate->transit_min_days && $rate->transit_max_days ? [(int) $rate->transit_min_days, (int) $rate->transit_max_days] : self::TRANSIT;
            $out[] = [
                '@type' => 'OfferShippingDetails',
                'shippingRate' => ['@type' => 'MonetaryAmount', 'value' => Money::format((int) $rate->price), 'currency' => $this->store->currency],
                'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => $country],
                'deliveryTime' => [
                    '@type' => 'ShippingDeliveryTime',
                    'handlingTime' => ['@type' => 'QuantitativeValue', 'minValue' => self::HANDLING[0], 'maxValue' => self::HANDLING[1], 'unitCode' => 'DAY'],
                    'transitTime' => ['@type' => 'QuantitativeValue', 'minValue' => $transit[0], 'maxValue' => $transit[1], 'unitCode' => 'DAY'],
                ],
            ];
        }

        return $out ?: null;
    }

    private function returns(): array
    {
        $r = Returns::settings($this->store);
        $policy = ['@type' => 'MerchantReturnPolicy', 'applicableCountry' => $this->countries()];

        return $r['enabled']
            ? [...$policy, 'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow', 'merchantReturnDays' => (int) $r['window_days'],
                'returnMethod' => 'https://schema.org/ReturnByMail']
            : [...$policy, 'returnPolicyCategory' => 'https://schema.org/MerchantReturnNotPermitted'];
    }
}
