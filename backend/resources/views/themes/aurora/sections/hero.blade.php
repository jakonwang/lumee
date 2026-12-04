@php
    $img = $theme->image($s['image']);
    $mobileImg = $theme->image($s['mobile_image'] ?? null);
    $layout = $s['layout'] ?? 'full';
    $heights = ['small' => '360px', 'medium' => '520px', 'large' => '720px', 'full' => '100svh'];
    // Background video: an MP4 / WebM file (the picture is its poster); not used beside the copy in the split layouts
    $video = ! str_starts_with($layout, 'split') && preg_match('~\.(mp4|webm)$~i', (string) parse_url((string) ($s['video_url'] ?? ''), PHP_URL_PATH), $vm) ? $s['video_url'] : null;
    // No picture uploaded: an editorial collage of the store's best sellers (with photos) beside the copy, instead of an empty block
    $collage = $img || $video ? collect() : app(\App\Themes\SectionData::class)->products('bestsellers', null, 8)->filter(fn ($p) => $p->featured_image)->take(3)->values();
    $collage = $collage->count() >= 2 ? $collage : collect();
    // Split layouts: the picture (else the collage) on one side; with neither, shoppers get the centred copy and only the
    // editor preview shows the empty frame
    $split = str_starts_with($layout, 'split') && ($img || $collage->isNotEmpty() || $theme->preview);
    $pos = ! $split && $collage->isEmpty() && ($s['content_position'] ?? 'middle_center') !== 'middle_center' ? $s['content_position'] : null;
    $classes = array_filter([
        'hero',
        $split ? 'hero-split l-'.$layout : (($img || $video) ? 'has-img' : ''),
        ! $split && $collage->isNotEmpty() ? 'has-collage n-'.$collage->count() : '',
        $layout === 'boxed' ? 'l-boxed' : '',
        $s['height'] === 'full' ? 'h-full' : '',
        $pos ? 'pos pv-'.explode('_', $pos)[0].' ph-'.explode('_', $pos)[1] : '',
        ($s['text_color'] ?? 'auto') !== 'auto' ? 'tc-'.$s['text_color'] : '',
        ($s['overlay_style'] ?? 'flat') === 'gradient' ? 'ov-gradient' : '',
    ]);
    $tag = ! isset($blocks) || ($blocks[0]['id'] ?? null) === ($section['id'] ?? null) ? 'h1' : 'h2';
    $two = ($s['button2_label'] ?? '') !== '';
