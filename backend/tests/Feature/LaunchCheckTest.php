<?php

namespace Tests\Feature;

use App\Support\Heartbeat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** lumee:launch-check: is the server ready to take real orders? */
class LaunchCheckTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
    }

    public function test_test_payments_log_mail_and_no_workers_are_not_ready(): void
    {
        config(['mail.default' => 'log', 'services.stripe.secret' => 'sk_test_123', 'services.stripe.webhook_secret' => null]);

        $this->artisan('lumee:launch-check')->assertFailed()
            ->expectsOutputToContain('APP_ENV=production')
            ->expectsOutputToContain('test keys: no real money is taken')
            ->expectsOutputToContain('Stripe webhook secret')
            ->expectsOutputToContain('MAIL_MAILER=log')
            ->expectsOutputToContain('no heartbeat yet')
            ->expectsOutputToContain('Shop A');
    }

    public function test_live_payments_real_mail_and_running_workers_pass(): void
    {
        config(['mail.default' => 'smtp', 'services.stripe.secret' => 'sk_live_123', 'services.stripe.webhook_secret' => 'whsec_x']);
        Heartbeat::beat('schedule');
        Heartbeat::beat('queue');

        $this->artisan('lumee:launch-check')
            ->expectsOutputToContain('Stripe — live keys')
            ->expectsOutputToContain('MAIL_MAILER=smtp')
            ->doesntExpectOutputToContain('no heartbeat yet')
            ->doesntExpectOutputToContain('At least one payment method in live mode — set');
    }
}
