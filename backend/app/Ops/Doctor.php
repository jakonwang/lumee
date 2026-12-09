<?php

namespace App\Ops;

use App\Collect\Sourcing;
use App\Console\Commands\ExpireUnpaidOrders;
use App\LeadFinder\LeadSettings;
use App\Models\OperatorRun;
use App\Models\PricingRule;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SourcingTask;
use App\Models\Store;
use App\Operator\Operator;
use App\Operator\OperatorSettings;
use App\Payments\GatewayRegistry;
use App\Support\Heartbeat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Self-check (上线自检), hourly and on the home page, no AI involved: can this store take and fulfil an order, and is
 * the automation healthy? Repairs what is safe to repair by itself (runs stuck after a crash) and lists the rest, each
 * with the admin page where it is fixed. Critical issues are emailed to the owner once a day (OpsAlerts).
 *
 * Runs with the store as the current store (tenant-scoped models).
 */
class Doctor
{
    public const MIN_PRODUCTS = 20;

    /** @return array{checked_at: string, ok: bool, issues: list<array{code: string, level: string, message: string, route: ?string}>, fixed: list<string>} */
    public function run(Store $store): array
    {
        $fixed = $this->heal();
        $issues = [];
        $add = function (string $code, string $level, string $message, ?string $route = null) use (&$issues) {
            $issues[] = ['code' => $code, 'level' => $level, 'message' => $message, 'route' => $route];
        };

        // Taking money and telling the buyer
        $online = app(GatewayRegistry::class)->available()->keys()->intersect([...ExpireUnpaidOrders::ONLINE, 'test']);
        if ($online->isEmpty()) {
            $add('payments', 'critical', __('还没有可用的在线收款方式，买家无法付款：请接入 Stripe、PayPal 或 Airwallex'), 'settings-payments');
        }
        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            $add('mail', 'critical', __('邮件没有真正发出（MAIL_MAILER=log）：买家收不到订单确认和发货邮件。平台管理员在运营后台 › 平台设置 › 邮件发送 填写 SMTP 即可开通，不用改服务器'));
        }

        // Something worth buying, priced to make money
        $floor = (int) (OperatorSettings::get($store)['limits']['min_margin_pct'] ?? 40);
        $active = Product::where('status', 'active')->count();
        if ($active === 0) {
            $add('no_products', 'critical', __('还没有在售商品'), 'products');
        } elseif ($active < self::MIN_PRODUCTS) {
            $add('few_products', 'warning', __('在售商品只有 :n 件，建议至少 :min 件，方便测款和投广告', ['n' => $active, 'min' => self::MIN_PRODUCTS]), 'products');
        }
        $soldOut = Product::where('status', 'active')->whereDoesntHave('variants', fn ($q) => $q->where('inventory_quantity', '>', 0))->count();
        if ($soldOut) {
            $add('sold_out', 'warning', __(':n 件在售商品库存为 0，前台显示售罄：一件代发的商品请补上库存', ['n' => $soldOut]), 'products');
        }
        $thin = ProductVariant::whereHas('product', fn ($q) => $q->where('status', 'active'))->where('cost', '>', 0)->where('price', '>', 0)
            ->whereRaw('(price - cost) * 100 < ? * price', [$floor])->distinct()->count('product_id');
        if ($thin) {
            $add('low_margin', 'warning', __(':n 件在售商品毛利低于 :floor%，请调高售价', ['n' => $thin, 'floor' => $floor]), 'products');
        }
        // Paid orders the supplier hasn't been asked to ship yet
        $late = app(\App\Orders\Dropship::class)->late()->count();
        if ($late) {
            $add('dropship_late', 'critical', __(':n 个已付款订单超过 :h 小时还没向供应商下单，买家在等发货', ['n' => $late, 'h' => \App\Orders\Dropship::BUY_WITHIN_HOURS]), 'dropship');
        }
        // Promises on the live storefront the settings don't keep (free shipping, returns window): the design check that
        // the theme editor runs on drafts, here on what shoppers see now
        $themes = app(\App\Themes\ThemeService::class);
        $row = rescue(fn () => $themes->liveRow($store), null, false);
        if ($row?->published) {
            $promises = collect(rescue(fn () => app(\App\Themes\DesignCheck::class)->run($store, $row, null, $row->published), [], false))
                ->whereIn('code', ['free_shipping_unconditional', 'free_shipping_missing', 'free_shipping_amount', 'returns_days', 'returns_off']);
            foreach ($promises as $p) {
                $add('promise_'.$p['code'], 'critical', $p['message'].__('（改「在线商店 › 装修」里的文案，或改运费、退货设置）'), 'online-store');
            }
        }
        if (\App\Profit\ProfitSettings::get($store)['shipping_cost_per_order'] <= 0) {
            $add('shipping_cost', 'warning', __('还没有填每单运费成本：利润台账会算高利润'), 'profit');
        }
        $unbacked = \App\Catalog\PriceHistory::unbackedCompareAt()->count();
        if ($unbacked) {
            $add('compare_at', 'warning', __(':n 件商品的划线价近 :d 天从没真实卖过：虚标原价会被 Google 购物拒登，也违反美国和欧盟的规定，请去掉或改成真实卖过的价格', ['n' => $unbacked, 'd' => \App\Catalog\PriceHistory::REFERENCE_DAYS]), 'products');
        }
        // Shoppers abroad must never see Chinese: what is still untranslated is queued for AI translation again
        $chinese = \App\I18n\ShopperText::pending($store, 200);
        if ($chinese && \App\I18n\ShopperText::ready($store)) {
            foreach ($chinese as [$type, $id]) {
                \App\Jobs\TranslateShopperText::soon($store->id, $type, $id);
            }
            $add('chinese_text', 'warning', __('前台有 :n 处内容含中文（商品、页面、菜单或装修文字），正在自动翻译成店铺语言', ['n' => count($chinese)]), 'products');
        } elseif ($chinese) {
            $add('chinese_text', 'critical', __('前台有 :n 处内容含中文，海外买家会看到：配置 Claude API Key 后会自动翻译成店铺语言', ['n' => count($chinese)]), 'ai-manager-settings');
        }
        if (! PricingRule::exists()) {
            $add('pricing_rule', 'warning', __('没有定价规则：采集的商品会用默认加价（成本 × 3 + 2）'), 'collect');
        }

