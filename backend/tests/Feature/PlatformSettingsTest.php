<?php

namespace Tests\Feature;

use App\Support\PlatformSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Ops console 平台设置: payment keys saved encrypted in the database, laid over config('services.*'). */
class PlatformSettingsTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private int $storeId;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['services.stripe.secret' => null, 'services.paypal.client_id' => null, 'services.paypal.secret' => null]);
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'U', 'email' => 'ops@lumee.test', 'password' => 'secret-pass', 'store_name' => 'Shop'])->assertCreated();
        $this->token = $res['token'];
        $this->storeId = $res['stores'][0]['id'];
    }

    private function as(): static
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$this->token, 'X-Store-Id' => (string) $this->storeId, 'Accept' => 'application/json']);
    }

    public function test_only_platform_admins(): void
    {
        $this->as()->getJson('/api/ops/settings')->assertForbidden();
        $this->as()->putJson('/api/ops/settings', ['values' => ['services.stripe.secret' => 'sk_test_x']])->assertForbidden();
    }

    public function test_keys_saved_encrypted_and_used_by_payments(): void
    {
        $this->artisan('lumee:platform-admin', ['email' => 'ops@lumee.test'])->assertSuccessful();

        $this->as()->getJson('/api/admin/settings/payments')->assertOk()->assertJsonPath('available.paypal', false);

        $this->as()->putJson('/api/ops/settings', ['values' => [
            'services.paypal.client_id' => 'client-123',
            'services.paypal.secret' => 'pp-secret-abcd',
            'services.paypal.mode' => 'live',
        ]])->assertOk();

        // Stored encrypted, applied to config, and the store's payment page now offers PayPal
        $this->assertStringNotContainsString('pp-secret', (string) DB::table('platform_settings')->where('key', 'services.paypal.secret')->value('value'));
        $this->assertSame('pp-secret-abcd', config('services.paypal.secret'));
        $this->as()->getJson('/api/admin/settings/payments')->assertOk()->assertJsonPath('available.paypal', true);

        // Secrets are never sent back
        $res = $this->as()->getJson('/api/ops/settings')->assertOk();
        $paypal = collect($res['groups'])->firstWhere('key', 'paypal');
        $this->assertTrue($paypal['ready']);
        $fields = collect($paypal['fields'])->keyBy('key');
        $this->assertNull($fields['services.paypal.secret']['value']);
        $this->assertSame('••••abcd', $fields['services.paypal.secret']['preview']);
        $this->assertSame('db', $fields['services.paypal.secret']['source']);
        $this->assertSame('client-123', $fields['services.paypal.client_id']['value']);
        $this->assertStringNotContainsString('pp-secret-abcd', $res->getContent());

        // Bad option rejected; clearing falls back to .env (empty here)
        $this->as()->putJson('/api/ops/settings', ['values' => ['services.paypal.mode' => 'prod']])->assertUnprocessable();
        $this->as()->putJson('/api/ops/settings', ['values' => ['services.paypal.secret' => null]])->assertOk();
        $this->assertEmpty(config('services.paypal.secret'));   // null, or '' when .env has an empty PAYPAL_SECRET= (as in CI)
        $this->assertSame([], array_diff(['services.paypal.client_id', 'services.paypal.mode'], array_keys(PlatformSettings::saved())));
        $this->as()->getJson('/api/admin/settings/payments')->assertJsonPath('available.paypal', false);
    }
}
