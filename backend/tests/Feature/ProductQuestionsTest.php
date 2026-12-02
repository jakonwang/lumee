<?php

namespace Tests\Feature;

use App\LeadFinder\LeadAi;
use App\Models\OperatorAction;
use App\Models\OperatorRun;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Models\Store;
use App\Notifications\QuestionAnsweredMail;
use App\Operator\OperatorSettings;
use App\Operator\Tools;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Product Q&A (商品问答): ask on the product page, answer in admin or by the AI store manager, FAQPage structured data. */
class ProductQuestionsTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    private array $a;

    private int $productId;

    private string $handle;

    protected function setUp(): void
    {
        parent::setUp();
        config(['lumee.storefront_scheme' => 'http', 'lumee.storefront_port' => null]);
        $this->a = $this->register('a@example.com', 'Shop A');
        $this->productId = $this->as($this->a)->postJson('/api/admin/products', [
            'title' => 'Silver Hoop', 'price' => 49, 'inventory' => 5, 'status' => 'active', 'description' => 'Solid 925 silver hoop, 20 mm, hypoallergenic.',
        ])->assertCreated()->json('data.id');
        $this->handle = Product::withoutGlobalScopes()->find($this->productId)->handle;
    }

    private function register(string $email, string $store): array
    {
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => $email, 'password' => 'secret-pass', 'store_name' => $store])->assertCreated();

        return ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function as(array $m): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$m['token'], 'X-Store-Id' => (string) $m['store_id'], 'Accept' => 'application/json']);
    }

    private function shopper(): static
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this;
    }

    private function ask(string $question, ?string $email = 'ann@example.com'): \Illuminate\Testing\TestResponse
    {
        return $this->shopper()->post(self::HOST."/products/{$this->handle}/questions", ['name' => 'Ann Lee', 'email' => $email, 'question' => $question]);
    }

    public function test_question_is_pending_until_answered_then_published_with_faq_json_ld_and_email(): void
    {
        Mail::fake();
        $this->ask('Is this hoop nickel free?')->assertRedirect("/products/{$this->handle}#qa");
        $q = ProductQuestion::withoutGlobalScopes()->sole();
        $this->assertSame('pending', $q->status);
        $this->assertSame('ann@example.com', $q->email);
        $this->assertSame($this->a['store_id'], $q->store_id);

        // Nothing shows on the page while it's unanswered
        $this->shopper()->get(self::HOST."/products/{$this->handle}")->assertOk()
            ->assertDontSee('Is this hoop nickel free?')->assertSee('id="qa"', false)->assertDontSee('"FAQPage"', false);

        // Admin sees it under "unanswered" and answers it
        $this->as($this->a)->getJson('/api/admin/product-questions?status=unanswered')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('counts.unanswered', 1)->assertJsonPath('data.0.product.id', $this->productId);
        $this->as($this->a)->patchJson("/api/admin/product-questions/{$q->id}", ['answer' => 'Yes — it is solid 925 silver with no nickel.'])
            ->assertOk()->assertJsonPath('data.status', 'published')->assertJsonPath('data.answered_by', 'user')->assertJsonPath('data.notified', true);
        Mail::assertSent(QuestionAnsweredMail::class, fn ($m) => $m->hasTo('ann@example.com'));

        $html = $this->shopper()->get(self::HOST."/products/{$this->handle}")->assertOk()
            ->assertSee('Is this hoop nickel free?')->assertSee('Yes — it is solid 925 silver with no nickel.')->assertDontSee('ann@example.com')
            ->getContent();
        preg_match_all('#<script type="application/ld\+json">(.+?)</script>#s', $html, $m);
        $faq = collect($m[1])->map(fn ($j) => json_decode($j, true))->firstWhere('@type', 'FAQPage');
        $this->assertNotNull($faq);
        $this->assertSame('Is this hoop nickel free?', $faq['mainEntity'][0]['name']);
        $this->assertSame('Yes — it is solid 925 silver with no nickel.', $faq['mainEntity'][0]['acceptedAnswer']['text']);

        // Changing the answer doesn't email again; "helpful" counts
        $this->as($this->a)->patchJson("/api/admin/product-questions/{$q->id}", ['answer' => 'Yes, nickel free.'])->assertOk();
        Mail::assertSent(QuestionAnsweredMail::class, 1);
        $this->shopper()->postJson(self::HOST."/products/{$this->handle}/questions/{$q->id}/helpful")->assertOk()->assertJsonPath('helpful', 1);
    }

    public function test_hidden_and_unanswered_questions_are_not_shown(): void
    {
        $this->ask('First question here?');
        $this->ask('Spammy question text');
        [$first, $spam] = ProductQuestion::withoutGlobalScopes()->orderBy('id')->get()->all();
        $this->as($this->a)->patchJson("/api/admin/product-questions/{$spam->id}", ['status' => 'published'])->assertStatus(422);   // no answer yet
        $this->as($this->a)->patchJson("/api/admin/product-questions/{$first->id}", ['answer' => 'An answer.'])->assertOk();
        $this->as($this->a)->patchJson("/api/admin/product-questions/{$first->id}", ['status' => 'hidden'])->assertOk();
        $this->as($this->a)->patchJson("/api/admin/product-questions/{$spam->id}", ['answer' => 'Draft only', 'status' => 'pending'])->assertOk()
            ->assertJsonPath('data.status', 'pending');

        $this->shopper()->get(self::HOST."/products/{$this->handle}")->assertOk()
            ->assertDontSee('First question here?')->assertDontSee('Draft only')->assertDontSee('"FAQPage"', false);
        $this->shopper()->postJson(self::HOST."/products/{$this->handle}/questions/{$first->id}/helpful")->assertNotFound();

        // Bulk publish only publishes answered ones
        $this->as($this->a)->postJson('/api/admin/product-questions/bulk', ['ids' => [$first->id, $spam->id], 'action' => 'publish'])->assertOk()->assertJsonPath('affected', 2);
        $this->shopper()->get(self::HOST."/products/{$this->handle}")->assertSee('First question here?')->assertSee('Draft only');
    }

    public function test_questions_are_store_isolated_and_honeypot_and_validation_apply(): void
    {
        $this->ask('Does it come in gold?');
        $q = ProductQuestion::withoutGlobalScopes()->sole();
        $b = $this->register('b@example.com', 'Shop B');
        $this->as($b)->getJson('/api/admin/product-questions')->assertOk()->assertJsonCount(0, 'data');
        $this->as($b)->patchJson("/api/admin/product-questions/{$q->id}", ['answer' => 'Hacked'])->assertNotFound();
        $this->as($b)->deleteJson("/api/admin/product-questions/{$q->id}")->assertNotFound();
        $this->as($b)->postJson('/api/admin/product-questions/bulk', ['ids' => [$q->id], 'action' => 'delete'])->assertOk()->assertJsonPath('affected', 0);
        $this->assertNull($q->fresh()->answer);

        // Bots filling the hidden field are thanked but nothing is stored; too-short questions are refused
        $this->shopper()->post(self::HOST."/products/{$this->handle}/questions", ['name' => 'Bot', 'question' => 'Buy cheap pills now', 'website' => 'http://spam'])->assertRedirect();
        $this->ask('Hi?')->assertSessionHasErrorsIn('question', 'question');
        $this->assertSame(1, ProductQuestion::withoutGlobalScopes()->count());
    }

    public function test_asking_is_throttled(): void
    {
        foreach (range(1, 5) as $i) {
            $this->ask("Question number {$i} please?")->assertRedirect();
        }
        $this->ask('One question too many?')->assertStatus(429);
        $this->assertSame(5, ProductQuestion::withoutGlobalScopes()->count());
    }

    public function test_admin_ai_draft_and_ai_manager_answers_with_approval_and_undo(): void
    {
        Mail::fake();
        config(['services.anthropic.key' => 'test-key']);
        $this->mock(LeadAi::class, function ($m) {
            $m->shouldReceive('json')->andReturn(['answer' => 'It is 20 mm across.', 'confident' => true, 'notes' => []]);
        });
        $this->ask('How big is the hoop?');
        $this->ask('Can I get a refund?');
        [$size, $refund] = ProductQuestion::withoutGlobalScopes()->orderBy('id')->get()->all();
        $this->as($this->a)->postJson("/api/admin/product-questions/{$size->id}/draft")->assertOk()->assertJsonPath('data.answer', 'It is 20 mm across.');
        $this->assertNull($size->fresh()->answer);   // a draft is not saved

        $store = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($store);
        OperatorSettings::save($store, ['enabled' => true]);
        $tools = new Tools($store->fresh(), OperatorRun::create(['trigger' => 'manual', 'status' => 'running']), OperatorSettings::get($store->fresh()));
        $this->assertContains('answer_questions', array_column($tools->definitions(), 'name'));
        $open = $tools->call('list_open_questions', [])['questions'];
        $this->assertSame($size->id, $open[0]['question_id']);
        $this->assertSame('Silver Hoop', $open[0]['product_facts']['title']);

        // Default: needs the merchant's approval — nothing is published yet
        $r = $tools->call('answer_questions', ['answers' => [['question_id' => $size->id, 'answer' => 'It is 20 mm across.']], 'reason' => '回答买家问题']);
        $this->assertSame('pending', $r['status']);
        $this->assertNull($size->fresh()->answer);
        // A promise of money back is refused before it reaches the queue
        $bad = $tools->call('answer_questions', ['answers' => [['question_id' => $refund->id, 'answer' => 'Sure, full refund any time!']], 'reason' => 'x']);
        $this->assertSame('error', $bad['status']);

        $tools->execute(OperatorAction::find($r['approval_id']));
        $size->refresh();
        $this->assertSame('published', $size->status);
        $this->assertSame('ai', $size->answered_by);
        Mail::assertSent(QuestionAnsweredMail::class, 1);

        // Merchant allows auto: published straight away; undo takes the answer back down
        OperatorSettings::save($store->fresh(), ['permissions' => ['answer_questions' => 'auto']]);
        $tools = new Tools($store->fresh(), OperatorRun::create(['trigger' => 'manual', 'status' => 'running']), OperatorSettings::get($store->fresh()));
        $r = $tools->call('answer_questions', ['answers' => [['question_id' => $refund->id, 'answer' => 'Our returns page explains the options.']], 'reason' => '回答']);
        $this->assertSame('ok', $r['status']);
        $this->assertSame('published', $refund->fresh()->status);
        $again = $tools->call('answer_questions', ['answers' => [['question_id' => $refund->id, 'answer' => 'Again']], 'reason' => 'x']);
        $this->assertSame('error', $again['status']);   // already answered
        $tools->undo(OperatorAction::find($r['action_id']));
        $this->assertNull($refund->fresh()->answer);
        $this->assertSame('pending', $refund->fresh()->status);
    }
}
