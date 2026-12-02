<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Is the shop's background work alive? The scheduler stamps a heartbeat every minute and queues a tiny job that
 * stamps the queue's; GET /internal/health (loopback or ?token=LUMEE_TLS_ASK_TOKEN) reports their age, the queue
 * backlog and failed jobs, with 503 when something is down — for an uptime monitor or the server's own checks.
 */
class Heartbeat
{
    public const STALE_SECONDS = 300;

    public static function beat(string $what): void
    {
        Cache::forever("lumee:heartbeat:{$what}", now()->timestamp);
    }

    public static function age(string $what): ?int
    {
        $at = Cache::get("lumee:heartbeat:{$what}");

        return $at === null ? null : max(0, now()->timestamp - (int) $at);
    }

    public static function report(): array
    {
        $scheduler = self::age('schedule');
        $queue = self::age('queue');
        $pending = rescue(fn () => DB::table(config('queue.connections.database.table', 'jobs'))->count(), null, false);
        $failed = rescue(fn () => DB::table(config('queue.failed.table', 'failed_jobs'))->where('failed_at', '>=', now()->subDay())->count(), null, false);
        $problems = array_values(array_filter([
            $scheduler === null || $scheduler > self::STALE_SECONDS ? 'scheduler not running (cron schedule:run)' : null,
            $queue === null || $queue > self::STALE_SECONDS ? 'queue worker not running (queue:work)' : null,
        ]));

        return ['ok' => ! $problems, 'problems' => $problems, 'scheduler_age_s' => $scheduler, 'queue_age_s' => $queue,
            'queue_pending' => $pending, 'failed_jobs_24h' => $failed, 'checked_at' => now()->toIso8601String()];
    }
}
