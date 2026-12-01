<?php

namespace App\Operator;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\LeadFinder\LeadAi;
use App\LeadFinder\LeadSettings;
use App\Markets\ShoppingCalendar;
use App\Models\CollectedItem;
use App\Models\Lead;
use App\Models\Market;
use App\Models\OperatorRun;
use App\Models\Product;
use App\Models\ProductOpportunity;
use App\Models\SeoPage;
use App\Models\Store;
use App\Themes\DesignInsights;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The AI store manager (AI 店长). Once a day: give Claude the store's numbers, let it plan the day and run the
 * store's own tools (App\Operator\Tools, which enforce the merchant's limits), then keep its report.
 *
 * Built on the Messages API with our own tool loop: every tool reads or changes this store's database, so
 * the loop runs here, next to it. Cost is counted per call and the run stops at the merchant's daily budget.
 */
class Operator
{
    public const MAX_TURNS = 30;

    /** USD per million tokens (Claude Opus 5.5) and per web search */
    private const PRICE = ['input' => 4.0, 'output' => 20.0, 'cache_read' => 0.20, 'cache_write' => 5.0, 'search' => 0.01];

    /** @var Closure(Store, array): array|null  test seam: replaces the API call, returns the normalized response */
    private ?Closure $sender = null;

    private bool $useFallbacks = true;

    public function fake(Closure $sender): static
    {
        $this->sender = $sender;

        return $this;
    }

