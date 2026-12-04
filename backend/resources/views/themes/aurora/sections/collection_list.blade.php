{{-- The chosen collections in order (up to 8), else the first 4 (App\Themes\SectionData) --}}
@php
    $list = app(\App\Themes\SectionData::class)->collections(array_map(fn ($n) => $s["collection_$n"] ?? null, range(1, 8)), 4);
@endphp
{{-- Shoppers never see an empty list or an admin hint; only the editor preview says what to do --}}
@if ($list->isNotEmpty() || $theme->preview)
<section class="section" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        @if ($s['eyebrow'] || $s['heading'])
            <div class="section-head" data-reveal>
                @if ($s['eyebrow'])<div class="eyebrow"{!! $theme->editable('eyebrow') !!}>{{ $s['eyebrow'] }}</div>@endif
                @if ($s['heading'])<h2 class="display"{!! $theme->editable('heading') !!}>{{ $s['heading'] }}</h2>@endif
            </div>
        @endif
        @if ($list->isEmpty())
            <div class="empty" style="text-align:center;color:var(--ink-muted)">{{ __('Create collections in the admin to show them here.') }}</div>
        @else
            @include($theme->view('partials.collection-grid'), ['collections' => $list, 'style' => $s['style'] ?? 'below', 'ratio' => $s['ratio'] ?? 'theme'])
        @endif
    </div>
</section>
@endif
