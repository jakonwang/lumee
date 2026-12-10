<?php

namespace App\Collect;

use App\Models\SourcingTask;
use App\Models\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Product searches run by the browser extension's autopilot (自动选品). The server can't search 1688, Temu or SHEIN
 * itself (logins, bot checks, and we never get around those), so the AI manager queues a search here and the
 * extension, in the merchant's own logged-in browser, opens the search page, scans it, collects the products it
 * hasn't collected yet, and reports back. Captchas still stop it and wait for the merchant, as in batch mode.
 */
class Sourcing
{
    /** site => name, search page, the currency its prices are in */
    public const SITES = [
        '1688' => ['name' => '1688', 'currency' => 'CNY'],
        'temu' => ['name' => 'Temu', 'currency' => 'USD'],
        'shein' => ['name' => 'SHEIN', 'currency' => 'USD'],
        'aliexpress' => ['name' => 'AliExpress', 'currency' => 'USD'],
    ];

    public const AIR_1688 = 'https://air.1688.com/app/1688-lp/landing-page/new-home/find-products.html?bizType=browser&customerId=AIBUY&lang=en';

    /** Sites whose search page takes the keyword typed in, not in the address */
    public const TYPED = ['1688'];

    public const MAX_ITEMS = 30;       // products one search may collect

    public const OPEN_MAX = 10;        // searches waiting at once

    public const STALE_MINUTES = 120;  // a search the extension took but never finished goes back in the queue

    public const ONLINE_MINUTES = 20;  // the autopilot asked for work this recently

    public static function searchUrl(string $site, string $keyword): string
    {
        $k = trim($keyword);

        return match ($site) {
            // 1688 跨境找货: English or Chinese keywords, cross-border sales and repurchase data, no login needed.
            // The keyword is typed in by the extension (the page doesn't read it from the address).
            '1688' => self::AIR_1688,
            'temu' => 'https://www.temu.com/search_result.html?search_key='.rawurlencode($k),
            'shein' => 'https://us.shein.com/pdsearch/'.rawurlencode($k).'/',
            'aliexpress' => 'https://www.aliexpress.com/w/wholesale-'.rawurlencode(preg_replace('/\s+/', '-', $k)).'.html',
            default => throw new RuntimeException('不支持的网站：'.$site),
        };
    }

    public function queue(array $in, ?int $runId = null): SourcingTask
    {
        $site = strtolower(trim((string) ($in['site'] ?? '')));
        if (! isset(self::SITES[$site])) {
            throw new RuntimeException('只能在这些网站搜索：'.implode(', ', array_keys(self::SITES)));
        }
        $keyword = Str::limit(trim(preg_replace('/\s+/u', ' ', (string) ($in['keyword'] ?? ''))), 120, '');
        if (mb_strlen($keyword) < 2) {
            throw new RuntimeException('搜索词太短');
        }
        if (SourcingTask::whereIn('status', ['queued', 'running'])->where('site', $site)->where('keyword', $keyword)->exists()) {
            throw new RuntimeException('这个搜索已经在排队了');
        }
        if (SourcingTask::whereIn('status', ['queued', 'running'])->count() >= self::OPEN_MAX) {
            throw new RuntimeException('已经有 '.self::OPEN_MAX.' 个搜索在排队，等浏览器插件跑完再加');
        }

        return SourcingTask::create([
            'run_id' => $runId, 'site' => $site, 'keyword' => $keyword,
            'max_items' => max(1, min(self::MAX_ITEMS, (int) ($in['max_items'] ?? 10))),
            'note' => Str::limit(trim((string) ($in['note'] ?? '')), 300, '') ?: null,
        ]);
    }

    /** The extension's autopilot asked for work just now (it is online) */
    public static function seen(Store $store): void
    {
        Cache::put(self::seenKey($store), now()->toIso8601String(), now()->addDay());
    }