@endphp
<section class="{{ implode(' ', $classes) }}" data-section-id="{{ $section['id'] }}"
         style="--hero-h: {{ $heights[$s['height']] ?? '520px' }}; --overlay: {{ $s['overlay'] / 100 }}">
    @if (! $split && $video)
        <video class="hero-bg" autoplay muted loop playsinline preload="metadata" aria-hidden="true" @if ($img) poster="{{ \App\Media\Img::url($img, 1280) }}" @endif>
            <source src="{{ $video }}" type="video/{{ strtolower($vm[1]) }}">
        </video>
    @elseif (! $split && $img && $mobileImg)
        <picture>
            <source media="(max-width: 720px)" srcset="{{ \App\Media\Img::url($mobileImg, 960) }}">
            <img class="hero-bg" {{ \App\Media\Img::attrs($img, 'hero') }} alt="{{ $theme->imageAlt($s['image'] ?? null) }}" @if ($focal = $theme->focalStyle($s['image'] ?? null)) style="{{ $focal }}" @endif fetchpriority="high">
        </picture>
    @elseif (! $split && $img)
        <img class="hero-bg" {{ \App\Media\Img::attrs($img, 'hero') }} alt="{{ $theme->imageAlt($s['image'] ?? null) }}" @if ($focal = $theme->focalStyle($s['image'] ?? null)) style="{{ $focal }}" @endif fetchpriority="high">
    @endif
    <div class="wrap hero-inner">
        @if ($split)
            <div class="hs-media">
                @if ($img)
                    <picture>
                        @if ($mobileImg)<source media="(max-width: 720px)" srcset="{{ \App\Media\Img::url($mobileImg, 960) }}">@endif
                        <img {{ \App\Media\Img::attrs($img, 'half') }} alt="{{ $theme->imageAlt($s['image'] ?? null) }}" @if ($focal = $theme->focalStyle($s['image'] ?? null)) style="{{ $focal }}" @endif fetchpriority="high">
                    </picture>
                @elseif ($collage->isNotEmpty())
                    <div class="hero-collage n-{{ $collage->count() }}" aria-label="{{ __('Best sellers') }}">
                        @foreach ($collage as $i => $p)
                            <a href="{{ route('store.product', $p->handle, false) }}" class="hc-{{ $i + 1 }}">
                                <img {{ \App\Media\Img::attrs($p->featured_image, 'card') }} alt="{{ $p->title }}" @if ($i === 0) fetchpriority="high" @else loading="lazy" @endif>
                                <span class="hc-cap" aria-hidden="true">{{ \Illuminate\Support\Str::of($p->title)->before(' – ')->before(' | ')->before(' - ')->limit(40) }}</span>
                            </a>
                        @endforeach
                    </div>
                @else
                    <div class="hs-ph"><img src="{{ $theme->placeholderUrl() }}" alt=""></div>
                @endif
            </div>
        @endif
        <div class="hero-copy">
            @if ($s['eyebrow'])<div class="eyebrow"{!! $theme->editable('eyebrow') !!}>{{ $s['eyebrow'] }}</div>@endif
            <{{ $tag }} class="display"{!! $theme->editable('heading') !!}>{{ $s['heading'] ?: $store->name }}</{{ $tag }}>
            @if ($s['text'])<p{!! $theme->editable('text', true) !!}>{{ $s['text'] }}</p>@endif
            @if ($two)
                <div class="hero-actions">
                    @if ($s['button_label'])<a class="btn" href="{{ $s['button_link'] ?: '#shop' }}"{!! $theme->editable('button_label') !!}>{{ $s['button_label'] }}</a>@endif
                    <a class="btn btn-ghost hero-btn2" href="{{ $s['button2_link'] ?: '/collections/all' }}"{!! $theme->editable('button2_label') !!}>{{ $s['button2_label'] }}</a>
                </div>
            @elseif ($s['button_label'])
                <a class="btn" href="{{ $s['button_link'] ?: '#shop' }}"{!! $theme->editable('button_label') !!}>{{ $s['button_label'] }}</a>
            @endif
        </div>
        @if (! $split && $collage->isNotEmpty())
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
    .hero:not(.has-img):not(.hero-split)::before { content: ''; position: absolute; inset: -40% 10%; background: var(--gradient-gem); filter: blur(120px); opacity: .28; }
    .hero-bg { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
    .hero.has-img::after { content: ''; position: absolute; inset: 0; background: rgba(0, 0, 0, var(--overlay)); }
    .hero.has-img.ov-gradient::after { background: linear-gradient(to top, rgba(0, 0, 0, min(.9, calc(var(--overlay) * 1.8))) 0%, rgba(0, 0, 0, calc(var(--overlay) * .4)) 45%, rgba(0, 0, 0, 0) 75%); }
    .hero-inner { position: relative; z-index: 1; width: 100%; padding-block: 64px; }
    .hero h1, .hero h2.display { font-size: clamp(38px, 7vw, 76px); margin: 16px 0 12px; line-height: 1.1; }
    .hero p { color: var(--ink-muted); max-width: 520px; margin: 0 auto 36px; line-height: 1.7; white-space: pre-line; }
    .hero.has-img .hero-inner, .hero.has-img .eyebrow, .hero.has-img p { color: #fff; }
    .hero.has-img h1 { color: #fff; text-shadow: 0 2px 24px rgba(0,0,0,.25); }
    .hero-actions { display: flex; flex-wrap: wrap; gap: 12px; justify-content: var(--hero-justify, center); }
    .hero.has-img .hero-btn2, .hero.tc-light .hero-btn2 { background: transparent; color: #fff; border: 1px solid rgba(255, 255, 255, .85); }
    .hero.has-img .hero-btn2:hover, .hero.tc-light .hero-btn2:hover { background: #fff; color: #111; }
    @media (max-width: 720px) { .hero { min-height: min(var(--hero-h), 520px); } .hero.h-full { min-height: 100svh; } }

    /* Text colour chosen by the merchant (instead of white on pictures, ink elsewhere) */
    .hero.tc-light .hero-inner, .hero.tc-light .eyebrow, .hero.tc-light p, .hero.tc-light h1, .hero.tc-light h2.display { color: #fff; }
    .hero.tc-dark .hero-inner, .hero.tc-dark h1, .hero.tc-dark h2.display { color: var(--ink); text-shadow: none; }
    .hero.tc-dark .eyebrow { color: var(--rose-gold-700); }
    .hero.tc-dark p { color: var(--ink-muted); }

    /* Copy position (nine places) over a full-width or boxed picture */
    .hero.pos { align-items: stretch; }
    .hero.pos .hero-inner { display: flex; flex-direction: column; padding-block: clamp(40px, 6vw, 80px); }
    .hero.pos .hero-copy { max-width: 600px; }
    .hero.pv-top .hero-inner { justify-content: flex-start; }
    .hero.pv-middle .hero-inner { justify-content: center; }
    .hero.pv-bottom .hero-inner { justify-content: flex-end; }
    .hero.ph-left .hero-inner { align-items: flex-start; text-align: start; --hero-justify: flex-start; }
    .hero.ph-center .hero-inner { align-items: center; }
    .hero.ph-right .hero-inner { align-items: flex-end; text-align: end; --hero-justify: flex-end; }
    .hero.ph-left p { margin-inline: 0; }
    .hero.ph-right p { margin-inline: auto 0; }

    /* Boxed: the picture sits inside the page width with rounded corners */
    .hero.l-boxed { width: min(100% - 32px, 1168px); margin: 24px auto 0; border-radius: var(--radius-card); }

    /* Collage hero: copy on one side, three product photos on the other */
    .hero.has-collage { min-height: 0; text-align: start; }
    .hero.has-collage .hero-inner { display: grid; grid-template-columns: minmax(0, 5fr) minmax(0, 6fr); gap: clamp(32px, 6vw, 88px); align-items: center; padding-block: clamp(48px, 7vw, 96px); }
    .hero.has-collage h1, .hero.has-collage h2.display { font-size: clamp(38px, 5.2vw, 68px); }
    .hero.has-collage p { margin-inline: 0; }
    .hero.has-collage { --hero-justify: flex-start; }
    .hero-collage { display: grid; grid-template-columns: 1.15fr 1fr; grid-template-rows: 1fr 1fr; gap: 14px; height: clamp(360px, 42vw, 580px); }
    .hero-collage a { display: block; overflow: hidden; border-radius: var(--radius-card); background: var(--surface-muted); }
    .hero-collage img { width: 100%; height: 100%; object-fit: cover; display: block; transition: transform .9s cubic-bezier(.2,.6,.2,1); }
    .hero-collage a:hover img { transform: scale(1.04); }
    .hero-collage .hc-1 { grid-row: 1 / 3; }
    .hc-cap { display: none; }   /* product name under a collage picture: shown by themes that want it (Maison) */
    .hero.n-2 .hero-collage, .hero-collage.n-2 { grid-template-columns: 1fr 1fr; grid-template-rows: 1fr; }
    .hero.n-2 .hero-collage .hc-1, .hero-collage.n-2 .hc-1 { grid-row: auto; }
    .hero.n-2 .hero-collage .hc-2, .hero-collage.n-2 .hc-2 { margin-top: 48px; }

    /* Split: picture on one half, copy on the other (split_left = picture first) */
    .hero.hero-split { text-align: start; --hero-justify: flex-start; }
    .hero.hero-split .hero-inner { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: clamp(32px, 6vw, 96px); align-items: center; padding-block: clamp(32px, 5vw, 64px); }
    .hero.l-split_right .hs-media { order: 2; }
    .hero.hero-split p { margin-inline: 0; }
    .hero.hero-split h1, .hero.hero-split h2.display { font-size: clamp(36px, 5vw, 64px); }
    .hs-media > picture img, .hs-ph { display: block; width: 100%; height: clamp(360px, calc(var(--hero-h) - 64px), 86svh); object-fit: cover; border-radius: var(--radius-card); }
    .hs-media .hero-collage { height: clamp(360px, calc(var(--hero-h) - 64px), 86svh); }
    .hs-ph { background: var(--surface-muted); display: flex; align-items: center; justify-content: center; }
    .hs-ph img { width: 26%; opacity: .4; }

    @media (max-width: 860px) {
        .hero.has-collage { text-align: center; }
        .hero.has-collage .hero-inner { grid-template-columns: 1fr; gap: 32px; padding-block: 40px 32px; }
        .hero.has-collage p { margin-inline: auto; }
        .hero.has-collage { --hero-justify: center; }
        .hero-collage { height: auto; grid-template-columns: repeat(var(--n, 3), 1fr); grid-template-rows: auto; gap: 8px; }
        .hero.n-2 .hero-collage, .hero-collage.n-2 { --n: 2; }
        .hero-collage a { aspect-ratio: 4 / 5; }
        .hero-collage .hc-1 { grid-row: auto; }
        .hero.n-2 .hero-collage .hc-2, .hero-collage.n-2 .hc-2 { margin-top: 0; }
        .hero.hero-split .hero-inner { grid-template-columns: 1fr; gap: 28px; padding-block: 0 40px; padding-inline: 0; }
        .hero.l-split_right .hs-media { order: 0; }
        .hero.hero-split .hero-copy { padding-inline: 16px; text-align: center; }
        .hero.hero-split p { margin-inline: auto; }
        .hero.hero-split { --hero-justify: center; }
        .hs-media > picture img, .hs-ph { height: auto; aspect-ratio: 4 / 5; border-radius: 0; }
        .hs-media .hero-collage { height: auto; padding-inline: 16px; }
        .hero.l-boxed { width: calc(100% - 24px); margin-top: 12px; }
    }
</style>
@endpush
@push('scripts')
<script>
    // Background videos stay still for shoppers who ask for less motion
    if (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) {
        document.querySelectorAll('.hero video').forEach(function (v) { v.removeAttribute('autoplay'); v.pause(); });
    }
</script>
@endpush
@endonce
