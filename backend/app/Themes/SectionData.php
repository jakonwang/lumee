<?php

namespace App\Themes;

use App\Markets\MarketContext;
use App\Models\Collection;
use App\Models\Discount;
use App\Models\Product;
use App\Models\ProductReview;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection as Items;
use Illuminate\Support\Facades\DB;

/**
 * Data the storefront blocks need (products, collections, coupons, trust items…), looked up by the
 * block itself so any block works on any page (home, landing pages, product / collection / cart).
 * Everything respects the current market: its products, prices, currency, payment methods.
 * Request-scoped; results are memoized per call signature.
 */
class SectionData
{
    public const VARIANTS = 'variants:id,product_id,price,compare_at_price,inventory_quantity,position';

    /** Pictures a product card can use (the second one shows on hover, see partials/product-grid). */
    public const IMAGES = 'images:id,product_id,disk,path,position,media_type,video_url';

    /**
     * What every product list here loads up front: one query per relation, however many products. Pictures only when
     * the theme's cards show a second one on hover (theme settings › product cards), so other stores pay nothing.
     */
    private function card(): array
    {
        return $this->memo('card', fn () => rescue(fn () => app(ThemeContext::class)->setting('cards.hover'), null, false) === 'second_image'
            ? [self::VARIANTS, self::IMAGES] : [self::VARIANTS]);
    }

    private array $memo = [];

    private function memo(string $key, callable $fn): mixed
    {
        return $this->memo[$key] ??= $fn();
    }

    /** newest | for_market | bestsellers | sale | collection */
    public function products(string $source, ?int $collectionId, int $limit, int $days = 30): Items
    {
        return $this->memo("p|$source|$collectionId|$limit|$days", fn () => match ($source) {
            'bestsellers' => $this->bestsellers($days, $limit),
            'for_market' => $this->forMarket($limit),
            'sale' => Product::active()->with($this->card())
                ->whereHas('variants', fn ($q) => $q->whereColumn('compare_at_price', '>', 'price'))->latest('id')->take($limit)->get(),
            'collection' => ($c = $collectionId ? Collection::published()->find($collectionId) : null)
                ? $c->sortedProducts()->with($this->card())->take($limit)->get() : collect(),
            default => Product::active()->with($this->card())->latest('id')->take($limit)->get(),
        });
    }

    /**
     * What sells in the current market (its own orders; the default site counts orders without a market)
     * over the last $days, by units. Topped up with the newest products while there's little data.
     */
    public function bestsellers(int $days, int $limit): Items
    {
        return $this->memo("b|$days|$limit", function () use ($days, $limit) {
            $marketId = app(MarketContext::class)->market()?->id;
            $ids = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->where('orders.store_id', app(\App\Tenancy\CurrentStore::class)->id())
                ->when($marketId, fn ($q) => $q->where('orders.market_id', $marketId), fn ($q) => $q->whereNull('orders.market_id'))
                ->whereNull('orders.cancelled_at')->where('orders.created_at', '>=', now()->subDays($days))
                ->whereNotNull('order_items.product_id')
                ->groupBy('order_items.product_id')->orderByRaw('SUM(order_items.quantity) DESC')
                ->limit($limit * 2)->pluck('order_items.product_id')->all();
            $products = $ids ? Product::active()->with($this->card())->whereIn('id', $ids)->get()
                ->sortBy(fn ($p) => array_search($p->id, $ids))->values()->take($limit) : collect();
            if ($products->count() < $limit) {
                $products = $products->concat($this->forMarket($limit, $products->pluck('id')->all())->take($limit - $products->count()));
            }

            return $products->values();
        });
    }

    /** Good fits from this score up are shown first; below LOW_FIT they go last. */
    public const GOOD_FIT = 50;

    public const LOW_FIT = 40;

    /**
     * What suits the current market (App\Markets\MarketFit): the best-fitting products first, then the
     * newest ones that aren't known to be poor fits, then the poor fits. Outside a market (or before any
     * product has been scored) this is simply the newest products.
     *
     * @param  int[]  $except
     */
    public function forMarket(int $limit, array $except = []): Items
    {
        return $this->memo("f|$limit|".implode(',', $except), function () use ($limit, $except) {
            $newest = fn (array $not, int $n) => $n > 0 ? Product::active()->with($this->card())->when($not, fn ($q) => $q->whereNotIn('id', $not))->latest('id')->take($n)->get() : collect();
            $market = app(MarketContext::class)->market();
            if (! $market) {
                return $newest($except, $limit);
            }
            $good = \App\Models\ProductMarketFit::where('market_id', $market->id)->where('score', '>=', self::GOOD_FIT)
                ->when($except, fn ($q) => $q->whereNotIn('product_id', $except))
                ->orderByDesc('score')->orderByDesc('product_id')->limit($limit * 2)->pluck('product_id')->all();
            $low = \App\Models\ProductMarketFit::where('market_id', $market->id)->where('score', '<', self::LOW_FIT)
                ->orderByDesc('score')->limit(500)->pluck('product_id')->all();
            $products = $good ? Product::active()->with($this->card())->whereIn('id', $good)->get()
                ->sortBy(fn ($p) => array_search($p->id, $good))->values()->take($limit) : collect();
            $products = $products->concat($newest([...$except, ...$products->pluck('id')->all(), ...$low], $limit - $products->count()));
            if ($products->count() < $limit && $low) {
                $products = $products->concat(Product::active()->with($this->card())->whereIn('id', array_diff($low, $except))->get()
                    ->sortBy(fn ($p) => array_search($p->id, $low))->take($limit - $products->count()));
            }

            return $products->values();
        });
    }