        // The automation
        $beat = Heartbeat::report();
        $stale = fn (?int $age) => $age === null || $age > Heartbeat::STALE_SECONDS;
        if ($stale($beat['scheduler_age_s'])) {
            $add('scheduler', 'critical', __('定时任务没有运行（服务器需要 cron 执行 schedule:run）：AI 店长、自动邮件和订单核对都会停下'));
        }
        if ($stale($beat['queue_age_s'])) {
            $add('queue', 'critical', __('队列 worker 没有运行（服务器需要 queue:work 常驻）：邮件、商品上架和 AI 任务不会执行'));
        }
        $failed = (int) rescue(fn () => DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count(), 0, false);
        if ($failed) {
            $add('failed_jobs', 'warning', __('最近 24 小时有 :n 个后台任务失败（服务器上运行 php artisan queue:failed 查看）', ['n' => $failed]));
        }
        $s = OperatorSettings::get($store);
        if ($s['enabled']) {
            if (! LeadSettings::anthropicKey($store)) {
                $add('ai_key', 'critical', __('AI 店长已开启，但没有配置 Claude API Key'), 'ai-manager-settings');
            } else {
                $budget = (float) $s['max_usd_per_month'];
                $spent = Operator::monthSpent($store);
                if ($budget > 0 && $spent >= $budget) {
                    $add('ai_budget', 'critical', __('本月 AI 预算 $:b 已用完，AI 店长已停止工作', ['b' => $budget]), 'ai-manager-settings');
                } elseif ($budget > 0 && $spent >= $budget * 0.8) {
                    $add('ai_budget', 'warning', __('本月 AI 预算已用 $:s / $:b', ['s' => number_format($spent, 2), 'b' => $budget]), 'ai-manager-settings');
                }
            }
        }
        $bounce = \App\Outreach\Sequencer::bounceHealth();
        if ($bounce['paused']) {
            $add('outreach_bounce', 'warning', __('开发信退信率 :r%，已自动暂停发送：请清理名单里无效的邮箱', ['r' => $bounce['rate']]), 'outreach');
        }
        if (\App\Models\OutreachSequence::where('status', 'active')->exists() && ! \App\Outreach\MailboxSettings::canSend($store)) {
            $add('outreach_mailbox', 'critical', __('开发信序列已启用，但发信邮箱还不能用（没配 SMTP，或没填公司地址）：客户加入序列后一封也发不出去'), 'outreach');
        }
        if (\App\Models\LeadSearch::where('created_at', '>=', now()->subDays(3))->where('error', 'like', '%Google 地图接口报错%')->exists()) {
            $add('google_key', 'warning', __('获客雷达的 Google 地图 Key 调用失败（Key 无效或没开结算），搜索已临时改用网页搜索：请在「获客设置」更换 Key'), 'leads');
        }
        if (SourcingTask::where('status', 'queued')->exists() && ! Sourcing::online($store)) {
            $add('extension', 'warning', __('有选品任务在排队，但浏览器采集插件不在线：请打开装了插件的浏览器并保持登录'), 'collect');
        }

        $report = ['checked_at' => now()->toIso8601String(), 'ok' => ! collect($issues)->contains('level', 'critical'), 'issues' => $issues, 'fixed' => $fixed];
        Cache::put(self::key($store), $report, now()->addHours(2));

        return $report;
    }

    /** The last report (the hourly command keeps it fresh), or a new one */
    public function latest(Store $store): array
    {
        return Cache::get(self::key($store)) ?? $this->run($store);
    }

    /** Safe repairs: AI manager runs left "queued" / "running" by a crash or a killed worker (a run times out after 20 minutes) */
    private function heal(): array
    {
        $fixed = [];
        $stuck = OperatorRun::whereIn('status', ['queued', 'running'])->where('updated_at', '<', now()->subMinutes(45))
            ->update(['status' => 'failed', 'finished_at' => now(), 'error' => '运行中断，已由自检清理（之后会自动重试）']);
        if ($stuck) {
            $fixed[] = __('清理了 :n 个卡住的 AI 店长运行', ['n' => $stuck]);
        }

        return $fixed;
    }

    private static function key(Store $store): string
    {
        return "lumee:doctor:{$store->id}";
    }
}
