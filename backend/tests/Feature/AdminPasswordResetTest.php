<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** 管理员忘记密码: an emailed link to the admin site, a new password, every old session signed out. */
class AdminPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<\Symfony\Component\Mime\Email> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array', 'lumee.admin_url' => 'https://admin.example.test']);
        Event::listen(MessageSending::class, fn (MessageSending $e) => $this->sent[] = $e->message);
        $this->postJson('/api/admin/auth/register', ['name' => 'Mia', 'email' => 'owner@example.com', 'password' => 'old-password', 'store_name' => 'Shop'])->assertCreated();
    }

    private function link(): array
    {
        $this->assertCount(1, $this->sent);
        preg_match('~https://admin\.example\.test/reset-password\?(\S+)~', $this->sent[0]->getTextBody(), $m);
        parse_str($m[1] ?? '', $q);

        return $q;
    }

    public function test_the_link_goes_to_the_admin_site_and_sets_a_new_password(): void
    {
        $old = $this->postJson('/api/admin/auth/login', ['email' => 'owner@example.com', 'password' => 'old-password'])->assertOk()->json('token');

        $this->postJson('/api/admin/auth/forgot-password', ['email' => 'owner@example.com'])->assertOk()->assertJsonPath('ok', true);
        $this->assertSame('owner@example.com', $this->sent[0]->getTo()[0]->getAddress());
        $this->assertStringContainsString('重置你的 Lumée 后台密码', $this->sent[0]->getSubject());   // the owner's language (zh_CN by default)
        $q = $this->link();
        $this->assertSame('owner@example.com', $q['email']);

        $this->postJson('/api/admin/auth/reset-password', [...$q, 'password' => 'new-password', 'password_confirmation' => 'nope'])->assertUnprocessable();
        $this->postJson('/api/admin/auth/reset-password', [...$q, 'password' => 'new-password', 'password_confirmation' => 'new-password'])->assertOk();
        $this->assertTrue(Hash::check('new-password', User::where('email', 'owner@example.com')->value('password')));

        // Sessions signed in with the old password end; the link works once
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$old)->getJson('/api/admin/me')->assertUnauthorized();
        $this->postJson('/api/admin/auth/reset-password', [...$q, 'password' => 'other-password', 'password_confirmation' => 'other-password'])->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->postJson('/api/admin/auth/login', ['email' => 'owner@example.com', 'password' => 'new-password'])->assertOk();
    }

    public function test_an_unknown_email_gets_the_same_answer_and_no_mail(): void
    {
        $known = $this->postJson('/api/admin/auth/forgot-password', ['email' => 'owner@example.com'])->assertOk()->json();
        $unknown = $this->postJson('/api/admin/auth/forgot-password', ['email' => 'nobody@example.com'])->assertOk()->json();
        $this->assertSame($known, $unknown);
        $this->assertCount(1, $this->sent);
    }

    public function test_a_wrong_token_is_refused(): void
    {
        $this->postJson('/api/admin/auth/reset-password', ['email' => 'owner@example.com', 'token' => 'made-up', 'password' => 'new-password', 'password_confirmation' => 'new-password'])
            ->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->assertTrue(Hash::check('old-password', User::where('email', 'owner@example.com')->value('password')));
    }
}
