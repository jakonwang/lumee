{{-- The chosen product lines / brands in order, else every top-level line with something to buy here (App\Catalog\ProductLines) --}}
@php
    $picked = array_values(array_filter(array_map(fn ($n) => $s["line_$n"] ?? null, range(1, 8))));
    $list = app(\App\Catalog\ProductLines::class)->tree($picked ? array_map('intval', $picked) : null);
@endphp
@if ($list->isNotEmpty() || $theme->preview)
<section class="section" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        @if ($s['eyebrow'] || $s['heading'])
            <div class="section-head">
                @if ($s['eyebrow'])<div class="eyebrow">{{ $s['eyebrow'] }}</div>@endif
                @if ($s['heading'])<h2 class="display">{{ $s['heading'] }}</h2>@endif
            </div>
        @endif
        @if ($list->isEmpty())
            <div class="empty" style="text-align:center;color:var(--ink-muted)">{{ __('Create product lines in the admin to show them here.') }}</div>
        @else
            @include($theme->view('partials.line-grid'), ['lines' => $list, 'style' => $s['style'] ?? 'cards', 'columns' => (int) ($s['columns'] ?? 3),
                'showTagline' => (bool) ($s['show_tagline'] ?? true), 'showCount' => (bool) ($s['show_count'] ?? true)])
        @endif
    </div>
</section>
@endif
