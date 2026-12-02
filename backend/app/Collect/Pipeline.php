<?php

namespace App\Collect;

use App\Content\ImagePicker;
use App\Markets\MarketFit;
use App\Models\CollectedItem;
use App\Models\Store;
use Illuminate\Support\Str;
use Throwable;

/**
 * Collected data → review pool: rule cleanup, pricing, duplicate check. Every step's notes land
 * in collected_items.checks so the merchant sees what to look at before publishing.
 */
class Pipeline
{
    public function __construct(private Cleaner $cleaner, private Pricing $pricing, private Duplicates $duplicates) {}

    /** Create (or refresh) the pool entry for a URL. Published items are left alone. */
    public function receive(Store $store, string $url, string $platform, array $data): CollectedItem
    {
        $item = CollectedItem::firstOrNew(['url_hash' => Item::hash($url)]);
        if ($item->exists && $item->status === 'published') {
            return $item;
        }
        $item->fill(['url' => $url, 'platform' => $platform, 'original' => $data, 'error' => null]);

        return $this->process($store, $item, $data);
    }

    public function process(Store $store, CollectedItem $item, array $data): CollectedItem
    {
        [$data, $notes] = $this->cleaner->clean($store, $data);
        try {
            $data = $this->pricing->apply($store, $data);
        } catch (Throwable $e) {
            $notes[] = ['type' => 'pricing', 'message' => $e->getMessage()];
        }
        $item->fill([
            'status' => 'ready',
            'data' => $data,
            'checks' => ['notes' => $notes, 'duplicate' => $this->duplicates->find($item->url, $data['title'] ?? '')],
        ])->save();

        return $this->fit($store, $item, false);
    }

    public function fail(CollectedItem $item, string $reason): void
    {
        $item->forceFill(['status' => 'failed', 'error' => Str::limit($reason, 480)])->save();
    }

    /** AI rewrite on top of the cleaned data (keeps pricing and the rule notes). */
    public function rewrite(Store $store, CollectedItem $item): CollectedItem
    {
        $d = app(CollectAi::class)->rewrite($store, $item->data);
        $risks = $d['ai_risks'] ?? [];
        $missing = $d['ai_missing'] ?? [];
        unset($d['ai_risks'], $d['ai_missing']);
        [$d, $notes] = $this->cleaner->clean($store, $d);
        $d['variants'] = array_map(fn ($v, $old) => [...$v, 'price' => $old['price'] ?? $v['price'], 'compare_at_price' => $old['compare_at_price'] ?? $v['compare_at_price']],
            $d['variants'], array_pad($item->data['variants'] ?? [], count($d['variants']), []));
        $d['pricing'] = $item->data['pricing'] ?? null;
        foreach ($risks as $r) {
            $notes[] = ['type' => 'ai', 'message' => $r];
        }
        if ($missing) {
            // Not a reason to hold it back: the copy is written around it; the merchant can add it later
            $notes[] = ['type' => 'missing', 'message' => '供应商没写：'.implode('、', array_slice($missing, 0, 8)).'（文案已用中性描述，不影响上架）'];
        }
        $item->forceFill(['data' => Item::normalize($d), 'checks' => [...($item->checks ?? []), 'notes' => $notes, 'ai' => now()->toIso8601String(), 'ai_v' => CollectAi::VERSION]])->save();
        $this->pickImages($store, $item);

        return $this->fit($store, $item, true);
    }

    /**
     * AI art direction for the photos (App\Content\ImagePicker): the cleanest product shot first, cheap-looking supplier
     * photos (text, watermarks, collages, size charts) left out. Photos a variant points at are always kept.
     * A failure never blocks publishing: it becomes a note.
     */
    public function pickImages(Store $store, CollectedItem $item): CollectedItem
    {
        $d = $item->data;
        $images = array_values($d['images'] ?? []);
        if (count($images) < 2 || ! ImagePicker::ready($store)) {
            return $item;
        }
        $checks = $item->checks ?? [];
        $checks['notes'] = array_values(array_filter($checks['notes'] ?? [], fn ($n) => ($n['type'] ?? '') !== 'photos'));
        $look = array_slice($images, 0, ImagePicker::MAX_LOOK);
        try {
            $r = app(ImagePicker::class)->pick($store, $look, (string) ($d['title'] ?? ''));
        } catch (Throwable $e) {
            $checks['notes'][] = ['type' => 'photos', 'message' => '图片整理没完成，按原顺序上架：'.Str::limit($e->getMessage(), 150)];
            $item->forceFill(['checks' => $checks])->save();

            return $item;
        }
        $variantImages = array_filter(array_column($d['variants'] ?? [], 'image'));
        $kept = array_map(fn ($i) => $look[$i], $r['order']);
        $dropped = [];
        foreach ($r['drop'] as $x) {
            $url = $look[$x['index']];
            if (in_array($url, $variantImages, true)) {
                $kept[] = $url;   // a colour's own photo: keep it, at the end
            } else {
                $dropped[] = ['url' => $url, 'why' => $x['why']];
            }
        }
        $d['images'] = array_values(array_unique([...$kept, ...array_slice($images, ImagePicker::MAX_LOOK)]));
        $checks['images'] = ['main_why' => $r['main_why'], 'dropped' => $dropped, 'before' => $images, 'at' => now()->toIso8601String()];
        $checks['notes'][] = ['type' => 'photos', 'message' => 'AI 整理了图片：'.($r['main_why'] ?: '换了主图')
            .($dropped ? '；去掉 '.count($dropped).' 张（'.Str::limit(implode('、', array_unique(array_column($dropped, 'why'))), 80).'）' : '')];
        $item->forceFill(['data' => $d, 'checks' => $checks])->save();

        return $item;
    }

    /**
     * Which markets it suits (rules and local trends; with $withAi also Claude's judgement per market).
     * A failure never loses the collected data: it becomes a note.
     */
    public function fit(Store $store, CollectedItem $item, bool $withAi): CollectedItem
    {
        try {
            return app(MarketFit::class)->scoreItem($store, $item, $withAi && MarketFit::aiReady($store));
        } catch (Throwable $e) {
            $withAi || report($e);
            $checks = $item->checks ?? [];
            $checks['notes'][] = ['type' => 'markets', 'message' => '市场适合度：'.Str::limit($e->getMessage(), 200)];
            $item->forceFill(['checks' => $checks])->save();

            return $item;
        }
    }

    public function reprice(Store $store, CollectedItem $item, ?\App\Models\PricingRule $rule = null): CollectedItem
    {
        $item->forceFill(['data' => $this->pricing->apply($store, $item->data, $rule)])->save();

        return $item;
    }
}
