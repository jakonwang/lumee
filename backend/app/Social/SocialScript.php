<?php

namespace App\Social;

use App\Content\BrandKit;
use App\LeadFinder\LeadAi;
use App\Models\Product;
use App\Models\Store;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The script of a social video: which photo each shot starts from, how the camera moves (Klipmill prompt), the line shown
 * on screen, plus the post caption and hashtags. Written by AI from the product's facts and photos when the store has
 * AI set up, otherwise from a template. Shoppers see all of it, so it is English and never claims what the facts don't.
 * Nothing is saved: the merchant edits the draft before making the video.
 */
class SocialScript
{
    /** Camera moves for template shots, in order */
    private const MOVES = [
        'Slow cinematic push-in toward the product',
        'Gentle orbit around the product, light glinting on its surface',
        'Extreme close-up slowly gliding across the product details',
        'Slow pull-back revealing the whole product',
        'Soft parallax slide from left to right',
    ];

    /**
     * @return array{shots: array<int, array{image_id: int, prompt: string, line: string, duration: int}>, caption: string, hashtags: string[], ai: bool}
     */
    public function plan(Store $store, Product $product, int $count): array
    {
        $count = max(1, min(\App\Models\SocialVideo::MAX_SHOTS, $count));
        $images = $product->images()->get()->reject(fn ($i) => $i->isVideo())->values();
        if ($images->isEmpty()) {
            throw new \RuntimeException(__('这个商品还没有图片'));
        }
        if (LeadAi::ready($store)) {
            try {
                return $this->withAi($store, $product, $images->all(), $count);
            } catch (Throwable $e) {
                Log::warning('social script AI failed, using the template', ['product' => $product->id, 'error' => $e->getMessage()]);
            }
        }

        return $this->template($store, $product, $images->all(), $count);
    }

    public static function defaultPrompt(Store $store, Product $product, ?string $move = null): string
    {
        $kit = BrandKit::for($store)->all();

        return implode(' ', array_filter([
            'Short product video for social media.',
            ($move ?? 'Smooth, slow cinematic camera movement (gentle push-in or orbit)').', soft natural light and subtle reflections.',
            'Keep the product exactly as in the photo: same shape, colour, material, details and logo. Do not add, remove or change anything on the product.',
            'Product: '.Str::limit($product->title, 120).'.',
            $kit['positioning'] !== '' ? 'Brand mood: '.Str::limit($kit['positioning'], 160).'.' : null,
            'No text, no captions, no watermark, no people unless already in the photo.',
        ]));
    }

    /** Lower-case words without "#", spaces or punctuation; at most 10 */
    public static function cleanHashtags(array $tags): array
    {
        return collect($tags)
            ->map(fn ($t) => strtolower(preg_replace('/[^\p{L}\p{N}_]+/u', '', (string) $t)))
            ->filter(fn ($t) => $t !== '' && mb_strlen($t) <= 40)
            ->unique()->take(10)->values()->all();
    }

