<?php

namespace App\Markets;

use App\Currency\ExchangeRates;
use App\Models\Market;
use App\Models\MarketProductExclusion;
use App\Models\Product;
use App\Models\ProductMarketFit;
use App\Models\Store;
use App\Themes\AutoDesigner;
use App\Themes\MarketThemes;
use App\Themes\ThemeService;
use Illuminate\Support\Str;
use Throwable;

/**
 * One-click global sites (全球站点一键开通): the merchant ticks regions, and each country site is made with
 * its currency, languages, regional preset (price endings, duties, cash on delivery, store texts), a design in
 * the region's style, and only the products that suit it. Countries that already belong to a market are left
 * as they are. Runs on the queue (SetupGlobalSites); progress is kept in stores.settings['global_sites'].
 */
class GlobalSites
{
    /** region => [label, sites]; each site: name shoppers see, URL handle, countries, currency, languages (first = default), preset */
    public const REGIONS = [
        'us' => ['北美', [
            ['name' => 'United States', 'handle' => 'us', 'countries' => ['US'], 'currency' => 'USD', 'locales' => ['en', 'es'], 'preset' => 'us'],
            ['name' => 'Canada', 'handle' => 'ca', 'countries' => ['CA'], 'currency' => 'CAD', 'locales' => ['en', 'fr'], 'preset' => 'us'],
        ]],
        'eu' => ['欧洲', [
            ['name' => 'Europe', 'handle' => 'eu', 'countries' => ['DE', 'FR', 'IT', 'ES', 'NL', 'BE', 'AT', 'PT', 'IE', 'FI', 'LU', 'GR'], 'currency' => 'EUR', 'locales' => ['en', 'de', 'fr', 'es', 'it'], 'preset' => 'eu'],
            ['name' => 'United Kingdom', 'handle' => 'uk', 'countries' => ['GB'], 'currency' => 'GBP', 'locales' => ['en'], 'preset' => 'eu'],
        ]],
        'sea' => ['东南亚', [
            ['name' => 'Singapore', 'handle' => 'sg', 'countries' => ['SG'], 'currency' => 'SGD', 'locales' => ['en'], 'preset' => 'sea'],
            ['name' => 'Malaysia', 'handle' => 'my', 'countries' => ['MY'], 'currency' => 'MYR', 'locales' => ['en'], 'preset' => 'sea'],
            ['name' => 'ประเทศไทย', 'handle' => 'th', 'countries' => ['TH'], 'currency' => 'THB', 'locales' => ['th', 'en'], 'preset' => 'sea'],
            ['name' => 'Indonesia', 'handle' => 'id', 'countries' => ['ID'], 'currency' => 'IDR', 'locales' => ['id', 'en'], 'preset' => 'sea', 'rounding' => '1000'],
            ['name' => 'Việt Nam', 'handle' => 'vn', 'countries' => ['VN'], 'currency' => 'VND', 'locales' => ['vi', 'en'], 'preset' => 'sea', 'rounding' => '1000'],
            ['name' => 'Philippines', 'handle' => 'ph', 'countries' => ['PH'], 'currency' => 'PHP', 'locales' => ['en'], 'preset' => 'sea'],
        ]],
        'me' => ['中东', [
            ['name' => 'الإمارات', 'handle' => 'ae', 'countries' => ['AE', 'QA', 'KW', 'BH', 'OM'], 'currency' => 'AED', 'locales' => ['ar', 'en'], 'preset' => 'me'],
            ['name' => 'السعودية', 'handle' => 'sa', 'countries' => ['SA'], 'currency' => 'SAR', 'locales' => ['ar', 'en'], 'preset' => 'me'],
        ]],
        'latam' => ['拉美', [
            ['name' => 'México', 'handle' => 'mx', 'countries' => ['MX'], 'currency' => 'MXN', 'locales' => ['es'], 'preset' => 'latam'],
            ['name' => 'Brasil', 'handle' => 'br', 'countries' => ['BR'], 'currency' => 'BRL', 'locales' => ['pt'], 'preset' => 'latam'],
        ]],
    ];

    public function __construct(private ExchangeRates $rates, private ThemeService $themes, private MarketThemes $marketThemes, private AutoDesigner $designer, private MarketFit $fit) {}

    /** The catalog for the admin, with what this store already has. */
    public static function catalog(): array
    {
        $taken = Market::get(['id', 'name', 'countries'])->flatMap(fn ($m) => array_fill_keys((array) $m->countries, $m->name));

        return collect(self::REGIONS)->map(fn ($r, $key) => ['key' => $key, 'name' => $r[0], 'sites' => array_map(fn ($s) => [
            'name' => $s['name'], 'handle' => $s['handle'], 'countries' => $s['countries'], 'currency' => $s['currency'], 'languages' => $s['locales'],
            'exists' => collect($s['countries'])->every(fn ($c) => $taken->has($c)),
        ], $r[1])])->values()->all();
    }

    public static function status(Store $store): array
    {
        return (array) ($store->fresh()->settings['global_sites'] ?? ['status' => 'idle']);
    }

