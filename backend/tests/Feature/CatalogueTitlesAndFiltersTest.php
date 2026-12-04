<?php

namespace Tests\Feature;

use App\Support\ProductTitle;
use Tests\TestCase;

/** Long marketplace titles split into a name and a subtitle; long filter lists fold behind "+ N more". */
class CatalogueTitlesAndFiltersTest extends TestCase
{
    public function test_titles_split_at_the_first_dash_or_bar(): void
    {
        $this->assertSame(['Starry Star Hoop Earrings', '925 Silver 18K Gold Plated · Minimalist Sparkle'],
            ProductTitle::split('Starry Star Hoop Earrings – 925 Silver 18K Gold Plated | Minimalist Sparkle'));
        $this->assertSame(['Twist Ring', 'Gold'], ProductTitle::split('Twist Ring | Gold'));
        $this->assertSame(['Butterfly Necklace', null], ProductTitle::split('Butterfly Necklace'));
        $this->assertSame(['Rose-Gold Ring', null], ProductTitle::split('Rose-Gold Ring'));   // a hyphen inside a word is not a break
    }

    public function test_long_filter_lists_fold_but_keep_ticked_values_in_view(): void
    {
        $values = collect(range(1, 12))->map(fn ($i) => ['value' => "Tone $i", 'count' => 1, 'checked' => $i === 10])->all();
        $html = view('themes.aurora.partials.filters', ['filters' => [
            'any' => true, 'active' => [], 'stock' => false, 'in_stock_count' => 12, 'price' => null,
            'groups' => [['label' => 'Color', 'param' => 'f[o:Color][]', 'values' => $values]],
        ]])->render();

        $this->assertStringContainsString('<summary>+ 5 more</summary>', $html);
        $shown = substr($html, 0, strpos($html, 'class="f-more"'));
        $this->assertStringContainsString('value="Tone 6"', $shown);
        $this->assertStringContainsString('value="Tone 10" checked', $shown);   // ticked stays outside the fold
        $this->assertStringNotContainsString('value="Tone 7"', $shown);

        // Two extra values are not worth a fold
        $html = view('themes.aurora.partials.filters', ['filters' => [
            'any' => false, 'active' => [], 'stock' => false, 'in_stock_count' => 8, 'price' => null,
            'groups' => [['label' => 'Color', 'param' => 'f[o:Color][]', 'values' => array_slice($values, 0, 8)]],
        ]])->render();
        $this->assertStringNotContainsString('f-more', $html);
    }
}