    /** The extension asks for work: the oldest queued search (a stale running one counts as queued again). */
    public function claim(Store $store): ?SourcingTask
    {
        self::seen($store);
        SourcingTask::where('status', 'running')->where('claimed_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update(['status' => 'queued', 'claimed_at' => null]);
        $task = SourcingTask::where('status', 'queued')->oldest('id')->first();
        $task?->forceFill(['status' => 'running', 'claimed_at' => now(), 'error' => null])->save();

        return $task;
    }

    /** The extension's report: done / failed, or 'queued' to hand it back (a captcha stopped it before the search ran). */
    public function report(SourcingTask $task, array $r): SourcingTask
    {
        if ($task->status === 'cancelled') {
            return $task;   // the merchant stopped it meanwhile
        }
        $status = in_array($r['status'] ?? '', ['done', 'failed', 'queued'], true) ? $r['status'] : 'done';
        $task->forceFill([
            'status' => $status,
            'found' => max($task->found, (int) ($r['found'] ?? 0)),
            'error' => Str::limit((string) ($r['error'] ?? ''), 290, '') ?: null,
            'claimed_at' => $status === 'queued' ? null : $task->claimed_at,
            'finished_at' => in_array($status, ['done', 'failed'], true) ? now() : null,
        ])->save();

        return $task;
    }

    /**
     * Which of the products the extension found on a search page are really what the search was for. Search pages
     * mix in ads, "recommended for you" strips and, on 1688's finder, the landing page's own picks; sorted by sales
     * those float to the top and fill the review pool with unrelated products. Claude reads the titles when the store
     * has AI (any language: a Chinese keyword against English titles); otherwise the keyword's words must appear.
     *
     * @param  list<array{url: string, title?: ?string}>  $items
     * @return array{keep: list<string>, dropped: int, by: string}
     */
    public function screen(Store $store, SourcingTask $task, array $items): array
    {
        $items = array_values(array_filter($items, fn ($i) => is_string($i['url'] ?? null) && $i['url'] !== ''));
        if (! $items) {
            return ['keep' => [], 'dropped' => 0, 'by' => 'none'];
        }
        $titled = array_filter($items, fn ($i) => trim((string) ($i['title'] ?? '')) !== '');
        if (! $titled) {
            return ['keep' => array_column($items, 'url'), 'dropped' => 0, 'by' => 'none'];   // nothing to judge by
        }
        $keep = null;
        $by = 'words';
        if (\App\LeadFinder\LeadAi::ready($store)) {
            $keep = rescue(fn () => $this->screenWithAi($store, $task, array_values($titled)), null);
            $by = $keep === null ? 'words' : 'ai';
        }
        $keep ??= array_column(array_filter($titled, fn ($i) => self::matches($task->keyword, (string) $i['title'])), 'url');
        $keep = array_values(array_unique($keep));

        return ['keep' => $keep, 'dropped' => count($items) - count($keep), 'by' => $by];
    }

    /** @param list<array{url: string, title: string}> $items @return list<string> */
    private function screenWithAi(Store $store, SourcingTask $task, array $items): array
    {
        $kept = [];
        foreach (array_chunk($items, 80) as $chunk) {
            $list = collect($chunk)->map(fn ($i, $n) => ($n + 1).'. '.Str::limit(trim(preg_replace('/\s+/u', ' ', $i['title'])), 140, ''))->implode("\n");
            $data = app(\App\LeadFinder\LeadAi::class)->json($store,
                "A shop searched a supplier site for: \"{$task->keyword}\"".($task->note ? " (looking for: {$task->note})" : '').".\n"
                ."These product titles were on the results page. Some are ads, recommendations or unrelated products.\n\n{$list}\n\n"
                .'Return JSON: keep = the numbers of the products that ARE what was searched for (same kind of product; style, material or colour may differ). '
                .'Leave out anything of another product type (e.g. a phone case, clothing or a tool on an earrings search). Titles may be in any language.',
                ['type' => 'object', 'properties' => ['keep' => ['type' => 'array', 'items' => ['type' => 'integer']]], 'required' => ['keep'], 'additionalProperties' => false],
                'low', 2000, [], \App\Ai\AiModels::for($store, 'routine'), 'sourcing_screen');
            foreach ((array) ($data['keep'] ?? []) as $n) {
                if (isset($chunk[(int) $n - 1])) {
                    $kept[] = $chunk[(int) $n - 1]['url'];
                }
            }
        }

        return $kept;
    }

    /**
     * Without AI: the title must contain the keyword's product words. Latin words match whole (a trailing s ignored),
     * Chinese ones by two-character pieces ("珍珠耳环" → 珍珠, 珠耳, 耳环). Half the words is enough: titles add and drop words.
     */
    public static function matches(string $keyword, string $title): bool
    {
        $title = mb_strtolower($title);
        $words = preg_split('/[\s,，、\/|+\-]+/u', mb_strtolower($keyword), -1, PREG_SPLIT_NO_EMPTY);
        $need = [];
        foreach ($words as $w) {
            if (preg_match('/\p{sc=Han}/u', $w)) {
                $han = preg_replace('/[^\p{sc=Han}]/u', '', $w);
                $len = mb_strlen($han);
                if ($len <= 2) {
                    $need[] = [$han];
                } else {
                    $need[] = array_map(fn ($i) => mb_substr($han, $i, 2), range(0, $len - 2));
                }
            } elseif (mb_strlen($w) >= 3 && ! in_array($w, ['for', 'the', 'and', 'with', 'women', 'woman', 'men', 'new', 'set', '2025', '2026'], true)) {
                $need[] = [preg_replace('/(es|s)$/u', '', $w)];
            }
        }
        if (! $need) {
            return true;
        }
        $hit = 0;
        foreach ($need as $pieces) {
            $found = count(array_filter($pieces, fn ($p) => $p !== '' && preg_match('/'.(preg_match('/\p{sc=Han}/u', $p) ? '' : '(?<![\p{L}\p{N}])').preg_quote($p, '/').'/u', $title)));
            if ($found >= max(1, (int) ceil(count($pieces) / 2))) {
                $hit++;
            }
        }

        return $hit >= max(1, (int) ceil(count($need) / 2));
    }

    public function payload(SourcingTask $t): array
    {
        return ['id' => $t->id, 'site' => $t->site, 'keyword' => $t->keyword, 'max_items' => $t->max_items,
            'url' => self::searchUrl($t->site, $t->keyword), 'currency' => self::SITES[$t->site]['currency'],
            'search' => in_array($t->site, self::TYPED, true),
            'tag' => 'AI选品：'.$t->keyword];
    }

    public static function lastSeen(Store $store): ?string
    {
        return Cache::get(self::seenKey($store));
    }

    public static function online(Store $store): bool
    {
        $seen = self::lastSeen($store);

        return $seen !== null && now()->diffInMinutes($seen, true) <= self::ONLINE_MINUTES;
    }

    private static function seenKey(Store $store): string
    {
        return 'collector-autopilot:'.$store->id;
    }
}
