<?php

namespace App\Operator\Toolkit;

use App\Models\ContentExperiment;
use App\Models\DesignExperiment;
use App\Models\OperatorAction;
use App\Models\Product;
use App\Operator\Tools;
use App\Storefront\PageCache;
use App\Testing\Experiments;
use App\Themes\DesignExperiments;
use RuntimeException;

/**
 * A/B tests (A/B 测试决策): running title / image tests with their numbers, a new title test, and deciding a test.
 * Whether a test may be decided is computed here from the raw counts (never taken from the AI): each version needs
 * the minimum visits and either a significant difference (p < 0.05) or the full sample size for the difference seen.
 */
class Testing extends ToolkitGroup
{
    public static function meta(): array
    {
        return [
            'list_experiments' => ['area' => 'testing', 'risk' => 'read', 'label' => '查看 A/B 测试'],
            'start_title_test' => ['area' => 'testing', 'limit' => 'experiments_per_week', 'period' => 'week', 'risk' => 'low', 'default' => 'auto', 'undo' => true, 'label' => '开始标题测试'],
            'finish_experiment' => ['area' => 'testing', 'limit' => 'experiments_per_week', 'period' => 'week', 'risk' => 'high', 'default' => 'auto', 'undo' => false, 'label' => '结束 A/B 测试'],
        ];
    }

    public function definitions(Tools $ctx, array $settings): array
    {
        return [
            self::def($ctx, 'list_experiments', 'Running A/B tests of product titles and main images (views and add-to-cart rate per version, uplift, p-value, the visits each version still needs, whether it can be decided), and the store design tests (read only).', []),
            self::def($ctx, 'start_title_test', 'Start an A/B test of a new title (B) for a product on sale against its current title (A), in the store\'s default language. One running test per product.', [
                'product_id' => ['type' => 'integer'], 'title_b' => ['type' => 'string', 'description' => 'Up to 255 characters, honest, same facts'], 'reason' => self::reason(),
            ], ['product_id', 'title_b']),
            self::def($ctx, 'finish_experiment', 'Decide a title / image test: winner "b" makes version B the product\'s real title or main image, "a" keeps the current one, null stops it without a winner. Refused until the numbers are conclusive (checked in code).', [
                'experiment_id' => ['type' => 'integer'], 'winner' => ['type' => ['string', 'null'], 'enum' => ['a', 'b', null]], 'reason' => self::reason(),
            ], ['experiment_id']),
        ];
    }

    public function act(string $name, array $in, int $remaining): array
    {
        return match ($name) {
            'list_experiments' => [$this->list()],
            'start_title_test' => $this->start($in),
            'finish_experiment' => $this->finish($in),
        };
    }

    public function propose(string $name, array $in): array
    {
        if ($name === 'finish_experiment') {
            $in['decision'] = $this->decidable(ContentExperiment::find((int) ($in['experiment_id'] ?? 0)) ?? throw new RuntimeException('找不到这个测试'), $in['winner'] ?? null);
        }

        return $in;
    }

    public function undo(OperatorAction $a): void
    {
        $e = ContentExperiment::find((int) ($a->undo['experiment_id'] ?? 0)) ?? throw new RuntimeException('测试已经不存在了');
        if ($e->status !== 'running') {
            throw new RuntimeException('测试已经结束');
        }
        $e->forceFill(['status' => 'stopped', 'ended_at' => now()])->save();
    }

    /** Can this test be decided? Throws with the numbers when it can't. */
    public static function decidable(ContentExperiment $e, ?string $winner): array
    {
        if ($e->status !== 'running') {
            throw new RuntimeException('这个测试已经结束了');
        }
        if ($winner !== null && ! in_array($winner, ['a', 'b'], true)) {
            throw new RuntimeException('winner 只能是 a、b 或 null');
        }
        $s = Experiments::stats($e);
        $p = Experiments::zTest((int) $e->a_views, (int) $e->a_carts, (int) $e->b_views, (int) $e->b_carts);
        $needed = Experiments::sampleSize($s['a_rate'] / 100, $s['b_rate'] / 100);
        $min = min((int) $e->a_views, (int) $e->b_views);
        $significant = $p !== null && $p < 0.05;
        $enough = $min >= Experiments::MIN_VIEWS && ($significant || ($needed !== null && $min >= $needed));
        if (! $enough) {
            throw new RuntimeException('数据还不够下结论：每个版本至少 '.Experiments::MIN_VIEWS.' 次浏览（现在 A '.$e->a_views.' / B '.$e->b_views.'）'
                .'，并且差异显著（p = '.($p === null ? '—' : round($p, 4)).'）或达到所需样本量（'.($needed ?? '—').'）');
        }
        if ($winner !== null && $significant && $winner !== $s['leader']) {
            throw new RuntimeException("数据显示 {$s['leader']} 版本更好，不能选 {$winner}");
        }

        return ['p_value' => $p === null ? null : round($p, 4), 'needed' => $needed, 'leader' => $s['leader'], 'uplift' => $s['uplift']];
    }

