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
 * uses); the limits in OperatorSettings are checked here before anything happens, so the AI cannot go past
 * them. Nothing is ever deleted: products are moved to draft, emails are scheduled ahead (the merchant can
 * still cancel them), every action is logged with the manager's reason.
 */
class Tools
{
    /** tool => [area, limit key, period]  (read-only tools are not listed) */
    private const ACTIONS = [
        'refresh_product_ideas' => ['products', null, 'day'],
        'collect_supplier_product' => ['products', 'collect_per_day', 'day'],
        'publish_product' => ['products', 'publish_per_day', 'day'],
        'retire_product' => ['products', 'retire_per_day', 'day'],
        'create_seo_page' => ['seo', 'seo_pages_per_day', 'day'],
        'start_lead_search' => ['leads', 'lead_searches_per_day', 'day'],
        'enroll_leads' => ['leads', 'enroll_per_day', 'day'],
        'schedule_email_campaign' => ['email', 'campaigns_per_week', 'week'],
        'schedule_campaign_design' => ['design', 'designs_per_week', 'week'],
    ];

    public function __construct(private Store $store, private OperatorRun $run, private array $settings) {}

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
        $t[] = $this->def('list_seo_pages', 'SEO landing pages already made (keyword, market, status), so you don\'t repeat one.', []);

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
            $t[] = $this->def('retire_product', 'Move a product whose test verdict is "cold" back to draft (not deleted), to make room for new ones.', [
                'product_id' => ['type' => 'integer'], 'reason' => $reason,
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

        return $t;
    }

    private function def(string $name, string $description, array $properties): array
    {
        return ['name' => $name, 'description' => $description, 'inputSchema' => [
            'type' => 'object', 'additionalProperties' => false, 'properties' => (object) $properties,
            'required' => array_values(array_intersect(array_keys($properties), ['items', 'item_id', 'product_id', 'url', 'keyword', 'keywords', 'country', 'sequence_id', 'lead_ids', 'subject', 'body_html', 'audience', 'send_at', 'event_key', 'reason'])),
        ]];
    }

    /** Run one tool call; returns what the AI reads back. Errors are returned, never thrown (the day goes on). */
    public function call(string $name, array $input): array
    {
        $meta = self::ACTIONS[$name] ?? null;
        if (! $meta) {
            return $this->read($name, $input);
        }
        [$area, $limitKey, $period] = $meta;
        $reason = Str::limit(trim((string) ($input['reason'] ?? '')), 480, '');
        unset($input['reason']);

        $areaKey = $area === 'products' ? 'products' : $area;
        if (empty($this->settings['areas'][$areaKey])) {
            return $this->log($name, $area, $reason, $input, 'blocked', ['error' => '这项工作已被商家关闭']);
        }
        $limit = $limitKey ? max(0, (int) $this->settings['limits'][$limitKey]) : 1;
        $used = $this->used($name, $period);
        if ($used >= $limit) {
            return $this->log($name, $area, $reason, $input, 'blocked', ['error' => "已达到上限（{$limit} / ".($period === 'week' ? '周' : '天').'），今天不要再做这一项'], );
        }

        try {
            [$result, $subject] = $this->act($name, $input, $limit - $used);

            return $this->log($name, $area, $reason, $input, 'ok', $result, $subject);
        } catch (ValidationException $e) {
            return $this->log($name, $area, $reason, $input, 'error', ['error' => collect($e->errors())->flatten()->first()]);
        } catch (RuntimeException $e) {
            return $this->log($name, $area, $reason, $input, 'error', ['error' => Str::limit($e->getMessage(), 300)]);
        } catch (Throwable $e) {
            report($e);

            return $this->log($name, $area, $reason, $input, 'error', ['error' => '系统出错：'.Str::limit($e->getMessage(), 200)]);
        }
    }

    /** Units already used in the period (store time zone): most tools count calls; enroll_leads counts people. */
    public function used(string $tool, string $period): int
    {
        $now = CarbonImmutable::now($this->store->timezone ?: 'UTC');
        $from = ($period === 'week' ? $now->subDays(6) : $now)->startOfDay()->utc();

        return (int) OperatorAction::where('tool', $tool)->where('status', 'ok')->where('created_at', '>=', $from)->get(['result'])
            ->sum(fn ($a) => (int) ($a->result['units'] ?? 1));
    }

    private function log(string $tool, string $area, string $reason, array $input, string $status, array $result, ?array $subject = null): array
    {
        OperatorAction::create(['run_id' => $this->run->id, 'tool' => $tool, 'area' => $area, 'reason' => $reason ?: null, 'input' => $input,
            'result' => $result, 'status' => $status, 'subject_type' => $subject[0] ?? null, 'subject_id' => $subject[1] ?? null]);
        if ($status === 'ok') {
            $this->run->increment('actions_count');
        }

        return [...$result, 'status' => $status];   // the action's outcome wins over any field of the same name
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
            'list_seo_pages' => ['pages' => SeoPage::latest('id')->limit(60)->get(['id', 'keyword', 'market_id', 'status'])->toArray()],
            default => ['status' => 'error', 'error' => "没有这个工具：{$name}"],
        };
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

        return [
            'can_send_email' => MailboxSettings::canSend($this->store),
            'sequences' => OutreachSequence::where('audience', 'leads')->get(['id', 'name', 'status'])->toArray(),
            'leads' => $leads->map(fn (Lead $l) => ['id' => $l->id, 'name' => $l->name, 'category' => $l->category, 'segment' => $l->segment, 'country' => $l->country,
                'city' => $l->city, 'score' => $l->score, 'has_email' => (bool) Sequencer::emailOf($l), 'in_sequence' => $enrolled->has($l->id), 'status' => $l->status])->all(),
            'running_searches' => LeadSearch::whereIn('status', ['queued', 'running'])->count(),
        ];
    }

