<?php

namespace App\Operator\Toolkit;

use App\Content\ImagePicker;
use App\Models\OperatorAction;
use App\Models\Product;
use App\Models\ProductImage;
use App\Operator\Tools;
use App\Storefront\PageCache;
use RuntimeException;

/**
 * Product photos of products already on sale (商品图片整理): Claude looks at the photos and puts the cleanest
 * product shot first (the grid picture), then the good ones; cheap-looking supplier photos (text, watermarks,
 * collages, size charts) move to the end. Nothing is deleted or edited, and undo restores the previous order.
 */
class Images extends ToolkitGroup
{
    public const PER_CALL = 5;

    public static function meta(): array
    {
        return [
            'tidy_product_images' => ['area' => 'content', 'limit' => 'image_tidies_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => true, 'label' => '整理商品图片'],
        ];
    }

    public function definitions(Tools $ctx, array $settings): array
    {
        return [
            self::def($ctx, 'tidy_product_images', 'Art-direct the photos of products on sale: you look at each product\'s photos and the cleanest product-only shot becomes the main (grid) picture; supplier photos with text, watermarks, collages or size charts move to the end. Nothing is deleted. Up to '.self::PER_CALL.' products per call; best for new products and products whose main photo looks cheap (list_weak_content shows image scores).', [
                'product_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => '1–'.self::PER_CALL.' products'],
                'reason' => self::reason(),
            ], ['product_ids']),
        ];
    }

    public function act(string $name, array $in, int $remaining): array
    {
        if (! ImagePicker::ready($this->store())) {
            throw new RuntimeException('还没有配置 AI（Claude API Key），看不了图片');
        }
        $ids = array_slice(array_values(array_unique(array_map('intval', (array) ($in['product_ids'] ?? [])))), 0, min(self::PER_CALL, max(1, $remaining)));
        if (! $ids) {
            throw new RuntimeException('需要商品 ID');
        }
        $done = [];
        $undo = [];
        foreach (Product::whereIn('id', $ids)->with('images')->get() as $p) {
            try {
                [$row, $before] = $this->tidy($p);
                $done[] = $row;
                $undo[$p->id] = $before;
            } catch (RuntimeException $e) {
                $done[] = ['product_id' => $p->id, 'error' => $e->getMessage()];
            }
        }
        if (! $undo) {
            throw new RuntimeException($done[0]['error'] ?? '找不到这些商品');
        }
        PageCache::bump($this->store()->id);

        return [['products' => $done, 'units' => count($undo)], ['product', array_key_first($undo)], ['positions' => $undo]];
    }

    public function undo(OperatorAction $a): void
    {
        foreach ((array) ($a->undo['positions'] ?? []) as $productId => $positions) {
            foreach ((array) $positions as $imageId => $pos) {
                ProductImage::where('product_id', (int) $productId)->whereKey((int) $imageId)->update(['position' => (int) $pos]);
            }
        }
        PageCache::bump($this->store()->id);
    }

    /** @return array{0: array, 1: array<int, int>} result row, previous positions (image id => position) */
    private function tidy(Product $p): array
    {
        $images = $p->images->where('media_type', '!=', 'video')->sortBy('position')->values()->take(ImagePicker::MAX_LOOK);
        if ($images->count() < 2) {
            throw new RuntimeException('图片少于 2 张，没有可整理的');
        }
        $base = rtrim((string) config('app.url'), '/');
        $urls = $images->map(fn (ProductImage $i) => str_starts_with($u = $i->url(), '/') ? $base.$u : $u)->all();
        $r = app(ImagePicker::class)->pick($this->store(), $urls, (string) $p->title);

        $before = $p->images->mapWithKeys(fn (ProductImage $i) => [$i->id => (int) $i->position])->all();
        $order = [...$r['order'], ...array_column($r['drop'], 'index')];   // dropped ones go to the end
        $pos = 0;
        foreach ($order as $i) {
            $images[$i]->forceFill(['position' => $pos++])->save();
        }
        foreach ($p->images->whereNotIn('id', $images->pluck('id'))->sortBy('position') as $rest) {
            $rest->forceFill(['position' => $pos++])->save();   // videos and photos past the first 12 keep their order after
        }

        return [['product_id' => $p->id, 'title' => $p->title, 'main_why' => $r['main_why'],
            'moved_to_end' => array_map(fn ($d) => $d['why'], $r['drop'])], $before];
    }
}
