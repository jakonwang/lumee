<?php

namespace App\Themes;

/**
 * Merchant CSS (theme-wide "custom code" and each section's "custom CSS"), printed inside a <style> tag.
 *
 *  - clean(): what is stored. Control characters, "<" and "\" are removed (so "</style" and CSS escapes
 *    such as \3c are impossible), comments and @import / @charset / @namespace go, expression(),
 *    javascript:, vbscript:, behavior: and -moz-binding are removed, url() keeps only https://… and /…
 *    targets. The merchant's formatting is kept (an unfinished rule while typing is not thrown away).
 *  - normalize(): what is printed theme-wide: parsed and written back, rules with broken braces dropped.
 *  - scope(): a section's CSS: every selector prefixed with the section's selector (also inside @media /
 *    @supports / @container), :root / html / body become the section itself, @keyframes kept,
 *    @font-face / @page / @layer and anything else dropped.
 */
final class CustomCss
{
    /** Group at-rules whose children are rules. */
    private const GROUPS = ['media', 'supports', 'container'];

    public static function clean(string $css, int $max = 5000): string
    {
        $css = str_replace(["\r\n", "\r"], "\n", $css);
        $css = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $css) ?? '';
        $css = str_replace(['<', '\\'], '', $css);
        // Removing one thing can join the pieces of another ("javajavascript:script:"), so repeat until stable
        for ($i = 0; $i < 10; $i++) {
            $before = $css;
            $css = preg_replace('~/\*.*?(\*/|$)~s', '', $css) ?? '';
            $css = preg_replace('/@(?:import|charset|namespace)\b[^;{}]*;?/i', '', $css) ?? '';
            $css = preg_replace('/expression\s*\(|javascript\s*:|vbscript\s*:|behavior\s*:|-moz-binding/i', '', $css) ?? '';
            $css = preg_replace_callback('/url\s*\(\s*([\'"]?)(.*?)\1\s*\)/is', fn ($m) => self::safeUrl($m[2]) ? 'url("'.$m[2].'")' : 'none', $css) ?? '';
            // An url( that is never closed could swallow what follows
            $css = preg_replace('/url\s*\((?![^)]*\))/i', '', $css) ?? '';
            if ($css === $before) {
                break;
            }
        }
        $css = trim($css);
        if (mb_strlen($css) > $max) {
            $css = mb_substr($css, 0, $max);
            // Don't end inside a rule: cut back to the last complete one
            $end = strrpos($css, '}');
            $css = $end === false ? '' : substr($css, 0, $end + 1);
        }

