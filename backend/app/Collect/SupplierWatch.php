<?php

namespace App\Collect;

use App\Currency\ExchangeRates;
use App\Models\OperatorTask;
use App\Models\Product;
use App\Models\ProductSource;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Operator\OperatorSettings;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Supplier watch (供应商监控): re-reads the supplier page of every product on sale, oldest check first, so the store
 * never keeps selling what it can't buy or sells at a loss:
 *
 *   page gone (404 / 410)                     → product back to draft, high-priority to-do
 *   cost went up, margin now under the floor  → product back to draft, to-do with the new cost
 *   cost changed otherwise                    → variant cost updated (the profit ledger stays true)
 *   site refuses servers (403 / 429 …)        → "blocked": nothing changes, checked again later
 *   1688 / AliExpress / Temu / SHEIN pages    → read by the browser extension instead (nextForExtension / fromExtension):
 *                                               its autopilot opens the page like a shopper and sends what it saw
 *
 * Runs with the store as the current store.
 */
class SupplierWatch
{
    /** Sites that refuse servers: their pages are read by the browser extension, not here */
    public const EXTENSION_ONLY = ['1688', 'aliexpress', 'temu', 'shein', 'taobao', 'alibaba'];

    public const PER_RUN = 40;

    public const EVERY_DAYS = 3;

    public function __construct(private Collector $collector) {}

    /** @return array{checked: int, ok: int, price_up: int, gone: int, blocked: int, extension: int, cost_updated: int} */
    public function run(Store $store, int $limit = self::PER_RUN): array
    {
        $out = ['checked' => 0, 'ok' => 0, 'price_up' => 0, 'gone' => 0, 'blocked' => 0, 'extension' => 0, 'cost_updated' => 0];
        // Pages the browser extension reads are left to it (and must not crowd out the rest)
        $sources = $this->due()->whereNotIn('platform', self::EXTENSION_ONLY)->limit($limit * 3)->get()
            ->reject(fn (ProductSource $s) => self::extensionOnly($s))->take($limit);
        foreach ($sources as $s) {
            $r = $this->check($store, $s);
            $out['checked']++;
            $out[$r['status']]++;
            $out['cost_updated'] += $r['cost_updated'];
        }

        return $out;
    }

    /** Products on sale whose supplier page is due a check (never checked first, then the oldest) */
    private function due(): \Illuminate\Database\Eloquent\Builder
    {
        return ProductSource::whereHas('product', fn ($q) => $q->where('status', 'active'))
            ->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<', now()->subDays(self::EVERY_DAYS)))
            ->orderByRaw('checked_at IS NOT NULL')->orderBy('checked_at');
    }

    public static function extensionOnly(ProductSource $s): bool
    {
        return in_array(mb_strtolower((string) $s->platform), self::EXTENSION_ONLY, true) || self::extensionHost($s->url);
    }

    /**
     * The next page for the browser extension to read, claimed so two browsers don't take the same one (a claim the
     * extension never reports back on is free again after CLAIM_MINUTES).
     */
    public function nextForExtension(): ?ProductSource
    {
        $s = $this->due()->limit(200)->get()->first(fn (ProductSource $s) => self::extensionOnly($s));
        $s?->forceFill(['checked_at' => now()->subDays(self::EVERY_DAYS)->addMinutes(self::CLAIM_MINUTES), 'check_status' => 'checking'])->save();

        return $s;
    }

    public const CLAIM_MINUTES = 30;

    /**
     * What the extension saw on the supplier page: product data ($d, normalized like a collected item), or that the
     * page says the product is gone / sold out, or that it couldn't read the page (captcha, login, no product).
     *
     * @return array{status: string, cost_updated: int}
     */
    public function fromExtension(Store $store, ProductSource $s, ?array $d, ?string $gone, ?string $error): array
    {
        if ($gone !== null) {
            return $this->gone($s, $gone);
        }
        if (! $d) {
            return $this->mark($s, 'blocked', $error ?: __('插件没有读到商品数据'));
        }

        return $this->evaluate($store, $s, $d);
    }

    /** @return array{status: string, cost_updated: int} */
    public function check(Store $store, ProductSource $s): array
    {
        if (self::extensionOnly($s)) {
            return $this->mark($s, 'extension', __('这个网站只能用浏览器插件读取'));
        }
        try {
            $r = $this->collector->product($s->url, $s->currency ?: $store->baseCurrency());
        } catch (RuntimeException $e) {
            if (preg_match('/HTTP (404|410)\b/', $e->getMessage())) {
                return $this->gone($s, $e->getMessage());
            }

            return $this->mark($s, 'blocked', $e->getMessage());   // protection, timeouts, no product data: try again next time
        } catch (Throwable $e) {
            report($e);

            return $this->mark($s, 'blocked', $e->getMessage());
        }

        return $this->evaluate($store, $s, $r['data']);
    }

