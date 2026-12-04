<?php

namespace Tests\Feature;

use App\Support\Money;
use Tests\TestCase;

/** Vietnam: Vietnamese storefront text, dong prices without decimals. */
class VietnamTest extends TestCase
{
    public function test_vietnamese_storefront_text_covers_every_string_the_other_languages_have(): void
    {
        $this->assertSame('Tiếng Việt', config('lumee.languages.vi'));
        $vi = json_decode(file_get_contents(lang_path('vi.json')), true);
        $th = json_decode(file_get_contents(lang_path('th.json')), true);
        $this->assertSame([], array_values(array_diff(array_keys($th), array_keys($vi))));
        foreach ($vi as $en => $text) {
            preg_match_all('/:[a-z]+/', $en, $a);
            preg_match_all('/:[a-z]+/', $text, $b);
            $this->assertEqualsCanonicalizing(array_unique($a[0]), array_unique($b[0]), $en);   // placeholders kept
        }
        app()->setLocale('vi');
        $this->assertSame('Thêm vào giỏ', __('Add to bag'));
        $this->assertSame('Vui lòng nhập email', __('validation.required', ['attribute' => __('validation.attributes.email')]));
    }

    public function test_dong_is_a_store_currency_shown_without_decimals(): void
    {
        $this->assertContains('VND', config('lumee.currencies'));
        $this->assertSame('₫1,250,000', Money::display(125000000, 'VND'));
    }
}