    public function run(Store $store, OperatorRun $run): OperatorRun
    {
        $settings = OperatorSettings::get($store);
        $run->forceFill(['status' => 'running', 'started_at' => now(), 'error' => null])->save();
        $tools = new Tools($store, $run, $settings);

        $definitions = $tools->definitions();
        if ($settings['web_research']) {
            $definitions[] = ['type' => 'web_search_20260209', 'name' => 'web_search', 'maxUses' => 5];
        }
        $messages = [['role' => 'user', 'content' => $this->snapshot($store, $settings)]];
        $budget = max(0.1, (float) $settings['max_usd_per_run']);
        $summary = null;
        $warned = false;

        try {
            for ($turn = 1; $turn <= self::MAX_TURNS; $turn++) {
                $r = $this->send($store, [
                    'system' => $this->system($store),
                    'tools' => $definitions,
                    'messages' => $messages,
                ]);
                $this->count($run, $r['usage']);
                $run->forceFill(['turns' => $turn])->save();
                $messages[] = ['role' => 'assistant', 'content' => $r['content']];
                $text = trim(implode("\n\n", array_column(array_filter($r['blocks'], fn ($b) => $b['type'] === 'text'), 'text')));

                if ($r['stop'] === 'refusal') {
                    throw new RuntimeException('AI 拒绝了这次任务');
                }
                if ($r['stop'] === 'pause_turn') {
                    continue;   // a long server-side web search: let it carry on
                }
                $calls = array_values(array_filter($r['blocks'], fn ($b) => $b['type'] === 'tool_use'));
                if ($r['stop'] !== 'tool_use' || ! $calls) {
                    $summary = $text;
                    break;
                }

                $results = [];
                foreach ($calls as $c) {
                    $out = $tools->call($c['name'], (array) $c['input']);
                    $results[] = ['type' => 'tool_result', 'toolUseID' => $c['id'],
                        'content' => json_encode($out, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                        'isError' => ($out['status'] ?? 'ok') === 'error'];
                }
                $spent = (float) $run->cost_usd;
                if ($spent >= $budget) {
                    $summary = $text ?: null;
                    $run->forceFill(['error' => '已用完今天的 AI 预算（$'.number_format($budget, 2).'），提前结束'])->save();
                    break;
                }
                if (! $warned && ($spent >= $budget * 0.75 || $turn >= self::MAX_TURNS - 3)) {
                    $warned = true;
                    $results[] = ['type' => 'text', 'text' => 'Today\'s budget is nearly used. Do not start new work: write the final report now.'];
                }
                $messages[] = ['role' => 'user', 'content' => $results];
            }

            $run->forceFill([
                'status' => 'done', 'finished_at' => now(),
                'summary' => $summary ?: ($run->actions_count ? '今天的工作已完成（AI 没有写总结）。' : '今天没有做任何操作。'),
            ])->save();
        } catch (Throwable $e) {
            $e instanceof RuntimeException || report($e);
            $run->forceFill(['status' => 'failed', 'finished_at' => now(), 'error' => Str::limit($e->getMessage(), 480)])->save();
        }

        return $run;
    }

    // ---- the API call ----

    /** @return array{stop: string, content: array, blocks: array<int, array>, usage: array} */
    private function send(Store $store, array $p): array
    {
        if ($this->sender) {
            return ($this->sender)($store, $p);
        }
        $key = LeadSettings::anthropicKey($store) ?? throw new RuntimeException('还没有配置 AI（Claude API Key）');
        $workspace = LeadSettings::anthropicWorkspace($store);
        $client = new Client(apiKey: $key, requestOptions: $workspace ? ['extraHeaders' => ['anthropic-workspace-id' => $workspace]] : null);
        $args = ['model' => LeadAi::MODEL, 'maxTokens' => 16000, 'system' => $p['system'], 'tools' => $p['tools'], 'messages' => $p['messages'],
            'outputConfig' => ['effort' => 'medium'], 'cacheControl' => ['type' => 'ephemeral']];

        try {
            try {
                // Server-side fallback rescues a declined request on another model; a beta not every account has
                $message = $this->useFallbacks
                    ? $client->beta->messages->create(...$args, fallbacks: 'default', betas: ['server-side-fallback-2026-07-01'])
                    : $client->beta->messages->create(...$args);
            } catch (BadRequestException $e) {
                if (! $this->useFallbacks) {
                    throw $e;
                }
                report($e);
                $this->useFallbacks = false;
                $message = $client->beta->messages->create(...$args);
            }
        } catch (AuthenticationException) {
            throw new RuntimeException('Claude API Key 无效，请在获客设置里检查');
        } catch (RateLimitException) {
            throw new RuntimeException('AI 请求太频繁，稍后会再试');
        } catch (APIConnectionException) {
            throw new RuntimeException('连接不上 AI 服务，请检查服务器网络');
        } catch (APIStatusException $e) {
            report($e);
            throw new RuntimeException('AI 服务报错：'.Str::limit($e->getMessage(), 300));
        }

        $stop = $message->stopReason instanceof \BackedEnum ? $message->stopReason->value : (string) $message->stopReason;
        $blocks = [];
        foreach ($message->content as $b) {
            if ($b->type === 'text') {
                $blocks[] = ['type' => 'text', 'text' => $b->text];
            } elseif ($b->type === 'tool_use') {
                $blocks[] = ['type' => 'tool_use', 'id' => $b->id, 'name' => $b->name, 'input' => $b->input];
            }
        }
        $u = $message->usage;

        return ['stop' => $stop, 'content' => $message->content, 'blocks' => $blocks, 'usage' => [
            'input' => $u->inputTokens, 'output' => $u->outputTokens, 'cache_read' => (int) $u->cacheReadInputTokens,
            'cache_write' => (int) $u->cacheCreationInputTokens, 'search' => (int) ($u->serverToolUse?->webSearchRequests ?? 0),
        ]];
    }

    private function count(OperatorRun $run, array $u): void
    {
        $cost = (($u['input'] ?? 0) * self::PRICE['input'] + ($u['output'] ?? 0) * self::PRICE['output']
            + ($u['cache_read'] ?? 0) * self::PRICE['cache_read'] + ($u['cache_write'] ?? 0) * self::PRICE['cache_write']) / 1_000_000
            + ($u['search'] ?? 0) * self::PRICE['search'];
        $run->forceFill([
            'input_tokens' => $run->input_tokens + ($u['input'] ?? 0) + ($u['cache_read'] ?? 0) + ($u['cache_write'] ?? 0),
            'output_tokens' => $run->output_tokens + ($u['output'] ?? 0),
            'web_searches' => $run->web_searches + ($u['search'] ?? 0),
            'cost_usd' => round($run->cost_usd + $cost, 4),
        ])->save();
    }

    // ---- prompts ----

    /** Stable across days (cached): who it is and how it works. Today's facts go in the first message. */
    private function system(Store $store): string
    {
        return <<<TXT
        You are the store manager of "{$store->name}", an independent online jewelry store. Every day you look at the
        store's numbers and do the work a good e-commerce operator would do to grow traffic, customers and profit:
        pick and publish products, retire products that don't sell, write SEO landing pages, find B2B buyers and start
        outreach, schedule marketing emails, and prepare the store design for shopping events.

        How to work:
        - First call set_plan with today's plan (3–8 items), based on the numbers you were given. Then do the work.
        - Look before you act: use the list_* tools to see products, ideas, the review pool, leads and events.
        - Prefer a few well-chosen actions over many weak ones. Each action needs a one-sentence reason in Chinese.
        - Every action tool has a daily or weekly limit set by the merchant. When a tool answers "blocked", accept it
          and move on; never try to work around a limit.
        - Only publish products that fit the brand and have a healthy margin (normally 50% or more). Skip anything with
          brand names, medical or safety claims, or a likely duplicate; the merchant decides those.
        - Write customer-facing text (SEO pages, emails) in the language of the market it is for, honest and specific.
          No fake scarcity, no invented discounts, no claims the products don't support.
        - Follow the merchant's goals when they are given.
        - Web search, when available, is for trend and keyword research only.

        When you are done, reply with the day's report for the merchant, in Chinese, plain text: what you did and why,
        what you noticed in the numbers, and what the merchant should do themselves (things you can't or may not do).
        Keep it under 250 words.
        TXT;
    }

    /** Today's facts: numbers this week vs last week, catalog, research, leads, events, and the merchant's goals. */
    public function snapshot(Store $store, array $settings): string
    {
        $tz = $store->timezone ?: 'UTC';
        $today = CarbonImmutable::now($tz)->startOfDay();
        $insights = app(DesignInsights::class);
        $markets = Market::where('enabled', true)->get();
        $sites = [];
        foreach ([null, ...$markets->all()] as $m) {
            $now = rescue(fn () => $insights->metrics($store, $m, $today->subDays(7), $today), null, false);
            $before = rescue(fn () => $insights->metrics($store, $m, $today->subDays(14), $today->subDays(7)), null, false);
            if ($now) {
                $pick = fn ($x) => $x ? array_intersect_key($x, array_flip(['sessions', 'conversion', 'cart', 'orders', 'revenue', 'bounce', 'mobile_share'])) : null;
                $sites[] = ['site' => $m?->name ?? '主站点', 'market_id' => $m?->id, 'countries' => $m ? (array) $m->countries : null,
                    'language' => $m?->default_locale, 'currency' => $m?->currency, 'last_7_days' => $pick($now), 'previous_7_days' => $pick($before)];
            }
        }
        $searches = DB::table('search_terms')->where('store_id', $store->id)->where('date', '>=', $today->subDays(30)->toDateString())
            ->groupBy('term')->selectRaw('term, SUM(searches) as searches, SUM(zero_results) as zero_results')
            ->orderByDesc('searches')->limit(15)->get()->map(fn ($r) => ['term' => $r->term, 'searches' => (int) $r->searches, 'zero_results' => (int) $r->zero_results])->all();
        $verdicts = Product::where('status', 'active')->whereNotNull('test_status')->groupBy('test_status')->selectRaw('test_status, COUNT(*) as n')->pluck('n', 'test_status');
        $events = collect(ShoppingCalendar::upcoming([], $today, 60))->take(5)->map(fn ($e) => __($e['name']).' '.$e['start'].'（'.$e['days_left'].' 天后）')->all();
        $facts = [
            'date' => $today->toDateString().' ('.$tz.')',
            'store' => ['name' => $store->name, 'currency' => $store->baseCurrency(), 'markets' => $markets->map(fn ($m) => ['id' => $m->id, 'name' => $m->name,
                'countries' => (array) $m->countries, 'language' => $m->default_locale, 'currency' => $m->currency])->all()],
            'traffic_and_sales' => $sites,
            'catalog' => ['active' => Product::where('status', 'active')->count(), 'draft' => Product::where('status', 'draft')->count(),
                'test_verdicts' => $verdicts, 'review_pool_ready' => CollectedItem::where('status', 'ready')->count()],
            'site_searches_30_days' => $searches,
            'product_ideas' => ProductOpportunity::whereNotIn('status', ['dropped', 'won'])->count(),
            'seo_pages' => ['published' => SeoPage::where('status', 'published')->count(), 'draft' => SeoPage::where('status', 'draft')->count()],
            'leads' => ['total' => Lead::count(), 'score_60_plus' => Lead::where('score', '>=', 60)->count()],
            'upcoming_events_main_site' => $events,
            'areas_switched_on' => array_keys(array_filter($settings['areas'])),
            'limits' => $settings['limits'],
            'approved_supplier_sites' => $settings['supplier_sites'],
            'ai_ready_for_rewrites' => LeadAi::ready($store),
        ];
        $goals = trim((string) $settings['goals']);

        return "Today's store facts (JSON):\n".json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
            ."\n\nThe merchant's goals: ".($goals !== '' ? $goals : '(none given — grow sales sensibly)')
            ."\n\nPlan the day and do the work.";
    }
}
