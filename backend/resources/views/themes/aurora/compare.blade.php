@extends($theme->view('layout'))

@section('title', __('Compare products').' · '.$store->name)
@section('noindex', '1')

@push('head')
<style>
    .compare { padding-block: 56px 88px; }
    .compare h1 { font-size: clamp(30px, 4vw, 44px); margin: 6px 0 8px; }
    .compare .lead { color: var(--ink-muted); margin: 0 0 28px; }
    .cmp-bar { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between; margin-bottom: 18px; font-size: 14px; }
    .cmp-bar label { display: inline-flex; gap: 8px; align-items: center; cursor: pointer; }
    .cmp-scroll { overflow-x: auto; -webkit-overflow-scrolling: touch; border-top: 1px solid var(--border); }
    .cmp-table { width: 100%; border-collapse: collapse; table-layout: fixed; min-width: calc(180px + var(--n) * 200px); font-size: 14px; }
    .cmp-table th, .cmp-table td { padding: 14px 16px; border-bottom: 1px solid var(--border); text-align: start; vertical-align: top; }
    .cmp-table thead th { vertical-align: top; }
    .cmp-table .label-col { width: 180px; color: var(--ink-muted); font-weight: 500; }
    .cmp-prod { display: grid; gap: 10px; position: relative; }
    .cmp-prod .img { aspect-ratio: 4 / 5; border-radius: var(--radius-card, 12px); background: var(--surface-muted); overflow: hidden; display: block; }
    .cmp-prod .img img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .cmp-prod h2 { font-size: 15px; font-weight: 500; margin: 0; line-height: 1.4; }
    .cmp-prod h2 a { color: inherit; text-decoration: none; }
    .cmp-prod .line { font-size: 11px; letter-spacing: .14em; text-transform: uppercase; color: var(--ink-muted); }
    .cmp-remove { position: absolute; top: 8px; inset-inline-end: 8px; width: 30px; height: 30px; border-radius: 50%; border: 0; background: rgba(255,255,255,.92); cursor: pointer; font-size: 16px; color: var(--ink); }
    .cmp-price { color: var(--rose-gold-700); font-size: 16px; }
    .cmp-price .was { color: var(--ink-muted); text-decoration: line-through; font-size: 13px; margin-inline-start: 6px; }
    .cmp-stars { color: var(--rose-gold-500); letter-spacing: 1px; }
    .cmp-stars span { color: var(--ink-muted); letter-spacing: 0; font-size: 12px; margin-inline-start: 4px; }
    .cmp-table tr.group th { font-size: 11px; letter-spacing: .16em; text-transform: uppercase; color: var(--ink); padding-top: 26px; border-bottom-color: var(--ink); }
    .cmp-table tr.differs td { background: var(--surface-muted); font-weight: 500; }
    .cmp-table td.none { color: var(--ink-muted); }
    .only-diff tr.same { display: none; }
    .cmp-buy .btn { width: 100%; }
    .cmp-empty { text-align: center; color: var(--ink-muted); padding: 48px 0; display: grid; gap: 16px; justify-items: center; }
</style>
@endpush

