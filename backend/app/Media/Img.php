<?php

namespace App\Media;

use App\Models\Domain;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;

/**
 * Responsive storefront images. Uploaded images (on the media disk) are served in a few widths as WebP through
 * /_img/{width}/{path} — made on first request, then kept on the disk next to the original (see ImageVariantController).
 * Images from elsewhere (external URLs, theme assets) are left as they are.
 *
 *   <img {{ \App\Media\Img::attrs($url, 'card') }} alt="…" loading="lazy">
 */
class Img
{
    /** Widths a variant can be made in (anything else is a 404, so nobody can fill the disk with sizes). */
    public const WIDTHS = [160, 320, 480, 640, 960, 1280, 1920];

    /** preset => [widths in srcset, sizes, width used for src] */
    public const PRESETS = [
        'hero' => [[640, 960, 1280, 1920], '100vw', 1280],
        'half' => [[480, 640, 960, 1280], '(max-width: 768px) 100vw, 50vw', 960],
        'product' => [[480, 640, 960, 1280], '(max-width: 900px) 100vw, 50vw', 960],
        'card' => [[320, 480, 640], '(max-width: 640px) 50vw, (max-width: 1024px) 33vw, 25vw', 480],
        'thumb' => [[160, 320], '96px', 160],
    ];

    public const VARIANT_DIR = '_variants';

    /**
     * Bumped when resize() starts making different pictures: it goes on the URL (?v=), so browsers and CDNs that keep
     * /_img/… for a year fetch the new one, and into the variant folder, so the server makes it again. 2: framed photos trimmed.
     */
    public const VERSION = 2;

    /** The file's path on the media disk when the URL points at an upload we can resize, else null. */
    public static function path(?string $url): ?string
    {
        if (! $url) {
            return null;
        }
        $base = Storage::disk(config('lumee.media_disk'))->url('');
        // Local disks: the URL's host can be APP_URL or the shop's own host — compare paths only
        $prefix = str_starts_with($base, 'http') && config('filesystems.disks.'.config('lumee.media_disk').'.driver') === 'local'
            ? (string) parse_url($base, PHP_URL_PATH)
            : $base;
        if (str_starts_with($prefix, '/') && ($host = parse_url($url, PHP_URL_HOST)) && ! self::ownHost((string) $host, $base)) {
            return null;   // another site's image that happens to have a similar path
        }
        $candidate = str_starts_with($prefix, '/') ? (string) parse_url($url, PHP_URL_PATH) : $url;
        if ($prefix === '' || ! str_starts_with($candidate, $prefix)) {
            return null;
        }
        $path = rawurldecode(substr($candidate, strlen($prefix)));

        return self::resizable($path) ? $path : null;
    }

    /** A host this app serves uploads from: APP_URL's / the disk URL's host, this request's host, or a store host. */
    private static function ownHost(string $host, string $base): bool
    {
        $host = strtolower($host);
        $mine = array_filter([parse_url($base, PHP_URL_HOST), parse_url((string) config('app.url'), PHP_URL_HOST), app()->runningInConsole() ? null : request()->getHost()]);
        if (in_array($host, array_map('strtolower', $mine), true)) {
            return true;
        }
        $root = strtolower((string) config('lumee.storefront_domain'));

        return ($root !== '' && str_ends_with($host, '.'.$root)) || Domain::withoutGlobalScopes()->where('host', $host)->exists();
    }

    public static function resizable(string $path): bool
    {
        return str_starts_with($path, 'stores/') && ! str_contains($path, '..')
            && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp'], true);
    }

    /** URL of the image at (at most) this width; the original URL when it can't be resized. */
    public static function url(?string $url, int $width): ?string
    {
        $path = self::path($url);

        return $path ? '/_img/'.$width.'/'.implode('/', array_map('rawurlencode', explode('/', $path))).'?v='.self::VERSION : $url;
    }

    /** src + srcset + sizes for an <img>. */
    public static function attrs(?string $url, string $preset = 'card'): HtmlString
    {
        [$widths, $sizes, $default] = self::PRESETS[$preset] ?? self::PRESETS['card'];
        if (! self::path($url)) {
            return new HtmlString('src="'.e((string) $url).'"');
        }
        $set = implode(', ', array_map(fn (int $w) => self::url($url, $w).' '.$w.'w', $widths));

        return new HtmlString('src="'.e(self::url($url, $default)).'" srcset="'.e($set).'" sizes="'.e($sizes).'"');
    }

