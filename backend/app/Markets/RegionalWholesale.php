<?php

namespace App\Markets;

use App\B2B\Catalogs;
use App\LeadFinder\LeadProfiles;
use App\LeadFinder\LeadSettings;
use App\LeadFinder\RunLeadSearch;
use App\Models\Lead;
use App\Models\LeadSearch;
use App\Models\Market;
use App\Models\OutreachEnrollment;
use App\Models\OutreachSequence;
use App\Models\Store;
use App\Models\WholesaleCatalog;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Wholesale by region (地区批发): every B2B lead belongs to the country site of its country, gets the outreach
 * sequence of that region (first email written by AI in the buyer's language) and a wholesale catalog link in
 * that site's currency and prices. Each new country site can also start finding boutiques and jewelry buyers in
 * its own language.
 */
class RegionalWholesale
{
    /** Search terms for jewelry buyers (shops that could stock us), per language. */
    public const KEYWORDS = [
        'en' => ['jewelry boutique', 'fashion accessories store', 'gift shop', 'jewelry wholesale'],
        'es' => ['joyería boutique', 'tienda de accesorios', 'tienda de regalos', 'bisutería mayoreo'],
        'pt' => ['loja de bijuterias', 'loja de acessórios', 'loja de presentes', 'semijoias atacado'],
        'fr' => ['bijouterie fantaisie', 'boutique accessoires', 'boutique cadeaux', 'bijoux grossiste'],
        'de' => ['Schmuck Boutique', 'Accessoires Laden', 'Geschenkeladen', 'Modeschmuck Großhandel'],
        'it' => ['bigiotteria', 'negozio accessori moda', 'negozio regali', 'bigiotteria ingrosso'],
        'ar' => ['محل اكسسوارات', 'متجر مجوهرات', 'محل هدايا', 'اكسسوارات جملة'],
        'id' => ['toko aksesoris', 'toko perhiasan', 'toko kado', 'grosir aksesoris'],
        'th' => ['ร้านเครื่องประดับ', 'ร้านแอคเซสซอรี่', 'ร้านของขวัญ', 'เครื่องประดับขายส่ง'],
        'vi' => ['cửa hàng phụ kiện', 'cửa hàng trang sức', 'shop quà tặng', 'phụ kiện bán sỉ'],
    ];

    /** Country → its live market (null = the main site). */
    public static function marketFor(?string $country, ?Collection $markets = null): ?Market
    {
        $country = strtoupper((string) $country);
        if ($country === '') {
            return null;
        }
        $markets ??= Market::where('enabled', true)->get();

        return $markets->first(fn (Market $m) => in_array($country, array_map('strtoupper', (array) $m->countries), true));
    }

    /** The shared wholesale catalog of a site (its currency and prices), made the first time it's needed. */
    public static function catalog(?Market $market): WholesaleCatalog
    {
        return WholesaleCatalog::whereNull('lead_id')->where('market_id', $market?->id)->where('name', 'like', 'Wholesale · %')->latest('id')->first()
            ?? Catalogs::create(['name' => 'Wholesale · '.($market?->name ?? 'International'), 'market_id' => $market?->id, 'show_stock' => true]);
    }

    public static function catalogUrl(Store $store, ?string $country): string
    {
        return Catalogs::url($store, self::catalog(self::marketFor($country)));
    }

    /** The store site a buyer should see: their country's site, else the main one. */
    public static function siteUrl(Store $store, ?string $country): string
    {
        $m = self::marketFor($country);

        return $store->storefrontUrl().($m ? $m->prefix().'/' : '/');
    }

    /**
     * The region's outreach sequence: buyers from its countries are added automatically when they score
     * well (Sequencer::autoEnroll), the first email is written by AI in their language, follow-ups carry the
     * site's wholesale catalog. Made once per site; an existing one is returned as it is.
     */
    public static function sequence(Market $market): OutreachSequence
    {
        $name = '批发开发 · '.$market->name;

        return OutreachSequence::where('name', $name)->first() ?? OutreachSequence::create([
            'name' => $name, 'audience' => 'leads', 'ai_first' => true, 'status' => 'active',
            'auto' => ['enabled' => true, 'min_score' => 60, 'segments' => [], 'countries' => array_values((array) $market->countries)],
            'steps' => [
                ['delay_days' => 0, 'subject' => '', 'body' => "Hi {{first_name}},\n\nWe design fashion jewelry for boutiques like {{company}}. Would you like to see our wholesale prices?\n\n{{catalog_link}}\n\nBest,\n{{sender_name}}"],
                ['delay_days' => 4, 'subject' => 'Our wholesale catalog for {{company}}', 'body' => "Hi {{first_name}},\n\nHere is our wholesale catalog with prices in your currency and live stock. Small first orders are welcome.\n\n{{catalog_link}}\n\nShop window: {{site_link}}\n\n{{sender_name}}"],
                ['delay_days' => 10, 'subject' => '', 'body' => "Hi {{first_name}},\n\nLast note from me: if new jewelry styles for {{company}} are of interest now or later, just reply and I'll send samples info.\n\n{{sender_name}}"],
            ],
        ]);
    }

    /** Start a jewelry-buyer search in the site's main country (Google Maps with a key, else the web or OpenStreetMap). */
    public static function startSearch(Store $store, Market $market): ?LeadSearch
    {
        $country = strtoupper((string) (((array) $market->countries)[0] ?? ''));
        $profile = LeadProfiles::countries()[$country] ?? null;
        if (! $profile || LeadSearch::whereIn('status', ['queued', 'running'])->count() >= 3) {
            return null;
        }
        $lang = $profile['lang'] ?? 'en';
        $keywords = self::KEYWORDS[$lang] ?? self::KEYWORDS['en'];
        $source = match (true) {
            (bool) LeadSettings::googleKey($store) => 'google',
            LeadSettings::serpReady($store) => 'web',
            default => 'osm',
        };
        $cities = array_slice((array) ($profile['cities'] ?? []), 0, 3);
        $search = LeadSearch::create([
            'name' => $profile['zh'].' · 饰品批发客户'.($cities ? ' · '.implode('、', $cities) : ''),
            'industry' => 'jewelry', 'keywords' => $keywords, 'country' => $country, 'cities' => $cities,
            'source' => $source, 'channels' => $source === 'web' ? ['web', 'instagram'] : null, 'status' => 'queued', 'repeat_daily' => false,
        ]);
        RunLeadSearch::dispatch($search->id, 60);

        return $search;
    }

    /**
     * Leads, outreach and wholesale results per site (main site = market_id null).
     *
     * @return array<int, array{market_id: ?int, name: string, countries: string[], leads: int, top_leads: int, in_sequence: int, replied: int, catalog_url: string}>
     */
    public static function overview(Store $store): array
    {
        $markets = Market::orderBy('position')->get();
        $leads = Lead::query()->selectRaw('country, COUNT(*) as n, SUM(CASE WHEN score >= 70 THEN 1 ELSE 0 END) as top')->groupBy('country')->get()->keyBy('country');
        $enroll = OutreachEnrollment::query()->whereNotNull('lead_id')->selectRaw("country, COUNT(*) as n, SUM(CASE WHEN status = 'replied' THEN 1 ELSE 0 END) as replied")
            ->groupBy('country')->get()->keyBy('country');
        $rows = [];
        $assigned = [];
        foreach ($markets as $m) {
            $cs = array_map('strtoupper', (array) $m->countries);
            $assigned = [...$assigned, ...$cs];
            $rows[] = self::row($store, $m, $cs, $leads, $enroll);
        }
        $rest = $leads->keys()->filter(fn ($c) => $c && ! in_array(strtoupper($c), $assigned, true))->values()->all();
        $rows[] = self::row($store, null, $rest, $leads, $enroll);

        return $rows;
    }

    private static function row(Store $store, ?Market $m, array $countries, Collection $leads, Collection $enroll): array
    {
        $sum = fn (Collection $c, string $f) => (int) collect($countries)->sum(fn ($k) => (int) ($c->get($k)?->{$f} ?? 0));

        return [
            'market_id' => $m?->id, 'name' => $m?->name ?? '其他国家（主站点）', 'currency' => $m?->currency ?? $store->baseCurrency(), 'countries' => $countries,
            'leads' => $sum($leads, 'n'), 'top_leads' => $sum($leads, 'top'), 'in_sequence' => $sum($enroll, 'n'), 'replied' => $sum($enroll, 'replied'),
            'sequence_id' => $m ? OutreachSequence::where('name', '批发开发 · '.$m->name)->value('id') : null,
            'catalog_url' => Catalogs::url($store, self::catalog($m)),
        ];
    }

    /** Placeholders for outreach emails: {{catalog_link}} and {{site_link}} for the buyer's country. */
    public static function variables(Store $store, ?string $country): array
    {
        return [
            '{{catalog_link}}' => Str::of(self::catalogUrl($store, $country))->toString(),
            '{{site_link}}' => self::siteUrl($store, $country),
        ];
    }
}
