<?php

namespace App\Themes;

use Illuminate\Support\Str;

/**
 * Blocks inside a section (slides, questions, quotes, product page parts…): config "blocks" of a section
 * type (config/themes.php, config/theme_blocks.php) and the header / footer regions.
 *
 *  - defaults(): a new section's blocks (ids "{type}-{n}").
 *  - migrate(): configs saved before blocks existed keep numbered fields (slide1_heading, q3, item2_title…);
 *    "legacy_blocks" says how they become blocks, using the OLD field definitions so a missing value gets the
 *    old default of that theme. Only the items that rendered then become blocks, in the same order.
 *  - sanitize(): untrusted blocks from the editor against the schema.
 */
final class SectionBlocks
{
    public const ID = '/^[a-z0-9_-]{1,40}$/';

    public const DEFAULT_MAX = 12;

    /** Field types that only label the editor form; never stored. */
    public const DISPLAY_TYPES = ['header', 'paragraph'];

    public static function isDisplay(array $field): bool
    {
        return in_array($field['type'] ?? null, self::DISPLAY_TYPES, true);
    }

    /** Default value of every stored field. */
    public static function fieldDefaults(array $fields): array
    {
        $out = [];
        foreach ($fields as $key => $f) {
            if (! self::isDisplay($f)) {
                $out[$key] = $f['default'] ?? null;
            }
        }

        return $out;
    }

    /** A new section's blocks: "default_blocks" (partial settings, the rest = field defaults). */
    public static function defaults(array $def): array
    {
        if (empty($def['blocks'])) {
            return [];
        }
        $out = [];
        $n = [];
        foreach ($def['default_blocks'] ?? [] as $b) {
            $type = $b['type'] ?? null;
            if (! isset($def['blocks'][$type])) {
                continue;
            }
            $n[$type] = ($n[$type] ?? 0) + 1;
            $out[] = [
                'id' => $b['id'] ?? "$type-{$n[$type]}",
                'type' => $type,
                'enabled' => (bool) ($b['enabled'] ?? true),
                'settings' => array_replace(self::fieldDefaults($def['blocks'][$type]['fields']),
                    array_intersect_key((array) ($b['settings'] ?? []), self::fieldDefaults($def['blocks'][$type]['fields']))),
            ];
        }

        return $out;
    }

    /** How many numbered items a legacy section had (promo grid: by layout). */
    private static function legacyCount(array $def, array $raw): int
    {
        $count = $def['legacy_blocks']['count'] ?? 0;
        if (is_array($count)) {
            $field = $count['field'];
            $value = $raw[$field] ?? null;
            $f = $def['fields'][$field] ?? null;
            if (! is_scalar($value) || ! $f || ! array_key_exists((string) $value, $f['options'] ?? [])) {
                $value = $f['default'] ?? null;
            }

            return (int) ($count['map'][(string) $value] ?? $count['default']);
        }

        return (int) $count;
    }

    /**
     * Blocks from a section saved with numbered fields. $coerce(field def, value) cleans one value.
     */
    public static function migrate(array $def, array $raw, callable $coerce): array
    {
        $legacy = $def['legacy_blocks'] ?? null;
        if (! $legacy || empty($def['blocks'])) {
            return self::defaults($def);
        }
        if (($legacy['special'] ?? null) === 'main_product') {
            // Product info: the standard parts; "show_perks" decides whether the perks part shows
            $blocks = self::defaults($def);
            $show = $coerce(['type' => 'checkbox', 'default' => true], $raw['show_perks'] ?? null);
            foreach ($blocks as $i => $b) {
                if ($b['type'] === 'perks') {
                    $blocks[$i]['enabled'] = (bool) $show;
                }
            }

            return $blocks;
        }

        $type = $legacy['block'];
        $blockFields = $def['blocks'][$type]['fields'];
        $out = [];
        for ($n = 1, $count = self::legacyCount($def, $raw); $n <= $count; $n++) {
            $settings = self::fieldDefaults($blockFields);
            foreach ($legacy['map'] as $key => $pattern) {
                $old = str_replace('{n}', (string) $n, $pattern);
                $oldDef = $legacy['fields'][$old] ?? ($blockFields[$key] ?? null);
                if ($oldDef) {
                    $settings[$key] = $coerce($oldDef, $raw[$old] ?? null);
                }
            }
            $present = $legacy['present_if'] ?? [];
            if ($present && ! collect($present)->contains(fn ($k) => ($settings[$k] ?? null) !== null && $settings[$k] !== '')) {
                continue;
            }
            $out[] = ['id' => "$type-$n", 'type' => $type, 'enabled' => true, 'settings' => $settings];
        }

        return $out;
    }

