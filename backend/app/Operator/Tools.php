<?php

namespace App\Operator;

use App\Collect\Collector;
use App\Collect\Pipeline;
use App\Collect\Publisher;
use App\LeadFinder\LeadAi;
use App\LeadFinder\LeadProfiles;
use App\LeadFinder\LeadSettings;
use App\LeadFinder\RunLeadSearch;
use App\Marketing\CampaignSender;
use App\Marketing\SendQuota;
use App\Marketing\SeoPages;
use App\Markets\ShoppingCalendar;
use App\Models\CollectedItem;
use App\Models\EmailCampaign;
use App\Models\Lead;
use App\Models\LeadSearch;
use App\Models\Market;
use App\Models\OperatorAction;
use App\Models\OperatorMemory;
use App\Models\OperatorRun;
use App\Models\OutreachSequence;
use App\Models\Product;
use App\Models\ProductOpportunity;
use App\Models\SeoPage;
use App\Models\Store;
use App\Models\ThemeSchedule;
use App\Outreach\MailboxSettings;
use App\Outreach\Sequencer;
use App\Research\Radar;
use App\Research\SerpApi;
use App\Support\Money;
use App\Testing\TestAndLearn;
use App\Themes\ThemeSchedules;
use App\Themes\ThemeService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * What the AI store manager can do. Every tool runs the store's existing features (the same code the admin
 * uses); the area switches, limits and per-tool permissions (auto / approve / off, see ToolRegistry) are
 * checked here before anything happens, so the AI cannot go past them. A tool that needs approval only files
 * a request; the merchant's approval runs it (execute()). Nothing is ever deleted: products are moved to
 * draft, emails are scheduled ahead (the merchant can still cancel them), every action is logged with the
 * manager's reason, and most can be undone for 7 days (undo()).
 */
class Tools
{
    public const UNDO_DAYS = 7;

    /** Memories the AI may write per day */
    public const MEMORY_WRITES_PER_DAY = 20;

    public function __construct(private Store $store, private OperatorRun $run, private array $settings) {}

    public function store(): Store
    {
        return $this->store;
    }

    public function run(): OperatorRun
    {
        return $this->run;
    }

    public function settings(): array
    {
        return $this->settings;
    }