    /** The chosen collections in order, else the first $limit published ones. @param array<int|null> $ids */
    public function collections(array $ids, int $limit): Items
    {
        $ids = array_values(array_filter($ids));

        return $this->memo('c|'.implode(',', $ids)."|$limit", fn () => $ids
            ? Collection::published()->with('image')->whereIn('id', $ids)->get()->sortBy(fn ($c) => array_search($c->id, $ids))->values()
            : Collection::published()->with('image')->orderBy('title')->take($limit)->get());
    }

    /**
     * Flash sale: products (a collection, else what's on sale) and when it ends — the block's own time
     * (store time zone), else the soonest-ending running automatic promotion. Null once it's over.
     *
     * @return array{products: Items, ends_at: CarbonImmutable}|null
     */
    public function flashSale(array $s): ?array
    {
        $tz = app(\App\Tenancy\CurrentStore::class)->getOrFail()->timezone ?: 'UTC';
        $ends = $s['ends_at'] ? CarbonImmutable::parse($s['ends_at'], $tz)
            : \App\Models\Promotion::where('enabled', true)->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                ->where('ends_at', '>', now())->orderBy('ends_at')->value('ends_at');
        $ends = $ends ? CarbonImmutable::parse($ends) : null;
        if (! $ends || $ends->isPast()) {
            return null;
        }
        $products = $this->products($s['collection'] ? 'collection' : 'sale', $s['collection'], (int) $s['limit']);

        return $products->isEmpty() ? null : ['products' => $products, 'ends_at' => $ends];
    }

    /** Coupon codes that work right now, with what they give. @return array<int, array{code: string, label: string}> */
    public function coupons(array $s): array
    {
        $out = [];
        $currency = app(\App\Tenancy\CurrentStore::class)->getOrFail()->currency;   // market currency inside a market
        foreach ([1, 2, 3] as $n) {
            $code = trim((string) ($s["code$n"] ?? ''));
            $d = $code !== '' ? Discount::where('code', $code)->first() : null;
            if (! $d || $d->status() !== 'active') {
                continue;   // only codes shoppers can actually use
            }
            $label = trim((string) ($s["label$n"] ?? ''));
            if ($label === '') {
                $label = $d->type === 'fixed'
                    ? __(':amount off', ['amount' => \App\Support\Money::display(app(MarketContext::class)->money($d->value), $currency)])
                    : $d->label($currency);
                if ($d->min_subtotal) {
                    $label .= ' · '.__('Spend :amount or more to use this code.', ['amount' => \App\Support\Money::display(app(MarketContext::class)->money($d->min_subtotal), $currency)]);
                }
            }
            $out[] = ['code' => $d->code, 'label' => $label];
        }

        return $out;
    }

    /** Trust items for the current market: payment methods, free-shipping threshold, duties, returns. @return string[] */
    public function trust(array $s): array
    {
        $store = app(\App\Tenancy\CurrentStore::class)->getOrFail();
        $items = [];
        if ($s['show_shipping']) {
            $min = \App\Models\ShippingRate::where('price', 0)->whereNotNull('min_subtotal')->min('min_subtotal');
            if ($min) {
                $items[] = __('Free shipping over :amount', ['amount' => \App\Support\Money::display(app(MarketContext::class)->money((int) $min), $store->currency)]);
            }
        }
        if ($s['returns'] !== '') {
            $items[] = $s['returns'];
        }
        if ($s['show_duties'] && ($market = app(MarketContext::class)->market())) {
            $mode = \App\Markets\MarketSettings::of($market)['duties']['mode'];
            if ($mode === 'included') {
                $items[] = __('Duties included');
            }
        }
        if ($s['show_payments']) {
            $names = $this->paymentNames();
            if ($names) {
                $items[] = __('Pay with :methods', ['methods' => implode(' · ', $names)]);
            }
        }

        return $items;
    }