    private function mark(ProductSource $s, string $status, ?string $note = null, int $updated = 0): array
    {
        $s->forceFill(['checked_at' => now(), 'check_status' => $status, 'check_note' => $note ? mb_substr($note, 0, 300) : null])->save();

        return ['status' => $status, 'cost_updated' => $updated];
    }

    private function gone(ProductSource $s, string $why): array
    {
        $this->retire(Product::find($s->product_id), __('供应商页面已经不存在（:m），这个商品可能已经下架', ['m' => mb_substr($why, 0, 120)]), $s->url);

        return $this->mark($s, 'gone', $why);
    }

    /** New supplier cost per variant (store currency): costs kept true, and a margin under the floor pauses the product */
    private function evaluate(Store $store, ProductSource $s, array $d): array
    {
        $product = Product::find($s->product_id);
        $mark = fn (string $status, ?string $note = null, int $updated = 0) => $this->mark($s, $status, $note, $updated);
        $rate = app(ExchangeRates::class)->rate($d['currency'] ?? ($s->currency ?: $store->baseCurrency()), $store->baseCurrency());
        if ($rate === null) {
            return $mark('blocked', __('没有汇率，无法换算成本'));
        }
        $floor = (int) (OperatorSettings::get($store)['limits']['min_margin_pct'] ?? 40);
        $updated = 0;
        $worst = null;
        foreach ($product->variants()->get() as $v) {
            $src = collect($d['variants'] ?? [])->first(fn ($x) => ($x['options'] ?? []) == ($v->options ?? [])) ?? (count($d['variants'] ?? []) === 1 ? $d['variants'][0] : null);
            if (! $src || (int) ($src['cost'] ?? 0) <= 0) {
                continue;
            }
            $cost = (int) round((int) $src['cost'] * $rate);
            $price = (int) $v->getAttributes()['price'];
            if ($v->cost !== null && (int) $v->cost !== $cost) {
                ProductVariant::whereKey($v->id)->update(['cost' => $cost]);
                $updated++;
            }
            $margin = $price > 0 ? ($price - $cost) / $price * 100 : 0;
            if ($margin < $floor && ($worst === null || $margin < $worst['margin'])) {
                $worst = ['margin' => round($margin, 1), 'cost' => $cost, 'price' => $price, 'variant' => $v->title];
            }
        }
        if ($worst) {
            $this->retire($product, __('供应商涨价：成本 :c，售价 :p，毛利只剩 :m%（底线 :f%）。调高售价后再上架，或者换供应商', [
                'c' => number_format($worst['cost'] / 100, 2), 'p' => number_format($worst['price'] / 100, 2), 'm' => $worst['margin'], 'f' => $floor]), $s->url);

            return $mark('price_up', __('毛利 :m%', ['m' => $worst['margin']]), $updated);
        }

        return $mark('ok', $updated ? __('成本已更新 :n 个规格', ['n' => $updated]) : null, $updated);
    }

    /** Back to draft (never deleted) with a to-do saying why; the merchant decides what to do */
    private function retire(Product $product, string $why, string $url): void
    {
        if ($product->status === 'active') {
            Product::whereKey($product->id)->update(['status' => 'draft']);
        }
        $exists = OperatorTask::where('status', 'open')->where('subject_type', 'product')->where('subject_id', $product->id)
            ->where('title', 'like', '%'.__('供应商').'%')->exists();
        if (! $exists) {
            OperatorTask::create(['area' => 'suppliers', 'priority' => 'high', 'subject_type' => 'product', 'subject_id' => $product->id,
                'title' => mb_substr(__('供应商有变化，已暂停销售：:t', ['t' => $product->title]), 0, 200),
                'body' => $why."\n".$url]);
        }
    }

    private static function extensionHost(string $url): bool
    {
        $host = mb_strtolower((string) parse_url($url, PHP_URL_HOST));

        return (bool) preg_match('/(^|\.)(1688|aliexpress|temu|shein|taobao|tmall|alibaba)\./', $host);
    }

    /** Counts for the self-check and the AI manager */
    public static function summary(): array
    {
        $rows = ProductSource::whereNotNull('check_status')->where('checked_at', '>=', now()->subDays(30))
            ->groupBy('check_status')->select('check_status', DB::raw('COUNT(*) as n'))->pluck('n', 'check_status');

        return ['ok' => (int) ($rows['ok'] ?? 0), 'price_up' => (int) ($rows['price_up'] ?? 0), 'gone' => (int) ($rows['gone'] ?? 0),
            'blocked' => (int) ($rows['blocked'] ?? 0), 'extension' => (int) ($rows['extension'] ?? 0)];
    }
}
