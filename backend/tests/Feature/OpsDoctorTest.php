<?php

namespace Tests\Feature;

use App\Ai\AiModels;
use App\Console\Commands\RunStoreOperators;
use App\Models\OperatorRun;
use App\Models\Store;
use App\Operator\Operator;
use App\Operator\OperatorSettings;
use App\Ops\Doctor;
use App\Support\Heartbeat;
use App\Tenancy\CurrentStore;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Self-check (上线自检), owner alerts, AI spend across features, and retries of failed scheduled runs. */
class OpsDoctorTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'owner@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function store(): Store
    {
        $s = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($s);

        return $s;
    }

    private function codes(array $report): array
    {
        return array_column($report['issues'], 'code');
    }

    public function test_self_check_lists_what_blocks_orders_and_heals_stuck_runs(): void
    {
        config(['mail.default' => 'log', 'lumee.payments.test_gateway' => false, 'services.stripe.secret' => null, 'services.paypal.client_id' => null]);
        $store = $this->store();
        $stuck = OperatorRun::create(['trigger' => 'schedule', 'kind' => 'daily', 'status' => 'running']);
        OperatorRun::whereKey($stuck->id)->update(['updated_at' => now()->subHour()]);

        $report = app(Doctor::class)->run($store);
        $this->assertFalse($report['ok']);
        foreach (['payments', 'mail', 'no_products', 'scheduler', 'queue'] as $code) {
            $this->assertContains($code, $this->codes($report));
        }
        $this->assertNotContains('pricing_rule', $this->codes($report));   // new stores get the default markup rule
        $this->assertSame('settings-payments', collect($report['issues'])->firstWhere('code', 'payments')['route']);
        $this->assertSame('failed', $stuck->fresh()->status);               // a crash-stuck run is cleared, so the schedule retries it
        $this->assertCount(1, $report['fixed']);

        // Background work running, mail sent for real: those issues go away
        config(['mail.default' => 'smtp']);
        Heartbeat::beat('schedule');
        Heartbeat::beat('queue');
        $report = app(Doctor::class)->run($store);
        $this->assertNotContains('mail', $this->codes($report));
        $this->assertNotContains('scheduler', $this->codes($report));

        // The home page shows the last report to members who manage settings
        $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id']])
            ->getJson('/api/admin/dashboard')->assertOk()->assertJsonPath('readiness.ok', false);
    }

    public function test_a_free_shipping_promise_the_rates_dont_keep_is_flagged(): void
    {
        $store = $this->store();   // new stores ship free from $99 (StoreProvisioner)
        $themes = app(\App\Themes\ThemeService::class);
        $row = $themes->ensureLive($store);
        $live = function (string $announcement, string $perks) use ($themes, $row, $store) {
            $config = $row->fresh()->published ?? $themes->defaults($row->theme);
            $config['settings']['header'] = [...($config['settings']['header'] ?? []), 'announcement_enabled' => true, 'announcement_text' => $announcement];
            $config['settings']['product'] = [...($config['settings']['product'] ?? []), 'perks' => $perks];
            $row->forceFill(['published' => $config])->save();

            return collect(app(Doctor::class)->run($store)['issues'])->filter(fn ($i) => str_starts_with($i['code'], 'promise_'));
        };

        // The old luxury template copy: free shipping with no amount, while shoppers pay under $99
        $issues = $live('Complimentary shipping & 30-day returns', 'Returns within 30 days');
        $this->assertSame(['promise_free_shipping_unconditional'], $issues->pluck('code')->values()->all());
        $this->assertStringContainsString('99.00', $issues->first()['message']);   // the real threshold, not the "30" of the returns
        $this->assertSame('critical', $issues->first()['level']);

        // A threshold below the real one; a returns window the settings don't have
        $codes = $live('Free shipping over $49', "Free shipping over \$99\n60-day returns")->pluck('code')->all();
        $this->assertEqualsCanonicalizing(['promise_free_shipping_amount', 'promise_returns_days'], $codes);

        // The new default copy keeps its word; "plastic-free shipping" is no promise
        $this->assertCount(0, $live('Complimentary shipping over $99 & 30-day returns', "Plastic-free shipping\nReturns within 30 days"));
    }

    public function test_critical_issues_email_the_owner_once_a_day(): void
    {
        // The "array" mailer keeps messages in memory (and counts as "not really sent", one of the critical issues)
        config(['mail.default' => 'array']);
        $messages = fn () => Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->artisan('lumee:doctor')->assertSuccessful();
        $count = $messages()->count();
        $this->assertGreaterThanOrEqual(3, $count);   // mail, scheduler, queue (and payments / no products): one email each
        $this->assertSame('owner@example.com', $messages()->first()->getEnvelope()->getRecipients()[0]->getAddress());
        $this->assertStringContainsString('[Shop A]', $messages()->first()->getOriginalMessage()->getSubject());

        // An hour later the same issues: no second round of emails
        $this->artisan('lumee:doctor')->assertSuccessful();
        $this->assertSame($count, $messages()->count());
    }

    public function test_every_ai_feature_counts_toward_the_monthly_budget(): void
    {
        $store = $this->store();
        OperatorSettings::save($store, ['max_usd_per_month' => 5]);
        // 1M input + 100k output tokens on Opus = $4 + $2
        AiModels::record($store, 'collect', AiModels::OPUS, ['input' => 1_000_000, 'output' => 100_000]);
        $this->assertEqualsWithDelta(6.0, Operator::monthSpent($store), 0.001);
        $this->assertEqualsWithDelta(3.0, AiModels::cost(AiModels::SONNET, ['input' => 1_000_000, 'output' => 100_000]), 0.001);

        // The budget is used up, so a run stops before asking the AI
        $run = OperatorRun::create(['trigger' => 'manual', 'kind' => 'daily', 'status' => 'queued']);
        app(Operator::class)->fake(fn () => $this->fail('the AI must not be called'))->run($store, $run);
        $this->assertSame('本月 AI 预算已用完', $run->fresh()->error);
    }

    public function test_a_failed_daily_plan_is_retried_up_to_three_times(): void
    {
        $store = $this->store();
        $schedule = ['hourly' => false, 'daily_hour' => 6, 'weekly_day' => 7, 'weekly_hour' => 8];
        $now = CarbonImmutable::parse('2026-12-01 07:10', $store->timezone ?: 'UTC');   // a Tuesday, after the daily hour
        $this->travelTo($now);
        $cmd = app(RunStoreOperators::class);
        $fail = function () {
            $r = new OperatorRun(['trigger' => 'schedule', 'kind' => 'daily', 'status' => 'failed']);
            $r->forceFill(['store_id' => $this->a['store_id']])->save();
        };

        $this->assertSame('daily', $cmd->due($store, $schedule, $now));
        $fail();
        $this->assertSame('daily', $cmd->due($store, $schedule, $now));   // failed: due again
        $fail();
        $fail();
        $this->assertNull($cmd->due($store, $schedule, $now));            // three attempts: wait for tomorrow
    }
}
