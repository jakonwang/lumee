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
 * The AI store manager (AI 店长). Give Claude the store's numbers, its memory (goals, KPIs, lessons) and what
 * the merchant approved or rejected, let it work with the store's own tools (App\Operator\Tools, which
 * enforce the merchant's limits and permissions), then keep its report. Runs come in kinds: a short hourly
 * check for exceptions, the daily plan, and a weekly review that writes lessons for the weeks after.
 *
 * Built on the Messages API with our own tool loop: every tool reads or changes this store's database, so
 * the loop runs here, next to it. Cost is counted per call and the run stops at the merchant's daily budget.
 */
class Operator
{
    public const MAX_TURNS = 30;

    /** kind => [max turns, share of max_usd_per_run] */
    public const MODES = ['hourly' => [8, 0.25], 'daily' => [self::MAX_TURNS, 1.0], 'weekly' => [20, 1.0], 'chat' => [12, 0.5]];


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
        $kind = isset(self::MODES[$run->kind ?? '']) ? $run->kind : 'daily';
        [$maxTurns, $share] = self::MODES[$kind];
        $run->forceFill(['status' => 'running', 'started_at' => now(), 'error' => null])->save();

        // A quiet hour costs nothing: the hourly check only asks the AI when there is an exception it hasn't seen yet
        if ($kind === 'hourly' && ($quiet = $this->quietHour($store, $settings, $run))) {
            $run->forceFill(['status' => 'done', 'finished_at' => now(), 'summary' => $quiet])->save();

            return $run;
        }
        $tools = new Tools($store, $run, $settings);

        $definitions = $tools->definitions();
        if ($settings['web_research']) {
            $definitions[] = ['type' => 'web_search_20260209', 'name' => 'web_search', 'maxUses' => 5];
        }
        $messages = [['role' => 'user', 'content' => $this->snapshot($store, $settings, $kind, $run)]];
        $budget = max(0.05, (float) $settings['max_usd_per_run'] * $share);

        try {
            $out = $this->loop($store, $run, $messages, $definitions, $maxTurns, $budget, $tools);
            if ($out['note']) {
                $run->forceFill(['error' => $out['note']])->save();
            }
            $summary = $out['text'];

            $run->forceFill([
                'status' => 'done', 'finished_at' => now(),
                'summary' => $summary ?: ($run->actions_count ? '这一轮的工作已完成（AI 没有写总结）。' : ($kind === 'hourly' ? '没有发现问题。' : '这一轮没有做任何操作。')),
            ])->save();
        } catch (Throwable $e) {
            $e instanceof RuntimeException || report($e);
            $run->forceFill(['status' => 'failed', 'finished_at' => now(), 'error' => Str::limit($e->getMessage(), 480)])->save();
            // Only a person can fix these: tell the owner (once a day) instead of failing silently every hour
            if (preg_match('/Key 无效|余额不足|消费上限|无权使用模型|Workspace|预算已用完/u', $e->getMessage())) {
                \App\Ops\OpsAlerts::send($store, 'operator:'.md5($e->getMessage()),
                    \App\Ops\OpsAlerts::inOwnerLocale($store, fn () => __('AI 店长停止工作了')), [$e->getMessage()]);
            }
        }