    /** Payment methods shoppers in the current market can use. @return string[] */
    public function paymentNames(): array
    {
        return $this->memo('pay', function () {
            $store = app(\App\Tenancy\CurrentStore::class)->getOrFail();
            $gateways = app(\App\Payments\GatewayRegistry::class)->available();
            $names = [];
            foreach ($gateways as $key => $g) {
                $names[] = match ($key) {
                    'stripe' => 'Visa · Mastercard',
                    'paypal' => 'PayPal',
                    'cod' => __('Cash on delivery'),
                    'test', 'manual', 'terms' => null,
                    default => $g->label(),
                };
                if ($key === 'stripe') {
                    foreach (\App\Payments\PaymentSettings::for($store)->stripeMethods($store->currency) as $m) {
                        $names[] = \App\Payments\PaymentSettings::STRIPE_METHODS[$m][0];
                    }
                }
            }
            if (\App\Payments\Installments::settings()) {
                $names[] = __('Installments');
            }

            return array_values(array_unique(array_filter($names)));
        });
    }

    /** Customer photos from published reviews. @return array<int, array{url: string, author: string, rating: int, product: ?Product}> */
    public function ugc(int $limit, int $minRating): array
    {
        return $this->memo("u|$limit|$minRating", function () use ($limit, $minRating) {
            $reviews = ProductReview::published()->where('rating', '>=', $minRating)->whereNotNull('images')->latest('id')->limit($limit * 2)->get();
            $products = Product::active()->whereIn('id', $reviews->pluck('product_id'))->get(['id', 'title', 'handle'])->keyBy('id');
            $out = [];
            foreach ($reviews as $r) {
                foreach ($r->imageUrls() as $url) {
                    $out[] = ['url' => $url, 'author' => $r->displayName(), 'rating' => (int) $r->rating, 'product' => $products->get($r->product_id)];
                    if (count($out) >= $limit) {
                        return $out;
                    }
                }
            }

            return $out;
        });
    }

    /**
     * Quotes for the testimonials block from the store's real reviews: published, with words, at least $minRating
     * stars, newest first. One query plus the products (on sale here) they're about.
     *
     * @return array<int, array{quote: string, author: string, rating: int, photo: ?string, product_title: ?string, product_url: ?string}>
     */
    public function reviewQuotes(int $limit, int $minRating): array
    {
        $limit = max(1, min(24, $limit));
        $minRating = max(1, min(5, $minRating));

        return $this->memo("rq|$limit|$minRating", function () use ($limit, $minRating) {
            $reviews = ProductReview::published()->where('rating', '>=', $minRating)
                ->whereNotNull('body')->where('body', '!=', '')
                ->with(['product' => fn ($q) => $q->active()->select('id', 'title', 'handle')])
                ->latest('id')->limit($limit)->get();

            return $reviews->map(fn ($r) => [
                'quote' => \Illuminate\Support\Str::limit(trim((string) $r->body), 400),
                'author' => $r->displayName(),
                'rating' => (int) $r->rating,
                'photo' => $r->imageUrls()[0] ?? null,
                'product_title' => $r->product?->title,
                'product_url' => $r->product ? route('store.product', $r->product->handle, false) : null,
            ])->filter(fn ($q) => $q['quote'] !== '')->values()->all();
        });
    }

    /**
     * "Complete the look" on the product page: products from the same collections, topped up with the newest ones;
     * never the product itself. Cards' variants come in the same queries.
     */
    public function complementary(Product $product, int $limit): Items
    {
        $limit = max(1, min(8, $limit));

        return $this->memo("cmp|{$product->id}|$limit", function () use ($product, $limit) {
            $ids = $product->collections()->pluck('collections.id');
            $list = $ids->isEmpty() ? collect() : Product::active()->with(self::VARIANTS)->whereKeyNot($product->id)
                ->whereHas('collections', fn ($q) => $q->whereIn('collections.id', $ids))->latest('id')->limit($limit)->get();
            if ($list->count() < $limit) {
                $list = $list->concat(Product::active()->with(self::VARIANTS)->whereKeyNot($product->id)
                    ->whereNotIn('id', $list->pluck('id'))->latest('id')->limit($limit - $list->count())->get());
            }

            return $list->values();
        });
    }

    /** The product for the "featured product" block: the chosen one, else the first best seller (null when there's nothing). */
    public function featuredProduct(?int $id): ?Product
    {
        return $this->memo('fp|'.(int) $id, function () use ($id) {
            $with = ['variants', 'images', 'options'];
            if ($id && ($product = Product::active()->with($with)->find($id))) {
                return $product;
            }
            $best = $this->bestsellers(30, 1)->first();

            return $best ? Product::active()->with($with)->find($best->id) : null;
        });
    }

