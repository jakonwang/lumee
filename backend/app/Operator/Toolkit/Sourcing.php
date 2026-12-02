<?php

namespace App\Operator\Toolkit;

use App\Collect\Sourcing as Searches;
use App\Models\OperatorAction;
use App\Models\SourcingTask;
use App\Operator\Tools;
use RuntimeException;

/**
 * Automatic product sourcing (自动选品): the manager queues searches on 1688 / Temu / SHEIN / AliExpress, the browser
 * extension's autopilot runs them in the merchant's logged-in browser and fills the review pool, and the next run
 * picks the good ones from list_review_pool and publishes them.
 */
class Sourcing extends ToolkitGroup
{
    public static function meta(): array
    {
        return [
            'list_sourcing_searches' => ['area' => 'products', 'risk' => 'read', 'label' => '查看选品搜索'],
            'queue_sourcing_search' => ['area' => 'products', 'limit' => 'sourcing_searches_per_day', 'period' => 'day', 'risk' => 'low', 'default' => 'auto', 'undo' => true, 'label' => '安排选品搜索'],
        ];
    }

    public function definitions(Tools $ctx, array $settings): array
    {
        $sites = implode(', ', array_map(fn ($k, $s) => "{$k} ({$s['name']}, prices in {$s['currency']})", array_keys(Searches::SITES), Searches::SITES));

        return [
            self::def($ctx, 'list_sourcing_searches', 'Product searches you queued for the browser extension (自动选品): status, products found and collected into the review pool, errors; and whether the extension\'s autopilot is online.', []),
            self::def($ctx, 'queue_sourcing_search', "Find new products yourself: queue a search on a supplier / marketplace site. The merchant's browser extension runs it (logged in, at a human pace), collects up to max_items products you haven't collected yet into the review pool, and a later run of yours reviews them (list_review_pool) and publishes the good ones. Sites: {$sites}. 1688 is the factory source (lowest cost; its cross-border finder ranks results by sales and repurchase rate and takes English or Chinese keywords); Temu / SHEIN / AliExpress show what sells. Use specific keywords (style + material + type), one idea per search.", [
                'site' => ['type' => 'string', 'enum' => array_keys(Searches::SITES)],
                'keyword' => ['type' => 'string', 'description' => 'The search words, e.g. "316L钛钢 耳环 金色" or "gold huggie hoop earrings"'],
                'max_items' => ['type' => 'integer', 'description' => '1–'.Searches::MAX_ITEMS.' products to collect (default 10)'],
                'note' => ['type' => 'string', 'description' => 'What you are looking for, in Chinese (shown to the merchant)'],
                'reason' => self::reason(),
            ], ['site', 'keyword']),
        ];
    }

    public function act(string $name, array $in, int $remaining): array
    {
        return match ($name) {
            'list_sourcing_searches' => [$this->list()],
            'queue_sourcing_search' => $this->queue($in),
        };
    }

    public function undo(OperatorAction $a): void
    {
        $t = SourcingTask::find((int) ($a->undo['task_id'] ?? 0)) ?? throw new RuntimeException('这个搜索已经不存在了');
        if ($t->status !== 'queued') {
            throw new RuntimeException('插件已经开始或完成了这个搜索');
        }
        $t->forceFill(['status' => 'cancelled'])->save();
    }

    private function queue(array $in): array
    {
        $t = app(Searches::class)->queue($in, $this->ctx->run()->id);

        return [['task_id' => $t->id, 'site' => $t->site, 'keyword' => $t->keyword, 'max_items' => $t->max_items,
            'note' => Searches::online($this->store()) ? null : '浏览器插件的「自动选品」现在不在线：搜索会排队，等商家打开浏览器后自动运行'],
            ['sourcing_task', $t->id], ['task_id' => $t->id]];
    }

    private function list(): array
    {
        $store = $this->store();

        return [
            'autopilot_online' => Searches::online($store),
            'autopilot_last_seen' => Searches::lastSeen($store),
            'searches' => SourcingTask::where(fn ($q) => $q->whereIn('status', ['queued', 'running'])->orWhere('updated_at', '>=', now()->subDays(14)))
                ->latest('id')->limit(30)->get()->map(fn (SourcingTask $t) => [
                    'task_id' => $t->id, 'site' => $t->site, 'keyword' => $t->keyword, 'status' => $t->status, 'max_items' => $t->max_items,
                    'found' => $t->found, 'collected' => $t->collected, 'error' => $t->error, 'created' => $t->created_at?->toDateString(),
                ])->all(),
        ];
    }
}
