<?php

namespace App\Operator\Toolkit;

use App\Http\Controllers\Admin\DiscountController;
use App\Models\Collection;
use App\Models\Discount;
use App\Models\OperatorAction;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Operator\Tools;
use App\Storefront\PageCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Promotions (促销 / 折扣码): honest, time-boxed sales (App\Models\Promotion type sale, the shape documented in
 * App\Promotions\Promotions) and discount codes (the admin's own validation). Code-enforced: never deeper than the
 * merchant's maximum, never past the margin floor, always an end date within 14 days and no countdown timers.
 */
class Promotions extends ToolkitGroup
{
    public const MAX_DAYS = 14;

    public static function meta(): array
    {
        return [
            'list_promotions' => ['area' => 'promotions', 'risk' => 'read', 'label' => '查看促销'],
            'create_sale' => ['area' => 'promotions', 'limit' => 'promotions_per_week', 'period' => 'week', 'risk' => 'high', 'default' => 'auto', 'undo' => true, 'label' => '创建限时折扣'],
            'create_discount_code' => ['area' => 'promotions', 'limit' => 'promotions_per_week', 'period' => 'week', 'risk' => 'high', 'default' => 'approve', 'undo' => true, 'label' => '创建折扣码'],
            'suggest_bundles' => ['area' => 'promotions', 'risk' => 'read', 'label' => '查看组合套装建议'],
            'create_bundle' => ['area' => 'promotions', 'limit' => 'promotions_per_week', 'period' => 'week', 'risk' => 'high', 'default' => 'approve', 'undo' => true, 'label' => '创建组合套装'],
        ];
    }

    public function definitions(Tools $ctx, array $settings): array
    {
        $max = (int) ($settings['limits']['max_discount_pct'] ?? 30);
        $floor = (int) ($settings['limits']['min_margin_pct'] ?? 40);

        return [
            self::def($ctx, 'list_promotions', 'Sales and discount codes running now or scheduled, with how often they were used and the discount given, so you don\'t overlap or repeat one.', []),
            self::def($ctx, 'create_sale', "Start a time-boxed sale (percent off) on chosen products or collections, on every site. Honest: at most {$max}% off, an end date within ".self::MAX_DAYS." days, no countdown timer, and every variant must keep a margin of {$floor}% or more after the discount.", [
                'title' => ['type' => 'string', 'description' => 'Internal name, in Chinese'],
                'product_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Up to 200 products (or use collection_ids)'],
                'collection_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                'percent' => ['type' => 'integer', 'description' => "1–{$max}"],
                'starts_at' => ['type' => 'string', 'description' => 'ISO 8601 in the store time zone (default now)'],
                'ends_at' => ['type' => 'string', 'description' => 'ISO 8601 in the store time zone, at most '.self::MAX_DAYS.' days after the start'],
                'reason' => self::reason(),
            ], ['percent', 'ends_at']),
            self::def($ctx, 'create_discount_code', "Create a discount code (e.g. for an email, a creator or a shop event). Percentage at most {$max}%; a fixed amount needs a minimum order so it stays within {$max}% of it. Needs an end date and a usage limit.", [
                'code' => ['type' => 'string', 'description' => 'A–Z, 0–9, - and _'],
                'type' => ['type' => 'string', 'enum' => ['percentage', 'fixed']],
                'value' => ['type' => 'number', 'description' => 'Percent, or an amount in the store currency'],
                'min_subtotal' => ['type' => 'number', 'description' => 'Minimum order, store currency'],
                'usage_limit' => ['type' => 'integer', 'description' => '1–1000 uses'],
                'ends_at' => ['type' => 'string', 'description' => 'ISO 8601 in the store time zone, within 30 days'],
                'reason' => self::reason(),
            ], ['code', 'type', 'value', 'usage_limit', 'ends_at']),
            self::def($ctx, 'suggest_bundles', 'Pairs of products to sell together as a set at a small discount (a bundle raises the order value): different kinds worn together (earrings + necklace), similar prices, same product line or collection first, with the largest discount (15/10/5%) that keeps the margin floor. Only products with a cost price.', []),
            self::def($ctx, 'create_bundle', "Create a bundle: 2–3 products bought together get percent off the set (the cart applies it; the product pages show it). At most {$max}% off, every variant must keep a margin of {$floor}% or more, ends within ".\App\Promotions\Bundles::MAX_DAYS.' days. Use suggest_bundles first.', [
                'product_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => '2–3 products'],
                'percent' => ['type' => 'integer', 'description' => "1–{$max}"],
                'title' => ['type' => 'string', 'description' => 'Shopper-facing set name in the store language, e.g. "The Everyday Gold Set"'],
                'reason' => self::reason(),
            ], ['product_ids', 'percent']),
        ];
    }

    public function act(string $name, array $in, int $remaining): array
    {
        return match ($name) {
            'list_promotions' => [$this->list()],
            'create_sale' => $this->sale($in),
            'create_discount_code' => $this->code($in),
            'suggest_bundles' => [['bundles' => app(\App\Promotions\Bundles::class)->suggest($this->store())]],
            'create_bundle' => $this->bundle($in),
        };
    }

    public function propose(string $name, array $in): array
    {
        match ($name) {
            'create_sale' => $this->checkSale($in),
            'create_bundle' => app(\App\Promotions\Bundles::class)->check($this->store(), (array) ($in['product_ids'] ?? []), (int) ($in['percent'] ?? 0)),
            default => $this->checkCode($in),
        };

        return $in;
    }

    public function undo(OperatorAction $a): void
    {
        $u = (array) $a->undo;
        if (($u['type'] ?? '') === 'discount') {
            $d = Discount::find((int) $u['id']) ?? throw new RuntimeException('折扣码已经不存在了');
            $d->forceFill(['active' => false])->save();
        } else {
            $p = Promotion::find((int) ($u['id'] ?? 0)) ?? throw new RuntimeException('活动已经不存在了');
            $p->forceFill(['enabled' => false])->save();
        }
        PageCache::bump($this->store()->id);
    }

    private function list(): array
    {
        return [
            'sales_and_offers' => Promotion::where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->where('enabled', true)->latest('id')->limit(20)->get()
                ->map(fn ($p) => ['id' => $p->id, 'title' => $p->title, 'type' => $p->type, 'status' => $p->status(), 'value' => $p->config['value'] ?? null,
                    'value_type' => $p->value_type, 'applies_to' => $p->config['applies_to'] ?? null, 'starts_at' => $p->starts_at?->toIso8601String(),
                    'ends_at' => $p->ends_at?->toIso8601String(), 'orders' => (int) $p->orders_count, 'discount_given' => self::major((int) $p->discount_total)])->all(),
            'discount_codes' => Discount::where('active', true)->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->latest('id')->limit(20)->get()
                ->map(fn ($d) => ['id' => $d->id, 'code' => $d->code, 'type' => $d->type, 'value' => $d->type === 'fixed' ? self::major($d->value) : $d->value,
                    'status' => $d->status(), 'used' => $d->usage_count, 'usage_limit' => $d->usage_limit, 'ends_at' => $d->ends_at?->toIso8601String()])->all(),
            'max_discount_pct' => $this->setting('max_discount_pct', 30), 'min_margin_pct' => $this->setting('min_margin_pct', 40),
        ];
    }

    private function time(?string $value, ?CarbonImmutable $default = null): CarbonImmutable
    {
        if ($value === null || trim($value) === '') {
            return $default ?? throw new RuntimeException('需要结束时间');
        }
        try {
            return CarbonImmutable::parse($value, $this->store()->timezone ?: 'UTC')->utc();
        } catch (\Throwable) {
            throw new RuntimeException("时间格式不对：{$value}");
        }
    }

    /** @return array{0: int[], 1: int[], 2: int, 3: CarbonImmutable, 4: CarbonImmutable} */
    private function checkSale(array $in): array
    {
        $percent = (int) ($in['percent'] ?? 0);
        $max = $this->setting('max_discount_pct', 30);
        if ($percent < 1 || $percent > $max) {
            throw new RuntimeException("折扣只能在 1–{$max}% 之间（商家设定的上限）");
        }
        $start = $this->time($in['starts_at'] ?? null, CarbonImmutable::now());
        $end = $this->time($in['ends_at'] ?? null);
        if ($start->lt(now()->subHour())) {
            throw new RuntimeException('开始时间不能是过去');
        }
        if ($end->lte($start) || $end->gt($start->addDays(self::MAX_DAYS))) {
            throw new RuntimeException('结束时间必须在开始后 '.self::MAX_DAYS.' 天之内');
        }
        $productIds = array_slice(array_values(array_unique(array_map('intval', (array) ($in['product_ids'] ?? [])))), 0, 200);
        $collectionIds = array_slice(array_values(array_unique(array_map('intval', (array) ($in['collection_ids'] ?? [])))), 0, 20);
        $collectionIds = Collection::whereIn('id', $collectionIds)->pluck('id')->all();   // this store's only
        if (! $productIds && ! $collectionIds) {
            throw new RuntimeException('请指定商品或分类（不做全店折扣）');
        }
        $covered = [...Product::whereIn('id', $productIds)->pluck('id')->all(),
            ...($collectionIds ? DB::table('collection_product')->whereIn('collection_id', $collectionIds)->pluck('product_id')->all() : [])];
        if (! $covered) {
            throw new RuntimeException('这些商品或分类里没有商品');
        }
        // Margin after the discount, every variant (cost in the store currency like the price)
        $floor = $this->setting('min_margin_pct', 40);
        foreach (ProductVariant::with('product:id,title')->whereIn('product_id', array_unique($covered))->get() as $v) {
            $price = (int) $v->getAttributes()['price'];
            $sale = $price - (int) round($price * $percent / 100);
            if (! $v->cost) {
                throw new RuntimeException("「{$v->product?->title}」没有成本价，无法确认折后毛利");
            }
            $m = self::margin($sale, (float) $v->cost);
            if ($m < $floor) {
                throw new RuntimeException("「{$v->product?->title}」打 {$percent}% 折后毛利只有 {$m}%，低于底线 {$floor}%");
            }
        }

        return [$productIds, $collectionIds, $percent, $start, $end];
    }

    private function sale(array $in): array
    {
        [$productIds, $collectionIds, $percent, $start, $end] = $this->checkSale($in);
        if ($productIds && $collectionIds) {   // both: one product list (a sale covers products or collections, not a mix)
            $productIds = array_values(array_unique([...$productIds, ...DB::table('collection_product')->whereIn('collection_id', $collectionIds)->pluck('product_id')->all()]));
        }
        $p = Promotion::create([
            'title' => Str::limit(trim((string) ($in['title'] ?? '')), 110, '') ?: "AI 店长 · {$percent}% 限时折扣",
            'type' => 'sale', 'value_type' => 'percentage', 'combines_with_codes' => false, 'enabled' => true,
            'config' => ['value' => $percent, 'applies_to' => $productIds ? 'products' : 'collections',
                'product_ids' => $productIds, 'collection_ids' => $productIds ? [] : $collectionIds, 'countdown' => false],   // no fake urgency
            'starts_at' => $start, 'ends_at' => $end,
        ]);
        PageCache::bump($this->store()->id);

        return [['promotion_id' => $p->id, 'title' => $p->title, 'percent' => $percent, 'starts_at' => $start->toIso8601String(), 'ends_at' => $end->toIso8601String(),
            'status' => $p->status()], ['promotion', $p->id], ['type' => 'promotion', 'id' => $p->id]];
    }

    private function bundle(array $in): array
    {
        $percent = (int) ($in['percent'] ?? 0);
        $products = app(\App\Promotions\Bundles::class)->check($this->store(), (array) ($in['product_ids'] ?? []), $percent);
        $p = Promotion::create([
            'title' => Str::limit(trim((string) ($in['title'] ?? '')), 110, '') ?: Str::limit($products->pluck('title')->implode(' + '), 110, ''),
            'type' => 'bundle', 'value_type' => 'percentage', 'combines_with_codes' => false, 'enabled' => true,
            'config' => ['value' => $percent, 'product_ids' => $products->pluck('id')->values()->all()],
            'starts_at' => now(), 'ends_at' => now()->addDays(\App\Promotions\Bundles::MAX_DAYS),
        ]);
        PageCache::bump($this->store()->id);

        return [['promotion_id' => $p->id, 'title' => $p->title, 'percent' => $percent, 'product_ids' => $p->config['product_ids'],
            'ends_at' => $p->ends_at?->toIso8601String()], ['promotion', $p->id], ['type' => 'promotion', 'id' => $p->id]];
    }

    private function checkCode(array $in): array
    {
        $max = $this->setting('max_discount_pct', 30);
        $type = (string) ($in['type'] ?? '');
        $value = (float) ($in['value'] ?? 0);
        if (! in_array($type, ['percentage', 'fixed'], true)) {
            throw new RuntimeException('折扣码类型只能是 percentage 或 fixed');
        }
        if ($type === 'percentage' && $value > $max) {
            throw new RuntimeException("折扣不能超过 {$max}%（商家设定的上限）");
        }
        if ($type === 'fixed' && ($value <= 0 || (float) ($in['min_subtotal'] ?? 0) <= 0 || $value > (float) $in['min_subtotal'] * $max / 100)) {
            throw new RuntimeException("固定金额折扣需要最低消费，且不能超过最低消费的 {$max}%");
        }
        $uses = (int) ($in['usage_limit'] ?? 0);
        if ($uses < 1 || $uses > 1000) {
            throw new RuntimeException('使用次数上限要在 1–1000 之间');
        }
        $end = $this->time($in['ends_at'] ?? null);
        if ($end->lte(now()) || $end->gt(now()->addDays(30))) {
            throw new RuntimeException('结束时间要在 30 天之内');
        }

        return DiscountController::clean(['code' => $in['code'] ?? '', 'type' => $type, 'value' => $value, 'min_subtotal' => $in['min_subtotal'] ?? null,
            'usage_limit' => $uses, 'once_per_customer' => true, 'active' => true, 'starts_at' => now()->toDateTimeString(), 'ends_at' => $end->toDateTimeString()],
            $this->store()->id);
    }

    private function code(array $in): array
    {
        $d = Discount::create($this->checkCode($in));

        return [['discount_id' => $d->id, 'code' => $d->code, 'type' => $d->type, 'value' => $d->type === 'fixed' ? self::major($d->value) : $d->value,
            'usage_limit' => $d->usage_limit, 'ends_at' => $d->ends_at?->toIso8601String()], ['discount', $d->id], ['type' => 'discount', 'id' => $d->id]];
    }
}
