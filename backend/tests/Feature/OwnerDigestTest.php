<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** 经营日报: the owner's morning email, once a day at 8:00 store time, and it can be switched off. */
class OwnerDigestTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'owner@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
        config(['mail.default' => 'array']);
    }

    private function as(): static
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function messages()
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->filter(fn ($m) => str_contains($m->getOriginalMessage()->getSubject(), '经营日报'))->values();
    }

    public function test_one_morning_email_with_yesterdays_numbers_and_what_waits(): void
    {
        $store = Store::find($this->a['store_id']);
        $tz = $store->timezone ?: 'UTC';
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-03 07:30', $tz));
        Order::withoutGlobalScope('store')->forceCreate(['store_id' => $store->id, 'number' => 1001, 'token' => bin2hex(random_bytes(16)), 'email' => 'b@x.test',
            'shipping_address' => ['country' => 'US'], 'payment_gateway' => 'manual', 'currency' => 'USD', 'exchange_rate' => 1, 'subtotal' => 5000, 'total' => 5000,
            'financial_status' => 'paid', 'fulfillment_status' => 'unfulfilled', 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);

        $this->artisan('lumee:owner-digest')->assertSuccessful();
        $this->assertCount(0, $this->messages());   // before 8:00

        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-03 08:15', $tz));
        $this->artisan('lumee:owner-digest')->assertSuccessful();
        $this->artisan('lumee:owner-digest')->assertSuccessful();
        $this->assertCount(1, $this->messages());   // once a day
        $mail = $this->messages()->first();
        $this->assertSame('owner@example.com', $mail->getEnvelope()->getRecipients()[0]->getAddress());
        $body = $mail->getOriginalMessage()->getTextBody();
        $this->assertStringContainsString('昨天（2026-12-02）', $body);
        $this->assertStringContainsString('1 单，净销售额 USD 50.00', $body);
        $this->assertStringContainsString('需要你处理', $body);   // the self-check has critical issues on a fresh store (payments, background work)

        // Switched off on the business goals page: no more emails
        $this->as()->putJson('/api/admin/operator/goals', ['daily_digest' => false])->assertOk()->assertJsonPath('daily_digest', false);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-04 08:15', $tz));
        $this->artisan('lumee:owner-digest')->assertSuccessful();
        $this->assertCount(1, $this->messages());
        $this->as()->getJson('/api/admin/operator/goals')->assertJsonPath('daily_digest', false);
    }
}