    public static function variantPath(int $width, string $path): string
    {
        return self::VARIANT_DIR.'/v'.self::VERSION.'/'.$width.'/'.$path.'.webp';
    }

    /** Remove the made sizes of an original (when it's deleted or replaced). */
    public static function forget(string $disk, ?string $path): void
    {
        if ($path && self::resizable($path)) {
            Storage::disk($disk)->delete([
                ...array_map(fn (int $w) => self::variantPath($w, $path), self::WIDTHS),
                ...array_map(fn (int $w) => self::VARIANT_DIR.'/'.$w.'/'.$path.'.webp', self::WIDTHS),   // made before VERSION
            ]);
        }
    }

    /** Product photos (only these get a pasted-on canvas trimmed: theme banners are designed as they are). */
    public static function isProductPhoto(string $path): bool
    {
        return (bool) preg_match('#^stores/\d+/products/#', $path);
    }

    /**
     * Scale down to the width (never up) and encode as WebP. Null when the image can't be read.
     * $trim: take off a canvas a product shot was pasted onto (see frame()).
     */
    public static function resize(string $bytes, int $width, bool $trim = false): ?string
    {
        @ini_set('memory_limit', '512M');   // large uploads (up to 8000px) need room while decoding
        $src = @imagecreatefromstring($bytes);
        if (! $src) {
            return null;
        }
        if ($trim && ($box = self::frame($src))) {
            [$bx, $by, $bw, $bh, $white] = $box;
            if ($white) {
                // A white shot on a pale canvas: trim the canvas above and below (a chain then runs off the top, as in a
                // real shot) and paint the sides white, which melts into the tile colour on the storefront
                imagepalettetotruecolor($src);
                $c = imagecolorallocate($src, 255, 255, 255);
                $sh = imagesy($src);
                imagefilledrectangle($src, 0, 0, $bx - 1, $sh - 1, $c);
                imagefilledrectangle($src, $bx + $bw, 0, imagesx($src) - 1, $sh - 1, $c);
                if ($cropped = imagecrop($src, ['x' => 0, 'y' => $by, 'width' => imagesx($src), 'height' => $bh])) {
                    imagedestroy($src);
                    $src = $cropped;
                }
            } elseif ($cropped = imagecrop($src, ['x' => $bx, 'y' => $by, 'width' => $bw, 'height' => $bh])) {
                imagedestroy($src);   // a tinted shot: keep just the shot
                $src = $cropped;
            }
        }
        $w = imagesx($src);
        $h = imagesy($src);
        if ($w > $width) {
            $dst = imagecreatetruecolor($width, max(1, (int) round($h * $width / $w)));
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
            imagecopyresampled($dst, $src, 0, 0, 0, 0, imagesx($dst), imagesy($dst), $w, $h);
            imagedestroy($src);
            $src = $dst;
        } else {
            imagepalettetotruecolor($src);
            imagealphablending($src, false);
            imagesavealpha($src, true);
        }
        ob_start();
        $ok = function_exists('imagewebp') ? imagewebp($src, null, 80) : imagejpeg($src, null, 82);
        $out = (string) ob_get_clean();
        imagedestroy($src);

        return $ok && $out !== '' ? $out : null;
    }

    /**
     * A product photo pasted onto a plain canvas (a pale backing around a white or tinted shot): the inner photo's box
     * [x, y, w, h, white?] (white?: the shot's own background is white), else null. On a shop's studio-tone tiles the canvas and the photo are two colours, so the card shows
     * a box inside a box; trimmed, the photo fills the tile. Only when every corner is the canvas colour and the inner
     * photo's edges differ from it almost all the way along: a product floating on a plain backdrop (a chain touching
     * the box here and there) and lifestyle shots are left alone.
     */
    public static function frame(\GdImage $img): ?array
    {
        $W = imagesx($img);
        $H = imagesy($img);
        if ($W < 64 || $H < 64) {
            return null;
        }
        // Work on a small copy: plenty for finding edges, and quick on 8000px uploads
        $scale = min(1, 320 / max($W, $H));
        $w = max(1, (int) round($W * $scale));
        $h = max(1, (int) round($H * $scale));
        $s = imagecreatetruecolor($w, $h);
        imagefill($s, 0, 0, imagecolorallocate($s, 255, 255, 255));   // transparent PNG areas count as white
        imagecopyresampled($s, $img, 0, 0, 0, 0, $w, $h, $W, $H);
        $px = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($s, $x, $y);
                $px[$y][$x] = [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
            }
        }
        imagedestroy($s);