    private function list(): array
    {
        $tests = ContentExperiment::where('status', 'running')->latest('id')->limit(20)->get();
        $titles = Product::whereIn('id', $tests->pluck('product_id'))->get(['id', 'title'])->mapWithKeys(fn ($p) => [$p->id => $p->getRawOriginal('title')]);
        $design = class_exists(DesignExperiment::class) ? DesignExperiment::where('status', 'running')->latest('id')->limit(5)->get() : collect();

        return [
            'product_tests' => $tests->map(function (ContentExperiment $e) use ($titles) {
                $s = Experiments::stats($e);
                $needed = Experiments::sampleSize($s['a_rate'] / 100, $s['b_rate'] / 100);

                return ['experiment_id' => $e->id, 'product_id' => $e->product_id, 'product' => $titles[$e->product_id] ?? null, 'kind' => $e->kind,
                    'b' => $e->kind === 'title' ? $e->b_value : 'image #'.$e->b_value, 'a_views' => $e->a_views, 'b_views' => $e->b_views,
                    'a_cart_rate' => $s['a_rate'], 'b_cart_rate' => $s['b_rate'], 'uplift_pct' => $s['uplift'], 'p_value' => $s['p_value'], 'leader' => $s['leader'],
                    'needed_per_version' => $needed, 'days' => (int) $e->started_at?->diffInDays(now()),
                    'can_decide' => rescue(fn () => (bool) self::decidable($e, null), false, false)];
            })->all(),
            'design_tests' => $design->map(fn ($e) => ['id' => $e->id, 'name' => $e->name, ...array_intersect_key(DesignExperiments::stats($e), array_flip(['p_value', 'uplift', 'leader', 'ready', 'needed', 'days', 'advice']))])->all(),
            'min_views' => Experiments::MIN_VIEWS,
        ];
    }

    private function start(array $in): array
    {
        $product = Product::find((int) ($in['product_id'] ?? 0)) ?? throw new RuntimeException('找不到这个商品');
        if ($product->status !== 'active') {
            throw new RuntimeException('只能测试在售商品');
        }
        $title = trim((string) ($in['title_b'] ?? ''));
        if ($title === '' || mb_strlen($title) > 255) {
            throw new RuntimeException('新标题要在 1–255 个字符之间');
        }
        if (ContentExperiment::where('product_id', $product->id)->where('status', 'running')->exists()) {
            throw new RuntimeException('这个商品已经有一个正在进行的测试');
        }
        if ($title === trim((string) $product->getRawOriginal('title'))) {
            throw new RuntimeException('新标题和现在的标题一样');
        }
        $e = ContentExperiment::create(['product_id' => $product->id, 'kind' => 'title', 'b_value' => $title, 'status' => 'running', 'started_at' => now()]);

        return [['experiment_id' => $e->id, 'product_id' => $product->id, 'a' => $product->getRawOriginal('title'), 'b' => $title], ['product', $product->id], ['experiment_id' => $e->id]];
    }

    private function finish(array $in): array
    {
        $e = ContentExperiment::find((int) ($in['experiment_id'] ?? 0)) ?? throw new RuntimeException('找不到这个测试');
        $winner = $in['winner'] ?? null;
        $d = self::decidable($e, $winner);
        app(Experiments::class)->finish($e, $winner);
        PageCache::bump($this->store()->id);

        return [['experiment_id' => $e->id, 'winner' => $winner, ...$d], ['product', $e->product_id]];
    }
}
