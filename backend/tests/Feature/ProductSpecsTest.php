<?php

namespace Tests\Feature;

use App\LeadFinder\LeadAi;
use App\Models\OperatorAction;
use App\Models\OperatorRun;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Models\Store;
use App\Operator\OperatorSettings;
use App\Operator\Tools;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Structured specs, certifications, public downloads, gallery videos, spec filters, comparison and the AI spec filler. */
class ProductSpecsTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://shop-a.lumee.localhost';

    private array $a;

    /** @var array<string,int> attribute name => id */
    private array $attr = [];

    /** @var array<string,int> product title => id */
    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['lumee.storefront_scheme' => 'http', 'lumee.storefront_port' => null]);
        $this->a = $this->register('a@example.com', 'Shop A');
        foreach ([
            ['name' => 'Material', 'group' => 'Material', 'type' => 'select', 'options' => ['Silver', 'Gold'], 'filterable' => true],
            ['name' => 'Length', 'group' => 'Dimensions', 'type' => 'number', 'unit' => 'cm', 'filterable' => true],
            ['name' => 'Waterproof', 'type' => 'bool', 'comparable' => true],
            ['name' => 'Internal code', 'type' => 'text', 'comparable' => false],
        ] as $def) {
            $this->attr[$def['name']] = $this->as($this->a)->postJson('/api/admin/product-attributes', $def)->assertCreated()->json('data.id');
        }
        foreach (['Silver Chain' => ['Silver', '40', 'yes'], 'Gold Chain' => ['Gold', '45,5 cm', 'no'], 'Plain Ring' => null] as $title => $specs) {
            $this->p[$title] = $this->as($this->a)->postJson('/api/admin/products', ['title' => $title, 'price' => 50, 'inventory' => 5, 'status' => 'active'])
                ->assertCreated()->json('data.id');
            if ($specs) {
                $this->as($this->a)->putJson("/api/admin/products/{$this->p[$title]}", ['specs' => [
                    ['attribute_id' => $this->attr['Material'], 'value' => $specs[0]],
                    ['attribute_id' => $this->attr['Length'], 'value' => $specs[1]],
                    ['attribute_id' => $this->attr['Waterproof'], 'value' => $specs[2]],
                ]])->assertOk();
            }
        }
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

    private function handle(string $title): string
    {
        return Product::withoutGlobalScopes()->find($this->p[$title])->handle;
    }

    public function test_specs_highlights_and_certifications_are_saved_normalised_and_read_back(): void
    {
        $id = $this->p['Silver Chain'];
        $data = $this->as($this->a)->putJson("/api/admin/products/{$id}", [
            'highlights' => ['  Tarnish resistant ', '', 'Tarnish resistant', 'Hypoallergenic clasp'],
            'materials' => '925 sterling silver', 'care' => 'Wipe with a soft cloth.',
            'certifications' => ['ce', 'RoHS', 'Nickel-free tested'],
        ])->assertOk()->json('data');
        $this->assertSame(['Tarnish resistant', 'Hypoallergenic clasp'], $data['highlights']);
        $this->assertSame(['CE', 'RoHS', 'Nickel-free tested'], $data['certifications']);
        $this->assertSame('925 sterling silver', $data['materials']);
        $specs = collect($data['specs'])->keyBy('name');
        $this->assertSame('Silver', $specs['Material']['value']);
        $this->assertSame('40', $specs['Length']['value']);
        $this->assertSame('1', $specs['Waterproof']['value']);
        $this->assertNull($specs['Internal code']['value']);   // template lists every attribute, empty ones too
        $this->assertSame(45.5, (float) ProductAttributeValue::withoutGlobalScopes()->where('product_id', $this->p['Gold Chain'])->where('attribute_id', $this->attr['Length'])->value('value_num'));

        // Wrong values are refused; an empty value removes the row; select matches case-insensitively
        $this->as($this->a)->putJson("/api/admin/products/{$id}", ['specs' => [['attribute_id' => $this->attr['Material'], 'value' => 'Plastic']]])->assertStatus(422);
        $this->as($this->a)->putJson("/api/admin/products/{$id}", ['specs' => [['attribute_id' => $this->attr['Length'], 'value' => 'long']]])->assertStatus(422);
        $this->as($this->a)->putJson("/api/admin/products/{$id}", ['specs' => [
            ['attribute_id' => $this->attr['Material'], 'value' => 'gold'], ['attribute_id' => $this->attr['Length'], 'value' => ''],
        ]])->assertOk();
        $this->assertSame(['Gold'], ProductAttributeValue::withoutGlobalScopes()->where('product_id', $id)->pluck('value')->all());

        // A select attribute's options changing drops values that no longer fit
        $this->as($this->a)->putJson("/api/admin/product-attributes/{$this->attr['Material']}", ['options' => ['Silver']])->assertOk();
        $this->assertSame(0, ProductAttributeValue::withoutGlobalScopes()->where('product_id', $id)->count());
    }

    public function test_attributes_and_values_are_store_isolated(): void
    {
        $b = $this->register('b@example.com', 'Shop B');
        $bProduct = $this->as($b)->postJson('/api/admin/products', ['title' => 'B item', 'price' => 1, 'status' => 'active'])->json('data.id');
        $this->as($b)->getJson('/api/admin/product-attributes')->assertOk()->assertJsonCount(0, 'data');
        $this->as($b)->getJson("/api/admin/product-attributes/{$this->attr['Material']}")->assertNotFound();
        $this->as($b)->putJson("/api/admin/product-attributes/{$this->attr['Material']}", ['name' => 'Hacked'])->assertNotFound();
        $this->as($b)->putJson("/api/admin/products/{$bProduct}", ['specs' => [['attribute_id' => $this->attr['Material'], 'value' => 'Silver']]])->assertStatus(422);
        $this->assertSame(0, ProductAttributeValue::withoutGlobalScopes()->where('product_id', $bProduct)->count());
        $this->as($this->a)->getJson('/api/admin/product-attributes')->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.products_count', 2);
    }

    public function test_product_page_shows_spec_table_badges_json_ld_and_video_thumb(): void
    {
        $id = $this->p['Silver Chain'];
        Storage::fake(config('lumee.media_disk'));
        $image = $this->as($this->a)->post('/api/admin/uploads/images', ['file' => UploadedFile::fake()->image('a.jpg', 800, 1000)])->assertCreated()->json('data.id');
        $this->as($this->a)->postJson('/api/admin/uploads/videos', ['url' => 'https://example.com/v.mp4'])->assertStatus(422);
        $video = $this->as($this->a)->postJson('/api/admin/uploads/videos', ['url' => 'https://youtu.be/dQw4w9WgXcQ'])->assertCreated()
            ->assertJsonPath('data.media_type', 'video')->json('data.id');
        $this->as($this->a)->putJson("/api/admin/products/{$id}", [
            'images' => [['id' => $image], ['id' => $video]],
            'highlights' => ['Tarnish resistant'], 'materials' => '925 sterling silver', 'certifications' => ['CE', 'Lab tested'],
        ])->assertOk()->assertJsonPath('data.images.1.media_type', 'video');

        $html = $this->shopper()->get(self::HOST.'/products/'.$this->handle('Silver Chain'))->assertOk()->getContent();
        $this->assertStringContainsString('id="specs"', $html);
        $this->assertStringContainsString('<caption>Dimensions</caption>', $html);
        $this->assertStringContainsString('<td>40 cm</td>', $html);
        $this->assertStringContainsString('Tarnish resistant', $html);
        $this->assertStringContainsString('925 sterling silver', $html);
        $this->assertStringContainsString('Lab tested', $html);
        $this->assertStringContainsString('data-video="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', $html);
        $this->assertStringContainsString('class="cmp-toggle" data-compare="'.$id.'"', $html);
        $this->assertStringNotContainsString('Internal code', $html);   // not filled
        preg_match('#<script type="application/ld\+json">(.+?)</script>#s', $html, $m);
        $ld = json_decode($m[1], true);
        $this->assertContains(['@type' => 'PropertyValue', 'name' => 'Length', 'value' => '40 cm'], $ld['additionalProperty']);
        $this->assertSame('925 sterling silver', $ld['material']);
    }

    public function test_only_public_files_can_be_downloaded_from_the_product_page(): void
    {
        Storage::fake('local');
        $id = $this->p['Silver Chain'];
        $public = $this->as($this->a)->post("/api/admin/products/{$id}/files", ['file' => UploadedFile::fake()->createWithContent('spec.pdf', '%PDF spec'), 'public' => 1, 'label' => 'Spec sheet'])
            ->assertCreated()->assertJsonPath('data.public', true)->json('data.id');
        $this->assertFalse((bool) Product::withoutGlobalScopes()->find($id)->digital);   // a spec sheet is not a digital product
        $private = $this->as($this->a)->post("/api/admin/products/{$id}/files", ['file' => UploadedFile::fake()->createWithContent('paid.zip', 'secret')])
            ->assertCreated()->assertJsonPath('data.public', false)->json('data.id');

        $handle = $this->handle('Silver Chain');
        $this->shopper()->get(self::HOST."/products/{$handle}")->assertSee('Spec sheet')->assertDontSee('paid.zip');
        $res = $this->shopper()->get(self::HOST."/products/{$handle}/files/{$public}")->assertOk();
        $this->assertSame('%PDF spec', $res->streamedContent());
        $this->shopper()->get(self::HOST."/products/{$handle}/files/{$private}")->assertNotFound();
        $this->shopper()->get(self::HOST.'/products/'.$this->handle('Gold Chain')."/files/{$public}")->assertNotFound();   // another product's file
        Product::withoutGlobalScopes()->whereKey($id)->update(['status' => 'draft']);
        $this->shopper()->get(self::HOST."/products/{$handle}/files/{$public}")->assertNotFound();
    }

    public function test_compare_page_shows_up_to_four_active_products_of_this_store(): void
    {
        $draft = $this->as($this->a)->postJson('/api/admin/products', ['title' => 'Draft Thing', 'price' => 5, 'status' => 'draft'])->json('data.id');
        $b = $this->register('b@example.com', 'Shop B');
        $other = $this->as($b)->postJson('/api/admin/products', ['title' => 'Other Store Thing', 'price' => 5, 'status' => 'active'])->json('data.id');

        $ids = implode(',', [$this->p['Silver Chain'], $this->p['Gold Chain'], $draft, $other, $this->p['Silver Chain']]);
        $html = $this->shopper()->get(self::HOST."/compare?ids={$ids}")->assertOk()
            ->assertSee('Silver Chain')->assertSee('Gold Chain')->assertDontSee('Draft Thing')->assertDontSee('Other Store Thing')
            ->getContent();
        $this->assertMatchesRegularExpression('#<tr class="differs">\s*<th scope="row" class="label-col">Material</th>#', $html);
        $this->assertStringContainsString('45.5 cm', $html);
        $this->assertStringNotContainsString('Internal code', $html);   // not comparable

        $more = [];
        foreach (range(1, 4) as $i) {
            $more[] = $this->as($this->a)->postJson('/api/admin/products', ['title' => "Extra {$i}", 'price' => 5, 'status' => 'active'])->json('data.id');
        }
        $html = $this->shopper()->get(self::HOST.'/compare?ids='.implode(',', [...$more, $this->p['Silver Chain']]))->assertOk()->getContent();
        $this->assertSame(4, substr_count($html, 'class="cmp-remove"'));
        $this->assertStringNotContainsString('Silver Chain', $html);
        $this->shopper()->get(self::HOST.'/compare')->assertOk()->assertSee('side by side', false);
    }

    public function test_filterable_specs_narrow_a_collection(): void
    {
        $page = fn (string $q) => $this->shopper()->get(self::HOST.'/collections/all?'.$q)->assertOk()->getContent();
        $all = $page('');
        $this->assertStringContainsString('name="f[a'.$this->attr['Material'].'][]"', $all);
        $this->assertStringContainsString('name="f[a'.$this->attr['Length'].'][min]"', $all);

        $silver = $page(http_build_query(['f' => ['a'.$this->attr['Material'] => ['Silver']]]));
        $this->assertStringContainsString('Silver Chain', $silver);
        $this->assertStringNotContainsString('>Gold Chain<', $silver);
        $this->assertStringNotContainsString('>Plain Ring<', $silver);

        $long = $page(http_build_query(['f' => ['a'.$this->attr['Length'] => ['min' => 42]]]));
        $this->assertStringContainsString('>Gold Chain<', $long);
        $this->assertStringNotContainsString('>Silver Chain<', $long);
        $this->assertStringContainsString('Length: 42 – ∞ cm', $long);   // active chip
    }

    public function test_ai_manager_fills_specs_from_the_description_and_can_undo(): void
    {
        config(['services.anthropic.key' => 'test-key']);
        $id = $this->p['Plain Ring'];
        $this->mock(LeadAi::class, fn ($m) => $m->shouldReceive('json')->andReturn([
            'specs' => [['attribute_id' => $this->attr['Material'], 'value' => 'silver'], ['attribute_id' => $this->attr['Length'], 'value' => 'about'], ['attribute_id' => 999999, 'value' => 'x']],
            'highlights' => ['Polished by hand'], 'materials' => 'Sterling silver', 'care' => '', 'certifications' => ['oeko-tex', 'Made up'],
        ]));
        $store = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($store);
        OperatorSettings::save($store, ['enabled' => true, 'limits' => ['specs_per_day' => 5]]);
        $tools = new Tools($store->fresh(), OperatorRun::create(['trigger' => 'manual', 'status' => 'running']), OperatorSettings::get($store->fresh()));

        $this->assertContains('fill_specs', array_column($tools->definitions(), 'name'));
        $gaps = $tools->call('list_spec_gaps', [])['products'];
        $this->assertSame($id, $gaps[0]['id']);   // emptiest first

        $r = $tools->call('fill_specs', ['product_id' => $id, 'reason' => '补全规格']);
        $this->assertSame('ok', $r['status']);
        $this->assertSame(1, $r['specs_filled']);   // the bad number and the unknown attribute are dropped
        $p = Product::withoutGlobalScopes()->find($id);
        $this->assertSame(['Polished by hand'], $p->highlights);
        $this->assertSame(['OEKO-TEX', 'Made up'], $p->certifications);
        $this->assertSame('Silver', ProductAttributeValue::withoutGlobalScopes()->where('product_id', $id)->value('value'));

        $tools->undo(OperatorAction::find($r['action_id']));
        $p->refresh();
        $this->assertNull($p->highlights);
        $this->assertNull($p->materials);
        $this->assertSame(0, ProductAttributeValue::withoutGlobalScopes()->where('product_id', $id)->count());

        // Approval mode: the request carries the dry run; approving writes exactly that
        OperatorSettings::save($store->fresh(), ['permissions' => ['fill_specs' => 'approve']]);
        $tools = new Tools($store->fresh(), OperatorRun::create(['trigger' => 'manual', 'status' => 'running']), OperatorSettings::get($store->fresh()));
        $r = $tools->call('fill_specs', ['product_id' => $id, 'reason' => '补全规格']);
        $this->assertSame('pending', $r['status']);
        $a = OperatorAction::find($r['approval_id']);
        $this->assertSame('Silver', $a->input['proposal']['specs'][0]['value']);   // normalised to the option
        $this->assertSame(0, ProductAttributeValue::withoutGlobalScopes()->where('product_id', $id)->count());
        $tools->execute($a);
        $this->assertSame('ok', $a->fresh()->status);
        $this->assertSame(1, ProductAttributeValue::withoutGlobalScopes()->where('product_id', $id)->count());
    }
}
