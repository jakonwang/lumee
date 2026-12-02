<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Ops\Doctor;
use App\Ops\OpsAlerts;
use App\Support\Heartbeat;
use App\Tenancy\CurrentStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Go-live check (上线检查) for the server: production settings, HTTPS and DNS, payments in live mode with their
 * webhooks, real email, background work, the admin build; then every store's self-check (App\Ops\Doctor).
 * Exit code 1 when something must be fixed before taking real orders. Read-only: run it by hand on the server.
 */
class LaunchCheck extends Command
{
    protected $signature = 'lumee:launch-check';

    protected $description = 'Check the server is ready to take real orders (settings, HTTPS, DNS, payments, email, workers) and each store\'s self-check';

    /** @var list<array{0: string, 1: string, 2: string}> level (ok|warn|fail), item, detail */
    private array $rows = [];

    public function handle(Doctor $doctor, CurrentStore $current): int
    {
        $this->platform();
        $this->payments();
        $this->dns();

        foreach ($this->rows as [$level, $item, $detail]) {
            $mark = ['ok' => '<fg=green>✓</>', 'warn' => '<fg=yellow>!</>', 'fail' => '<fg=red>✗</>'][$level];
            $this->line("  {$mark} {$item}".($detail !== '' ? " — {$detail}" : ''));
        }

        $storeCritical = 0;
        $stores = collect($this->rows)->contains(fn ($r) => $r[1] === 'Database' && $r[0] === 'fail') ? collect() : Store::where('status', 'active')->get();
        foreach ($stores as $store) {
            $current->set($store);
            $report = OpsAlerts::inOwnerLocale($store, fn () => rescue(fn () => $doctor->run($store), null));
            if (! $report) {
                continue;
            }
            $this->newLine();
            $this->line("  <options=bold>{$store->name}</> (#{$store->id})");
            foreach ($report['issues'] as $i) {
                $this->line('    '.($i['level'] === 'critical' ? '<fg=red>✗</>' : '<fg=yellow>!</>').' '.$i['message']);
            }
            if (! $report['issues']) {
                $this->line('    <fg=green>✓</> '.__('自检没有发现问题'));
            }
            $storeCritical += collect($report['issues'])->where('level', 'critical')->count();
        }
        $current->set(null);

        $fails = collect($this->rows)->where(0, 'fail')->count() + $storeCritical;
        $this->newLine();
        $fails ? $this->error("  {$fails} item(s) must be fixed before taking real orders.") : $this->info('  Ready to take real orders.');

        return $fails ? self::FAILURE : self::SUCCESS;
    }

    private function add(string $level, string $item, string $detail = ''): void
    {
        $this->rows[] = [$level, $item, $detail];
    }

