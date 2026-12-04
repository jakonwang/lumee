{{--
    Page numbers under a product grid ($pager: a LengthAwarePaginator). Quiet and typographic: no boxes, the
    current page underlined, arrows only where there is somewhere to go, a few pages either side with … gaps.
--}}
@if ($pager->lastPage() > 1)
@php
    $pgCur = $pager->currentPage();
    $pgLast = $pager->lastPage();
    $pgPages = collect([1, $pgLast, ...range(max(1, $pgCur - 1), min($pgLast, $pgCur + 1))])->unique()->sort()->values();
@endphp
<nav class="pager" aria-label="{{ __('Page navigation') }}">
    @if ($pager->onFirstPage())
        <span class="pg-arrow is-off" aria-hidden="true"></span>
    @else
        <a class="pg-arrow" href="{{ $pager->previousPageUrl() }}" rel="prev" aria-label="{{ __('Previous page') }}">
            <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M15 5l-7 7 7 7" fill="none" stroke="currentColor" stroke-width="1.4"/></svg>
        </a>
    @endif
    <span class="pg-nums">
        @foreach ($pgPages as $i => $page)
            @if ($i > 0 && $page - $pgPages[$i - 1] > 1)<span class="pg-gap" aria-hidden="true">…</span>@endif
            @if ($page === $pgCur)
                <span class="pg-num is-current" aria-current="page">{{ $page }}</span>
            @else
                <a class="pg-num" href="{{ $pager->url($page) }}" aria-label="{{ __('Page :n', ['n' => $page]) }}">{{ $page }}</a>
            @endif
        @endforeach
    </span>
    @if ($pager->hasMorePages())
        <a class="pg-arrow" href="{{ $pager->nextPageUrl() }}" rel="next" aria-label="{{ __('Next page') }}">
            <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M9 5l7 7-7 7" fill="none" stroke="currentColor" stroke-width="1.4"/></svg>
        </a>
    @else
        <span class="pg-arrow is-off" aria-hidden="true"></span>
    @endif
</nav>
@once
@push('head')
<style>
    .pager { display: flex; align-items: center; justify-content: center; gap: 28px; margin: 64px 0 8px; }
    .pager .pg-nums { display: flex; align-items: center; gap: 6px; }
    .pager .pg-num { position: relative; min-width: 32px; padding: 6px 4px 8px; text-align: center; font-size: 14px; letter-spacing: .04em; color: var(--ink-muted); text-decoration: none; transition: color .2s; }
    .pager .pg-num::after { content: ""; position: absolute; left: 50%; bottom: 0; width: 0; height: 1px; background: currentColor; transition: width .25s, left .25s; }
    .pager a.pg-num:hover { color: var(--ink); }
    .pager a.pg-num:hover::after, .pager .pg-num.is-current::after { left: 25%; width: 50%; }
    .pager .pg-num.is-current { color: var(--ink); font-weight: 500; }
    .pager .pg-gap { color: var(--ink-muted); font-size: 13px; padding: 0 2px; }
    .pager .pg-arrow { display: inline-flex; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 50%; color: var(--ink); border: 1px solid var(--border); transition: border-color .2s, background .2s; }
    .pager a.pg-arrow:hover { border-color: var(--ink); }
    .pager .pg-arrow.is-off { visibility: hidden; }
    [dir="rtl"] .pager .pg-arrow svg { transform: scaleX(-1); }
</style>
@endpush
@endonce
@endif