    public static function setStatus(Store $store, array $patch): void
    {
        $store->refresh();
        $settings = $store->settings ?? [];
        $settings['global_sites'] = [...(array) ($settings['global_sites'] ?? []), ...$patch];
        $store->settings = $settings;
        $store->save();
    }

    private function log(Store $store, string $line): void
    {
        $s = self::status($store);
        self::setStatus($store, ['log' => array_slice([...(array) ($s['log'] ?? []), now()->format('H:i:s').' '.$line], -80)]);
    }

    /**
     * Make the sites of the chosen regions. Options: design (make each site's design), publish (put it live),
     * hide_unfit (don't sell products that don't suit a market).
     *
     * @return Market[] the markets made
     */
    public function setup(Store $store, array $regions, array $options): array
    {
        if (! $this->rates->all() || count($this->rates->all()) < 3) {
            rescue(fn () => $this->rates->refresh(), null, false);
        }
        $made = [];
        $taken = Market::get(['countries'])->flatMap(fn ($m) => (array) $m->countries)->flip();
        $handles = Market::pluck('handle')->flip();
        foreach ($regions as $region) {
            foreach (self::REGIONS[$region][1] ?? [] as $site) {
                $countries = array_values(array_filter($site['countries'], fn ($c) => ! $taken->has($c)));
                if (! $countries) {
                    $this->log($store, "「{$site['name']}」已经有站点，跳过");

                    continue;
                }
                try {
                    $made[] = $market = $this->site($store, $site, $countries, $handles->has($site['handle']) ? $site['handle'].Str::lower(Str::random(2)) : $site['handle']);
                    foreach ($countries as $c) {
                        $taken->put($c, true);
                    }
                    $this->log($store, "已建「{$market->name}」：{$market->currency}，语言 ".implode('/', $market->languages()).($market->enabled ? '' : '（缺少汇率，暂未上线）'));
                } catch (Throwable $e) {
                    report($e);
                    $this->log($store, "「{$site['name']}」失败：".Str::limit($e->getMessage(), 150));
                }
            }
        }
        if (! $made) {
            return [];
        }
        // Products: score every product for every market, then keep unfit ones off each new site
        self::setStatus($store, ['step' => 'products']);
        $this->fit->scoreAll($store);
        if ($options['hide_unfit'] ?? true) {
            foreach ($made as $m) {
                $off = ProductMarketFit::where('market_id', $m->id)->where('score', '<', MarketFit::DEFAULT_MIN)->pluck('product_id');
                foreach ($off as $pid) {
                    MarketProductExclusion::firstOrCreate(['market_id' => $m->id, 'product_id' => $pid]);
                }
                $sold = Product::where('status', 'active')->count() - $off->count();
                $this->log($store, "「{$m->name}」上架 {$sold} 个商品，{$off->count()} 个不适合当地的不卖");
            }
        }

        // Wholesale: each site gets its own outreach sequence, and starts finding buyers in its language
        if ($options['wholesale'] ?? true) {
            self::setStatus($store, ['step' => 'wholesale']);
            foreach ($made as $m) {
                RegionalWholesale::sequence($m);
                RegionalWholesale::catalog($m);
                $search = rescue(fn () => RegionalWholesale::startSearch($store, $m), null);
                $this->log($store, "「{$m->name}」批发：开发信序列已建好".($search ? '，开始寻找当地饰品店和批发商' : '（寻找客户排队中，可在获客雷达里手动开始）'));
            }
        }

        // Design in the region's style
        if ($options['design'] ?? true) {
            self::setStatus($store, ['step' => 'design']);
            $row = $this->themes->ensureLive($store);
            foreach ($made as $m) {
                try {
                    $r = $this->designer->generate($store, $row, $m);
                    if ($options['publish'] ?? true) {
                        $this->marketThemes->publish($row, $m);
                    }
                    $this->log($store, "「{$m->name}」装修：".AutoDesigner::regionName($r['region']).(($options['publish'] ?? true) ? '，已上线' : '，已存为草稿'));
                } catch (Throwable $e) {
                    report($e);
                    $this->log($store, "「{$m->name}」装修失败：".Str::limit($e->getMessage(), 150));
                }
            }
        }

        return $made;
    }

    /** One country site, with its regional preset applied (also onto its store design's texts). */
    private function site(Store $store, array $site, array $countries, string $handle): Market
    {
        $preset = Presets::ALL[$site['preset']];
        $market = new Market([
            'name' => $site['name'], 'handle' => $handle, 'countries' => $countries, 'currency' => $site['currency'],
            'default_locale' => $site['locales'][0], 'locales' => $site['locales'], 'price_adjustment' => 0,
            'rounding' => $site['rounding'] ?? $preset['rounding'], 'enabled' => false, 'position' => (int) Market::max('position') + 1,
        ]);
        $market->forceFill(['settings' => Presets::settingsFor($site['preset'], [])]);
        $market->setRelation('store', $store);
        $market->enabled = $market->rate($store) !== null;   // no rate yet: made, but not live until rates arrive
        $market->save();
        $live = $this->themes->ensureLive($store);
        $this->marketThemes->setLive($live, $market, Presets::themeTexts($site['preset'], $market->default_locale));

        return $market;
    }
}