    /** Tool definitions for the Messages API (read tools first; actions only for the areas that are switched on). */
    public function definitions(): array
    {
        $reason = ['type' => 'string', 'description' => 'One short sentence, in Chinese, on why this helps the store (shown to the merchant).'];
        $t = [];
        $t[] = $this->def('set_plan', 'Record today\'s plan before acting: 3–8 concrete items, each with its area. Call once, first.', [
            'items' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['area', 'title'],
                'properties' => ['area' => ['type' => 'string', 'enum' => [...OperatorSettings::AREAS, 'research']], 'title' => ['type' => 'string', 'description' => 'In Chinese']]]],
        ]);
        $t[] = $this->def('list_products', 'Products on sale with their test results over the test window: views, add-to-cart rate, orders, revenue and verdict (hot / testing / no_traffic / cold).', [
            'verdict' => ['type' => 'string', 'enum' => ['any', 'hot', 'testing', 'no_traffic', 'cold']],
            'limit' => ['type' => 'integer', 'description' => '1–50'],
        ]);
        $t[] = $this->def('list_product_ideas', 'Product research ideas (选品雷达): keyword, market, score 0–100 from demand, trend, competition, price and fit.', [
            'limit' => ['type' => 'integer', 'description' => '1–30'],
        ]);
        $t[] = $this->def('list_review_pool', 'Collected products waiting to be published: title, price, cost, margin, notes from checks (risks, duplicates) and market fit.', [
            'limit' => ['type' => 'integer', 'description' => '1–30'],
        ]);
        $t[] = $this->def('list_upcoming_events', 'Shopping events in the next months per market (holidays, sales days), with campaign designs already prepared.', []);
        $t[] = $this->def('list_leads', 'B2B buyer leads (shops, boutiques, wholesalers) found by the lead finder, best first, with whether they can be emailed, plus the store\'s outreach sequences.', [
            'min_score' => ['type' => 'integer', 'description' => '0–100'],
            'limit' => ['type' => 'integer', 'description' => '1–50'],
        ]);
        $t[] = $this->def('list_product_lines', 'The store\'s product lines / brands / series (产品线): handle, title, kind, parent, products in it and on sale. Products without a line show product_line = null in list_products.', []);
        $t[] = $this->def('list_stock_by_location', 'Stock per location (shops, warehouses): for each location the variants running low, with units sold there in the last 14 days, daily sales, days of stock left, and other locations holding spare units.', [
            'threshold' => ['type' => 'integer', 'description' => 'Also list variants with this many units or fewer (default 3)'],
        ]);
        $t[] = $this->def('channel_report', 'Sales by channel (online shop, in-store POS, B2B, API, subscriptions) and by location (each shop / warehouse) for the last 7 and 30 days: orders, revenue, AOV, plus the best sellers of each shop. Use it to plan shop-specific promotions and stock.', []);
        $t[] = $this->def('list_spec_gaps', 'Products on sale whose spec sheet (规格参数: specs of their line\'s template, highlights, materials, certifications) is incomplete, emptiest first, with what is missing.', [
            'limit' => ['type' => 'integer', 'description' => '1–50'],
        ]);
        $t[] = $this->def('list_seo_pages', 'SEO landing pages already made (keyword, market, status), so you don\'t repeat one; plus the store\'s physical shops (city, country) for local-intent pages such as "jewelry store in {city}".', []);
        $t[] = $this->def('list_pickup_queue', 'Click-and-collect (到店自提) orders by pickup shop: how many are being prepared or ready, and those waiting more than 24 hours (not yet marked ready, or ready but not collected), oldest first.', [
            'hours' => ['type' => 'integer', 'description' => 'Count an order as stale after this many hours (default 24)'],
        ]);
        $t[] = $this->def('get_memory', 'What you remember: the merchant\'s goals, KPIs with the actual value so far vs the target, and your last lessons and decisions.', []);
        $t[] = $this->def('remember', 'Write down something to remember next time (a note, a lesson learned from the numbers, or a decision you made and why). Short, in Chinese. Goals and KPIs are set by the merchant only.', [
            'kind' => ['type' => 'string', 'enum' => ['note', 'lesson', 'decision']],
            'title' => ['type' => 'string', 'description' => 'One line'],
            'body' => ['type' => 'string', 'description' => 'Up to a few sentences'],
        ]);
        $t[] = $this->def('list_pending_approvals', 'Your requests still waiting for the merchant\'s approval, so you don\'t file the same one twice.', []);
        $t[] = $this->def('list_recent_actions', 'What you (the store manager) already did in the last days, including rejected and undone actions, so you don\'t redo work.', [
            'days' => ['type' => 'integer', 'description' => '1–30, default 7'],
        ]);

        $areas = $this->settings['areas'];
        if ($areas['products']) {
            $t[] = $this->def('refresh_product_ideas', 'Refresh product research from the store\'s own searches and hot product types, and add search-trend and competition data to the top new ideas.', ['reason' => $reason]);
            if ($this->settings['supplier_sites']) {
                $t[] = $this->def('collect_supplier_product', 'Read one product page from an approved supplier site into the review pool (prices are set by the store\'s pricing rules). Allowed sites: '.implode(', ', $this->settings['supplier_sites']).'.', [
                    'url' => ['type' => 'string'], 'currency' => ['type' => 'string', 'description' => 'The supplier\'s currency, 3 letters, if the page doesn\'t say'], 'reason' => $reason,
                ]);
            }
            $t[] = $this->def('publish_product', 'Publish one review-pool product: the AI rewrites it in the brand\'s voice, then it goes on sale in the markets where it fits. Refused when the checks found risks (brands, claims) or a duplicate.', [
                'item_id' => ['type' => 'integer'], 'reason' => $reason,
            ]);
            $t[] = $this->def('assign_product_line', 'Sort products into a product line / brand / series so the storefront shows them as one branded catalog (/lines/{handle}, menus, filters). Use an existing line handle from list_product_lines; a new title creates the line (counts twice against the daily limit, so only when no existing line fits).', [
                'line' => ['type' => 'string', 'description' => 'Existing line handle, or the title of a new line (in the store\'s language)'],
                'kind' => ['type' => 'string', 'enum' => array_keys(\App\Models\ProductLine::KINDS), 'description' => 'For a new line: brand, line or series'],
                'tagline' => ['type' => 'string', 'description' => 'For a new line: one short sentence for shoppers'],
                'product_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => '1–100 products'],
                'reason' => $reason,
            ]);
            $t[] = $this->def('fill_specs', 'Fill in one product\'s spec sheet (specs of its line\'s template, highlights, materials, care, certifications) with AI, reading only what its description and supplier page state. Existing values are kept; only empty ones are filled.', [
                'product_id' => ['type' => 'integer'], 'reason' => $reason,
            ]);
            $t[] = $this->def('retire_product', 'Move a product whose test verdict is "cold" back to draft (not deleted), to make room for new ones.', [
                'product_id' => ['type' => 'integer'], 'reason' => $reason,
            ]);
        }
        if ($areas['inventory'] ?? false) {
            $t[] = $this->def('create_stock_transfer', 'Draft a stock transfer between two locations (e.g. from a warehouse with spare units to a shop or market warehouse running out, based on list_stock_by_location). It is only a draft: the merchant checks and ships it.', [
                'from_location' => ['type' => 'string', 'description' => 'Location code or id to take stock from'],
                'to_location' => ['type' => 'string', 'description' => 'Location code or id to send it to'],
                'items' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['variant_id', 'quantity'],
                    'properties' => ['variant_id' => ['type' => 'integer'], 'quantity' => ['type' => 'integer']]], 'description' => '1–50 variants'],
                'note' => ['type' => 'string', 'description' => 'In Chinese, for the warehouse staff'],
                'reason' => $reason,
            ]);
        }
        if ($areas['seo']) {
            $t[] = $this->def('create_seo_page', 'Write and publish an SEO landing page for a search keyword (in the market\'s language), showing the store\'s matching products. Needs enough matching products, otherwise it stays a draft.', [
                'keyword' => ['type' => 'string', 'description' => 'What shoppers type, in the market\'s language, e.g. "pearl drop earrings"'],
                'market_id' => ['type' => ['integer', 'null'], 'description' => 'null = the main site'],
                'idea_id' => ['type' => ['integer', 'null'], 'description' => 'Product idea this page is for, if any'],
                'reason' => $reason,
            ]);
        }
        if ($areas['leads']) {
            $t[] = $this->def('start_lead_search', 'Search for B2B buyers (boutiques, gift shops, jewelry retailers, wholesalers) in a country; runs in the background and scores each lead.', [
                'keywords' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '1–6 search terms in the country\'s language, e.g. "jewelry boutique"'],
                'country' => ['type' => 'string', 'description' => '2-letter country code'],
                'cities' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '0–5 cities'],
                'reason' => $reason,
            ]);
            $t[] = $this->def('enroll_leads', 'Add leads to an active outreach sequence (first email written by AI in their language, follow-ups automatic, stops on reply or unsubscribe).', [
                'sequence_id' => ['type' => 'integer'], 'lead_ids' => ['type' => 'array', 'items' => ['type' => 'integer']], 'reason' => $reason,
            ]);
        }
        if ($areas['email']) {
            $t[] = $this->def('schedule_email_campaign', 'Schedule a marketing email to the store\'s subscribers. It is sent at send_at (at least 3 hours ahead, so the merchant can still stop it). Write it in the store\'s language, honest, no fake urgency.', [
                'subject' => ['type' => 'string'], 'preheader' => ['type' => 'string'], 'heading' => ['type' => 'string'],
                'body_html' => ['type' => 'string', 'description' => 'Short HTML with <p>, <strong>, <ul>, <li> only'],
                'product_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => '0–4 products to show'],
                'audience' => ['type' => 'string', 'enum' => array_keys(EmailCampaign::AUDIENCES)],
                'send_at' => ['type' => 'string', 'description' => 'ISO 8601 date-time in the store time zone'],
                'reason' => $reason,
            ]);
        }
        if ($areas['design']) {
            $t[] = $this->def('schedule_campaign_design', 'Prepare a store design for an upcoming shopping event (banners, colors, featured products) and schedule it to go live on the event dates and come down after. Also approves a version already waiting for review.', [
                'event_key' => ['type' => 'string', 'description' => 'From list_upcoming_events'],
                'market_id' => ['type' => ['integer', 'null'], 'description' => 'null = the main site'],
                'reason' => $reason,
            ]);
        }

        foreach (ToolRegistry::groups() as $class) {
            $active = array_filter($class::meta(), fn ($m) => ($m['risk'] ?? 'low') === 'read' || ! empty($areas[$m['area'] ?? 'tasks']));
            if ($active) {
                $t = [...$t, ...array_values(array_filter((new $class($this))->definitions($this, $this->settings), fn ($d) => isset($active[$d['name'] ?? ''])))];
            }
        }

        // Tools the merchant switched off are not offered; tools that need approval say so
        $out = [];
        foreach ($t as $d) {
            $meta = ToolRegistry::get($d['name'] ?? '');
            if ($meta && $meta['risk'] !== 'read') {
                $mode = OperatorSettings::permission($this->settings, $d['name']);
                if ($mode === 'off') {
                    continue;
                }
                if ($mode === 'approve') {
                    $d['description'] .= ' NEEDS THE MERCHANT\'S APPROVAL: calling it only files a request (it runs once approved), so make the reason convincing and never file the same request twice.';
                }
            }
            $out[] = $d;
        }

        return $out;
    }

    public function def(string $name, string $description, array $properties): array
    {
        return ['name' => $name, 'description' => $description, 'inputSchema' => [
            'type' => 'object', 'additionalProperties' => false, 'properties' => (object) $properties,
            'required' => array_values(array_intersect(array_keys($properties), ['items', 'item_id', 'product_id', 'url', 'keyword', 'keywords', 'country', 'sequence_id', 'lead_ids', 'subject', 'body_html', 'audience', 'send_at', 'event_key', 'line', 'from_location', 'to_location', 'kind', 'title', 'reason'])),
        ]];
    }

    /** Run one tool call; returns what the AI reads back. Errors are returned, never thrown (the day goes on). */
    public function call(string $name, array $input): array
    {
        $meta = ToolRegistry::get($name);
        if (! $meta) {
            return $this->read($name, $input);
        }
        if ($meta['risk'] === 'read') {   // a group's read tool: not logged, not limited
            try {
                return [...($this->group($meta)->act($name, $input, 0)[0] ?? []), 'status' => 'ok'];
            } catch (RuntimeException $e) {
                return ['status' => 'error', 'error' => Str::limit($e->getMessage(), 300)];
            } catch (Throwable $e) {
                report($e);

                return ['status' => 'error', 'error' => '系统出错：'.Str::limit($e->getMessage(), 200)];
            }
        }
        ['area' => $area, 'limit' => $limitKey, 'period' => $period] = $meta;
        $reason = Str::limit(trim((string) ($input['reason'] ?? '')), 480, '');
        unset($input['reason']);

        if (empty($this->settings['areas'][$area])) {
            return $this->log($name, $area, $reason, $input, 'blocked', ['error' => '这项工作已被商家关闭']);
        }
        $limit = $limitKey ? max(0, (int) ($this->settings['limits'][$limitKey] ?? 0)) : 1;
        $used = $this->used($name, $period);
        if ($used >= $limit) {
            return $this->log($name, $area, $reason, $input, 'blocked', ['error' => "已达到上限（{$limit} / ".($period === 'week' ? '周' : '天').'），今天不要再做这一项']);
        }
        $mode = OperatorSettings::permission($this->settings, $name);
        if ($mode === 'off') {
            return $this->log($name, $area, $reason, $input, 'blocked', ['error' => '商家已关闭这个工具']);
        }
        if ($mode === 'approve') {
            try {
                $input = $this->propose($name, $input);   // dry run: what it would change, shown with the request
            } catch (RuntimeException $e) {
                return $this->log($name, $area, $reason, $input, 'error', ['error' => Str::limit($e->getMessage(), 300)]);
            }
            $out = $this->log($name, $area, $reason, $input, 'pending', ['units' => $this->units($name, $input, $limit - $used)], null, 'pending');

            return ['status' => 'pending', 'approval_id' => $out['action_id'], 'note' => '已提交商家审批，不要重复提交'];
        }

        try {
            [$result, $subject, $undo] = $this->perform($name, $input, $limit - $used);

            return $this->log($name, $area, $reason, $input, 'ok', $result, $subject, null, $undo);
        } catch (ValidationException $e) {
            return $this->log($name, $area, $reason, $input, 'error', ['error' => collect($e->errors())->flatten()->first()]);
        } catch (RuntimeException $e) {
            return $this->log($name, $area, $reason, $input, 'error', ['error' => Str::limit($e->getMessage(), 300)]);
        } catch (Throwable $e) {
            report($e);

            return $this->log($name, $area, $reason, $input, 'error', ['error' => '系统出错：'.Str::limit($e->getMessage(), 200)]);
        }
    }

    /**
     * Run an action the merchant approved (the same code as an automatic one). The approval is the merchant's
     * own decision, so the limit is not checked again; the area switch is.
     */
    public function execute(OperatorAction $a): OperatorAction
    {
        if ($a->status !== 'pending' || ! in_array($a->approval, ['pending', 'approved'], true)) {
            throw new RuntimeException('这个请求已经处理过了');
        }
        $meta = ToolRegistry::get($a->tool) ?? throw new RuntimeException('这个工具已经不存在了');
        if (empty($this->settings['areas'][$meta['area']])) {
            throw new RuntimeException('这项工作已被关闭，先在 AI 店长设置里打开');
        }
        $units = (int) ($a->result['units'] ?? 1);
        $left = $meta['limit'] ? max($units, (int) ($this->settings['limits'][$meta['limit']] ?? 0) - $this->used($a->tool, $meta['period']) + $units) : 1;
        try {
            [$result, $subject, $undo] = $this->perform($a->tool, (array) $a->input, $left);
            $a->forceFill(['status' => 'ok', 'approval' => 'approved', 'result' => $result, 'subject_type' => $subject[0] ?? null,
                'subject_id' => $subject[1] ?? null, 'undo' => $undo])->save();
            OperatorRun::whereKey($a->run_id)->increment('actions_count');
        } catch (ValidationException $e) {
            $a->forceFill(['status' => 'error', 'approval' => 'approved', 'result' => ['error' => collect($e->errors())->flatten()->first()]])->save();
        } catch (RuntimeException $e) {
            $a->forceFill(['status' => 'error', 'approval' => 'approved', 'result' => ['error' => Str::limit($e->getMessage(), 300)]])->save();
        }

        return $a;
    }

    /** Reverse an action (within UNDO_DAYS, once). Throws RuntimeException with the reason when it can't. */
    public function undo(OperatorAction $a, ?int $userId = null): OperatorAction
    {
        $meta = ToolRegistry::get($a->tool);
        if ($a->status !== 'ok' || $a->undone_at) {
            throw new RuntimeException($a->status === 'undone' ? '已经撤销过了' : '只有已完成的操作可以撤销');
        }
        if (! $meta || ! $meta['undo']) {
            throw new RuntimeException('这个操作无法撤销');
        }
        if ($a->created_at && $a->created_at->lt(now()->subDays(self::UNDO_DAYS))) {
            throw new RuntimeException('超过 '.self::UNDO_DAYS.' 天的操作不能撤销');
        }
        if ($meta['group']) {
            $this->group($meta)->undo($a);
        } else {
            $this->undoBuiltin((array) ($a->undo ?? []));
        }
        $a->forceFill(['status' => 'undone', 'undone_at' => now(), 'undone_by' => $userId])->save();

        return $a;
    }

    /** Units already used in the period (store time zone): most tools count calls; enroll_leads counts people. Requests waiting for approval count too. */
    public function used(string $tool, string $period): int
    {
        $now = CarbonImmutable::now($this->store->timezone ?: 'UTC');
        $from = ($period === 'week' ? $now->subDays(6) : $now)->startOfDay()->utc();

        return (int) OperatorAction::where('tool', $tool)->whereIn('status', ['ok', 'pending'])->where('created_at', '>=', $from)->get(['result'])
            ->sum(fn ($a) => (int) ($a->result['units'] ?? 1));
    }

    /** How much of the limit a request will use (known before it runs) */
    private function units(string $tool, array $input, int $left): int
    {
        return match ($tool) {
            'enroll_leads' => max(1, min($left, count((array) ($input['lead_ids'] ?? [])))),
            'answer_questions' => max(1, min(10, count((array) ($input['answers'] ?? [])))),
            'post_social_video' => max(1, min($left, count((array) ($input['account_uids'] ?? [])))),
            default => 1,
        };
    }

    private function group(array $meta): ToolGroup
    {
        return new $meta['group']($this);
    }

    /** @return array{0: array, 1: ?array, 2: ?array} */
    private function perform(string $name, array $in, int $left): array
    {
        $meta = ToolRegistry::get($name);
        $r = $meta && $meta['group'] ? $this->group($meta)->act($name, $in, $left) : $this->act($name, $in, $left);

        return [$r[0] ?? [], $r[1] ?? null, $r[2] ?? null];
    }

    private function log(string $tool, string $area, string $reason, array $input, string $status, array $result, ?array $subject = null, ?string $approval = null, ?array $undo = null): array
    {
        $a = OperatorAction::create(['run_id' => $this->run->id, 'tool' => $tool, 'area' => $area, 'reason' => $reason ?: null, 'input' => $input,
            'result' => $result, 'status' => $status, 'approval' => $approval, 'subject_type' => $subject[0] ?? null, 'subject_id' => $subject[1] ?? null, 'undo' => $undo]);
        if ($status === 'ok') {
            $this->run->increment('actions_count');
        }

        return [...$result, 'status' => $status, 'action_id' => $a->id];   // the action's outcome wins over any field of the same name
    }

    /** The built-in tools' undo (the payload was recorded when the action ran) */
    private function undoBuiltin(array $u): void
    {
        switch ($u['type'] ?? null) {
            case 'product_status':
                $p = Product::find((int) ($u['product_id'] ?? 0)) ?? throw new RuntimeException('商品已经不存在了');
                Product::whereKey($p->id)->update(['status' => (string) $u['from']]);
                break;
            case 'seo_page_status':
                $page = SeoPage::find((int) ($u['page_id'] ?? 0)) ?? throw new RuntimeException('页面已经不存在了');
                $page->forceFill(['status' => (string) $u['from']])->save();
                break;
            case 'email_campaign':
                $c = EmailCampaign::find((int) ($u['campaign_id'] ?? 0)) ?? throw new RuntimeException('邮件已经不存在了');
                if ($c->status !== 'scheduled') {
                    throw new RuntimeException('邮件已经在发送或已发出，不能撤销');
                }
                $c->forceFill(['status' => 'draft', 'scheduled_at' => null])->save();
                break;
            case 'theme_schedule':
                $sch = ThemeSchedule::find((int) ($u['schedule_id'] ?? 0)) ?? throw new RuntimeException('活动装修已经不存在了');
                if (($u['from'] ?? null) === 'review') {
                    if ($sch->status !== 'scheduled') {
                        throw new RuntimeException('活动装修已经上线或结束，请在装修排期里处理');
                    }
                    $sch->forceFill(['status' => 'review'])->save();
                } else {
                    if (! in_array($sch->status, ['review', 'scheduled', 'active'], true)) {
                        throw new RuntimeException('活动装修已经结束');
                    }
                    app(ThemeSchedules::class)->cancel($sch);
                }
                break;
            case 'product_specs':
                $p = Product::find((int) ($u['product_id'] ?? 0)) ?? throw new RuntimeException('商品已经不存在了');
                foreach ((array) ($u['values'] ?? []) as $attrId => $prev) {
                    $q = \App\Models\ProductAttributeValue::where('product_id', $p->id)->where('attribute_id', (int) $attrId);
                    if ($prev === null) {
                        $q->delete();
                    } else {
                        $q->update(['value' => $prev[0], 'value_num' => $prev[1]]);
                    }
                }
                Product::whereKey($p->id)->update(array_map(fn ($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v, (array) ($u['fields'] ?? [])));
                break;
            case 'stock_transfer':
                $t = \App\Models\StockTransfer::find((int) ($u['transfer_id'] ?? 0)) ?? throw new RuntimeException('调拨单已经不存在了');
                if ($t->status !== 'draft') {
                    throw new RuntimeException('调拨单已经发出，请在调拨单里处理');
                }
                app(\App\Inventory\Transfers::class)->cancel($t);
                break;
            default:
                throw new RuntimeException('这个操作没有记录撤销所需的信息');
        }
    }

    // ---- read-only ----

    private function read(string $name, array $in): array
    {
        $limit = fn (int $max, int $default) => max(1, min($max, (int) ($in['limit'] ?? $default)));

        return match ($name) {
            'set_plan' => $this->setPlan((array) ($in['items'] ?? [])),
            'list_products' => $this->products((string) ($in['verdict'] ?? 'any'), $limit(50, 20)),
            'list_product_ideas' => ['ideas' => ProductOpportunity::whereNotIn('status', ['dropped', 'won'])->orderByDesc('score')->limit($limit(30, 15))->get()
                ->map(fn ($o) => ['id' => $o->id, 'keyword' => $o->keyword, 'market_id' => $o->market_id ?: null, 'score' => $o->score, 'source' => $o->source,
                    'status' => $o->status, 'scores' => $o->scores, 'summary' => isset($o->ai['summary']) ? Str::limit((string) $o->ai['summary'], 200) : null])->all()],
            'list_review_pool' => ['items' => CollectedItem::where('status', 'ready')->latest('id')->limit($limit(30, 15))->get()
                ->map(fn ($i) => $this->poolRow($i))->all()],
            'list_upcoming_events' => $this->events(),
            'list_leads' => $this->leads((int) ($in['min_score'] ?? 60), $limit(50, 20)),
            'list_product_lines' => $this->lines(),
            'list_stock_by_location' => $this->stockByLocation(max(0, min(1000, (int) ($in['threshold'] ?? 3)))),
            'list_spec_gaps' => $this->specGaps($limit(50, 20)),
            'channel_report' => $this->channelReport(),
            'list_seo_pages' => ['pages' => SeoPage::latest('id')->limit(60)->get(['id', 'keyword', 'market_id', 'status'])->toArray(), 'shops' => $this->shopCities()],
            'list_pickup_queue' => $this->pickupQueue(max(1, min(720, (int) ($in['hours'] ?? 24)))),
            'get_memory' => Memory::forAi($this->store),
            'remember' => $this->remember($in),
            'list_pending_approvals' => ['pending' => OperatorAction::where('status', 'pending')->latest('id')->limit(30)->get()
                ->map(fn ($a) => ['id' => $a->id, 'tool' => $a->tool, 'reason' => $a->reason, 'input' => Memory::preview((array) $a->input), 'filed_at' => $a->created_at?->toIso8601String()])->all()],
            'list_recent_actions' => $this->recentActions(max(1, min(30, (int) ($in['days'] ?? 7)))),
            default => ['status' => 'error', 'error' => "没有这个工具：{$name}"],
        };
    }

    private function remember(array $in): array
    {
        $kind = (string) ($in['kind'] ?? 'note');
        if (! in_array($kind, ['note', 'lesson', 'decision'], true)) {
            return ['status' => 'error', 'error' => '目标和 KPI 只能由商家设定；你可以记 note、lesson 或 decision'];
        }
        $title = Str::limit(trim((string) ($in['title'] ?? '')), 200, '');
        if ($title === '') {
            return ['status' => 'error', 'error' => '需要标题'];
        }
        $today = CarbonImmutable::now($this->store->timezone ?: 'UTC')->startOfDay()->utc();
        if (OperatorMemory::where('source', 'ai')->where('created_at', '>=', $today)->count() >= self::MEMORY_WRITES_PER_DAY) {
            return ['status' => 'blocked', 'error' => '今天记的已经够多了（'.self::MEMORY_WRITES_PER_DAY.' 条）'];
        }
        $m = OperatorMemory::create(['kind' => $kind, 'title' => $title, 'body' => Str::limit(trim((string) ($in['body'] ?? '')), 2000, '') ?: null,
            'source' => 'ai', 'expires_at' => $kind === 'note' ? now()->addDays(60) : null]);

        return ['status' => 'ok', 'memory_id' => $m->id];
    }

    private function recentActions(int $days): array
    {
        $rows = OperatorAction::where('created_at', '>=', now()->subDays($days))
            ->where(fn ($q) => $q->whereIn('status', ['ok', 'pending', 'undone', 'error'])->orWhere('approval', 'rejected'))
            ->latest('id')->limit(60)->get();

        return ['actions' => $rows->map(fn ($a) => ['tool' => $a->tool, 'status' => $a->status, 'approval' => $a->approval, 'reason' => $a->reason,
            'input' => Memory::preview((array) $a->input), 'reject_note' => $a->result['reject_note'] ?? null,
            'subject' => $a->subject_type ? $a->subject_type.'#'.$a->subject_id : null, 'at' => $a->created_at?->toIso8601String()])->all()];
    }

    private function setPlan(array $items): array
    {
        $plan = array_map(fn ($i) => ['area' => (string) ($i['area'] ?? ''), 'title' => Str::limit((string) ($i['title'] ?? ''), 200, '')], array_slice($items, 0, 10));
        $this->run->forceFill(['plan' => $plan])->save();

        return ['status' => 'ok'];
    }

    private function products(string $verdict, int $limit): array
    {
        $rows = app(TestAndLearn::class)->report($this->store, null, false)['rows']
            ->when($verdict !== 'any', fn ($c) => $c->where('status', $verdict))
            ->take($limit)
            ->map(fn ($r) => array_intersect_key($r, array_flip(['id', 'title', 'age_days', 'views', 'cart_rate', 'orders', 'revenue', 'status'])))
            ->values()->all();
        // Which product line each is in (null = none yet), so the manager can sort them
        $lineOf = Product::whereIn('id', array_column($rows, 'id'))->pluck('product_line_id', 'id');
        $lineTitles = \App\Models\ProductLine::whereIn('id', $lineOf->filter()->unique()->values())->pluck('handle', 'id');
        $rows = array_map(fn ($r) => [...$r, 'product_line' => $lineTitles[$lineOf[$r['id']] ?? 0] ?? null], $rows);

        return ['currency' => $this->store->baseCurrency(), 'revenue_unit' => 'minor units (cents)', 'products' => $rows,
            'active_total' => Product::where('status', 'active')->count()];
    }

    private function poolRow(CollectedItem $i): array
    {
        $d = $i->data ?? [];
        $v = collect($d['variants'] ?? []);
        $price = (int) $v->min('price');
        $rate = (float) ($d['pricing']['rate'] ?? 1);
        $cost = (int) round((float) $v->min('cost') * $rate);
        $notes = collect($i->checks['notes'] ?? [])->pluck('message')->take(5)->all();

        return ['id' => $i->id, 'title' => $d['title'] ?? null, 'type' => $d['product_type'] ?? null, 'price_cents' => $price, 'cost_cents' => $cost,
            'margin_pct' => $price ? round(($price - $cost) / $price * 100) : null, 'images' => count($d['images'] ?? []), 'variants' => $v->count(),
            'rewritten' => ! empty($i->checks['ai']), 'duplicate' => ! empty($i->checks['duplicate']), 'notes' => $notes,
            'markets' => collect($i->checks['markets'] ?? [])->map(fn ($m) => is_array($m) ? ($m['score'] ?? null) : $m)->all()];
    }

    private function events(): array
    {
        $out = [];
        foreach ([null, ...Market::where('enabled', true)->get()->all()] as $market) {
            foreach (array_slice(ShoppingCalendar::upcoming($market ? (array) $market->countries : [], null, 120), 0, 6) as $e) {
                $out[] = ['event_key' => $e['key'], 'name' => __($e['name']), 'market_id' => $market?->id, 'market' => $market?->name ?? '主站点',
                    'start' => $e['start'], 'end' => $e['end'], 'days_left' => $e['days_left'], 'preparing' => $e['preparing']];
            }
        }
        $designs = ThemeSchedule::whereIn('status', ['review', 'scheduled', 'active'])->get(['id', 'name', 'event_key', 'market_id', 'status', 'starts_at', 'ends_at']);

        return ['events' => $out, 'campaign_designs' => $designs->toArray()];
    }

    private function leads(int $minScore, int $limit): array
    {
        $leads = Lead::where('score', '>=', $minScore)->orderByDesc('score')->limit($limit)->get();
        $enrolled = \App\Models\OutreachEnrollment::whereIn('lead_id', $leads->pluck('id'))->pluck('lead_id')->flip();
        $sequencer = app(Sequencer::class);

        return [
            'can_send_email' => MailboxSettings::canSend($this->store),
            'sequences' => OutreachSequence::where('audience', 'leads')->get(['id', 'name', 'status'])->toArray(),
            // can_enroll false: enroll_leads would skip them (cannot_enroll says why), so never ask for them
            'leads' => $leads->map(function (Lead $l) use ($enrolled, $sequencer) {
                $why = $sequencer->blocker($this->store, $l);

                return ['id' => $l->id, 'name' => $l->name, 'category' => $l->category, 'segment' => $l->segment, 'country' => $l->country,
                    'city' => $l->city, 'score' => $l->score, 'has_email' => (bool) Sequencer::emailOf($l), 'in_sequence' => $enrolled->has($l->id), 'status' => $l->status,
                    'can_enroll' => $why === null, 'cannot_enroll' => $why ? Sequencer::BLOCKERS[$why] : null];
            })->all(),
            'running_searches' => LeadSearch::whereIn('status', ['queued', 'running'])->count(),
        ];
    }

    // ---- actions ----

    /** @return array{0: array, 1: ?array, 2?: ?array} result (with 'units' when one call covers several), the [type, id] it touched, what undo needs */
    private function act(string $name, array $in, int $left): array
    {
        return match ($name) {
            'refresh_product_ideas' => $this->refreshIdeas(),
            'collect_supplier_product' => $this->collect((string) $in['url'], strtoupper((string) ($in['currency'] ?? 'USD'))),
            'publish_product' => $this->publish((int) $in['item_id']),
            'retire_product' => $this->retire((int) $in['product_id']),
            'assign_product_line' => $this->assignLine($in, $left),
            'fill_specs' => $this->fillSpecs($in),
            'create_stock_transfer' => $this->stockTransfer($in),
            'create_seo_page' => $this->seoPage((string) $in['keyword'], $in['market_id'] ?? null, $in['idea_id'] ?? null),
            'start_lead_search' => $this->leadSearch((array) $in['keywords'], strtoupper((string) $in['country']), (array) ($in['cities'] ?? [])),
            'enroll_leads' => $this->enroll((int) $in['sequence_id'], array_map('intval', (array) $in['lead_ids']), $left),
            'schedule_email_campaign' => $this->campaign($in),
            'schedule_campaign_design' => $this->design((string) $in['event_key'], $in['market_id'] ?? null),
        };
    }

    private function refreshIdeas(): array
    {
        $radar = app(Radar::class);
        $new = $radar->discover($this->store);
        $enriched = 0;
        if (Radar::serpApiKey($this->store)) {
            $api = new SerpApi(Radar::serpApiKey($this->store));
            foreach (ProductOpportunity::whereNull('enriched_at')->orderByDesc('score')->limit(5)->get() as $o) {
                rescue(function () use ($radar, $o, $api, &$enriched) {
                    $radar->enrich($this->store, $o, $api);
                    $enriched++;
                }, null, false);
            }
        }

        return [['new_ideas' => $new, 'enriched' => $enriched, 'note' => $enriched ? null : '没有 SerpApi Key，没有补充搜索趋势和竞争数据'], null];
    }

    private function collect(string $url, string $currency): array
    {
        if (! preg_match('#^https?://#i', $url) || ! OperatorSettings::supplierAllowed($this->store, $url)) {
            throw new RuntimeException('只能从商家批准的供应商网站采集：'.implode(', ', $this->settings['supplier_sites']));
        }
        $r = app(Collector::class)->product($url, preg_match('/^[A-Z]{3}$/', $currency) ? $currency : 'USD');
        $item = app(Pipeline::class)->receive($this->store, $url, $r['platform'], $r['data']);

        return [['item' => $this->poolRow($item->fresh())], ['collected_item', $item->id]];
    }

    private function publish(int $itemId): array
    {
        $item = CollectedItem::where('status', 'ready')->find($itemId) ?? throw new RuntimeException('审核池里没有这个待上架的商品');
        $pipeline = app(Pipeline::class);
        $held = collect($item->checks['notes'] ?? [])->where('type', 'ai')->isNotEmpty();
        $stale = $held && (int) ($item->checks['ai_v'] ?? 1) < \App\Collect\CollectAi::VERSION;   // held back under older, stricter rules
        if ((empty($item->checks['ai']) || $stale) && LeadAi::ready($this->store)) {
            $item = $pipeline->rewrite($this->store, $item);
        }
        if (! empty($item->checks['duplicate'])) {
            throw new RuntimeException('店里可能已经有同款，留给商家判断');
        }
        $risks = collect($item->checks['notes'] ?? [])->where('type', 'ai')->pluck('message');
        if ($risks->isNotEmpty()) {
            throw new RuntimeException('AI 检查发现风险，留给商家判断：'.Str::limit($risks->implode('；'), 200));
        }
        $product = app(Publisher::class)->publish($item, ['status' => 'active', 'market_mode' => 'fit']);
        $product->refresh();

        return [['product_id' => $product->id, 'title' => $product->title, 'product_status' => $product->status,
            'note' => $product->status === 'draft' ? ($item->fresh()->error ?: '已存为草稿') : null], ['product', $product->id],
            $product->status === 'active' ? ['type' => 'product_status', 'product_id' => $product->id, 'from' => 'draft'] : null];
    }

    private function lines(): array
    {
        $rows = \App\Models\ProductLine::withCount(['products', 'products as active_count' => fn ($q) => $q->where('status', 'active')])
            ->orderBy('position')->orderBy('id')->limit(100)->get();
        $handles = $rows->pluck('handle', 'id');

        return ['lines' => $rows->map(fn ($l) => ['handle' => $l->handle, 'title' => $l->title, 'kind' => $l->kind, 'parent' => $handles[$l->parent_id] ?? null,
            'published' => $l->published, 'products' => $l->products_count, 'on_sale' => $l->active_count])->all(),
            'products_without_line' => Product::where('status', 'active')->whereNull('product_line_id')->count()];
    }

    /** The approval request of a tool, with its dry run (fill_specs: the values it would write) */
    private function propose(string $name, array $in): array
    {
        $meta = ToolRegistry::get($name);
        if ($meta && $meta['group']) {
            return $this->group($meta)->propose($name, $in);
        }
        if ($name === 'enroll_leads') {
            return $this->enrollable($in);
        }
        if ($name === 'fill_specs' && ! isset($in['proposal'])) {
            $product = Product::find((int) ($in['product_id'] ?? 0)) ?? throw new RuntimeException('找不到这个商品');
            $in['proposal'] = $this->specProposal($product);
        }

        return $in;
    }

    /** Products on sale with the emptiest spec sheets */
    private function specGaps(int $limit): array
    {
        $specs = app(\App\Catalog\ProductSpecs::class);
        $products = Product::where('status', 'active')->withCount('specs')->orderBy('specs_count')->latest('id')->limit(200)
            ->get(['id', 'title', 'product_line_id', 'highlights', 'materials', 'certifications']);
        $rows = $products->map(function (Product $p) use ($specs) {
            $template = $specs->template($p->product_line_id);
            $filled = \App\Models\ProductAttributeValue::where('product_id', $p->id)->pluck('attribute_id');
            $missing = $template->whereNotIn('id', $filled)->map(fn ($a) => $a->getRawOriginal('name'))->values()->take(12)->all();
            $gaps = count($missing) + (count((array) $p->highlights) < 3 ? 1 : 0) + (trim((string) $p->getRawOriginal('materials')) === '' ? 1 : 0);

            return ['id' => $p->id, 'title' => $p->getRawOriginal('title'), 'specs_filled' => $filled->count(), 'template_size' => $template->count(),
                'missing_specs' => $missing, 'highlights' => count((array) $p->highlights), 'has_materials' => trim((string) $p->getRawOriginal('materials')) !== '',
                'certifications' => array_values((array) $p->certifications), 'gaps' => $gaps];
        })->filter(fn ($r) => $r['gaps'] > 0)->sortByDesc('gaps')->take($limit)->values();

        return ['products' => $rows->all(), 'attribute_library_size' => \App\Models\ProductAttribute::count(),
            'note' => \App\Models\ProductAttribute::count() ? null : '店铺还没有规格参数库：fill_specs 只会补卖点、材质和认证，规格模板需要商家先在「规格参数库」建好'];
    }

    /** What fill_specs would write: extracted values for empty fields only */
    private function specProposal(Product $product): array
    {
        if (! LeadAi::ready($this->store)) {
            throw new RuntimeException('还没有配置 AI（Claude API Key）');
        }
        $x = app(\App\Content\ContentAi::class)->extractSpecs($this->store, $product);
        $have = \App\Models\ProductAttributeValue::where('product_id', $product->id)->pluck('attribute_id')->all();
        $out = ['specs' => array_values(array_filter($x['specs'], fn ($s) => ! in_array($s['attribute_id'], $have, true)))];
        if (count((array) $product->highlights) === 0 && $x['highlights']) {
            $out['highlights'] = $x['highlights'];
        }
        foreach (['materials', 'care'] as $k) {
            if (trim((string) $product->getRawOriginal($k)) === '' && $x[$k]) {
                $out[$k] = $x[$k];
            }
        }
        $newCerts = array_values(array_diff($x['certifications'], (array) $product->certifications));
        if ($newCerts) {
            $out['certifications'] = $newCerts;
        }

        return $out;
    }

    /** Fill one product's spec sheet (empty fields only); an approved request writes exactly the proposal it showed */
    private function fillSpecs(array $in): array
    {
        $product = Product::find((int) ($in['product_id'] ?? 0)) ?? throw new RuntimeException('找不到这个商品');
        $proposal = isset($in['proposal']) && is_array($in['proposal']) ? $in['proposal'] : $this->specProposal($product);
        $specs = app(\App\Catalog\ProductSpecs::class);
        $attrs = \App\Models\ProductAttribute::whereIn('id', array_map(fn ($s) => (int) ($s['attribute_id'] ?? 0), (array) ($proposal['specs'] ?? [])))->get()->keyBy('id');
        $before = \App\Models\ProductAttributeValue::where('product_id', $product->id)->get()->keyBy('attribute_id');
        $write = [];
        $undoValues = [];
        foreach ((array) ($proposal['specs'] ?? []) as $s) {
            $id = (int) ($s['attribute_id'] ?? 0);
            if (! isset($attrs[$id]) || isset($before[$id])) {
                continue;   // other store's attribute, or filled since (the merchant's value wins)
            }
            if (rescue(fn () => $specs->normalise($attrs[$id], (string) ($s['value'] ?? '')), null, false)) {
                $write[$id] = (string) $s['value'];
                $undoValues[$id] = null;
            }
        }
        if ($write) {
            $specs->setValues($product, $write, false);
        }
        $fields = [];
        $undoFields = [];
        if (! empty($proposal['highlights']) && count((array) $product->highlights) === 0) {
            $fields['highlights'] = \App\Catalog\ProductSpecs::cleanHighlights($proposal['highlights']);
            $undoFields['highlights'] = null;
        }
        foreach (['materials', 'care'] as $k) {
            if (! empty($proposal[$k]) && trim((string) $product->getRawOriginal($k)) === '') {
                $fields[$k] = Str::limit(trim((string) $proposal[$k]), 2000, '');
                $undoFields[$k] = $product->getRawOriginal($k);
            }
        }
        if (! empty($proposal['certifications'])) {
            $merged = \App\Catalog\ProductSpecs::cleanCertifications([...(array) $product->certifications, ...(array) $proposal['certifications']]);
            if ($merged !== $product->certifications) {
                $fields['certifications'] = $merged;
                $undoFields['certifications'] = $product->certifications;
            }
        }
        if ($fields) {
            $product->forceFill($fields)->save();
        }
        if (! $write && ! $fields) {
            throw new RuntimeException('没有从描述或供应商页面里读到新的规格信息');
        }

        return [['product_id' => $product->id, 'specs_filled' => count($write), 'fields' => array_keys($fields)], ['product', $product->id],
            ['type' => 'product_specs', 'product_id' => $product->id, 'values' => $undoValues, 'fields' => $undoFields]];
    }

    /** Sort products into a line; a missing line is created (two units of the daily limit). */
    private function assignLine(array $in, int $left): array
    {
        $value = trim((string) ($in['line'] ?? ''));
        $ids = array_slice(array_values(array_unique(array_map('intval', (array) ($in['product_ids'] ?? [])))), 0, 100);
        if ($value === '' || ! $ids) {
            throw new RuntimeException('需要产品线和至少一个商品');
        }
        $products = Product::whereIn('id', $ids)->pluck('id')->all();   // this store's only
        if (! $products) {
            throw new RuntimeException('找不到这些商品');
        }
        $lines = app(\App\Catalog\ProductLines::class);
        $line = \App\Models\ProductLine::where('handle', $value)->first() ?? \App\Models\ProductLine::where('title', $value)->first();
        $created = false;
        if (! $line) {
            if ($left < 2) {
                throw new RuntimeException('今天的产品线额度只够分配商品，不够新建产品线；请用已有的产品线');
            }
            if (\App\Models\ProductLine::count() >= 200) {
                throw new RuntimeException('产品线已经很多了（200 个），请用已有的产品线');
            }
            $kind = array_key_exists((string) ($in['kind'] ?? ''), \App\Models\ProductLine::KINDS) ? $in['kind'] : 'line';
            $line = \App\Models\ProductLine::create(['title' => Str::limit($value, 120, ''), 'handle' => $lines->uniqueHandle($value), 'kind' => $kind,
                'tagline' => Str::limit(trim((string) ($in['tagline'] ?? '')), 200, '') ?: null, 'published' => true,
                'position' => (int) \App\Models\ProductLine::max('position') + 1]);
            $created = true;
        }
        $changed = $lines->assign($line, $products);

        return [['line' => $line->handle, 'title' => $line->title, 'created' => $created, 'assigned' => $changed,
            'not_found' => count($ids) - count($products), 'units' => $created ? 2 : 1], ['product_line', $line->id]];
    }

    /** Low stock per location with 14-day sales velocity there (orders.location_id) and spare units elsewhere. */
    private function stockByLocation(int $threshold): array
    {
        $locations = \App\Models\Location::where('active', true)->orderBy('position')->orderBy('id')->get();
        $since = now()->subDays(14);
        $sold = \Illuminate\Support\Facades\DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.store_id', $this->store->id)->where('orders.created_at', '>=', $since)->whereNull('orders.cancelled_at')
            ->whereNotNull('orders.location_id')->whereNotNull('order_items.variant_id')
            ->groupBy('orders.location_id', 'order_items.variant_id')
            ->selectRaw('orders.location_id as location_id, order_items.variant_id as variant_id, SUM(order_items.quantity - order_items.refunded_quantity) as units')
            ->get()->groupBy('location_id');
        $levels = \App\Models\InventoryLevel::whereIn('location_id', $locations->pluck('id'))->get(['location_id', 'variant_id', 'available']);
        $byVariant = $levels->groupBy('variant_id');
        $byLocation = $levels->groupBy('location_id');
        $out = [];
        foreach ($locations as $l) {
            $velocity = collect($sold[$l->id] ?? [])->mapWithKeys(fn ($r) => [(int) $r->variant_id => max(0, (int) $r->units)]);
            $stock = collect($byLocation[$l->id] ?? [])->mapWithKeys(fn ($r) => [(int) $r->variant_id => (int) $r->available]);
            $ids = $velocity->filter()->keys()->merge($stock->filter(fn ($a) => $a <= $threshold)->keys())->unique();
            $rows = $ids->map(function ($vid) use ($velocity, $stock, $byVariant, $l) {
                $available = (int) ($stock[$vid] ?? 0);
                $perDay = round(($velocity[$vid] ?? 0) / 14, 2);

                return ['variant_id' => $vid, 'available' => $available, 'sold_14d' => (int) ($velocity[$vid] ?? 0), 'per_day' => $perDay,
                    'days_left' => $perDay > 0 ? round(max(0, $available) / $perDay, 1) : null,
                    'spare_elsewhere' => collect($byVariant[$vid] ?? [])->filter(fn ($r) => (int) $r->location_id !== $l->id && (int) $r->available > 0)
                        ->map(fn ($r) => ['location_id' => (int) $r->location_id, 'available' => (int) $r->available])->values()->all()];
            })->filter(fn ($r) => $r['available'] <= $threshold || ($r['days_left'] !== null && $r['days_left'] < 21))
                ->sortBy(fn ($r) => $r['days_left'] ?? 9999)->take(20)->values();
            $variants = \App\Models\ProductVariant::with('product:id,title')->whereIn('id', $rows->pluck('variant_id'))->get()->keyBy('id');
            $out[] = ['id' => $l->id, 'code' => $l->code, 'name' => $l->name, 'type' => $l->type, 'country' => $l->country,
                'ships_online' => $l->ships_online, 'pickup' => $l->pickup_enabled, 'market_ids' => $l->market_ids ?: 'all',
                'units_in_stock' => (int) $stock->filter(fn ($a) => $a > 0)->sum(),
                'low' => $rows->map(fn ($r) => [...$r, 'sku' => $variants[$r['variant_id']]->sku ?? null,
                    'title' => ($variants[$r['variant_id']]->product->title ?? '').(($variants[$r['variant_id']]->title ?? 'Default') !== 'Default' ? ' · '.$variants[$r['variant_id']]->title : '')])->all()];
        }

        return ['locations' => $out, 'open_transfers' => \App\Models\StockTransfer::whereIn('status', ['draft', 'in_transit'])->count()];
    }

    /** Physical shops (city, country, locator page), for local-intent SEO pages ("jewelry store in Paris"). */
    private function shopCities(): array
    {
        return \App\Models\Location::where('active', true)->whereIn('type', ['store', 'popup'])->orderBy('position')->limit(30)
            ->get(['id', 'name', 'code', 'country', 'address', 'show_on_locator'])
            ->map(fn ($l) => ['code' => $l->code, 'name' => $l->name, 'city' => $l->address['city'] ?? null, 'country' => $l->country,
                'on_store_locator' => (bool) ($l->show_on_locator ?? true), 'page' => '/stores/'.strtolower($l->code)])->all();
    }

    /** Pickup orders not yet collected, per shop; stale = preparing (since payment) or ready for longer than $hours. */
    public function pickupQueue(int $hours = 24): array
    {
        $cut = now()->subHours($hours);
        $orders = \App\Models\Order::whereNull('cancelled_at')->whereIn('pickup_status', ['preparing', 'ready'])
            ->whereIn('financial_status', \App\Models\Order::PAID_STATUSES)->with('location:id,name,code')->orderBy('id')->limit(500)
            ->get(['id', 'number', 'location_id', 'pickup_status', 'pickup_ready_at', 'paid_at', 'created_at']);
        $since = fn ($o) => $o->pickup_status === 'ready' ? ($o->pickup_ready_at ?? $o->created_at) : ($o->paid_at ?? $o->created_at);
        $out = [];
        foreach ($orders->groupBy('location_id') as $rows) {
            $loc = $rows->first()->location;
            $stale = $rows->filter(fn ($o) => $since($o)?->lt($cut))
                ->map(fn ($o) => [
                    'order_id' => $o->id, 'order' => '#'.$o->number, 'status' => $o->pickup_status,
                    'waiting_hours' => (int) floor(($since($o)?->diffInMinutes(now(), true) ?? 0) / 60),
                ])->sortByDesc('waiting_hours')->values();
            $out[] = [
                'location' => $loc ? $loc->name.' ['.$loc->code.']' : '?',
                'preparing' => $rows->where('pickup_status', 'preparing')->count(),
                'ready' => $rows->where('pickup_status', 'ready')->count(),
                'stale_count' => $stale->count(),
                'stale' => $stale->take(20)->all(),
            ];
        }

        return ['stale_after_hours' => $hours, 'stale_total' => array_sum(array_column($out, 'stale_count')), 'shops' => $out];
    }

    /** Revenue by sales channel and by location (7 / 30 days), and each location's best sellers (30 days). */
    private function channelReport(): array
    {
        $since = now()->subDays(30);
        $orders = \App\Models\Order::where('created_at', '>=', $since)->whereNull('cancelled_at')->whereIn('financial_status', \App\Models\Order::PAID_STATUSES)
            ->get(['id', 'channel', 'location_id', 'total', 'refunded_total', 'exchange_rate', 'created_at']);
        $net = fn ($c) => (int) $c->sum(fn ($o) => $o->inStoreCurrency($o->total - $o->refunded_total));
        $sum = function ($c) use ($net) {
            $revenue = $net($c);

            return ['orders' => $c->count(), 'revenue' => Money::format($revenue), 'aov' => Money::format($c->count() ? intdiv($revenue, $c->count()) : 0)];
        };
        $week = $orders->filter(fn ($o) => $o->created_at->gte(now()->subDays(7)));
        $locations = \App\Models\Location::get(['id', 'code', 'name', 'type', 'country'])->keyBy('id');
        $best = \Illuminate\Support\Facades\DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.id', $orders->pluck('id'))->whereNotNull('orders.location_id')
            ->groupBy('orders.location_id', 'order_items.title')->selectRaw('orders.location_id as location_id, order_items.title as title, SUM(order_items.quantity) as units, SUM(order_items.total) as revenue')
            ->orderByDesc('units')->get()->groupBy('location_id');

        return [
            'currency' => $this->store->currency,
            'channels' => collect(\App\Models\Order::CHANNELS)->map(fn ($ch) => ['channel' => $ch,
                'last_7_days' => $sum($week->where('channel', $ch)), 'last_30_days' => $sum($orders->where('channel', $ch))])
                ->filter(fn ($r) => $r['last_30_days']['orders'] > 0)->values()->all(),
            'locations' => $orders->whereNotNull('location_id')->groupBy('location_id')->map(fn ($c, $id) => [
                'location_id' => (int) $id, 'code' => $locations[$id]->code ?? null, 'name' => $locations[$id]->name ?? null, 'type' => $locations[$id]->type ?? null,
                'country' => $locations[$id]->country ?? null, 'last_7_days' => $sum($week->where('location_id', $id)), 'last_30_days' => $sum($c),
                'pos_share_30d' => $c->count() ? round($c->where('channel', 'pos')->count() / $c->count() * 100) : 0,
                'best_sellers' => collect($best[$id] ?? [])->take(5)->map(fn ($r) => ['title' => $r->title, 'units' => (int) $r->units, 'revenue' => Money::format((int) $r->revenue)])->values()->all(),
            ])->values()->all(),
        ];
    }

    /** A draft transfer only: the merchant ships it (the AI never moves goods itself). */
    private function stockTransfer(array $in): array
    {
        $find = fn ($v) => \App\Models\Location::where('code', strtoupper(trim((string) $v)))->first() ?? (is_numeric($v) ? \App\Models\Location::find((int) $v) : null);
        $from = $find($in['from_location'] ?? '');
        $to = $find($in['to_location'] ?? '');
        if (! $from || ! $to) {
            throw new RuntimeException('找不到调出或调入地点，请用 list_stock_by_location 里的编码');
        }
        $items = array_slice((array) ($in['items'] ?? []), 0, 50);
        $available = \App\Models\InventoryLevel::where('location_id', $from->id)->whereIn('variant_id', array_map(fn ($i) => (int) ($i['variant_id'] ?? 0), $items))->pluck('available', 'variant_id');
        foreach ($items as $i) {
            if ((int) ($i['quantity'] ?? 0) > (int) ($available[(int) ($i['variant_id'] ?? 0)] ?? 0)) {
                throw new RuntimeException("「{$from->name}」没有这么多库存（规格 {$i['variant_id']}）");
            }
        }
        $t = app(\App\Inventory\Transfers::class)->create($from->id, $to->id, $items, Str::limit(trim((string) ($in['note'] ?? '')), 1000, '') ?: null, 'AI 店长');

        return [['transfer_id' => $t->id, 'name' => $t->name(), 'status' => $t->status, 'from' => $from->code, 'to' => $to->code, 'units' => $t->units(),
            'note' => '草稿，等商家确认后发出'], ['stock_transfer', $t->id], ['type' => 'stock_transfer', 'transfer_id' => $t->id]];
    }

    private function retire(int $productId): array
    {
        $product = Product::find($productId) ?? throw new RuntimeException('找不到这个商品');
        if ($product->status !== 'active') {
            throw new RuntimeException('这个商品不在售');
        }
        if ($product->test_status !== 'cold') {
            throw new RuntimeException('只能下架测款结论为「cold」的商品（这个是 '.($product->test_status ?: '未评估').'）');
        }
        Product::whereKey($product->id)->update(['status' => 'draft']);

        return [['product_id' => $product->id, 'title' => $product->title, 'product_status' => 'draft'], ['product', $product->id],
            ['type' => 'product_status', 'product_id' => $product->id, 'from' => 'active']];
    }

    private function seoPage(string $keyword, mixed $marketId, mixed $ideaId): array
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            throw new RuntimeException('关键词为空');
        }
        $market = $marketId ? (Market::find((int) $marketId) ?? throw new RuntimeException('找不到这个市场')) : null;
        $idea = $ideaId ? ProductOpportunity::find((int) $ideaId) : null;
        $pages = app(SeoPages::class);
        $wasLive = SeoPage::where('keyword', $keyword)->where('market_id', $market?->id)->where('status', 'published')->exists();
        $page = $pages->generate($this->store, $market, $keyword, true, $idea);
        $problem = $page->status === 'published' ? null : $pages->publish($page);
        $status = $page->fresh()->status;

        return [['page_id' => $page->id, 'title' => $page->title, 'page_status' => $status,
            'url' => $problem ? null : SeoPages::url($this->store, $page), 'note' => $problem], ['seo_page', $page->id],
            $status === 'published' && ! $wasLive ? ['type' => 'seo_page_status', 'page_id' => $page->id, 'from' => 'draft'] : null];
    }

    private function leadSearch(array $keywords, string $country, array $cities): array
    {
        $keywords = array_values(array_unique(array_filter(array_map(fn ($k) => Str::limit(trim((string) $k), 80, ''), $keywords))));
        if (! $keywords) {
            throw new RuntimeException('请至少给一个搜索关键词');
        }
        if (! isset(LeadProfiles::countries()[$country])) {
            throw new RuntimeException('获客雷达不支持这个国家：'.$country);
        }
        if (LeadSearch::whereIn('status', ['queued', 'running'])->count() >= 3) {
            throw new RuntimeException('已经有 3 个搜索在进行中');
        }
        $source = match (true) {
            (bool) LeadSettings::googleKey($this->store) => 'google',
            LeadSettings::serpReady($this->store) => 'web',
            default => 'osm',
        };
        $cities = array_slice(array_values(array_filter(array_map('trim', $cities))), 0, 5);
        $c = LeadProfiles::countries()[$country];
        $search = LeadSearch::create([
            'name' => 'AI 店长 · '.$c['zh'].($cities ? ' · '.implode('、', array_slice($cities, 0, 3)) : '').' · '.Str::limit($keywords[0], 40),
            'industry' => LeadSettings::industry($this->store), 'keywords' => array_slice($keywords, 0, 6), 'country' => $country, 'cities' => $cities,
            'source' => $source, 'channels' => $source === 'web' ? ['web', 'instagram'] : null, 'status' => 'queued',
        ]);
        RunLeadSearch::dispatch($search->id, 60);

        return [['search_id' => $search->id, 'source' => $source, 'note' => '在后台运行，明天可以用 list_leads 看结果'], ['lead_search', $search->id]];
    }

    /**
     * Before an enrolment goes to the merchant for approval: only the leads the sequence would really take, so an
     * approved request never turns out to add nobody (e.g. German shops that need prior consent).
     */
    private function enrollable(array $in): array
    {
        $seq = $this->enrollSequence((int) ($in['sequence_id'] ?? 0));
        $sequencer = app(Sequencer::class);
        $ok = $why = [];
        foreach (Lead::whereIn('id', array_map('intval', (array) ($in['lead_ids'] ?? [])))->get() as $lead) {
            if ($reason = $sequencer->blocker($this->store, $lead, $seq)) {
                $why[$reason] = ($why[$reason] ?? 0) + 1;
            } else {
                $ok[] = $lead->id;
            }
        }
        if (! $ok) {
            throw new RuntimeException('这些线索都不能加入，没有提交审批：'.self::skippedText($why ?: ['no_email' => 0]));
        }

        return [...$in, 'lead_ids' => $ok];
    }

    private function enrollSequence(int $id): OutreachSequence
    {
        if (! MailboxSettings::canSend($this->store)) {
            throw new RuntimeException('还没有设置发信邮箱，不能发开发信');
        }

        return OutreachSequence::where('audience', 'leads')->where('status', 'active')->find($id)
            ?? throw new RuntimeException('找不到这个进行中的开发信序列');
    }

    /** {"needs_consent": 6} → "6 个：所在国家（德国、奥地利）…" */
    private static function skippedText(array $skipped): string
    {
        return implode('；', array_map(fn ($k, $n) => ($n ? "{$n} 个：" : '').(Sequencer::BLOCKERS[$k] ?? $k), array_keys($skipped), $skipped));
    }

    private function enroll(int $sequenceId, array $leadIds, int $left): array
    {
        $seq = $this->enrollSequence($sequenceId);
        $people = Lead::whereIn('id', array_slice($leadIds, 0, $left))->get();
        $r = app(Sequencer::class)->enroll($this->store, $seq, $people);
        if (! $r['enrolled']) {
            throw new RuntimeException('没有人被加入：'.self::skippedText($r['skipped'] ?: ['no_email' => 0]));
        }

        return [['enrolled' => $r['enrolled'], 'skipped' => $r['skipped'], 'units' => $r['enrolled']], ['outreach_sequence', $seq->id]];
    }

    private function campaign(array $in): array
    {
        $tz = $this->store->timezone ?: 'UTC';
        try {
            $at = Carbon::parse((string) $in['send_at'], $tz);
        } catch (Throwable) {
            throw new RuntimeException('send_at 不是有效的时间');
        }
        if ($at->lt(now()->addHours(3))) {
            throw new RuntimeException('发送时间至少要在 3 小时以后，让商家有机会取消');
        }
        $audience = array_key_exists($in['audience'] ?? '', EmailCampaign::AUDIENCES) ? $in['audience'] : 'subscribers';
        $need = app(CampaignSender::class)->audience($this->store, $audience)->count();
        if ($need === 0) {
            throw new RuntimeException('这个收件人范围里还没有订阅者');
        }
        if ($need > app(SendQuota::class)->remaining($this->store)) {
            throw new RuntimeException('本月营销邮件额度不够');
        }
        $ids = Product::where('status', 'active')->whereIn('id', array_slice(array_map('intval', (array) ($in['product_ids'] ?? [])), 0, 4))->pluck('id')->all();
        $campaign = new EmailCampaign([
            'subject' => Str::limit((string) $in['subject'], 150, ''), 'preheader' => Str::limit((string) ($in['preheader'] ?? ''), 150, '') ?: null,
            'heading' => Str::limit((string) ($in['heading'] ?? ''), 150, '') ?: null,
            'body' => \App\Content\ContentAi::safeHtml((string) $in['body_html']), 'product_ids' => $ids ?: null, 'audience' => $audience, 'status' => 'draft',
        ]);
        $campaign->save();
        $campaign->forceFill(['status' => 'scheduled', 'scheduled_at' => $at->utc()])->save();

        return [['campaign_id' => $campaign->id, 'recipients' => $need, 'send_at' => $at->toIso8601String()], ['email_campaign', $campaign->id],
            ['type' => 'email_campaign', 'campaign_id' => $campaign->id]];
    }

    private function design(string $eventKey, mixed $marketId): array
    {
        $market = $marketId ? (Market::find((int) $marketId) ?? throw new RuntimeException('找不到这个市场')) : null;
        $schedules = app(ThemeSchedules::class);
        $row = app(ThemeService::class)->ensureLive($this->store);
        $existing = ThemeSchedule::where('store_theme_id', $row->id)->where('market_id', $market?->id)->where('event_key', $eventKey)
            ->whereIn('status', ['review', 'scheduled', 'active'])->first();
        $before = $existing?->status;
        $s = $existing ? $schedules->approve($existing) : $schedules->fromEvent($this->store, $row, $market, $eventKey, 'scheduled');
        $undo = match ($before) {
            null => ['type' => 'theme_schedule', 'schedule_id' => $s->id, 'from' => null],          // made now: cancel it
            'review' => ['type' => 'theme_schedule', 'schedule_id' => $s->id, 'from' => 'review'],  // approved now: back to review
            default => null,                                                                       // it was already the merchant's
        };

        return [['schedule_id' => $s->id, 'name' => $s->name, 'design_status' => $s->status, 'starts_at' => $s->starts_at?->toIso8601String(),
            'ends_at' => $s->ends_at?->toIso8601String()], ['theme_schedule', $s->id], $undo];
    }
}
