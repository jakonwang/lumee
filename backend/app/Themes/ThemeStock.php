<?php

namespace App\Themes;

use App\Models\StoreMedia;
use App\Tenancy\CurrentStore;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The platform's picture library for the industry templates (config/theme_stock.php).
 *
 * Theme image fields hold a media id. Until a template is added to a store its pictures are not the
 * store's, so inside a preset config a library picture is a negative id (-(ID_BASE + its position in the
 * manifest)): fill() puts them into the empty image fields of a preset's home page, media() gives their
 * URLs for the preview, and install() copies the ones a config uses into the store's media library and
 * swaps in the real ids when the merchant adds the template. Only pictures whose file exists are ever used.
 */
final class ThemeStock
{
    public const ID_BASE = 1000000;

    private const EXTENSIONS = ['webp', 'jpg', 'png'];

    /** Sections whose pictures are a person or a mark, never a library photo. */
    private const SKIP = ['testimonials', 'press_logos', 'materials', 'certifications_bar', 'team', 'before_after'];

    /** Sections whose main picture is a wide banner. */
    private const HERO = ['hero', 'editorial_hero', 'slideshow', 'editorial_slideshow'];

    /** @var array<string, array{alt: string, prompt: string, role: string, industry: string}>|null */
    private static ?array $manifest = null;

    /** @var array<string, ?string> key => file path (null: no file) */
    private static array $files = [];

    public static function flush(): void
    {
        self::$manifest = null;
        self::$files = [];
    }

    /**
     * Every picture of the library by key ("jewelry/hero-1"), in manifest order.
     *
     * @return array<string, array{alt: string, prompt: string, role: string, industry: string}>
     */
    public static function manifest(): array
    {
        if (self::$manifest !== null) {
            return self::$manifest;
        }
        $out = [];
        foreach ((array) config('theme_stock.industries') as $industry => $def) {
            foreach (['hero', 'scene'] as $role) {
                foreach (array_values($def[$role] ?? []) as $n => $img) {
                    $out["$industry/$role-".($n + 1)] = ['alt' => $img['alt'], 'prompt' => $img['prompt'], 'role' => $role, 'industry' => $industry];
                }
            }
            foreach (array_values($def['products'] ?? []) as $n => $p) {
                $out["$industry/product-".($n + 1)] = [
                    'alt' => $p['title'], 'role' => 'product', 'industry' => $industry,
                    'prompt' => 'studio product photo of '.$p['title'].', centred, plain light backdrop, soft shadow, no text, no logo',
                ];
            }
        }

        return self::$manifest = $out;
    }

    public static function id(string $key): ?int
    {
        $i = array_search($key, array_keys(self::manifest()), true);

        return $i === false ? null : -(self::ID_BASE + $i);
    }

    public static function key(mixed $id): ?string
    {
        return is_int($id) && $id <= -self::ID_BASE ? (array_keys(self::manifest())[-$id - self::ID_BASE] ?? null) : null;
    }

    /** The picture's file, when there is one. */
    public static function file(string $key): ?string
    {
        if (array_key_exists($key, self::$files)) {
            return self::$files[$key];
        }
        $found = null;
        if (isset(self::manifest()[$key])) {
            foreach (self::EXTENSIONS as $ext) {
                if (is_file($f = rtrim((string) config('theme_stock.path'), '/\\').'/'.$key.'.'.$ext)) {
                    $found = $f;
                    break;
                }
            }
        }

        return self::$files[$key] = $found;
    }

    public static function url(string $key): ?string
    {
        $file = self::file($key);

        return $file ? rtrim((string) config('theme_stock.url'), '/').'/'.$key.'.'.pathinfo($file, PATHINFO_EXTENSION) : null;
    }

    /**
     * An industry's pictures of one role that have a file, in order.
     *
     * @return list<string>
     */
    public static function pool(string $industry, string $role): array
    {
        return array_values(array_filter(
            array_keys(self::manifest()),
            fn ($k) => self::manifest()[$k]['industry'] === $industry && self::manifest()[$k]['role'] === $role && self::file($k) !== null,
        ));
    }

    /** A template's card screenshot ("" or "-mobile"), when it has been made. */
    public static function screenshot(string $preset, string $suffix = ''): ?string
    {
        $dir = trim((string) config('theme_stock.screens'), '/');
        foreach (self::EXTENSIONS as $ext) {
            $rel = "$dir/$preset$suffix.$ext";
            if (is_file($f = rtrim((string) config('theme_stock.path'), '/\\').'/'.$rel)) {
                return rtrim((string) config('theme_stock.url'), '/').'/'.$rel.'?v='.filemtime($f);
            }
        }

        return null;
    }