    private function platform(): void
    {
        $this->add(app()->environment('production') ? 'ok' : 'fail', 'APP_ENV=production', (string) app()->environment());
        $this->add(config('app.debug') ? 'fail' : 'ok', 'APP_DEBUG=false', config('app.debug') ? 'debug pages would show secrets to visitors' : '');
        $this->add(config('app.key') ? 'ok' : 'fail', 'APP_KEY set');
        $this->add(str_starts_with((string) config('app.url'), 'https://') ? 'ok' : 'fail', 'APP_URL uses https', (string) config('app.url'));
        $domain = (string) config('lumee.storefront_domain');
        $this->add(! str_ends_with($domain, '.localhost') && config('lumee.storefront_scheme') === 'https' ? 'ok' : 'fail', 'Storefront domain', "{$domain} (".config('lumee.storefront_scheme').')');
        $this->add(config('lumee.tls_ask_token') ? 'ok' : 'warn', 'LUMEE_TLS_ASK_TOKEN set');

        try {
            DB::select('select 1');
            $this->add('ok', 'Database');
        } catch (Throwable $e) {
            $this->add('fail', 'Database', $e->getMessage());
        }
        $this->add(is_link(public_path('storage')) || is_dir(public_path('storage')) ? 'ok' : 'fail', 'Uploads served (storage:link)');
        $this->add(is_file(base_path('../admin/dist/index.html')) ? 'ok' : 'fail', 'Admin built (admin/dist)');

        $mail = (string) config('mail.default');
        $this->add(in_array($mail, ['log', 'array'], true) ? 'fail' : 'ok', 'Email really sent', "MAIL_MAILER={$mail}");
        $beat = Heartbeat::report();
        $stale = fn (?int $age) => $age === null || $age > Heartbeat::STALE_SECONDS;
        $this->add($stale($beat['scheduler_age_s']) ? 'fail' : 'ok', 'Scheduler (cron schedule:run)', $beat['scheduler_age_s'] === null ? 'no heartbeat yet' : "last beat {$beat['scheduler_age_s']}s ago");
        $this->add($stale($beat['queue_age_s']) ? 'fail' : 'ok', 'Queue workers (supervisor)', $beat['queue_age_s'] === null ? 'no heartbeat yet' : "last beat {$beat['queue_age_s']}s ago");
        if ($beat['failed_jobs_24h']) {
            $this->add('warn', 'Failed jobs in 24h', "{$beat['failed_jobs_24h']} (php artisan queue:failed)");
        }
    }

    private function payments(): void
    {
        $live = 0;
        $stripe = (string) config('services.stripe.secret');
        if ($stripe !== '') {
            $isLive = str_starts_with($stripe, 'sk_live_') || str_starts_with($stripe, 'rk_live_');
            $live += (int) $isLive;
            $this->add($isLive ? 'ok' : 'warn', 'Stripe', $isLive ? 'live keys' : 'test keys: no real money is taken');
            $this->add(config('services.stripe.webhook_secret') ? 'ok' : 'fail', 'Stripe webhook secret', 'webhook URL: '.rtrim((string) config('app.url'), '/').'/webhooks/stripe');
        }
        if (config('services.paypal.client_id')) {
            $isLive = config('services.paypal.mode') === 'live';
            $live += (int) $isLive;
            $this->add($isLive ? 'ok' : 'warn', 'PayPal', $isLive ? 'live' : 'sandbox: no real money is taken');
            $this->add(config('services.paypal.webhook_id') ? 'ok' : 'warn', 'PayPal webhook id', 'webhook URL: '.rtrim((string) config('app.url'), '/').'/webhooks/paypal');
        }
        if (config('services.airwallex.client_id')) {
            $isLive = config('services.airwallex.env') === 'prod';
            $live += (int) $isLive;
            $this->add($isLive ? 'ok' : 'warn', 'Airwallex', $isLive ? 'production' : 'demo: no real money is taken');
            $this->add(config('services.airwallex.webhook_secret') ? 'ok' : 'fail', 'Airwallex webhook secret');
        }
        $this->add($live ? 'ok' : 'fail', 'At least one payment method in live mode', $live ? '' : 'set STRIPE_*, PAYPAL_* or AIRWALLEX_* live keys in .env');
    }

    private function dns(): void
    {
        $ip = (string) config('lumee.server_ip');
        $domain = (string) config('lumee.storefront_domain');
        if ($ip === '' || str_ends_with($domain, '.localhost')) {
            $this->add('warn', 'DNS', 'LUMEE_SERVER_IP not set: DNS not checked');

            return;
        }
        foreach ([$domain, 'admin.'.$domain, 'dns-check-'.substr(md5((string) now()->timestamp), 0, 6).'.'.$domain] as $host) {
            $got = gethostbyname($host);
            $wild = str_starts_with($host, 'dns-check-');
            $this->add($got === $ip ? 'ok' : 'fail', $wild ? "DNS *.{$domain} (store subdomains)" : "DNS {$host}", $got === $host ? 'does not resolve' : ($got === $ip ? '' : "points to {$got}, not {$ip}"));
        }
    }
}
