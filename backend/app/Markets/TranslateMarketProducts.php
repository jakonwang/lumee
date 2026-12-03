<?php

namespace App\Markets;

use App\Collect\CollectAi;
use App\Content\ContentAi;
use App\Content\ContentVersions;
use App\I18n\Localization;
use App\Models\Market;
use App\Models\MarketProductExclusion;
use App\Models\Product;
use App\Models\Store;
use App\Models\Translation;
use App\Tenancy\CurrentStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Queue job: product titles, descriptions and SEO in each country site's languages, written by AI in the
 * brand's voice (ContentAi), for the products that site sells. A batch per run; the job queues itself again
 * until every product is done, so a big catalog never blocks the queue. Existing translations are kept.
 */
class TranslateMarketProducts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const BATCH = 10;

    public const MAX_RUNS = 300;   // safety stop: 3,000 product-languages per setup

    public int $tries = 1;

    public int $timeout = 1200;

    public function __construct(public int $storeId, public int $run = 1)
    {
        $this->onQueue(\App\Support\Queues::SLOW);   // long work: its own worker
    }

    public function handle(CurrentStore $current, ContentAi $ai, ContentVersions $versions): void
    {
        $store = Store::find($this->storeId);
        if (! $store || ! CollectAi::ready($store)) {
            return;
        }
        $current->set($store);
        try {
            $todo = self::todo($store, self::BATCH);
            $done = 0;
            $failed = 0;
            foreach ($todo as [$product, $locale]) {
                try {
                    $s = $ai->suggest($store, $product, $locale);
                    $versions->apply($product, $locale, ['title' => $s['title'], 'description' => $s['description'],
                        'seo_title' => $s['seo_title'], 'seo_description' => $s['seo_description']], 'before_ai');
                    $done++;
                } catch (Throwable $e) {
                    $failed++;
                    report($e);
                    if ($failed >= 3) {
                        break;   // the AI account has a problem: stop, keep what's done
                    }
                }
            }
            $left = count(self::todo($store, 1000));
            $status = GlobalSites::status($store);
            GlobalSites::setStatus($store, ['translated' => (int) ($status['translated'] ?? 0) + $done, 'translate_left' => $left,
                'translating' => $left > 0 && $failed < 3 && $this->run < self::MAX_RUNS]);
            if ($left > 0 && $failed < 3 && $this->run < self::MAX_RUNS) {
                self::dispatch($store->id, $this->run + 1)->delay(now()->addSeconds(5));
            }
            \App\Storefront\PageCache::bump($store->id);
        } finally {
            $current->set(null);
        }
    }

    /**
     * [product, locale] pairs still missing a translation: each live site's languages (other than the store's
     * default), for active products that site sells; newest products first.
     *
     * @return array<int, array{0: Product, 1: string}>
     */
    public static function todo(Store $store, int $limit): array
    {
        $default = Localization::storeDefault($store);
        $out = [];
        foreach (Market::where('enabled', true)->get() as $m) {
            $excluded = MarketProductExclusion::where('market_id', $m->id)->pluck('product_id');
            foreach (array_diff($m->languages(), [$default]) as $locale) {
                $have = Translation::where('type', 'product')->where('locale', $locale)->pluck('resource_id');
                $products = Product::where('status', 'active')->whereNotIn('id', $excluded)->whereNotIn('id', $have)->latest('id')->limit($limit)->get();
                foreach ($products as $p) {
                    $key = $p->id.':'.$locale;
                    $out[$key] ??= [$p, $locale];
                    if (count($out) >= $limit) {
                        return array_values($out);
                    }
                }
            }
        }

        return array_values($out);
    }
}
