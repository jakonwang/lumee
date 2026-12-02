<?php

namespace App\Ai;

use App\Models\Store;
use App\Operator\OperatorSettings;
use Illuminate\Support\Facades\DB;

/**
 * Which Claude model a task uses, what it costs, and the store's AI spend this month.
 *
 * The merchant picks the AI level (AI 店长 › 设置 › ai_model):
 *  - quality (default): Claude Opus 5.5 for everything.
 *  - economy: routine work (hourly checks, chat, lead scoring) on Claude Sonnet 5.5, about half the price;
 *    planning, weekly reviews and customer-facing writing stay on Opus.
 */
class AiModels
{
    public const OPUS = 'claude-opus-5-5';

    public const SONNET = 'claude-sonnet-5-5';

    public const LEVELS = ['quality', 'economy'];

    /** USD per million tokens */
    public const PRICES = [
        self::OPUS => ['input' => 4.0, 'output' => 20.0, 'cache_read' => 0.20, 'cache_write' => 5.0],
        self::SONNET => ['input' => 2.0, 'output' => 10.0, 'cache_read' => 0.10, 'cache_write' => 2.5],
    ];

    public const WEB_SEARCH = 0.01;

    /** $task: routine (frequent, simple) or reasoning (planning, writing people read) */
    public static function for(Store $store, string $task): string
    {
        return $task === 'routine' && OperatorSettings::get($store)['ai_model'] === 'economy' ? self::SONNET : self::OPUS;
    }

    /** AI manager runs: hourly checks and chats are routine; daily plans and weekly reviews need the best model */
    public static function forRun(Store $store, ?string $kind): string
    {
        return self::for($store, in_array($kind, ['hourly', 'chat'], true) ? 'routine' : 'reasoning');
    }

    /** @param array{input?: int, output?: int, cache_read?: int, cache_write?: int, search?: int} $u */
    public static function cost(string $model, array $u): float
    {
        $p = self::PRICES[$model] ?? self::PRICES[self::OPUS];

        return (($u['input'] ?? 0) * $p['input'] + ($u['output'] ?? 0) * $p['output']
            + ($u['cache_read'] ?? 0) * $p['cache_read'] + ($u['cache_write'] ?? 0) * $p['cache_write']) / 1_000_000
            + ($u['search'] ?? 0) * self::WEB_SEARCH;
    }

    /** Record a call made outside the AI manager's runs (those count on operator_runs) */
    public static function record(Store $store, string $feature, string $model, array $u): void
    {
        rescue(fn () => DB::table('ai_usage')->insert([
            'store_id' => $store->id, 'feature' => mb_substr($feature, 0, 40), 'model' => $model,
            'input_tokens' => ($u['input'] ?? 0) + ($u['cache_read'] ?? 0) + ($u['cache_write'] ?? 0),
            'output_tokens' => $u['output'] ?? 0, 'cost_usd' => round(self::cost($model, $u), 4), 'created_at' => now(),
        ]), null, true);
    }

    /** Other AI features' spend since $from (the AI manager's runs are added by Operator::monthSpent) */
    public static function spentSince(Store $store, \DateTimeInterface $from): float
    {
        return (float) DB::table('ai_usage')->where('store_id', $store->id)->where('created_at', '>=', $from)->sum('cost_usd');
    }
}
