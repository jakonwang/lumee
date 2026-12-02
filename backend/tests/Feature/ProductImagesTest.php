<?php

namespace Tests\Feature;

use App\Collect\Item;
use App\Collect\Pipeline;
use App\Content\ImagePicker;
use App\Models\CollectedItem;
use App\Models\OperatorAction;
use App\Models\OperatorRun;
use App\Models\ProductImage;
use App\Models\Store;
use App\Operator\OperatorSettings;
use App\Operator\Tools;
use App\Tenancy\CurrentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** AI photo art direction: the cleanest photo first, cheap-looking supplier photos left out (collected) or moved last (on sale). */
class ProductImagesTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['services.anthropic.key' => 'sk-ant-test']);
        $res = $this->postJson('/api/admin/auth/register', ['name' => 'M', 'email' => 'a@example.com', 'password' => 'secret-pass', 'store_name' => 'Shop A'])->assertCreated();
        $this->a = ['token' => $res['token'], 'store_id' => $res['stores'][0]['id']];
    }

    private function store(): Store
    {
        $s = Store::find($this->a['store_id']);
        app(CurrentStore::class)->set($s);

        return $s;
    }

    private function as(): static
    {
        $this->app['auth']->forgetGuards();
        app(CurrentStore::class)->set(null);

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->a['token'], 'X-Store-Id' => (string) $this->a['store_id'], 'Accept' => 'application/json']);
    }

    public function test_ai_answer_is_normalized(): void
    {
        // main first, dropped ones out, forgotten ones kept at the end, the main photo never dropped
        $r = ImagePicker::normalize(['main' => 3, 'order' => [3, 1, 9], 'drop' => [['image' => 2, 'why' => '有中文水印'], ['image' => 3, 'why' => 'x']], 'main_why' => '白底'], 4);
        $this->assertSame([2, 0, 3], $r['order']);
        $this->assertSame([1], array_column($r['drop'], 'index'));
        $this->assertSame('https://cbu01.alicdn.com/img/a.jpg_400x400.jpg', ImagePicker::thumb('https://cbu01.alicdn.com/img/a.jpg'));
    }

    public function test_photos_are_downloaded_and_sent_as_pixels_and_unreadable_ones_stay(): void
    {
        $im = imagecreatetruecolor(1200, 900);
        ob_start();
        imagepng($im);
        $png = (string) ob_get_clean();
        $this->mock(\App\Services\ImageFetcher::class, fn ($m) => $m->shouldReceive('download')->andReturnUsing(function (string $url) use ($png) {
            if (str_contains($url, 'broken')) {
                throw new \RuntimeException('HTTP 404');
            }

            return [$png, [1200, 900, 'mime' => 'image/png'], 'png'];
        }));
        $sent = null;
        $this->mock(\App\LeadFinder\LeadAi::class, function ($m) use (&$sent) {
            $m->shouldReceive('json')->once()->andReturnUsing(function ($s, $p, $schema, $e, $t, array $images) use (&$sent) {
                $sent = $images;

                // Claude saw 3 photos (a, c, d): main = d, drop c
                return ['main' => 3, 'order' => [3, 1], 'drop' => [['image' => 2, 'why' => '有水印']], 'main_why' => '白底'];
            });
        });

        $r = app(ImagePicker::class)->pick($this->store(), ['https://img.test/a.jpg', 'https://img.test/broken.jpg', 'https://img.test/c.jpg', 'https://img.test/d.jpg'], 'Hoops');
        $this->assertCount(3, $sent);
        $this->assertSame('image/jpeg', $sent[0]['media_type']);
        $this->assertLessThanOrEqual(768, getimagesizefromstring(base64_decode($sent[0]['data']))[0]);   // shrunk
        $this->assertSame([3, 0, 1], $r['order']);   // d, a, then the photo Claude couldn't see
        $this->assertSame([2], array_column($r['drop'], 'index'));
    }

    public function test_collected_photos_are_picked_but_colour_photos_are_kept(): void
    {
        $store = $this->store();
        $imgs = ['https://img.test/hand.jpg', 'https://img.test/text.jpg', 'https://img.test/white.jpg', 'https://img.test/gold.jpg'];
        $data = Item::normalize(['title' => 'Hoops', 'description' => '', 'images' => $imgs, 'currency' => 'CNY',
            'options' => [['name' => 'Color', 'values' => ['Gold']]], 'variants' => [['options' => ['Color' => 'Gold'], 'cost' => 500, 'price' => 1999, 'image' => 'https://img.test/gold.jpg']]]);
        $item = CollectedItem::create(['url' => 'https://detail.1688.com/offer/2.html', 'url_hash' => Item::hash('https://detail.1688.com/offer/2.html'),
            'platform' => '1688', 'status' => 'ready', 'data' => $data, 'checks' => ['notes' => []]]);

        $this->mock(ImagePicker::class, fn ($m) => $m->shouldReceive('pick')->once()->andReturn(
            ['order' => [2, 0], 'drop' => [['index' => 1, 'why' => '有中文文字'], ['index' => 3, 'why' => '颜色图']], 'main_why' => '白底单品图']));

        $item = app(Pipeline::class)->pickImages($store, $item);
        $this->assertSame(['https://img.test/white.jpg', 'https://img.test/hand.jpg', 'https://img.test/gold.jpg'], $item->data['images']);
        $this->assertSame(['https://img.test/text.jpg'], array_column($item->checks['images']['dropped'], 'url'));
        $this->assertSame('photos', collect($item->checks['notes'])->last()['type']);
    }

    public function test_photos_of_products_on_sale_are_reordered_and_undo_restores_them(): void
    {
        $id = $this->as()->postJson('/api/admin/products', ['title' => 'Huggies', 'price' => 30, 'inventory' => 5, 'status' => 'active'])->assertCreated()->json('data.id');
        $store = $this->store();
        $ids = [];
        foreach (['hand', 'text', 'white'] as $pos => $name) {
            $ids[$name] = ProductImage::create(['product_id' => $id, 'disk' => 'public', 'path' => "p/{$name}.jpg", 'position' => $pos])->id;
        }
        $this->mock(ImagePicker::class, fn ($m) => $m->shouldReceive('pick')->once()->andReturn(
            ['order' => [2, 0], 'drop' => [['index' => 1, 'why' => '有文字']], 'main_why' => '白底']));

        $run = OperatorRun::create(['trigger' => 'manual', 'status' => 'running']);
        $tools = new Tools($store->fresh(), $run, OperatorSettings::get($store->fresh()));
        $this->assertContains('tidy_product_images', array_column($tools->definitions(), 'name'));
        $r = $tools->call('tidy_product_images', ['product_ids' => [$id], 'reason' => '测试']);
        $this->assertSame('ok', $r['status'], json_encode($r));

        $order = fn () => ProductImage::where('product_id', $id)->orderBy('position')->pluck('id')->all();
        $this->assertSame([$ids['white'], $ids['hand'], $ids['text']], $order());   // nothing deleted, the text photo last

        $tools->undo(OperatorAction::findOrFail($r['action_id']));
        $this->assertSame([$ids['hand'], $ids['text'], $ids['white']], $order());
    }
}