        return trim($css);
    }

    /** Parsed and written back: only complete rules survive. */
    public static function normalize(string $css): string
    {
        return self::write(self::parse(self::clean($css, PHP_INT_MAX)), null);
    }

    /** Every rule limited to $scope (a selector such as [data-section-id="faq-1"]). */
    public static function scope(string $css, string $scope): string
    {
        return self::write(self::parse(self::clean($css, PHP_INT_MAX)), $scope);
    }

    private static function safeUrl(string $url): bool
    {
        $url = trim($url);

        return (bool) preg_match('~^(https://|/(?!/))~i', $url) && ! preg_match('/[\s"\'()<>]/', $url);
    }

    // ── A small CSS parser: enough to find rules, group at-rules and their bodies ──

    /**
     * @return list<array{kind: 'rule'|'at', prelude: string, body: ?string, children: ?array}>
     */
    private static function parse(string $css): array
    {
        $pos = 0;
        $closed = false;

        return self::parseList($css, $pos, false, $closed);
    }

    private static function parseList(string $css, int &$pos, bool $nested, bool &$closed): array
    {
        $closed = false;
        $out = [];
        $len = strlen($css);
        while ($pos < $len) {
            $prelude = self::readUntil($css, $pos, ['{', ';', '}']);
            if ($pos >= $len) {
                break;   // trailing text without a block: dropped
            }
            $ch = $css[$pos];
            if ($ch === '}') {
                $pos++;
                if ($nested) {
                    $closed = true;

                    return $out;
                }

                continue;   // stray closing brace
            }
            if ($ch === ';') {
                $pos++;

                continue;   // statements (a declaration outside a rule, @import…): dropped
            }
            $pos++;   // past "{"
            $prelude = trim($prelude);
            if (preg_match('/^@([a-z-]+)/i', $prelude, $m)) {
                $name = strtolower($m[1]);
                if (in_array($name, self::GROUPS, true) || preg_match('/^(-[a-z]+-)?keyframes$/', $name) || $name === 'layer') {
                    $inner = false;
                    $children = self::parseList($css, $pos, true, $inner);
                    if (! $inner) {
                        return $out;   // never closed: dropped
                    }
                    $out[] = ['kind' => 'at', 'name' => $name, 'prelude' => $prelude, 'body' => null, 'children' => $children];

                    continue;
                }
                $body = self::readBody($css, $pos);
                if ($body === null) {
                    return $out;
                }
                $out[] = ['kind' => 'at', 'name' => $name, 'prelude' => $prelude, 'body' => $body, 'children' => null];

                continue;
            }
            $body = self::readBody($css, $pos);
            if ($body === null) {
                return $out;   // unbalanced: the broken rule is dropped
            }
            if ($prelude !== '' && $body !== false) {
                $out[] = ['kind' => 'rule', 'name' => null, 'prelude' => $prelude, 'body' => $body, 'children' => null];
            }
        }

        return $out;
    }

    /** Text up to (not including) one of $stops, skipping strings and parentheses. */
    private static function readUntil(string $css, int &$pos, array $stops): string
    {
        $len = strlen($css);
        $start = $pos;
        $depth = 0;
        while ($pos < $len) {
            $ch = $css[$pos];
            if ($ch === '"' || $ch === "'") {
                $end = strpos($css, $ch, $pos + 1);
                $pos = $end === false ? $len : $end + 1;

                continue;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0 && in_array($ch, $stops, true)) {
                break;
            }
            $pos++;
        }

        return substr($css, $start, $pos - $start);
    }

    /**
     * Declarations up to the matching "}" (pos moves past it). null = never closed;
     * false = a nested block inside (CSS nesting isn't supported here): skipped.
     */
    private static function readBody(string $css, int &$pos): string|false|null
    {
        $body = self::readUntil($css, $pos, ['{', '}']);
        if ($pos >= strlen($css)) {
            return null;
        }
        if ($css[$pos] === '}') {
            $pos++;

            return trim($body);
        }
        // Nested "{": skip to the brace that closes this rule
        $depth = 0;
        $len = strlen($css);
        while ($pos < $len) {
            self::readUntil($css, $pos, ['{', '}']);
            if ($pos >= $len) {
                return null;
            }
            $depth += $css[$pos] === '{' ? 1 : -1;
            $pos++;
            if ($depth < 0) {
                return false;
            }
        }

        return null;
    }

    private static function write(array $nodes, ?string $scope): string
    {
        $out = [];
        foreach ($nodes as $n) {
            if ($n['kind'] === 'rule') {
                $sel = $scope === null ? $n['prelude'] : self::scopeSelector($n['prelude'], $scope);
                if ($sel !== '') {
                    $out[] = $sel.' { '.$n['body'].' }';
                }

                continue;
            }
            $name = $n['name'];
            if (in_array($name, self::GROUPS, true)) {
                $inner = self::write($n['children'], $scope);
                if ($inner !== '') {
                    $out[] = $n['prelude']." {\n".$inner."\n}";
                }
            } elseif (preg_match('/^(-[a-z]+-)?keyframes$/', $name)) {
                $frames = array_map(fn ($f) => $f['prelude'].' { '.$f['body'].' }', array_filter($n['children'], fn ($f) => $f['kind'] === 'rule'));
                $out[] = $n['prelude'].' { '.implode(' ', $frames).' }';
            } elseif ($scope === null && $n['children'] !== null) {
                $inner = self::write($n['children'], null);   // @layer, theme-wide
                if ($inner !== '') {
                    $out[] = $n['prelude']." {\n".$inner."\n}";
                }
            } elseif ($scope === null && in_array($name, ['font-face', 'page', 'property', 'counter-style', 'font-feature-values'], true)) {
                $out[] = $n['prelude'].' { '.$n['body'].' }';
            }
            // Inside a section: @font-face, @page, @layer and unknown at-rules are dropped
        }

        return implode("\n", $out);
    }

    /** "a, :root .b, body" → "[s] a, [s] .b, [s]". */
    private static function scopeSelector(string $selectors, string $scope): string
    {
        $parts = [];
        foreach (self::splitSelectors($selectors) as $sel) {
            $sel = trim($sel);
            if ($sel === '') {
                continue;
            }
            // Leading :root / html / body (any combination) stand for the section itself
            $rest = preg_replace('/^(?:(?::root|html|body)(?![\w-])\s*>?\s*)+/i', '', $sel, -1, $count);
            if ($count > 0) {
                $parts[] = trim($scope.' '.$rest);
            } else {
                $parts[] = $scope.' '.$sel;
            }
        }

        return implode(', ', $parts);
    }

    /** Split a selector list on top-level commas (not inside :is(…) or [attr="a,b"]). */
    private static function splitSelectors(string $s): array
    {
        $out = [];
        $depth = 0;
        $cur = '';
        $quote = null;
        for ($i = 0, $len = strlen($s); $i < $len; $i++) {
            $ch = $s[$i];
            if ($quote !== null) {
                $quote = $ch === $quote ? null : $quote;
            } elseif ($ch === '"' || $ch === "'") {
                $quote = $ch;
            } elseif ($ch === '(' || $ch === '[') {
                $depth++;
            } elseif ($ch === ')' || $ch === ']') {
                $depth = max(0, $depth - 1);
            } elseif ($ch === ',' && $depth === 0) {
                $out[] = $cur;
                $cur = '';

                continue;
            }
            $cur .= $ch;
        }
        $out[] = $cur;

        return $out;
    }
}
