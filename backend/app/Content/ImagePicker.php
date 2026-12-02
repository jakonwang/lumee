<?php

namespace App\Content;

use App\LeadFinder\LeadAi;
use App\Models\Store;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Picks and orders a product's photos with Claude looking at them (the store's Claude key, nothing else needed):
 * the cleanest product-only shot first (the one shoppers see in the grid), then close-ups, worn / scale shots,
 * and drops what makes a store look cheap: supplier text and watermarks, Chinese promo banners, collages,
 * size charts, packaging and factory pictures. Nothing is invented or edited; it only chooses and orders.
 */
class ImagePicker
{
    public const MAX_LOOK = 12;   // photos Claude looks at in one go

    public static function ready(Store $store): bool
    {
        return LeadAi::ready($store);
    }

    /**
     * @param  array<int, string>  $urls  public image URLs, in their current order
     * @return array{order: array<int, int>, drop: array<int, array{index: int, why: string}>, main_why: string}
     *                                     indexes into $urls: order = kept photos best first, drop = photos to leave out
     */
    public function pick(Store $store, array $urls, string $title): array
    {
        $urls = array_values(array_slice($urls, 0, self::MAX_LOOK));
        $n = count($urls);
        if ($n < 2) {
            return ['order' => range(0, max(0, $n - 1)), 'drop' => [], 'main_why' => ''];
        }

        $prompt = <<<TXT
        These are the {$n} photos (Image 1 … Image {$n}) of one product in a premium online jewelry & accessories store: "{$title}".
        Choose and order them like the art director of a high-end brand would.

        - main: the best first photo, shown in product grids. Prefer the product alone, sharp, well lit, on a clean light or
          neutral background, the whole product visible and centred. No hands unless every photo has them. Never a photo
          with text, logos, watermarks, price tags, borders or several products in a collage.
        - order: every photo you keep, best first (main first), then: other clean product shots and angles, close-ups of
          details, worn / on a model / in hand (shows the scale), then colour options.
        - drop: photos that make a store look cheap or misleading: Chinese or other supplier text, banners, stickers,
          watermarks, supplier or factory logos, price or promo labels, size charts and info graphics, collages,
          packaging / warehouse / factory shots, blurry or tiny pictures, duplicates of a better photo, or a different product.
          Keep at least 3 photos when possible (prefer keeping a weaker clean photo over having fewer than 3).
        - main_why: one short sentence, in Chinese, on why the main photo is the best.
        Use the image numbers (1–{$n}).
        TXT;

        $schema = [
            'type' => 'object', 'additionalProperties' => false,
            'required' => ['main', 'order', 'drop', 'main_why'],
            'properties' => [
                'main' => ['type' => 'integer'],
                'order' => ['type' => 'array', 'items' => ['type' => 'integer']],
                'drop' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['image', 'why'],
                    'properties' => ['image' => ['type' => 'integer'], 'why' => ['type' => 'string']]]],
                'main_why' => ['type' => 'string'],
            ],
        ];

        $r = app(LeadAi::class)->json($store, $prompt, $schema, 'low', 2000, array_map([self::class, 'thumb'], $urls));

        return self::normalize($r, $n);
    }

    /** The AI answer → valid 0-based indexes: main first, every photo either kept or dropped, never fewer than 1 kept */
    public static function normalize(array $r, int $n): array
    {
        $valid = fn ($i) => is_int($i) && $i >= 1 && $i <= $n;
        $drop = [];
        foreach ((array) ($r['drop'] ?? []) as $d) {
            $i = $d['image'] ?? null;
            if ($valid($i) && ! isset($drop[$i - 1])) {
                $drop[$i - 1] = ['index' => $i - 1, 'why' => Str::limit(trim((string) ($d['why'] ?? '')), 120, '')];
            }
        }
        $order = [];
        $main = $r['main'] ?? null;
        if ($valid($main)) {
            $order[] = $main - 1;
            unset($drop[$main - 1]);   // the main photo is never dropped
        }
        foreach ((array) ($r['order'] ?? []) as $i) {
            if ($valid($i) && ! in_array($i - 1, $order, true) && ! isset($drop[$i - 1])) {
                $order[] = $i - 1;
            }
        }
        // Photos the answer forgot keep their place at the end
        for ($i = 0; $i < $n; $i++) {
            if (! in_array($i, $order, true) && ! isset($drop[$i])) {
                $order[] = $i;
            }
        }
        if (! $order) {
            throw new RuntimeException('AI 把所有图片都排除了');
        }

        return ['order' => $order, 'drop' => array_values($drop), 'main_why' => Str::limit(trim((string) ($r['main_why'] ?? '')), 200, '')];
    }

    /** A smaller copy for Claude to look at where the CDN makes one (alicdn: x.jpg_400x400.jpg) */
    public static function thumb(string $url): string
    {
        if (preg_match('#^https?://[^/]*alicdn\.com/.+\.(jpe?g|png|webp)$#i', $url)) {
            return $url.'_400x400.jpg';
        }

        return $url;
    }
}
