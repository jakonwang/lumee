<?php

namespace App\Content;

use App\Models\ProductImage;
use App\Models\Store;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Makes product images look like one brand (GD, no external service needed), 1600px tall in the brand ratio,
 * saved as WebP. A product shot on a plain (or removed) background is trimmed and placed on the brand
 * background colour with the margin; a photo with a scene (worn on a model, a lifestyle shot) fills the
 * whole frame, cropped from the centre — shrinking it into the margin would leave big empty bands. Optionally removes the background first with
 * remove.bg (the store's own key). The original file is kept, so it can always be reverted.
 * Processing always starts from the original, so repeated runs never degrade the image.
 */
class ImageStudio
{
    public const HEIGHT = 1600;

    public function standardize(Store $store, ProductImage $img, bool $removeBackground = false): ProductImage
    {
        $kit = BrandKit::for($store);
        $k = $kit->all();
        $source = $img->original_path ?: $img->path;
        $bytes = Storage::disk($img->disk)->get($source);
        if (! $bytes) {
            throw new RuntimeException('图片文件不存在');
        }
        if ($removeBackground) {
            $bytes = $this->removeBackground($kit, $bytes);
        }
        $src = @imagecreatefromstring($bytes);
        if (! $src) {
            throw new RuntimeException('无法读取这张图片');
        }
        imagepalettetotruecolor($src);
        // A supplier shot pasted onto a plain canvas (a grey backing round a white photo): keep just the photo, so its
        // own backdrop is what gets shifted to the brand colour and no box of it is left on the canvas
        $framed = null;   // the shot's own backdrop colour when it was cut out of such a canvas
        if (! $removeBackground && ($box = \App\Media\Img::frame($src))
            && ($inner = imagecrop($src, ['x' => $box[0], 'y' => $box[1], 'width' => $box[2], 'height' => $box[3]]))) {
            imagedestroy($src);
            $src = $inner;
            $framed = $box[4];
        }
        // A white framed shot is a product on white (a chain may touch a corner); a tinted one is a photo that fills the frame
        $scene = $framed === null ? $this->isScene($src) : ! $framed;
        $backdrop = null;   // a product photo's own plain backdrop colour (none for a cut-out or a scene)
        $clipped = ['left' => false, 'right' => false, 'top' => false, 'bottom' => false];
        if (! $scene) {
            if (imagecolorsforindex($src, imagecolorat($src, 0, 0))['alpha'] < 100) {
                $backdrop = $framed ? [255, 255, 255] : $this->backdrop($src);
                $clipped = $this->clippedSides($src, $backdrop);
            }
            $src = $this->trim($src);
        }

        // Canvas in the brand ratio: a cut-out product centred inside the margin, a scene photo filling it
        $h = self::HEIGHT;
        $w = (int) round($h * BrandKit::ratio($k['ratio']));
        $brand = sscanf($k['background'], '#%02x%02x%02x');
        // A photo on its own backdrop is laid on that colour, so no box of it shows; the backdrop is then shifted to the brand colour
        [$r, $g, $b] = $backdrop ?? $brand;
        $canvas = imagecreatetruecolor($w, $h);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, $r, $g, $b));
        imagealphablending($canvas, true);

        $sw = imagesx($src);
        $sh = imagesy($src);
        if ($scene) {
            // Crop the source to the brand ratio around its centre, then scale it to the canvas
            $cw = min($sw, (int) round($sh * $w / $h));
            $ch = min($sh, (int) round($sw * $h / $w));
            imagecopyresampled($canvas, $src, 0, 0, (int) (($sw - $cw) / 2), (int) (($sh - $ch) / 2), $w, $h, $cw, $ch);
        } else {
            // The margin goes round the product, except on a side where the photo already cuts through it:
            // there the product runs to the edge of the frame instead of stopping short in mid-air
            $pw = $w * $k['padding'] / 100;
            $ph = $h * $k['padding'] / 100;
            [$ml, $mr, $mt, $mb] = [$clipped['left'] ? 0 : $pw, $clipped['right'] ? 0 : $pw, $clipped['top'] ? 0 : $ph, $clipped['bottom'] ? 0 : $ph];
            $scale = min(($w - $ml - $mr) / $sw, ($h - $mt - $mb) / $sh, 2.0);   // never blow a small image up more than 2×
            $dw = (int) round($sw * $scale);
            $dh = (int) round($sh * $scale);
            $x = $this->place($clipped['left'], $clipped['right'], $w, $dw, $ml, $mr);
            $y = $this->place($clipped['top'], $clipped['bottom'], $h, $dh, $mt, $mb);
            imagecopyresampled($canvas, $src, $x, $y, 0, 0, $dw, $dh, $sw, $sh);
            if ($backdrop) {
                $this->tint($canvas, $backdrop, $brand);
            }
        }
        imagedestroy($src);

        ob_start();
        imagewebp($canvas, null, 86);
        $out = (string) ob_get_clean();
        imagedestroy($canvas);

        $path = "stores/{$store->id}/products/".Str::uuid().'.webp';
        Storage::disk($img->disk)->put($path, $out, ['visibility' => 'public']);
        if ($img->original_path && $img->path !== $img->original_path) {
            Storage::disk($img->disk)->delete($img->path);   // the previous processed version
        }
        $img->forceFill([
            'original_path' => $source, 'path' => $path, 'width' => $w, 'height' => $h, 'size' => strlen($out),
            'processed' => ['ratio' => $k['ratio'], 'background' => $k['background'], 'padding' => $scene ? 0 : $k['padding'], 'scene' => $scene,
                'clipped' => array_keys(array_filter($clipped)),
                'removed_background' => $removeBackground, 'at' => now()->toIso8601String()],
        ])->save();

        return $img;
    }

    public function revert(ProductImage $img): ProductImage
    {
        if (! $img->original_path) {
            return $img;
        }
        $bytes = Storage::disk($img->disk)->get($img->original_path);
        $info = $bytes ? @getimagesizefromstring($bytes) : false;
        Storage::disk($img->disk)->delete($img->path);
        $img->forceFill(['path' => $img->original_path, 'original_path' => null, 'processed' => null,
            'width' => $info[0] ?? $img->width, 'height' => $info[1] ?? $img->height, 'size' => $bytes ? strlen($bytes) : $img->size])->save();

        return $img;
    }

    /**
     * A photo with a scene rather than a product on a plain background: its four corners aren't all transparent
     * or the same light colour (white / grey studio backdrops are).
     */
    public function isScene(\GdImage $im): bool
    {
        $w = imagesx($im) - 1;
        $h = imagesy($im) - 1;
        $corners = array_map(fn ($xy) => imagecolorsforindex($im, imagecolorat($im, $xy[0], $xy[1])), [[0, 0], [$w, 0], [0, $h], [$w, $h]]);
        if (min(array_column($corners, 'alpha')) >= 100) {
            return false;   // transparent: a cut-out
        }
        foreach ($corners as $c) {
            $light = $c['red'] > 200 && $c['green'] > 200 && $c['blue'] > 200;
            if (! $light || abs($c['red'] - $corners[0]['red']) + abs($c['green'] - $corners[0]['green']) + abs($c['blue'] - $corners[0]['blue']) > 45) {
                return true;
            }
        }

        return false;
    }

    /** Where a product goes along one axis: against the edge its photo cuts it at, else centred between the margins. */
    private function place(bool $cutStart, bool $cutEnd, int $size, int $drawn, float $marginStart, float $marginEnd): int
    {
        if ($cutStart !== $cutEnd) {
            return $cutStart ? 0 : $size - $drawn;
        }

        return (int) round($marginStart + ($size - $marginStart - $marginEnd - $drawn) / 2);
    }

    /** The backdrop colour of a product photo: the average of its four corners. */
    private function backdrop(\GdImage $im): array
    {
        $w = imagesx($im) - 1;
        $h = imagesy($im) - 1;
        $sum = [0, 0, 0];
        foreach ([[0, 0], [$w, 0], [0, $h], [$w, $h]] as [$x, $y]) {
            $c = imagecolorsforindex($im, imagecolorat($im, $x, $y));
            $sum = [$sum[0] + $c['red'], $sum[1] + $c['green'], $sum[2] + $c['blue']];
        }

        return array_map(fn ($v) => (int) round($v / 4), $sum);
    }

    /**
     * The sides where the photo cuts through the product (a hoop running off the edge): a studio shot has only
     * backdrop along its edges, so a run of other colour on one means the product carries on past it.
     *
     * @return array{left: bool, right: bool, top: bool, bottom: bool}
     */
    public function clippedSides(\GdImage $im, array $backdrop): array
    {
        $w = imagesx($im);
        $h = imagesy($im);
        $count = function (int $x0, int $y0, int $dx, int $dy, int $n) use ($im, $backdrop) {
            $hits = 0;
            for ($i = 0; $i < $n; $i++) {
                $c = imagecolorsforindex($im, imagecolorat($im, $x0 + $dx * $i, $y0 + $dy * $i));
                if (abs($c['red'] - $backdrop[0]) + abs($c['green'] - $backdrop[1]) + abs($c['blue'] - $backdrop[2]) > 60) {
                    $hits++;
                }
            }

            return $hits >= max(3, $n * 0.01);
        };

        return [
            'left' => $count(0, 0, 0, 1, $h), 'right' => $count($w - 1, 0, 0, 1, $h),
            'top' => $count(0, 0, 1, 0, $w), 'bottom' => $count(0, $h - 1, 1, 0, $w),
        ];
    }

    /**
     * Shift a product photo's backdrop to the brand colour by multiplying the whole picture with brand ÷ backdrop:
     * the backdrop lands exactly on the brand colour and the product only takes the same faint tint, so there is
     * no box or halo. Left on its own backdrop when the brand colour is lighter or far from it (that would tint
     * the product visibly) or the GD build has no multiply.
     */
    private function tint(\GdImage $canvas, array $backdrop, array $brand): void
    {
        $f = array_map(fn ($b, $s) => $b / max(1, $s), $brand, $backdrop);
        if (max($f) > 1.0 || min($f) < 0.85 || ! defined('IMG_EFFECT_MULTIPLY')) {
            return;
        }
        if (min($f) < 1.0) {
            imagelayereffect($canvas, IMG_EFFECT_MULTIPLY);
            imagefilledrectangle($canvas, 0, 0, imagesx($canvas) - 1, imagesy($canvas) - 1,
                imagecolorallocate($canvas, ...array_map(fn ($v) => (int) round($v * 255), $f)));
            imagelayereffect($canvas, IMG_EFFECT_NORMAL);
        }
    }

    /** Cut away a plain border (the colour of the top-left corner, if it is light), so products sit consistently. */
    private function trim(\GdImage $im): \GdImage
    {
        $c = imagecolorsforindex($im, imagecolorat($im, 0, 0));
        $light = $c['red'] > 200 && $c['green'] > 200 && $c['blue'] > 200;
        if (! $light && $c['alpha'] < 100) {
            return $im;   // photo with a scene background: keep the composition
        }
        $box = self::contentBox($im, $c);
        if (! $box || $box[2] <= 20 || $box[3] <= 20) {
            return $im;
        }
        $cropped = imagecrop($im, ['x' => $box[0], 'y' => $box[1], 'width' => $box[2], 'height' => $box[3]]);
        if (! $cropped) {
            return $im;
        }
        imagedestroy($im);

        return $cropped;
    }

    /**
     * The box [x, y, w, h] round everything that isn't the backdrop $bg (or, for a cut-out, isn't transparent).
     * A strict tolerance (6 per channel), so a pale part of the product — the lower edge of a pearl, a clear stone — is
     * not taken for backdrop (GD's imagecropauto threshold cut those off), then one more step out so a soft edge is kept.
     * Found on a small copy, so it is quick on large uploads.
     *
     * @param  array{red: int, green: int, blue: int, alpha: int}  $bg
     */
    public static function contentBox(\GdImage $im, array $bg): ?array
    {
        $W = imagesx($im);
        $H = imagesy($im);
        $scale = min(1, 480 / max($W, $H));
        $w = max(1, (int) round($W * $scale));
        $h = max(1, (int) round($H * $scale));
        $s = imagecreatetruecolor($w, $h);
        imagealphablending($s, false);
        imagesavealpha($s, true);
        imagecopyresampled($s, $im, 0, 0, 0, 0, $w, $h, $W, $H);
        $cutout = $bg['alpha'] >= 100;
        $tol = 6;
        $rows = array_fill(0, $h, 0);
        $cols = array_fill(0, $w, 0);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($s, $x, $y);
                $content = $cutout
                    ? (($c >> 24) & 127) < 110
                    : abs((($c >> 16) & 255) - $bg['red']) > $tol || abs((($c >> 8) & 255) - $bg['green']) > $tol || abs(($c & 255) - $bg['blue']) > $tol;
                if ($content) {
                    $rows[$y]++;
                    $cols[$x]++;
                }
            }
        }
        imagedestroy($s);
        // A row / column holds the product when a couple of its pixels differ (one alone is noise in a JPEG backdrop)
        $first = fn (array $counts) => array_key_first(array_filter($counts, fn ($n) => $n >= 2));
        $last = fn (array $counts) => array_key_last(array_filter($counts, fn ($n) => $n >= 2));
        $top = $first($rows);
        if ($top === null) {
            return null;   // nothing but backdrop
        }
        $pad = 2;
        $x0 = max(0, $first($cols) - $pad);
        $y0 = max(0, $top - $pad);
        $x1 = min($w - 1, $last($cols) + $pad);
        $y1 = min($h - 1, $last($rows) + $pad);
        $X = (int) floor($x0 / $scale);
        $Y = (int) floor($y0 / $scale);

        return [$X, $Y, min($W, (int) ceil(($x1 + 1) / $scale)) - $X, min($H, (int) ceil(($y1 + 1) / $scale)) - $Y];
    }

    private function removeBackground(BrandKit $kit, string $bytes): string
    {
        $key = $kit->removeBgKey() ?? throw new RuntimeException('还没有填写 remove.bg API Key（在「内容工坊 › 品牌规范」里填写）');
        $res = Http::timeout(60)->withHeaders(['X-Api-Key' => $key])
            ->attach('image_file', $bytes, 'image')
            ->post('https://api.remove.bg/v1.0/removebg', ['size' => 'auto', 'format' => 'png']);
        if (! $res->successful()) {
            throw new RuntimeException(match ($res->status()) {
                402 => 'remove.bg 额度不足，请充值后再试',
                403 => 'remove.bg API Key 无效',
                429 => 'remove.bg 请求太频繁，请稍后再试',
                default => 'remove.bg 抠图失败（HTTP '.$res->status().'）',
            });
        }

        return $res->body();
    }
}