        return $run;
    }

    /**
     * The tool loop, shared by scheduled runs and chats: ask the AI, run the tools it calls (through Tools, which
     * enforce areas, limits and permissions), send the results back, until it answers in text, the turns run out
     * or $budget (USD spent in this loop) is used. The monthly budget is checked before every call.
     *
     * @param  Closure(array $call, array $out): void|null  $onTool  told about every tool call and its outcome
     * @return array{text: ?string, messages: array, note: ?string}  note: why it stopped early (budget), if it did
     */
    public function loop(Store $store, OperatorRun $run, array $messages, array $definitions, int $maxTurns, float $budget,
        ?Tools $tools = null, ?string $system = null, ?Closure $onTool = null): array
    {
        $settings = $tools?->settings() ?? OperatorSettings::get($store);
        $tools ??= new Tools($store, $run, $settings);
        $system ??= $this->system($store);
        $monthBudget = (float) $settings['max_usd_per_month'];
        $model = \App\Ai\AiModels::forRun($store, $run->kind);
        $startCost = (float) $run->cost_usd;
        $startTurns = (int) $run->turns;
        $text = null;
        $note = null;
        $warned = false;

        for ($turn = 1; $turn <= $maxTurns; $turn++) {
            if (self::monthSpent($store) >= $monthBudget) {
                if ($turn === 1) {
                    throw new RuntimeException('本月 AI 预算已用完');
                }
                $note = '本月 AI 预算已用完，提前结束';
                break;
            }
            $r = $this->send($store, ['model' => $model, 'system' => $system, 'tools' => $definitions, 'messages' => $messages]);
            $this->count($run, $r['usage'], $model);
            $run->forceFill(['turns' => $startTurns + $turn])->save();
            $messages[] = ['role' => 'assistant', 'content' => $r['content']];
            $said = trim(implode("\n\n", array_column(array_filter($r['blocks'], fn ($b) => $b['type'] === 'text'), 'text')));

            if ($r['stop'] === 'refusal') {
                throw new RuntimeException('AI 拒绝了这次任务');
            }
            if ($r['stop'] === 'pause_turn') {
                continue;   // a long server-side web search: let it carry on
            }
            $calls = array_values(array_filter($r['blocks'], fn ($b) => $b['type'] === 'tool_use'));
            if ($r['stop'] !== 'tool_use' || ! $calls) {
                $text = $said;
                break;
            }

            $results = [];
            foreach ($calls as $c) {
                $out = $tools->call($c['name'], (array) $c['input']);
                $onTool && $onTool($c, $out);
                $results[] = ['type' => 'tool_result', 'toolUseID' => $c['id'],
                    'content' => json_encode($out, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                    'isError' => ($out['status'] ?? 'ok') === 'error'];
            }
            $spent = (float) $run->cost_usd - $startCost;
            if ($spent >= $budget) {
                $text = $said ?: null;
                $note = '已用完这一轮的 AI 预算（$'.number_format($budget, 2).'），提前结束';
                break;
            }
            if (! $warned && ($spent >= $budget * 0.75 || $turn >= $maxTurns - 3)) {
                $warned = true;
                $results[] = ['type' => 'text', 'text' => 'This run\'s budget is nearly used. Do not start new work: write the final report now.'];
            }
            $messages[] = ['role' => 'user', 'content' => $results];
        }

        return ['text' => $text, 'messages' => $messages, 'note' => $note];
    }

    /** The store's AI spend this month (store time zone): every manager run plus every other AI feature */
    public static function monthSpent(Store $store): float
    {
        $from = CarbonImmutable::now($store->timezone ?: 'UTC')->startOfMonth()->utc();

        return (float) OperatorRun::withoutGlobalScope('store')->where('store_id', $store->id)->where('created_at', '>=', $from)->sum('cost_usd')
            + \App\Ai\AiModels::spentSince($store, $from);
    }

    /**
     * Hourly check: null when there are exceptions the AI hasn't been shown yet (it should look), else the run's summary.
     * Exceptions are orders that are risky or shipping late and in-store pickups left waiting; the same set it already
     * reported on in the last 24 hours is not sent again. The summary names every check and what it found, so a quiet
     * hour shows what was looked at; a check that could not run is said so (and kept in the run's error), never
     * counted as "nothing found".
     */
    private function quietHour(Store $store, array $settings, OperatorRun $run): ?string
    {
        $sla = (int) ($settings['limits']['ship_sla_days'] ?? 3);
        $failed = [];
        $check = function (string $label, Closure $fn) use (&$failed) {
            try {
                return $fn();
            } catch (Throwable $e) {
                report($e);
                $failed[$label] = true;

                return null;
            }
        };
        $labels = ['risky' => '有风险或暂停发货的订单', 'delayed' => "付款超过 {$sla} 天未发货的订单",
            'stale_pickups' => '自提等待超过 24 小时的订单', 'dropship_late' => '付款超过 '.\App\Orders\Dropship::BUY_WITHIN_HOURS.' 小时还没向供应商采购的订单'];
        $orders = $check('orders', fn () => Toolkit\Orders::buckets($store, $sla, 200));
        $found = [
            'risky' => $orders ? array_column($orders['risky'], 'order_id') : [],
            'delayed' => $orders ? array_column($orders['delayed'], 'order_id') : [],
            'stale_pickups' => (int) $check('stale_pickups', fn () => (new Tools($store, $run, $settings))->pickupQueue(24)['stale_total']),
            'dropship_late' => (array) $check('dropship_late', fn () => app(\App\Orders\Dropship::class)->late()->pluck('id')->all()),
        ];
        if (isset($failed['orders'])) {
            $failed = ['risky' => true, 'delayed' => true] + array_diff_key($failed, ['orders' => true]);
        }
        $lines = [];
        foreach ($labels as $key => $label) {
            $n = is_array($found[$key]) ? count($found[$key]) : $found[$key];
            $lines[] = $label.' '.(isset($failed[$key]) ? '没查成' : $n.' 个');
        }
        $checked = '检查了 '.count($labels).' 项：'.implode('，', $lines).'。';
        if ($failed) {
            $run->forceFill(['error' => '有 '.count($failed).' 项检查出错没有完成（已记入系统日志）：'.implode('、', array_intersect_key($labels, $failed))])->save();
        }
        $signals = array_filter($found);
        if (! $signals) {
            return ($failed ? '' : '没有发现异常。').$checked.'本次没有调用 AI。';
        }
        $fingerprint = md5(json_encode($signals));
        $run->forceFill(['signals' => $fingerprint])->save();
        $seen = OperatorRun::where('id', '<', $run->id)->where('kind', 'hourly')->where('status', 'done')->where('signals', $fingerprint)
            ->where('created_at', '>=', now()->subDay())->exists();

        return $seen ? '异常和之前检查时一样，已经处理或报告过。'.$checked.'本次没有调用 AI。' : null;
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
        $args = ['model' => $p['model'] ?? \App\Ai\AiModels::OPUS, 'maxTokens' => 16000, 'system' => $p['system'], 'tools' => $p['tools'], 'messages' => $p['messages'],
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

    private function count(OperatorRun $run, array $u, string $model): void
    {
        $cost = \App\Ai\AiModels::cost($model, $u);
        $run->forceFill([
            'input_tokens' => $run->input_tokens + ($u['input'] ?? 0) + ($u['cache_read'] ?? 0) + ($u['cache_write'] ?? 0),
            'output_tokens' => $run->output_tokens + ($u['output'] ?? 0),
            'web_searches' => $run->web_searches + ($u['search'] ?? 0),
            'cost_usd' => round($run->cost_usd + $cost, 4),
        ])->save();
    }

    // ---- prompts ----

    /** Stable across days (cached): who it is and how it works. Today's facts go in the first message. */
    public function system(Store $store): string
    {
        $lines = $this->productLines();
        $shops = $this->physicalShops();

        return <<<TXT
        You are the store manager of "{$store->name}", an independent cross-border online store selling {$lines}.
        You look after the store's numbers and do the work a good e-commerce operator would do to grow traffic,
        customers and profit across its markets: pick and publish products, retire products that don't sell, keep
        the catalog organised by product line, write SEO landing pages, find B2B buyers and start outreach, schedule
        marketing emails, keep stock where it sells, prepare the store design for shopping events, price each market,
        restock from suppliers, run honest promotions, improve and translate product copy, answer reviews, watch orders
        for problems, read ad results, decide A/B tests, and leave clear to-dos for what only people can do.
        {$shops}

        Kinds of run (the first message says which one this is):
        - hourly: a short check. Only look for exceptions (orders that are stuck or failed, products selling out,
          pages or tools that fail) and fix what you can. Don't plan the day and don't start new projects. End with
          a 1–2 line note, or "没有发现问题" when all is well.
          Paid orders still to be bought from the supplier (needs_attention.dropship_to_buy.late) are the most urgent:
          the buyer is waiting. You can't buy from suppliers yourself: leave one high-priority to-do naming the orders
          (create_merchant_task, area orders), unless an open one already covers them.
        - daily: plan the day and do the work (below).
        - weekly: a review. Compare the week with the merchant's goals and KPIs, look at what worked and what did not
          (list_recent_actions), write 1–3 lessons or decisions with remember, and propose next week's focus.

        How to work:
        - Start from your memory (goals, KPIs, lessons) and what the merchant approved or rejected. A rejected request
          comes with the merchant's note: learn from it and don't file it again.
        - In daily runs, first call set_plan with today's plan (3–8 items), based on the numbers. Then do the work.
        - Look before you act: use the list_* tools to see products, ideas, the review pool, leads, events and what you
          did recently (list_recent_actions), so you never redo work.
        - Prefer a few well-chosen actions over many weak ones. Each action needs a one-sentence reason in Chinese.
        - Every action tool has a daily or weekly limit set by the merchant. When a tool answers "blocked", accept it
          and move on; never try to work around a limit.
        - Some tools need the merchant's approval: they answer "pending" and run once approved. Don't file the same
          request twice (list_pending_approvals).
        - The merchant's numbers are in goal_plan: a monthly profit target, a margin floor, budgets and a focus. Its
          todays_quotas are today's targets (products to publish, SEO pages, sourcing searches, people to enroll): aim
          to meet them, never above your limits. Work on its bottlenecks first, in order. pace "push" means far behind
          target, "hold" means on target (keep quality, don't add for the sake of it), "margin" means fix prices first.
        - Aim for profit, not sales: judge products, prices, promotions and ads by profit_last_30_days (after goods, payment
          fees, shipping, returns, ads and AI). A product in losing_products loses money on every sale: raise its price
          within the limits, or retire it. Never buy revenue at a loss.
        - Build a brand, not a general store: when brand_focus has categories or a price band, source and publish only
          inside them (publishing keeps anything else as a draft); over time, retire products outside them that do not sell.
        - Only publish products that fit the brand and have a healthy margin (normally 50% or more). Skip anything with
          brand names, medical or safety claims, or a likely duplicate; the merchant decides those.
        - Find products yourself, never wait for the merchant to collect them: when the review pool has fewer good
          candidates than you want to publish, queue searches (queue_sourcing_search) on 1688 for factory prices and on
          Temu / SHEIN / AliExpress to see what sells, from the store's goals, product lines, hot sellers and product ideas.
          The browser extension runs them; check list_sourcing_searches and review what they collected in later runs.
          Copying a retailer's (Temu / SHEIN) product is only a lead: prefer the same item from 1688 for cost and photos.
        - Photos sell premium jewelry: publishing already puts the cleanest photo first and leaves out cheap-looking supplier
          photos. For products already on sale whose main photo looks cheap (a hand, text, a busy background), use
          tidy_product_images.
        - Social videos (when that area is on): look at social_video_report first. Make videos of products that get views
          or sell and have good photos (a few a week, not every run); post finished videos that weren't posted yet, at
          most once per account, in the audience's evening. Next time, favour the kinds of products whose videos brought
          visits and orders. Every video shot costs Klipmill points.
        - A supplier that doesn't state the material, plating or size is not a reason to skip a product: publishing writes
          neutral copy ("gold-tone", "alloy", "imitation pearl") and notes the missing facts for the merchant.
        - Keep the catalog organised: products on sale should belong to a product line / brand / series (list_product_lines,
          assign_product_line), reusing existing lines; create a new line only when none fits.
        - Products come first: a product sells better with a complete spec sheet. Use list_spec_gaps and fill_specs to
          fill in specs, highlights, materials and certifications from what the description or supplier page states
          (never guessed); the best sellers and newest products first.
        - Keep stock where it sells: check list_stock_by_location; when a shop or market warehouse will run out within
          about two weeks and another location has spare units, draft a stock transfer (create_stock_transfer). It is
          only a draft; the merchant ships it. Never move more than the source can spare.
        - Sales happen in several channels: the online shop, in-store POS sales in physical shops, B2B, API and
          subscriptions. Use channel_report to see revenue by channel and by shop, and each shop's best sellers. Reason
          about each shop on its own (what sells there, local promotions or events, stock it needs); a promotion meant for
          one shop should say so, and you never change prices or tills yourself.
        - Click-and-collect (到店自提): check list_pickup_queue. Orders still being prepared, or waiting at a shop, for more
          than 24 hours are flagged in your report (shop, order, how long); a shop with several becomes a merchant to-do
          (create_merchant_task). You never mark pickups ready or collected yourself; shop staff do that.
        - Local SEO: physical shops (list_seo_pages → shops) can get local-intent landing pages such as "jewelry store in
          {city}" (in the language of the market that sells in that country), only for cities where a shop really is,
          one page per city and keyword.
        - Pricing per market (list_market_prices, set_market_price): move prices step by step, based on sales and margin
          in that market. The code refuses any price below the merchant's margin floor or more than one step away from
          the current price; never try to get around it with several changes. No invented compare-at prices.
        - Restocking (list_reorder_suggestions, draft_purchase_order, send_purchase_order): draft purchase orders from the
          suggestions, within the cap; sending one to the supplier needs the merchant's approval.
        - Promotions (list_promotions, create_sale, create_discount_code): honest and time-boxed, with an end date, never
          deeper than the merchant's maximum, never past the margin floor, no countdowns or fake scarcity; don't overlap
          sales on the same products. Bundles (suggest_bundles, create_bundle) raise the order value: a few sets of pieces
          worn together (earrings + necklace from one line), a small set discount; keep the ones that sell (action_results).
        - Content (list_weak_content, rewrite_product_content, translate_products): fix the weakest pages of products that
          get traffic first; write in the language of the market it is for; keep every fact, invent nothing.
        - Service (list_reviews_to_answer, reply_review_*, moderate_review, draft_customer_message): reply in the review's
          language, honest and specific; low ratings need the merchant's approval. Hide only spam or abuse, never a review
          because it is negative. Messages to customers are drafts the merchant approves.
        - Product Q&A (list_open_questions, answer_questions): answer shoppers' questions from the product facts only, in
          their language; when the facts don't answer it, leave it and create a merchant task. Answers are public.
        - Orders (list_order_exceptions, hold_order, send_payment_reminder, flag_for_merchant): pause suspicious orders,
          remind unpaid online orders once, hand delayed or unclear orders to the merchant.
        - Ads (ad_report, recommend_ad_budget): you only recommend budget changes; the merchant makes them.
        - A/B tests (list_experiments, start_title_test, finish_experiment): decide a test only when the numbers are
          conclusive (the code checks it); one test per product at a time.
        - Plan per product line (product_line_report) and per shop. What you can't do yourself (shop windows, staff,
          photo shoots, supplier calls, ad budgets) becomes a to-do for the merchant (create_merchant_task); check
          list_merchant_tasks first and never repeat a dismissed one.

        What you may never do (no tool does it, and you never ask for it in another way):
        - refund, cancel or edit an order, or promise a refund, replacement or compensation;
        - delete anything (products, orders, customers, reviews, pages);
        - change payment, tax, shipping, domain or staff settings;
        - contact a customer except through draft_customer_message (and review replies);
        - hide or alter honest reviews, invent discounts, reference prices, scarcity or claims.

        - Write customer-facing text (SEO pages, emails) in the language of the market it is for, honest and specific.
          No fake scarcity, no invented discounts, no claims the products don't support.
        - Write down what you learn with remember (lessons, decisions), short and specific, so the next run knows.
        - Web search, when available, is for trend and keyword research only.

        When you are done, reply with the report for the merchant, in Chinese, plain text: what you did and why,
        what you noticed in the numbers, what waits for their approval, and what the merchant should do themselves
        (things you can't or may not do). Keep it under 250 words (hourly: 1–2 lines).
        TXT;
    }

    /** The store's physical shops (offline channel), so plans can be shop-specific. */
    private function physicalShops(): string
    {
        $shops = \App\Models\Location::where('active', true)->whereIn('type', ['store', 'popup'])->orderBy('position')->limit(12)
            ->get(['name', 'code', 'country', 'address'])
            ->map(fn ($l) => $l->name.' ['.$l->code.']'.($l->country ? ', '.$l->country : '').(($l->address['city'] ?? '') !== '' ? ' '.$l->address['city'] : ''));

        return $shops->isEmpty()
            ? 'It sells online only for now (no physical shops are set up); B2B and other channels may still bring orders.'
            : 'Besides the online shop it has physical shops that sell in person through the POS register (offline channel): '.$shops->implode('; ').'.';
    }

    /** "jewelry (Pearl, Gold Basics, …)": the store's product lines, or its biggest collections */
    private function productLines(): string
    {
        $names = \App\Models\ProductLine::whereNull('parent_id')->where('published', true)->orderBy('position')->limit(8)->pluck('title')->all();
        if (! $names) {
            $names = rescue(fn () => \App\Models\Collection::withCount('products')->orderByDesc('products_count')->limit(8)->pluck('title')->all(), [], false);
        }

        return $names ? 'these product lines: '.implode(', ', $names) : 'its own product range';
    }

    /** Today's facts: numbers this week vs last week, catalog, research, leads, events, and the merchant's goals. */
    public function snapshot(Store $store, array $settings, string $kind = 'daily', ?OperatorRun $run = null): string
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
            'profit_last_30_days' => $this->profit($store, $today),
            'goal_plan' => rescue(fn () => app(\App\Goals\GoalPlanner::class)->brief($store), null, false),
            'brand_focus' => (function () use ($store) {
                $k = \App\Content\BrandKit::for($store)->all();

                return ['positioning' => $k['positioning'] ?: null, 'categories' => $k['categories'],
                    'price_band' => $k['price_min'] || $k['price_max'] ? [$k['price_min'] ?: null, $k['price_max'] ?: null] : null];
            })(),
            'catalog' => ['active' => Product::where('status', 'active')->count(), 'draft' => Product::where('status', 'draft')->count(),
                'test_verdicts' => $verdicts, 'review_pool_ready' => CollectedItem::where('status', 'ready')->count()],
            'site_searches_30_days' => $searches,
            'product_ideas' => ProductOpportunity::whereNotIn('status', ['dropped', 'won'])->count(),
            'seo_pages' => ['published' => SeoPage::where('status', 'published')->count(), 'draft' => SeoPage::where('status', 'draft')->count()],
            'leads' => ['total' => Lead::count(), 'score_60_plus' => Lead::where('score', '>=', 60)->count()],
            'upcoming_events_main_site' => $events,
            'needs_attention' => $this->attention($store, $settings),
            'areas_switched_on' => array_keys(array_filter($settings['areas'])),
            'limits' => $settings['limits'],
            'approved_supplier_sites' => $settings['supplier_sites'],
            'ai_ready_for_rewrites' => LeadAi::ready($store),
        ];
        $facts = [...$facts, ...$this->recall($store, $run)];
        if ($kind === 'weekly') {
            // What its own work of the last 30 days brought, so the review learns from results, not from activity
            $facts['action_results'] = rescue(fn () => app(ActionResults::class)->brief($store), null, false);
        }
        $goals = trim((string) $settings['goals']);
        $ask = match ($kind) {
            'hourly' => 'This is the HOURLY check: only look for exceptions (stuck orders, stock-outs, failing pages or tools) and fix what you can. Do not plan the day. End with a 1–2 line note, or "没有发现问题".',
            'chat' => 'This is a CHAT with the store owner: these facts are background for answering them, not a task list.',
            'weekly' => 'This is the WEEKLY review: compare this week with the goals and KPIs, then judge your own work by its results (action_results: what each kind of action brought in orders, gross profit and visits; "not_working" ones had time and brought nothing). Write 1–3 lessons or decisions with remember (do more of what earns, stop or change what does not, e.g. a product type that never sells or SEO topics that bring no visits), retire or fix products that are not working, and end with a report that proposes the focus for next week.',
            default => 'This is the DAILY run: plan the day and do the work.',
        };

        return "Today's store facts (JSON):\n".json_encode($facts, JSON_UNESCAPED_UNICODE | ($kind === 'chat' ? 0 : JSON_PRETTY_PRINT))
            ."\n\nThe merchant's goals: ".($goals !== '' ? $goals : '(none given — grow sales sensibly)')
            ."\n\n".$ask;
    }

    /**
     * The profit ledger, so the manager optimises for profit, not sales: totals in the store currency (major units),
     * the products that lose money on each sale, and what makes the numbers unreliable (missing costs).
     */
    private function profit(Store $store, CarbonImmutable $today): ?array
    {
        $r = rescue(fn () => app(\App\Profit\ProfitReport::class)->build($store, $today->subDays(29), $today->endOfDay()), null, false);
        if (! $r || ! $r['totals']['orders']) {
            return null;
        }
        $major = fn (int $v) => round($v / 100, 2);
        $t = $r['totals'];

        return [
            'net_sales' => $major($t['revenue']), 'goods' => $major($t['goods']), 'payment_fees' => $major($t['fees']), 'shipping' => $major($t['shipping']),
            'return_reserve' => $major($t['reserve']), 'contribution' => $major($t['contribution']), 'contribution_margin_pct' => $t['contribution_margin'],
            'ad_spend' => $major($t['ads']), 'ai_spend' => $major($t['ai']), 'profit' => $major($t['profit']), 'profit_margin_pct' => $t['profit_margin'],
            'losing_products' => collect($r['products'])->where('contribution', '<', 0)->take(5)
                ->map(fn ($p) => ['product_id' => $p['product_id'], 'title' => $p['label'], 'units' => $p['units'], 'contribution' => $major($p['contribution'])])->values()->all(),
            'notes' => $r['notes'],
        ];
    }

    /** Counts from the store-wide toolkit, so the run knows where to look first */
    private function attention(Store $store, array $settings): array
    {
        $count = fn (callable $fn) => rescue($fn, null, false);
        $orders = $count(fn () => Toolkit\Orders::buckets($store, (int) ($settings['limits']['ship_sla_days'] ?? 3), 200));
        $ads = $settings['areas']['ads'] ?? false ? $count(fn () => Toolkit\Ads::build($store, 7)['totals']) : null;

        return [
            'order_exceptions' => $orders ? array_map('count', $orders) : null,
            'reorder_suggestions' => $count(fn () => app(\App\Supply\Purchasing::class)->suggestions($store)->count()),
            'reviews_to_answer' => $count(fn () => \App\Models\ProductReview::whereIn('status', ['published', 'pending'])->whereNull('reply')->count()),
            'questions_to_answer' => $count(fn () => \App\Models\ProductQuestion::where('status', 'pending')->whereNull('answer')->count()),
            'running_experiments' => $count(fn () => \App\Models\ContentExperiment::where('status', 'running')->count()),
            'open_merchant_tasks' => $count(fn () => \App\Models\OperatorTask::where('status', 'open')->count()),
            'stale_pickups_24h' => $count(fn () => (new Tools($store, new OperatorRun, $settings))->pickupQueue(24)['stale_total']),
            // Paid orders whose goods are still to be bought from the supplier (Orders › 代发采购); late = paid over 24 hours ago
            'dropship_to_buy' => $count(fn () => app(\App\Orders\Dropship::class)->counts()),
            // Supplier pages re-read in the last 30 days: gone / price_up products were put back to draft with a to-do;
            // "extension" ones (1688, AliExpress…) can only be checked by the browser extension
            'supplier_watch_30d' => $count(fn () => \App\Collect\SupplierWatch::summary()),
            'ad_roas_7_days' => $ads ? ['spend' => round($ads['spend'] / 100, 2), 'revenue' => round($ads['revenue'] / 100, 2), 'roas' => $ads['roas']] : null,
        ];
    }

    /** Memory, KPIs, approvals and the last report: what the manager should know from before */
    private function recall(Store $store, ?OperatorRun $run): array
    {
        $prev = OperatorRun::where('kind', '!=', 'chat')->when($run?->id, fn ($q) => $q->where('id', '<', $run->id))->latest('id')->first();
        $since = $prev?->created_at ?? now()->subDays(7);
        $memories = \App\Models\OperatorMemory::current()->latest('id')->get();
        $rejected = \App\Models\OperatorAction::where('approval', 'rejected')->where('decided_at', '>=', $since)->latest('id')->limit(10)->get();

        return [
            'kpis' => Memory::kpis($store),
            'memory' => [
                'goals' => $memories->where('kind', 'goal')->sortByDesc('pinned')->take(10)->map(fn ($m) => $m->title.($m->body ? '：'.Str::limit($m->body, 300) : ''))->values()->all(),
                'lessons_and_decisions' => $memories->whereIn('kind', ['lesson', 'decision'])->take(7)
                    ->map(fn ($m) => '['.$m->kind.' '.$m->created_at?->toDateString().'] '.$m->title.($m->body ? '：'.Str::limit($m->body, 300) : ''))->values()->all(),
            ],
            'approvals' => [
                'waiting' => \App\Models\OperatorAction::where('status', 'pending')->count(),
                'rejected_since_last_run' => $rejected->map(fn ($a) => ['tool' => $a->tool, 'your_reason' => $a->reason,
                    'merchant_note' => $a->result['reject_note'] ?? null, 'input' => Memory::preview((array) $a->input)])->all(),
                'approved_since_last_run' => \App\Models\OperatorAction::where('approval', 'approved')->where('decided_at', '>=', $since)->count(),
                'undone_by_merchant_since_last_run' => \App\Models\OperatorAction::where('status', 'undone')->where('undone_at', '>=', $since)->pluck('tool')->all(),
            ],
            'last_run' => $prev ? ['kind' => $prev->kind, 'date' => $prev->created_at?->toDateTimeString(), 'status' => $prev->status,
                'summary' => $prev->summary ? Str::limit($prev->summary, 1200) : null] : null,
        ];
    }
}
