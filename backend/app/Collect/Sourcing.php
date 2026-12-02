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