    private function withAi(Store $store, Product $product, array $images, int $count): array
    {
        $kit = BrandKit::for($store)->all();
        $facts = json_encode([
            'title' => $product->title,
            'description' => mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags((string) $product->description))), 0, 3000),
            'product_type' => $product->getRawOriginal('product_type'),
            'tags' => $product->tags,
        ], JSON_UNESCAPED_UNICODE);
        $photos = [];
        foreach (array_slice($images, 0, 6) as $img) {
            $bytes = Storage::disk($img->disk)->get($img->path);
            $mime = $bytes ? (@getimagesizefromstring($bytes)['mime'] ?? '') : '';
            if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true) && strlen($bytes) < 4_500_000) {
                $photos[] = ['image' => $img, 'source' => ['media_type' => $mime, 'data' => base64_encode($bytes)]];
            }
        }
        if (! $photos) {
            return $this->template($store, $product, $images, $count);
        }
        $n = count($photos);
        $prompt = <<<TXT
        You plan a {$count}-shot vertical short video (TikTok / Instagram Reels) for one product of the online store "{$store->name}".
        Brand positioning: {$kit['positioning']}
        Audience: {$kit['audience']}
        Voice: {$kit['voice']}
        Product facts (JSON): {$facts}

        The {$n} images above are the product's photos (Image 1 … Image {$n}). Each shot is made by an image-to-video model that animates ONE photo.
        Return exactly {$count} shots, in order:
        - image: the photo number (1–{$n}) that shot starts from. Prefer the clearest photos; vary them when there are enough.
        - prompt: English instructions for the video model: the camera move and light (e.g. slow push-in, gentle orbit, close-up glide), 1–2 sentences.
          The product must stay exactly as photographed (shape, colour, material, logo); no text, no new people, no new objects on the product.
        - line: the short English text shown on screen during that shot, at most 60 characters. Shot 1 is a hook that stops the scroll,
          the middle shots show a benefit or detail, the last one a call to action (e.g. "Shop the link in bio"). No emoji, no hashtags.
        Also return:
        - caption: the English post caption, 1–3 short sentences, at most 300 characters, ends with a call to action. No hashtags in it.
        - hashtags: 5–8 relevant hashtags without "#", lower case, no spaces.
        Use only facts given. Never claim materials, sizes, discounts, shipping or qualities (e.g. "waterproof", "hypoallergenic") the facts don't state.
        TXT;
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['shots', 'caption', 'hashtags'], 'properties' => [
            'shots' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['image', 'prompt', 'line'],
                'properties' => ['image' => ['type' => 'integer'], 'prompt' => ['type' => 'string'], 'line' => ['type' => 'string']]]],
            'caption' => ['type' => 'string'],
            'hashtags' => ['type' => 'array', 'items' => ['type' => 'string']],
        ]];
        $r = app(LeadAi::class)->json($store, $prompt, $schema, 'low', 3000, array_column($photos, 'source'), null, 'content');

        $shots = [];
        foreach (array_slice((array) ($r['shots'] ?? []), 0, $count) as $i => $s) {
            $photo = $photos[max(1, min($n, (int) ($s['image'] ?? 1))) - 1]['image'];
            $move = trim((string) ($s['prompt'] ?? ''));
            $shots[] = [
                'image_id' => $photo->id,
                'prompt' => self::defaultPrompt($store, $product, $move !== '' ? rtrim(Str::limit($move, 400, ''), '.') : self::MOVES[$i % count(self::MOVES)]),
                'line' => Str::limit(trim((string) ($s['line'] ?? '')), 60, ''),
                'duration' => 5,
            ];
        }
        if (! $shots) {
            return $this->template($store, $product, $images, $count);
        }

        return ['shots' => $shots, 'caption' => Str::limit(trim((string) ($r['caption'] ?? '')), 300, ''),
            'hashtags' => self::cleanHashtags((array) ($r['hashtags'] ?? [])), 'ai' => true];
    }

    private function template(Store $store, Product $product, array $images, int $count): array
    {
        $title = Str::limit($product->title, 50, '');
        $lines = match ($count) {
            1 => [$title],
            2 => [$title, 'Shop the link in bio'],
            default => array_merge([$title, 'See every detail up close'], array_fill(0, $count - 3, ''), ['Shop the link in bio']),
        };
        $shots = [];
        for ($i = 0; $i < $count; $i++) {
            $shots[] = [
                'image_id' => $images[$i % count($images)]->id,
                'prompt' => self::defaultPrompt($store, $product, self::MOVES[$i % count(self::MOVES)]),
                'line' => $lines[$i] ?? '',
                'duration' => 5,
            ];
        }
        $type = (string) $product->getRawOriginal('product_type');

        return [
            'shots' => $shots,
            'caption' => "{$title}, now at {$store->name}. Tap the link in bio to shop.",
            'hashtags' => self::cleanHashtags(array_merge([$type, $store->name], array_slice((array) $product->tags, 0, 5), ['newin', 'shopnow'])),
            'ai' => false,
        ];
    }
}
