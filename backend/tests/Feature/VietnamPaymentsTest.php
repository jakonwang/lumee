<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\ShippingRate;
use App\Models\Store;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** MoMo and ZaloPay (Vietnam): VND only, signed returns and callbacks, query on return, refunds. */
class VietnamPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    private array $a;

    private int $variant;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'U', 'email' => 'owner@shop-a.test', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
        Store::whereKey($this->a['store_id'])->update(['trial_ends_at' => now()->addYears(2)]);
        $p = $this->as()->postJson('/api/admin/products', ['title' => 'Silk Scarf', 'price' => 250000, 'inventory' => 10, 'status' => 'active'])->json('data');
        $this->variant = $p['variants'][0]['id'];
        config([
            'services.momo.partner_code' => 'MOMOTEST', 'services.momo.access_key' => 'ak', 'services.momo.secret_key' => 'sk',
            'services.zalopay.app_id' => '2553', 'services.zalopay.key1' => 'k1', 'services.zalopay.key2' => 'k2',
        ]);
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    private function shopper(): static
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this;
    }

    private function cart(): string
    {
        return $this->shopper()->post(self::HOST.'/cart/add', ['variant_id' => $this->variant, 'quantity' => 1])->getCookie('lumee_cart', false)->getValue();
    }

    private function checkout(string $cart, string $gateway)
    {
        return $this->withUnencryptedCookie('lumee_cart', $cart)->post(self::HOST.'/checkout', [
            'email' => 'an@buyer.test', 'first_name' => 'An', 'last_name' => 'Nguyen', 'address1' => '100 Congress Ave', 'city' => 'Austin',
            'province' => 'TX', 'zip' => '78701', 'country' => 'US',
            'shipping_rate_id' => ShippingRate::withoutGlobalScope('store')->where('store_id', $this->a['store_id'])->value('id'),
            'payment_gateway' => $gateway,
        ]);
    }

    private static function momoSign(array $r): string
    {
        $pairs = ['accessKey' => 'ak'];
        foreach (['amount', 'extraData', 'message', 'orderId', 'orderInfo', 'orderType', 'partnerCode', 'payType', 'requestId', 'responseTime', 'resultCode', 'transId'] as $f) {
            $pairs[$f] = (string) ($r[$f] ?? '');
        }
        ksort($pairs, SORT_STRING);

        return hash_hmac('sha256', collect($pairs)->map(fn ($v, $k) => "$k=$v")->implode('&'), 'sk');
    }

    public function test_only_vnd_orders_see_momo_and_zalopay(): void
    {
        $this->as()->getJson('/api/admin/settings/payments')->assertOk()
            ->assertJsonPath('available.momo', true)->assertJsonPath('available.zalopay', true)->assertJsonPath('vnd_ok', false);
        $cart = $this->cart();
        $this->withUnencryptedCookie('lumee_cart', $cart)->get(self::HOST.'/checkout')->assertOk()->assertDontSee('MoMo')->assertDontSee('ZaloPay');
        $this->checkout($cart, 'momo')->assertSessionHasErrors();
        $this->assertSame(0, Order::withoutGlobalScope('store')->count());

        Store::whereKey($this->a['store_id'])->update(['currency' => 'VND']);
        $this->as()->getJson('/api/admin/settings/payments')->assertJsonPath('vnd_ok', true);
        $this->shopper()->withUnencryptedCookie('lumee_cart', $cart)->get(self::HOST.'/checkout')->assertSee('MoMo e-wallet')->assertSee('ZaloPay');

        // The merchant can switch one off
        $settings = $this->as()->getJson('/api/admin/settings/payments')->json('settings');
        $settings['zalopay']['enabled'] = false;
        $settings['manual']['enabled'] = false;
        $this->as()->putJson('/api/admin/settings/payments', $settings)->assertOk();
        $this->shopper()->withUnencryptedCookie('lumee_cart', $cart)->get(self::HOST.'/checkout')->assertSee('MoMo e-wallet')->assertDontSee('ZaloPay');
    }

    public function test_momo_payment_ipn_return_and_refund(): void
    {
        Store::whereKey($this->a['store_id'])->update(['currency' => 'VND']);
        $query = ['resultCode' => 1000, 'amount' => 0];
        Http::fake([
            'test-payment.momo.vn/v2/gateway/api/create' => Http::response(['resultCode' => 0, 'payUrl' => 'https://test-payment.momo.vn/pay/abc']),
            'test-payment.momo.vn/v2/gateway/api/query' => function () use (&$query) {
                return Http::response($query);
            },
            'test-payment.momo.vn/v2/gateway/api/refund' => Http::response(['resultCode' => 0, 'transId' => 99001]),
        ]);
        $this->checkout($this->cart(), 'momo')->assertRedirect('https://test-payment.momo.vn/pay/abc');
        $order = Order::withoutGlobalScope('store')->latest('id')->firstOrFail();
        $this->assertSame('VND', $order->currency);
        $dong = (int) round($order->total / 100);
        $this->assertStringStartsWith($order->token.'-', $order->payment_reference);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/create') && $r['amount'] === $dong && $r['partnerCode'] === 'MOMOTEST'
            && str_ends_with($r['ipnUrl'], '/webhooks/momo') && strlen($r['signature']) === 64);

        $result = ['partnerCode' => 'MOMOTEST', 'orderId' => $order->payment_reference, 'requestId' => 'r1', 'amount' => $dong,
            'orderInfo' => 'x', 'orderType' => 'momo_wallet', 'transId' => 4088878653, 'resultCode' => 0, 'message' => 'Successful.',
            'payType' => 'qr', 'responseTime' => 1700000000000, 'extraData' => base64_encode(json_encode(['order_id' => $order->id]))];

        // Forged IPN: rejected
        $this->postJson(self::HOST.'/webhooks/momo', [...$result, 'signature' => 'bad'])->assertStatus(400);
        // Signed, but for less than the total: not paid
        $short = [...$result, 'amount' => $dong - 1000];
        $this->postJson(self::HOST.'/webhooks/momo', [...$short, 'signature' => self::momoSign($short)])->assertNoContent();
        $this->assertSame('pending', $order->fresh()->financial_status);
        // Buyer comes back without a valid result, MoMo still says unpaid → pending
        $this->get(self::HOST.'/checkout/momo/return?order='.$order->token)->assertRedirect("/orders/{$order->token}");
        $this->assertSame('pending', $order->fresh()->financial_status);

        // The real IPN
        $this->postJson(self::HOST.'/webhooks/momo', [...$result, 'signature' => self::momoSign($result)])->assertNoContent();
        $order->refresh();
        $this->assertSame('paid', $order->financial_status);
        $this->assertSame('4088878653', $order->payment_reference);
        // The redirect afterwards just confirms
        $this->get(self::HOST.'/checkout/momo/return?'.http_build_query(['order' => $order->token, ...$result, 'signature' => self::momoSign($result)]))
            ->assertRedirect("/orders/{$order->token}?paid=1");

        $this->as()->postJson("/api/admin/orders/{$order->id}/refunds", ['amount' => 50000, 'reason' => 'Damaged'])->assertOk();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/refund') && $r['transId'] === '4088878653' && $r['amount'] === 50000);
    }

    public function test_momo_return_confirms_by_query(): void
    {
        Store::whereKey($this->a['store_id'])->update(['currency' => 'VND']);
        Http::fake([
            'test-payment.momo.vn/v2/gateway/api/create' => Http::response(['resultCode' => 0, 'payUrl' => 'https://test-payment.momo.vn/pay/abc']),
            'test-payment.momo.vn/v2/gateway/api/query' => fn ($r) => Http::response(['resultCode' => 0, 'amount' => $r['orderId'] ? (int) round(Order::withoutGlobalScope('store')->latest('id')->value('total') / 100) : 0, 'transId' => 777]),
        ]);
        $this->checkout($this->cart(), 'momo');
        $order = Order::withoutGlobalScope('store')->latest('id')->firstOrFail();
        $this->get(self::HOST.'/checkout/momo/return?order='.$order->token)->assertRedirect("/orders/{$order->token}?paid=1");
        $this->assertSame('777', $order->fresh()->payment_reference);
    }

    public function test_zalopay_payment_callback_and_refund(): void
    {
        Store::whereKey($this->a['store_id'])->update(['currency' => 'VND']);
        $paid = false;
        Http::fake([
            'sb-openapi.zalopay.vn/v2/create' => Http::response(['return_code' => 1, 'order_url' => 'https://sbgateway.zalopay.vn/openinapp?order=abc']),
            'sb-openapi.zalopay.vn/v2/query' => function () use (&$paid) {
                return Http::response($paid ? ['return_code' => 1, 'amount' => (int) round(Order::withoutGlobalScope('store')->latest('id')->value('total') / 100), 'zp_trans_id' => 240001]
                    : ['return_code' => 3]);
            },
            'sb-openapi.zalopay.vn/v2/refund' => Http::response(['return_code' => 3, 'refund_id' => 555]),
        ]);
        $this->checkout($this->cart(), 'zalopay')->assertRedirect('https://sbgateway.zalopay.vn/openinapp?order=abc');
        $order = Order::withoutGlobalScope('store')->latest('id')->firstOrFail();
        $dong = (int) round($order->total / 100);
        $this->assertMatchesRegularExpression('/^\d{6}_'.$order->id.'x/', $order->payment_reference);
        Http::assertSent(function ($r) use ($dong) {
            if (! str_ends_with($r->url(), '/v2/create')) {
                return false;
            }
            $mac = hash_hmac('sha256', implode('|', [$r['app_id'], $r['app_trans_id'], $r['app_user'], $r['amount'], $r['app_time'], $r['embed_data'], $r['item']]), 'k1');

            return (int) $r['amount'] === $dong && $r['mac'] === $mac && str_ends_with($r['callback_url'], '/webhooks/zalopay');
        });

        // Redirect with a forged checksum: not trusted, nothing asked
        $q = ['order' => $order->token, 'appid' => '2553', 'apptransid' => $order->payment_reference, 'pmcid' => '38', 'bankcode' => '', 'amount' => $dong, 'discountamount' => 0, 'status' => 1];
        $this->get(self::HOST.'/checkout/zalopay/return?'.http_build_query([...$q, 'checksum' => 'bad']))->assertRedirect("/orders/{$order->token}");
        $this->assertSame('pending', $order->fresh()->financial_status);
        // Valid checksum, ZaloPay still processing → pending
        $checksum = hash_hmac('sha256', implode('|', ['2553', $order->payment_reference, '38', '', $dong, 0, 1]), 'k2');
        $this->get(self::HOST.'/checkout/zalopay/return?'.http_build_query([...$q, 'checksum' => $checksum]))->assertRedirect("/orders/{$order->token}");
        $this->assertSame('pending', $order->fresh()->financial_status);

        // Callback: forged mac rejected; a real one marks it paid
        $data = json_encode(['app_id' => 2553, 'app_trans_id' => $order->payment_reference, 'amount' => $dong, 'zp_trans_id' => 240001,
            'embed_data' => json_encode(['order_id' => $order->id])]);
        $this->postJson(self::HOST.'/webhooks/zalopay', ['data' => $data, 'mac' => 'bad', 'type' => 1])->assertJsonPath('return_code', -1);
        $this->assertSame('pending', $order->fresh()->financial_status);
        $this->postJson(self::HOST.'/webhooks/zalopay', ['data' => $data, 'mac' => hash_hmac('sha256', $data, 'k2'), 'type' => 1])->assertJsonPath('return_code', 1);
        $order->refresh();
        $this->assertSame('paid', $order->financial_status);
        $this->assertSame('240001', $order->payment_reference);

        $this->as()->postJson("/api/admin/orders/{$order->id}/refunds", ['amount' => 50000, 'reason' => 'Damaged'])->assertOk();
        Http::assertSent(function ($r) {
            if (! str_ends_with($r->url(), '/v2/refund')) {
                return false;
            }
            $mac = hash_hmac('sha256', implode('|', ['2553', '240001', $r['amount'], $r['description'], $r['timestamp']]), 'k1');

            return $r['zp_trans_id'] === '240001' && (int) $r['amount'] === 50000 && $r['mac'] === $mac && preg_match('/^\d{6}_2553_/', $r['m_refund_id']);
        });
    }

    public function test_expiry_asks_zalopay_before_cancelling(): void
    {
        Store::whereKey($this->a['store_id'])->update(['currency' => 'VND']);
        Http::fake([
            'sb-openapi.zalopay.vn/v2/create' => Http::response(['return_code' => 1, 'order_url' => 'https://sbgateway.zalopay.vn/x']),
            'sb-openapi.zalopay.vn/v2/query' => fn () => Http::response(['return_code' => 1, 'amount' => (int) round(Order::withoutGlobalScope('store')->latest('id')->value('total') / 100), 'zp_trans_id' => 31]),
        ]);
        $this->checkout($this->cart(), 'zalopay');
        $order = Order::withoutGlobalScope('store')->latest('id')->firstOrFail();
        $this->travel(25)->hours();
        $this->artisan('lumee:expire-unpaid-orders')->assertSuccessful();
        $order->refresh();
        $this->assertSame('paid', $order->financial_status);
        $this->assertNull($order->cancelled_at);
        $this->assertSame(10 - 1, (int) ProductVariant::withoutGlobalScope('store')->find($this->variant)->inventory_quantity);
    }
}