        $tol = 9;
        $near = fn (array $a, array $b) => abs($a[0] - $b[0]) <= $tol && abs($a[1] - $b[1]) <= $tol && abs($a[2] - $b[2]) <= $tol;
        $bg = $px[1][1];
        foreach ([$px[1][$w - 2], $px[$h - 2][1], $px[$h - 2][$w - 2]] as $corner) {
            if (! $near($bg, $corner)) {
                return null;
            }
        }
        // Share of a row / column that is not canvas
        $rowOff = function (int $y, int $x0, int $x1) use ($px, $bg, $near) {
            $n = 0;
            for ($x = $x0; $x <= $x1; $x++) {
                $n += $near($px[$y][$x], $bg) ? 0 : 1;
            }

            return $n / max(1, $x1 - $x0 + 1);
        };
        $colOff = function (int $x, int $y0, int $y1) use ($px, $bg, $near) {
            $n = 0;
            for ($y = $y0; $y <= $y1; $y++) {
                $n += $near($px[$y][$x], $bg) ? 0 : 1;
            }

            return $n / max(1, $y1 - $y0 + 1);
        };
        [$top, $bottom, $left, $right] = [0, $h - 1, 0, $w - 1];
        while ($top < $bottom && $rowOff($top, 0, $w - 1) < 0.02) {
            $top++;
        }
        while ($bottom > $top && $rowOff($bottom, 0, $w - 1) < 0.02) {
            $bottom--;
        }
        while ($left < $right && $colOff($left, $top, $bottom) < 0.02) {
            $left++;
        }
        while ($right > $left && $colOff($right, $top, $bottom) < 0.02) {
            $right--;
        }
        $bw = $right - $left + 1;
        $bh = $bottom - $top + 1;
        // Nothing to trim (a canvas thinner than ~2%), or too little left to be a photo
        if (($left + ($w - 1 - $right) + $top + ($h - 1 - $bottom)) < 0.04 * ($w + $h) || $bw * $bh < 0.2 * $w * $h) {
            return null;
        }
        // Step in a little past soft edges, then the box's sides must be photo almost all the way along
        $in = 2;
        if ($bw <= 2 * $in + 4 || $bh <= 2 * $in + 4) {
            return null;
        }
        foreach ([$rowOff($top + $in, $left + $in, $right - $in), $rowOff($bottom - $in, $left + $in, $right - $in),
            $colOff($left + $in, $top + $in, $bottom - $in), $colOff($right - $in, $top + $in, $bottom - $in)] as $share) {
            if ($share < 0.9) {
                return null;
            }
        }
        // Is the shot itself on white? (its edges, mostly)
        $edge = [];
        for ($x = $left + $in; $x <= $right - $in; $x++) {
            $edge[] = $px[$top + $in][$x];
            $edge[] = $px[$bottom - $in][$x];
        }
        for ($y = $top + $in; $y <= $bottom - $in; $y++) {
            $edge[] = $px[$y][$left + $in];
            $edge[] = $px[$y][$right - $in];
        }
        $whiteish = count(array_filter($edge, fn ($c) => min($c) >= 246));
        $white = $whiteish >= 0.85 * count($edge);
        // Back to full size, trimmed slightly inside the edge so no line of canvas shows
        $x = (int) ceil(($left + $in) / $scale);
        $y = (int) ceil(($top + $in) / $scale);

        return [$x, $y, max(1, (int) floor(($right - $in + 1) / $scale) - $x), max(1, (int) floor(($bottom - $in + 1) / $scale) - $y), $white];
    }
}
