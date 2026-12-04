@php($gems = ['var(--gem-lavender)', 'var(--gem-blush)', 'var(--gem-aqua)'])
<section class="section features-section" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        @if ($s['heading'])
            <div class="section-head"><h2 class="display"{!! $theme->editable('heading') !!}>{{ $s['heading'] }}</h2></div>
        @endif
        <div class="features">
            {{-- The dot colour follows the block's place in the list (an empty one keeps its colour slot) --}}
            @foreach (array_values($section['blocks'] ?? []) as $i => $b)
                @php($ft = (string) ($b['settings']['title'] ?? ''))
                @php($fx = (string) ($b['settings']['text'] ?? ''))
                @if ($ft !== '' || $fx !== '')
                    <div class="feature" data-block-id="{{ $b['id'] }}">
                        <span class="dot" style="background: {{ $gems[$i % 3] }}"></span>
                        <h3{!! $theme->editable('title') !!}>{{ $ft }}</h3>
                        <p{!! $theme->editable('text') !!}>{{ $fx }}</p>
                    </div>
                @endif
            @endforeach
        </div>
    </div>
</section>

@once
@push('head')
<style>
    .features-section { background: var(--rose-gold-50); border-block: 1px solid var(--border); padding-block: 56px; }
    .features { display: grid; grid-template-columns: repeat(3, 1fr); gap: 32px; text-align: center; }
    .feature .dot { display: inline-block; width: 12px; height: 12px; border-radius: 50%; }
    .feature h3 { font-family: var(--font-display); font-weight: 600; font-size: 22px; margin: 12px 0 6px; }
    .feature p { color: var(--ink-muted); font-size: 14px; line-height: 1.6; margin: 0; }
    @media (max-width: 720px) { .features { grid-template-columns: 1fr; gap: 28px; } }
</style>
@endpush
@endonce
