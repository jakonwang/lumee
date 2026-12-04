{{--
    Search overlay (theme settings › header › search style "overlay"): a full-width search bar under the header with
    suggestions as you type (products with picture and price, collections, pages from GET /search/suggest). Arrow keys
    move through the suggestions, Enter opens one or searches (/search?q=), Escape closes. Without JavaScript the
    header's search link goes to the search page as before.
--}}
@php($soL10n = app(\App\I18n\Localization::class))
<div class="search-ov" id="search-ov" hidden data-suggest="{{ $soL10n->url('/search/suggest') }}"
     data-text="{{ json_encode(['products' => __('Products'), 'collections' => __('Collections'), 'pages' => __('Pages'), 'none' => __('No results for “:q”'), 'all' => __('See all results for “:q”')], JSON_UNESCAPED_UNICODE) }}">
    <div class="wrap so-inner">
        <form class="so-form" action="{{ $soL10n->url('/search') }}" method="get" role="search">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <input class="so-input" type="search" name="q" autocomplete="off" maxlength="100" placeholder="{{ __('Search products') }}" aria-label="{{ __('Search') }}"
                   role="combobox" aria-expanded="false" aria-controls="so-list" aria-autocomplete="list">
            <button type="button" class="so-close" aria-label="{{ __('Close search') }}">&times;</button>
        </form>
        <div class="so-results" id="so-list" role="listbox" aria-label="{{ __('Search suggestions') }}"></div>
        <p class="so-status visually-hidden" aria-live="polite"></p>
    </div>
</div>
@once
<style>
    .search-ov { position: absolute; inset-inline: 0; top: 100%; z-index: 30; background: var(--surface); color: var(--ink); border-bottom: 1px solid var(--border); box-shadow: 0 24px 40px rgba(0,0,0,.08); text-transform: none; letter-spacing: normal; }
    .search-ov[hidden] { display: none; }
    .so-inner { padding-block: 18px 22px; }
    .so-form { display: flex; align-items: center; gap: 12px; border-bottom: 1px solid var(--ink); padding-bottom: 8px; }
    .so-input { flex: 1; min-width: 0; border: 0; background: none; font-size: 20px; padding: 6px 0; color: var(--ink); }
    .so-input:focus { outline: none; }
    .so-input::-webkit-search-cancel-button { display: none; }
    .so-close { width: 40px; height: 40px; border: 0; background: none; font-size: 26px; line-height: 1; color: var(--ink); cursor: pointer; }
    .so-results { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); gap: 8px 40px; margin-top: 14px; max-height: min(70vh, 560px); overflow-y: auto; }
    .so-results:empty { display: none; }
    .so-group h3 { margin: 10px 0 6px; font-size: 11px; letter-spacing: .18em; text-transform: uppercase; color: var(--ink-muted); font-weight: 600; font-family: var(--font-body); }
    .so-opt { display: flex; align-items: center; gap: 12px; padding: 8px; border-radius: 8px; font-size: 14px; }
    .so-opt img { width: 44px; height: 55px; object-fit: cover; border-radius: 6px; background: var(--surface-muted); flex: none; }
    .so-opt .so-price { margin-inline-start: auto; color: var(--ink-muted); font-variant-numeric: tabular-nums; }
    .so-opt:hover, .so-opt[aria-selected="true"] { background: var(--surface-muted); }
    .so-all { grid-column: 1 / -1; font-size: 13px; text-decoration: underline; text-underline-offset: 3px; padding: 8px; }
    .so-none { grid-column: 1 / -1; color: var(--ink-muted); margin: 6px 0; }
    @media (max-width: 720px) { .so-results { grid-template-columns: 1fr; } .so-input { font-size: 17px; } }
</style>
@endonce