    /**
     * Put the industry's pictures into the empty image fields of a (sanitized) config's home page: banners
     * get "hero" pictures, everything else "scene" pictures, each used once before any repeats. $turn (the
     * preset's position within its industry) moves the starting picture, so templates of one industry differ.
     */
    public static function fill(array $schema, array $config, string $industry, int $turn = 0): array
    {
        $pools = ['hero' => self::pool($industry, 'hero'), 'scene' => self::pool($industry, 'scene')];
        if (! $pools['hero'] && ! $pools['scene']) {
            return $config;
        }
        $next = ['hero' => $turn, 'scene' => $turn * 2];
        $take = function (string $role) use (&$next, $pools): ?int {
            $pool = $pools[$role] ?: $pools[$role === 'hero' ? 'scene' : 'hero'];

            return self::id($pool[$next[$role]++ % count($pool)]);
        };
        $fillFields = function (array $settings, array $fields, string $role) use ($take): array {
            foreach ($fields as $name => $field) {
                if (($field['type'] ?? '') === 'image' && empty($settings[$name]) && ! str_contains($name, 'mobile') && ! str_contains($name, 'logo')) {
                    $settings[$name] = $take($name === 'image' ? $role : 'scene');
                }
            }

            return $settings;
        };

        foreach ($config['sections'] ?? [] as $i => $s) {
            $type = $s['type'] ?? '';
            $def = $schema['sections'][$type] ?? null;
            if (! $def || in_array($type, self::SKIP, true)) {
                continue;
            }
            if ($type === 'newsletter' && ($s['settings']['layout'] ?? 'centered') !== 'split') {
                continue;   // only the split layout shows its picture
            }
            $role = in_array($type, self::HERO, true) ? 'hero' : 'scene';
            $s['settings'] = $fillFields($s['settings'] ?? [], $def['fields'] ?? [], $role);
            foreach ($s['blocks'] ?? [] as $j => $b) {
                $s['blocks'][$j]['settings'] = $fillFields($b['settings'] ?? [], $def['blocks'][$b['type'] ?? '']['fields'] ?? [], $role);
            }
            $config['sections'][$i] = $s;
        }

        return $config;
    }

    /**
     * The library pictures a config shows, for rendering a preview.
     *
     * @return array{0: array<int, string>, 1: array<int, array{0: string, 1: int, 2: int, 3: null, 4: null}>} [urls, meta] by id
     */
    public static function media(array $config): array
    {
        $urls = $meta = [];
        array_walk_recursive($config, function ($v) use (&$urls, &$meta) {
            if (($key = self::key($v)) !== null && ($url = self::url($key)) !== null) {
                $urls[$v] = $url;
                $meta[$v] = [self::manifest()[$key]['alt'], 50, 50, null, null];
            }
        });

        return [$urls, $meta];
    }

    /**
     * Copy the library pictures a config uses into the current store's media library and point the config
     * at the copies. A picture whose file is gone is cleared.
     */
    public static function install(array $config): array
    {
        $made = [];
        array_walk_recursive($config, function (&$v) use (&$made) {
            if (($key = self::key($v)) === null) {
                return;
            }
            $v = $made[$key] ??= self::copyToStore($key, 'theme')?->id;
        });

        return $config;
    }

    /** A library picture as bytes on the store's media disk: [disk, path, width, height, size], or null. */
    public static function copyFile(string $key, string $folder): ?array
    {
        $file = self::file($key);
        $bytes = $file ? @file_get_contents($file) : false;
        $info = $bytes ? @getimagesizefromstring($bytes) : false;
        if (! $info) {
            return null;
        }
        $disk = config('lumee.media_disk');
        $path = 'stores/'.app(CurrentStore::class)->id().'/'.$folder.'/'.Str::uuid().'.'.pathinfo($file, PATHINFO_EXTENSION);
        Storage::disk($disk)->put($path, $bytes, ['visibility' => 'public']);

        return ['disk' => $disk, 'path' => $path, 'width' => $info[0], 'height' => $info[1], 'size' => strlen($bytes)];
    }

    private static function copyToStore(string $key, string $folder): ?StoreMedia
    {
        $f = self::copyFile($key, $folder);

        return $f ? StoreMedia::create([...$f, 'alt' => self::manifest()[$key]['alt']]) : null;
    }
}