    // ---- actions ----

    /** @return array{0: array, 1: ?array} result (with 'units' when one call covers several), and the [type, id] it touched */
    private function act(string $name, array $in, int $left): array
    {
        return match ($name) {
            'refresh_product_ideas' => $this->refreshIdeas(),
            'collect_supplier_product' => $this->collect((string) $in['url'], strtoupper((string) ($in['currency'] ?? 'USD'))),
            'publish_product' => $this->publish((int) $in['item_id']),
            'retire_product' => $this->retire((int) $in['product_id']),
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
        if (empty($item->checks['ai']) && LeadAi::ready($this->store)) {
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
            'note' => $product->status === 'draft' ? '内容分不够，已存为草稿' : null], ['product', $product->id]];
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

        return [['product_id' => $product->id, 'title' => $product->title, 'product_status' => 'draft'], ['product', $product->id]];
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
        $page = $pages->generate($this->store, $market, $keyword, true, $idea);
        $problem = $page->status === 'published' ? null : $pages->publish($page);

        return [['page_id' => $page->id, 'title' => $page->title, 'page_status' => $page->fresh()->status,
            'url' => $problem ? null : SeoPages::url($this->store, $page), 'note' => $problem], ['seo_page', $page->id]];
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
            'industry' => 'custom', 'keywords' => array_slice($keywords, 0, 6), 'country' => $country, 'cities' => $cities,
            'source' => $source, 'channels' => $source === 'web' ? ['web', 'instagram'] : null, 'status' => 'queued',
        ]);
        RunLeadSearch::dispatch($search->id, 60);

        return [['search_id' => $search->id, 'source' => $source, 'note' => '在后台运行，明天可以用 list_leads 看结果'], ['lead_search', $search->id]];
    }

    private function enroll(int $sequenceId, array $leadIds, int $left): array
    {
        if (! MailboxSettings::canSend($this->store)) {
            throw new RuntimeException('还没有设置发信邮箱，不能发开发信');
        }
        $seq = OutreachSequence::where('audience', 'leads')->where('status', 'active')->find($sequenceId)
            ?? throw new RuntimeException('找不到这个进行中的开发信序列');
        $people = Lead::whereIn('id', array_slice($leadIds, 0, $left))->get();
        $r = app(Sequencer::class)->enroll($this->store, $seq, $people);
        if (! $r['enrolled']) {
            throw new RuntimeException('没有人被加入：'.json_encode($r['skipped'], JSON_UNESCAPED_UNICODE));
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

        return [['campaign_id' => $campaign->id, 'recipients' => $need, 'send_at' => $at->toIso8601String()], ['email_campaign', $campaign->id]];
    }

    private function design(string $eventKey, mixed $marketId): array
    {
        $market = $marketId ? (Market::find((int) $marketId) ?? throw new RuntimeException('找不到这个市场')) : null;
        $schedules = app(ThemeSchedules::class);
        $row = app(ThemeService::class)->ensureLive($this->store);
        $existing = ThemeSchedule::where('store_theme_id', $row->id)->where('market_id', $market?->id)->where('event_key', $eventKey)
            ->whereIn('status', ['review', 'scheduled', 'active'])->first();
        $s = $existing ? $schedules->approve($existing) : $schedules->fromEvent($this->store, $row, $market, $eventKey, 'scheduled');

        return [['schedule_id' => $s->id, 'name' => $s->name, 'design_status' => $s->status, 'starts_at' => $s->starts_at?->toIso8601String(),
            'ends_at' => $s->ends_at?->toIso8601String()], ['theme_schedule', $s->id]];
    }
}