    /**
     * The store's real figures for the stats band: countries it has shipped to, customers, average review rating.
     * Only figures worth showing (at least 3 countries, 50 customers, 5 reviews) have a value. Cached for 6 hours.
     *
     * @return array<int, array{value: ?string, label: string}>
     */
    public function storeStats(): array
    {
        $storeId = app(\App\Tenancy\CurrentStore::class)->id();

        return $this->memo('stats', function () use ($storeId) {
            $raw = \Illuminate\Support\Facades\Cache::remember("store:$storeId:stats", now()->addHours(6), function () {
                $countries = \App\Models\Order::whereNotNull('paid_at')->whereNull('cancelled_at')->latest('id')->limit(5000)->pluck('shipping_address')
                    ->map(fn ($a) => strtoupper((string) (((array) (is_string($a) ? json_decode($a, true) : $a))['country'] ?? '')))->filter()->unique()->count();

                return [
                    'countries' => $countries,
                    'customers' => \App\Models\Customer::count(),
                    'rating' => ProductReview::published()->avg('rating'),
                    'reviews' => ProductReview::published()->count(),
                ];
            });
            $short = fn (int $n) => $n >= 1000 ? rtrim(rtrim(number_format($n / 1000, $n >= 10000 ? 0 : 1), '0'), '.').'k+' : (string) $n;

            return [
                ['value' => $raw['countries'] >= 3 ? (string) $raw['countries'] : null, 'label' => __('Countries shipped to')],
                ['value' => $raw['customers'] >= 50 ? $short((int) $raw['customers']) : null, 'label' => __('Happy customers')],
                ['value' => $raw['reviews'] >= 5 ? number_format((float) $raw['rating'], 1).'/5' : null, 'label' => __('Average rating')],
            ];
        });
    }

    /**
     * Certification marks for the certifications bar: the union of what products on sale here carry (known codes in
     * their canonical spelling), and/or the block's own list (one per line). @return string[]
     */
    public function certifications(string $source, string $manual): array
    {
        return $this->memo('cert|'.$source.'|'.md5($manual), function () use ($source, $manual) {
            $out = [];
            if ($source !== 'manual') {
                Product::active()->whereNotNull('certifications')   // active(): on sale in this market
                    ->limit(2000)->pluck('certifications')->each(function ($list) use (&$out) {
                        foreach ((array) (is_string($list) ? json_decode($list, true) : $list) as $c) {
                            $out[] = \App\Catalog\ProductSpecs::CERTIFICATIONS[$c] ?? (string) $c;
                        }
                    });
            }
            if ($source !== 'products') {
                foreach (preg_split('/\R/u', $manual) as $line) {
                    $out[] = \Illuminate\Support\Str::limit(trim(strip_tags($line)), 40, '');
                }
            }

            return array_values(array_slice(array_unique(array_filter($out, fn ($c) => $c !== '')), 0, 16));
        });
    }

    /** Products for hotspots, by id (only ones on sale here). @param array<int|null> $ids */
    public function productsById(array $ids): Items
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids ? Product::active()->with($this->card())->whereIn('id', $ids)->get()->keyBy('id') : collect();
    }

    /**
     * "Order now, arrives between …" for the shipping estimate block (business days skipped). With a cutoff hour (store
     * time zone), orders placed before it leave the same business day and later ones the next; $cutoff is today's
     * deadline while it's still ahead (null otherwise). $start: a fixed dispatch start (pre-orders' ship date).
     * Per-country values come from App\Shipping\DeliveryEstimate.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: ?CarbonImmutable}
     */
    public static function deliveryWindow(int $processing, int $min, int $max, ?int $cutoffHour = null, ?CarbonImmutable $start = null): array
    {
        $add = function (CarbonImmutable $d, int $days): CarbonImmutable {
            while ($days > 0) {
                $d = $d->addDay();
                if (! $d->isWeekend()) {
                    $days--;
                }
            }

            return $d;
        };
        $tz = app(\App\Tenancy\CurrentStore::class)->getOrFail()->timezone ?: 'UTC';
        $now = CarbonImmutable::now($tz);
        $cutoff = null;
        $base = $now;
        if ($start && $start->gt($now)) {
            $base = $start->setTimezone($tz);
        } elseif ($cutoffHour !== null) {
            $deadline = $now->startOfDay()->setTime(max(0, min(23, $cutoffHour)), 0);
            if (! $now->isWeekend() && $now->lt($deadline)) {
                $cutoff = $deadline;   // still in time for today's dispatch
            } else {
                $base = $add($now, 1);   // the clock starts the next business day
            }
        }
        $dispatch = $add($base, $processing);

        return [$add($dispatch, $min), $add($dispatch, max($min, $max)), $cutoff];
    }
}
