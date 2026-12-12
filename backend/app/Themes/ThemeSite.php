<?php

namespace App\Themes;

use App\Models\Collection;
use App\Models\Menu;
use App\Models\Page;
use App\Services\MenuService;
use App\Support\PageTemplates;
use App\Tenancy\CurrentStore;
use Illuminate\Support\Facades\DB;

/**
 * The rest of a shop besides its design, set up when a merchant adds a template and asks for it: the
 * pages every store needs (About, Contact, FAQ and the policies, from PageTemplates) and a main and footer
 * menu that link to them and to the store's collections. Works on the current store and never overwrites:
 * a page whose handle exists is kept, and a menu the merchant has edited is left alone.
 */
class ThemeSite
{
    /** Page handles (PageTemplates keys), in the order they are made. */
    public const PAGES = ['about-us', 'contact-us', 'faq', 'shipping-policy', 'refund-policy', 'privacy-policy', 'terms-of-service'];

    private const MENU_COLLECTIONS = 6;

    public function __construct(private MenuService $menus, private CurrentStore $current) {}

    /** @return array{pages: int, menus: int} how many pages were made and menus were set */
    public function setUp(): array
    {
        return DB::transaction(function () {
            $made = $this->pages();

            return ['pages' => $made, 'menus' => $this->menus()];
        });
    }

    /** Create the standard pages that don't exist yet, published (the merchant asked for a ready site). */
    private function pages(): int
    {
        $have = Page::pluck('handle')->all();
        $templates = PageTemplates::all();
        $name = $this->current->getOrFail()->name;
        $made = 0;
        foreach (self::PAGES as $handle) {
            if (in_array($handle, $have, true) || ! isset($templates[$handle])) {
                continue;
            }
            Page::create([
                'title' => $templates[$handle]['title'], 'handle' => $handle,
                'body' => str_replace('{store}', $name, $templates[$handle]['body']), 'published' => true,
            ]);
            $made++;
        }

        return $made;
    }

    /** Point the main and footer menus at the pages and collections, where they are still the starting menus. */
    private function menus(): int
    {
        $pages = Page::where('published', true)->whereIn('handle', self::PAGES)->pluck('id', 'handle');
        $page = fn (string $title, string $handle) => isset($pages[$handle]) ? ['title' => $title, 'type' => 'page', 'target_id' => $pages[$handle]] : null;
        $collections = Collection::where('published', true)->orderBy('id')->limit(self::MENU_COLLECTIONS)->get(['id', 'title'])
            ->map(fn ($c) => ['title' => $c->title, 'type' => 'collection', 'target_id' => $c->id])->all();
        $shopAll = ['title' => 'Shop All', 'type' => 'all_products'];

        $build = [
            'main' => array_filter([
                ['title' => 'Home', 'type' => 'home'],
                ['title' => 'Shop', 'type' => 'all_products', 'children' => $collections ? [...$collections, $shopAll] : []],
                $page('About', 'about-us'),
                $page('Contact', 'contact-us'),
            ]),
            // Top-level items head the footer's columns
            'footer' => array_filter([
                ['title' => 'Shop', 'type' => 'all_products', 'children' => [...$collections, $shopAll]],
                ($help = array_values(array_filter([$page('FAQ', 'faq'), $page('Shipping', 'shipping-policy'), $page('Returns', 'refund-policy'), $page('Contact Us', 'contact-us')])))
                    ? ['title' => 'Help', 'type' => 'page', 'target_id' => $help[0]['target_id'], 'children' => $help] : null,
                ($about = array_values(array_filter([$page('About Us', 'about-us'), $page('Privacy Policy', 'privacy-policy'), $page('Terms of Service', 'terms-of-service')])))
                    ? ['title' => 'Company', 'type' => 'page', 'target_id' => $about[0]['target_id'], 'children' => $about] : null,
            ]),
        ];

        $set = 0;
        foreach ($build as $handle => $items) {
            $menu = $this->menus->get($handle);
            if (! $this->untouched($menu, $handle)) {
                continue;
            }
            $menu->update(['items' => $this->menus->sanitize(array_values($items))]);
            $set++;
        }

        return $set;
    }

    /** Still the menu a new store starts with (same links, no sub-items)? */
    private function untouched(Menu $menu, string $handle): bool
    {
        $shape = fn (array $items) => array_map(fn ($i) => [$i['title'] ?? '', $i['type'] ?? '', count($i['children'] ?? [])], $items);

        return $shape((array) $menu->items) === $shape($this->menus->defaults($handle));
    }
}