    /**
     * Clean untrusted blocks against a section's (or region's) schema: unknown types dropped, at most
     * "limit" of a type and "max_blocks" in all, required blocks put back (shown), ids unique.
     */
    public static function sanitize(array $def, mixed $rawBlocks, callable $coerce): array
    {
        $defs = $def['blocks'] ?? [];
        if (! $defs) {
            return [];
        }
        $max = (int) ($def['max_blocks'] ?? self::DEFAULT_MAX);
        $out = [];
        $ids = [];
        $perType = [];
        foreach (is_array($rawBlocks) ? array_values($rawBlocks) : [] as $raw) {
            $type = is_array($raw) && is_string($raw['type'] ?? null) ? $raw['type'] : null;
            $bdef = $type !== null ? ($defs[$type] ?? null) : null;
            if (! $bdef) {
                continue;
            }
            if (isset($bdef['limit']) && ($perType[$type] ?? 0) >= $bdef['limit']) {
                continue;
            }
            $perType[$type] = ($perType[$type] ?? 0) + 1;
            $id = is_string($raw['id'] ?? null) && preg_match(self::ID, $raw['id']) && ! isset($ids[$raw['id']]) ? $raw['id'] : self::newId($type, $ids);
            $ids[$id] = true;
            $values = [];
            $rawSettings = is_array($raw['settings'] ?? null) ? $raw['settings'] : [];
            foreach ($bdef['fields'] as $key => $f) {
                if (! self::isDisplay($f)) {
                    $values[$key] = $coerce($f, $rawSettings[$key] ?? null);
                }
            }
            $out[] = ['id' => $id, 'type' => $type, 'enabled' => ! empty($bdef['required']) || (bool) ($raw['enabled'] ?? true), 'settings' => $values];
        }

        // Required blocks are always there, at their place in the default order
        $order = array_values(array_unique(array_merge(array_column($def['default_blocks'] ?? [], 'type'), array_keys($defs))));
        foreach ($defs as $type => $bdef) {
            if (empty($bdef['required']) || in_array($type, array_column($out, 'type'), true)) {
                continue;
            }
            $rank = array_search($type, $order, true);
            $at = 0;
            foreach ($out as $i => $b) {
                if (array_search($b['type'], $order, true) < $rank) {
                    $at = $i + 1;
                }
            }
            $id = isset($ids["$type-1"]) ? self::newId($type, $ids) : "$type-1";
            $ids[$id] = true;
            $settings = [];
            foreach ($bdef['fields'] as $key => $f) {
                if (! self::isDisplay($f)) {
                    $settings[$key] = $coerce($f, null);
                }
            }
            array_splice($out, $at, 0, [['id' => $id, 'type' => $type, 'enabled' => true, 'settings' => $settings]]);
        }

        // Too many: drop from the end, never a required one
        for ($i = count($out) - 1; $i >= 0 && count($out) > $max; $i--) {
            if (empty($defs[$out[$i]['type']]['required'])) {
                array_splice($out, $i, 1);
            }
        }

        return array_values($out);
    }

    private static function newId(string $type, array $ids): string
    {
        do {
            $id = substr($type, 0, 33).'-'.Str::lower(Str::random(6));
        } while (isset($ids[$id]));

        return $id;
    }

    /**
     * A numbered field name of a section type → where it lives now: [block type, n, field] (null when it isn't one).
     * Used for market overrides and translations saved before blocks.
     */
    public static function legacyTarget(array $def, string $key): ?array
    {
        $legacy = $def['legacy_blocks'] ?? null;
        if (! $legacy || ! isset($legacy['map'])) {
            return null;
        }
        foreach ($legacy['map'] as $field => $pattern) {
            $re = '/^'.str_replace('\{n\}', '(\d+)', preg_quote($pattern, '/')).'$/';
            if (preg_match($re, $key, $m)) {
                return [$legacy['block'], (int) $m[1], $field];
            }
        }

        return null;
    }

    /** The numbered field a migrated block's field came from ("question-4", "answer" → "a4"), or null. */
    public static function legacyKey(array $def, string $blockId, string $field): ?string
    {
        $legacy = $def['legacy_blocks'] ?? null;
        $pattern = $legacy['map'][$field] ?? null;
        if (! $pattern || ! preg_match('/^'.preg_quote($legacy['block'], '/').'-(\d+)$/', $blockId, $m)) {
            return null;
        }

        return str_replace('{n}', $m[1], $pattern);
    }
}
