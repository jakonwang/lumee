@php($img = $theme->image($s['image']))
@php($heights = ['small' => '360px', 'medium' => '520px', 'large' => '720px'])
{{-- No picture uploaded: an editorial collage of the store's best sellers (with photos) beside the copy, instead of an empty block --}}
@php($collage = $img ? collect() : app(\App\Themes\SectionData::class)->products('bestsellers', null, 8)->filter(fn ($p) => $p->featured_image)->take(3)->values())
@php($collage = $collage->count() >= 2 ? $collage : collect())
<section class="hero {{ $img ? 'has-img' : '' }} {{ $collage->isNotEmpty() ? 'has-collage n-'.$collage->count() : '' }}" data-section-id="{{ $section['id'] }}"
         style="--hero-h: {{ $heights[$s['height']] ?? '520px' }}; --overlay: {{ $s['overlay'] / 100 }}">
    @if ($img)
        <img class="hero-bg" {{ \App\Media\Img::attrs($img, 'hero') }} alt="" fetchpriority="high">
    @endif
    <div class="wrap hero-inner">
        <div class="hero-copy">
            @if ($s['eyebrow'])<div class="eyebrow">{{ $s['eyebrow'] }}</div>@endif
            @php($tag = ! isset($blocks) || ($blocks[0]['id'] ?? null) === ($section['id'] ?? null) ? 'h1' : 'h2')
            <{{ $tag }} class="display">{{ $s['heading'] ?: $store->name }}</{{ $tag }}>
            @if ($s['text'])<p>{{ $s['text'] }}</p>@endif
            @if ($s['button_label'])
                <a class="btn" href="{{ $s['button_link'] ?: '#shop' }}">{{ $s['button_label'] }}</a>
            @endif
        </div>
        @if ($collage->isNotEmpty())
            <div class="hero-collage" aria-label="{{ __('Best sellers') }}">
                @foreach ($collage as $i => $p)
                    <a href="{{ route('store.product', $p->handle, false) }}" class="hc-{{ $i + 1 }}">
                        <img {{ \App\Media\Img::attrs($p->featured_image, 'card') }} alt="{{ $p->title }}" @if ($i === 0) fetchpriority="high" @else loading="lazy" @endif>
                    </a>
                @endforeach
            </div>
        @endif
    </div>
</section>

@once
@push('head')
<style>
    .hero { position: relative; overflow: hidden; min-height: var(--hero-h); display: flex; align-items: center; text-align: center; }
    .hero:not(.has-img)::before { content: ''; position: absolute; inset: -40% 10%; background: var(--gradient-gem); filter: blur(120px); opacity: .28; }
    .hero-bg { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
    .hero.has-img::after { content: ''; position: absolute; inset: 0; background: rgba(0, 0, 0, var(--overlay)); }
    .hero-inner { position: relative; z-index: 1; width: 100%; padding-block: 64px; }
    .hero h1, .hero h2.display { font-size: clamp(38px, 7vw, 76px); margin: 16px 0 12px; letter-spacing: .04em; line-height: 1.1; }
    .hero p { color: var(--ink-muted); max-width: 520px; margin: 0 auto 36px; line-height: 1.7; white-space: pre-line; }
    .hero.has-img .hero-inner, .hero.has-img .eyebrow, .hero.has-img p { color: #fff; }
    .hero.has-img h1 { color: #fff; text-shadow: 0 2px 24px rgba(0,0,0,.25); }
    @media (max-width: 720px) { .hero { min-height: min(var(--hero-h), 520px); } }

    /* Collage hero: copy on one side, three product photos on the other */
    .hero.has-collage { min-height: 0; text-align: start; }
    .hero.has-collage .hero-inner { display: grid; grid-template-columns: minmax(0, 5fr) minmax(0, 6fr); gap: clamp(32px, 6vw, 88px); align-items: center; padding-block: clamp(48px, 7vw, 96px); }
    .hero.has-collage h1, .hero.has-collage h2.display { font-size: clamp(38px, 5.2vw, 68px); }
    .hero.has-collage p { margin-inline: 0; }
    .hero-collage { display: grid; grid-template-columns: 1.15fr 1fr; grid-template-rows: 1fr 1fr; gap: 14px; height: clamp(360px, 42vw, 580px); }
    .hero-collage a { display: block; overflow: hidden; border-radius: var(--radius-card); background: var(--surface-muted); }
    .hero-collage img { width: 100%; height: 100%; object-fit: cover; display: block; transition: transform .9s cubic-bezier(.2,.6,.2,1); }
    .hero-collage a:hover img { transform: scale(1.04); }
    .hero-collage .hc-1 { grid-row: 1 / 3; }
    .hero.n-2 .hero-collage { grid-template-columns: 1fr 1fr; grid-template-rows: 1fr; }
    .hero.n-2 .hero-collage .hc-1 { grid-row: auto; }
    .hero.n-2 .hero-collage .hc-2 { margin-top: 48px; }
    @media (max-width: 860px) {
        .hero.has-collage { text-align: center; }
        .hero.has-collage .hero-inner { grid-template-columns: 1fr; gap: 32px; padding-block: 40px 32px; }
        .hero.has-collage p { margin-inline: auto; }
        .hero-collage { height: auto; grid-template-columns: repeat(var(--n, 3), 1fr); grid-template-rows: auto; gap: 8px; }
        .hero.n-2 .hero-collage { --n: 2; }
        .hero-collage a { aspect-ratio: 4 / 5; }
        .hero-collage .hc-1 { grid-row: auto; }
        .hero.n-2 .hero-collage .hc-2 { margin-top: 0; }
    }
</style>
@endpush
@endonce