@section('content')
    <section class="wrap compare" id="compare">
        <div class="eyebrow">{{ $store->name }}</div>
        <h1 class="display">{{ __('Compare products') }}</h1>
        @if ($products->isEmpty())
            <div class="cmp-empty">
                <p>{{ __('Pick up to :count products with “Compare” to see them side by side.', ['count' => \App\Http\Controllers\Storefront\ProductSpecsController::MAX_COMPARE]) }}</p>
                <a class="btn" href="{{ route('store.collections', [], false) }}">{{ __('Browse products') }}</a>
            </div>
        @else
            <p class="lead">{{ trans_choice(':count product side by side|:count products side by side', $products->count(), ['count' => $products->count()]) }}</p>
            @php
                $hidePrices = app(\App\B2B\B2B::class)->hidePrices();
                $groupsOf = collect($rows)->groupBy(fn ($r) => $r['group']);
            @endphp
            <div class="cmp-bar">
                @if ($rows)
                    <label><input type="checkbox" id="only-diff"> {{ __('Show differences only') }}</label>
                @endif
                <button type="button" class="btn btn-ghost" id="cmp-clear">{{ __('Clear all') }}</button>
            </div>
            <div class="cmp-scroll">
                <table class="cmp-table" id="cmp-table" style="--n: {{ $products->count() }}">
                    <thead>
                        <tr>
                            <th class="label-col" scope="col"><span class="sr">{{ __('Product') }}</span></th>
                            @foreach ($products as $p)
                                <th scope="col">
                                    <div class="cmp-prod">
                                        <a class="img" href="{{ route('store.product', $p->handle, false) }}">
                                            @if ($p->featured_image)
                                                <img {{ \App\Media\Img::attrs($p->featured_image, 'card') }} alt="{{ $p->title }}" loading="lazy">
                                            @else
                                                <img src="{{ $theme->placeholderUrl() }}" alt="">
                                            @endif
                                        </a>
                                        <button type="button" class="cmp-remove" data-remove="{{ $p->id }}" aria-label="{{ __('Remove :name', ['name' => $p->title]) }}">×</button>
                                        @if ($p->line?->published)<div class="line">{{ $p->line->title }}</div>@endif
                                        <h2><a href="{{ route('store.product', $p->handle, false) }}">{{ $p->title }}</a></h2>
                                    </div>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="same">
                            <th scope="row" class="label-col">{{ __('Price') }}</th>
                            @foreach ($products as $p)
                                @php($min = $p->variants->min('price'))
                                @php($cheapest = $p->variants->firstWhere('price', $min))
                                <td class="cmp-price">
                                    @if ($hidePrices)
                                        {{ __('Sign in for prices') }}
                                    @else
                                        {{ $p->variants->max('price') > $min ? __('From :price', ['price' => $px->display($min)]) : $px->display($min) }}
                                        @if ($cheapest?->compare_at_price > $min)<span class="was">{{ $px->display($cheapest->compare_at_price) }}</span>@endif
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                        @if ($reviewSettings['enabled'] ?? false)
                            <tr class="same">
                                <th scope="row" class="label-col">{{ __('Rating') }}</th>
                                @foreach ($products as $p)
                                    <td>
                                        @if ($p->rating_count)
                                            <span class="cmp-stars">{{ str_repeat('★', (int) round($p->rating_avg)).str_repeat('☆', 5 - (int) round($p->rating_avg)) }}<span>{{ number_format($p->rating_avg, 1) }} ({{ $p->rating_count }})</span></span>
                                        @else
                                            <span class="none">—</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endif
                        <tr class="same">
                            <th scope="row" class="label-col">{{ __('Availability') }}</th>
                            @foreach ($products as $p)
                                <td>{{ $p->variants->sum('inventory_quantity') > 0 ? __('In stock') : __('Sold out') }}</td>
                            @endforeach
                        </tr>
                        @foreach ($groupsOf as $group => $list)
                            @if ($group !== '' || $groupsOf->count() > 1)
                                <tr class="group"><th scope="rowgroup" colspan="{{ $products->count() + 1 }}">{{ $group !== '' ? $group : __('Specifications') }}</th></tr>
                            @endif
                            @foreach ($list as $r)
                                <tr class="{{ $r['differs'] ? 'differs' : 'same' }}">
                                    <th scope="row" class="label-col">{{ $r['name'] }}</th>
                                    @foreach ($products as $p)
                                        <td class="{{ $r['values'][$p->id] === null ? 'none' : '' }}">{{ $r['values'][$p->id] ?? '—' }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        @endforeach
                        @unless ($hidePrices)
                            <tr class="same cmp-buy">
                                <th scope="row" class="label-col"><span class="sr">{{ __('Add to bag') }}</span></th>
                                @foreach ($products as $p)
                                    @php($buy = $p->variants->first(fn ($v) => $v->inventory_quantity > 0))
                                    <td>
                                        @if ($p->variants->count() > 1)
                                            <a class="btn btn-ghost" href="{{ route('store.product', $p->handle, false) }}">{{ __('Choose options') }}</a>
                                        @elseif ($buy)
                                            <form method="post" action="/cart/add">@csrf<input type="hidden" name="variant_id" value="{{ $buy->id }}"><button class="btn" type="submit">{{ __('Add to bag') }}</button></form>
                                        @else
                                            <span class="none">{{ __('Sold out') }}</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endunless
                    </tbody>
                </table>
            </div>
        @endif
    </section>
    <script>
    (function () {
        var KEY = 'lumee_compare';
        var read = function () { try { return JSON.parse(localStorage.getItem(KEY) || '[]').map(Number).filter(Boolean); } catch (e) { return []; } };
        var write = function (ids) { try { localStorage.setItem(KEY, JSON.stringify(ids)); } catch (e) {} };
        var shown = @json($products->pluck('id')->values());
        if (shown.length) write(shown);   // what this page shows is the list
        var go = function (ids) { location.href = location.pathname + (ids.length ? '?ids=' + ids.join(',') : ''); };
        document.querySelectorAll('[data-remove]').forEach(function (b) {
            b.addEventListener('click', function () { go(read().filter(function (id) { return id !== Number(b.dataset.remove); })); });
        });
        var clear = document.getElementById('cmp-clear');
        if (clear) clear.addEventListener('click', function () { write([]); go([]); });
        var diff = document.getElementById('only-diff');
        if (diff) diff.addEventListener('change', function () { document.getElementById('cmp-table').classList.toggle('only-diff', diff.checked); });
        if (!shown.length && !location.search && read().length) go(read());   // opened from the menu: show the saved list
    })();
    </script>
@endsection
