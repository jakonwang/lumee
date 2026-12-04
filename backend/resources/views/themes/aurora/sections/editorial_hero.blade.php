{{--
    Editorial hero: an asymmetric two-column opener with a very large serif heading, an eyebrow on a fine accent
    rule, a short text and the button as an underlined text link. The main picture is tall (4:5); the optional
    second picture sits smaller over its corner, and an optional caption runs vertically beside it.
    Layouts: image_right, image_left, overlap (the heading runs over the picture's edge). Phones: picture first, then
    the copy. Without a picture it borrows the best-selling product photo; with none at all shoppers get the copy alone (no empty frame); the editor preview shows a placeholder.
    Shopper-facing file: English only.
--}}
@php
    // No picture uploaded: the store's best-selling product photo, so the opener is never bare
    $edhImg = $theme->image($s['image'] ?? null) ?: app(\App\Themes\SectionData::class)->products('bestsellers', null, 8)->pluck('featured_image')->filter()->unique()->values()->first();
    $edhImg2 = $theme->image($s['image_secondary'] ?? null);
    $edhMobile = $theme->image($s['mobile_image'] ?? null);
    $edhLayout = in_array($s['layout'] ?? 'image_right', ['image_right', 'image_left', 'overlap'], true) ? ($s['layout'] ?? 'image_right') : 'image_right';
    $edhHeight = ($s['height'] ?? 'large') === 'full' ? 'full' : 'large';
    $edhSize = ($s['heading_size'] ?? 'xl') === 'l' ? 'l' : 'xl';
    $edhMedia = $edhImg || $theme->preview;
    $edhCaption = trim((string) ($s['caption'] ?? ''));
    $edhHeading = (string) ($s['heading'] ?? '');
    $edhButton = (string) ($s['button_label'] ?? '');
    $edhLink = (string) ($s['button_link'] ?? '');
    // The page's first block carries the page's main heading
    $edhTag = ! isset($blocks) || ($blocks[0]['id'] ?? null) === ($section['id'] ?? null) ? 'h1' : 'h2';
@endphp
<section class="section edh l-{{ $edhLayout }} h-{{ $edhHeight }} hs-{{ $edhSize }}{{ $edhMedia ? '' : ' no-media' }}{{ $edhImg2 ? ' has-second' : '' }}" data-section-id="{{ $section['id'] }}">
    <div class="wrap edh-inner">
        @if ($edhMedia)
            <div class="edh-media">
                <figure class="edh-main">
                    @if ($edhImg)
                        <picture>
                            @if ($edhMobile)<source media="(max-width: 760px)" srcset="{{ \App\Media\Img::url($edhMobile, 960) }}">@endif
                            <img {{ \App\Media\Img::attrs($edhImg, 'half') }} alt="{{ $theme->imageAlt($s['image'] ?? null) }}" @if ($focal = $theme->focalStyle($s['image'] ?? null)) style="{{ $focal }}" @endif fetchpriority="high">
                        </picture>
                    @else
                        <img class="edh-ph" src="{{ $theme->placeholderUrl() }}" alt="">
                    @endif
                </figure>
                @if ($edhImg2)
                    <figure class="edh-second">
                        <img {{ \App\Media\Img::attrs($edhImg2, 'card') }} alt="{{ $theme->imageAlt($s['image_secondary'] ?? null) }}" @if ($focal = $theme->focalStyle($s['image_secondary'] ?? null)) style="{{ $focal }}" @endif loading="lazy">
                    </figure>
                @endif
                @if ($edhCaption !== '')<p class="edh-caption"{!! $theme->editable('caption') !!}>{{ $edhCaption }}</p>@endif
            </div>
        @endif
        <div class="edh-copy">
            @if (($s['eyebrow'] ?? '') !== '')<div class="eyebrow edh-eyebrow"><span{!! $theme->editable('eyebrow') !!}>{{ $s['eyebrow'] }}</span></div>@endif
            <{{ $edhTag }} class="display edh-heading"{!! $theme->editable('heading') !!}>{{ $edhHeading !== '' ? $edhHeading : $store->name }}</{{ $edhTag }}>
            @if (($s['text'] ?? '') !== '')<p class="edh-text"{!! $theme->editable('text', true) !!}>{{ $s['text'] }}</p>@endif
            @if ($edhButton !== '' && $edhLink !== '')<a class="edh-link" href="{{ $edhLink }}"{!! $theme->editable('button_label') !!}>{{ $edhButton }}</a>@endif
        </div>
    </div>
</section>

@once
@push('head')
<style>
    .edh { overflow: hidden; }
    .edh-inner { display: grid; grid-template-columns: minmax(0, 5fr) minmax(0, 6fr); gap: clamp(32px, 6vw, 112px); align-items: center; }
    .edh.h-large .edh-inner { min-height: min(86vh, 880px); }
    .edh.h-full .edh-inner { min-height: calc(100svh - var(--header-h, 72px)); }
    .edh.l-image_right .edh-media, .edh.l-overlap .edh-media { order: 2; }
    .edh.l-image_left .edh-inner { grid-template-columns: minmax(0, 6fr) minmax(0, 5fr); }
    .edh.l-overlap .edh-inner { grid-template-columns: minmax(0, 5fr) minmax(0, 7fr); }
    .edh.no-media .edh-inner { grid-template-columns: minmax(0, 1fr); max-width: 1040px; }
    .edh-media { position: relative; }
    .edh-main { position: relative; margin: 0; aspect-ratio: 4 / 5; overflow: hidden; background: var(--color-surface-muted); display: flex; align-items: center; justify-content: center; }
    .edh-main picture, .edh-main picture img { display: block; width: 100%; height: 100%; }
    .edh-main picture img { object-fit: cover; }
    .edh-main img.edh-ph { width: 36%; height: auto; opacity: .5; }
    .edh-second { position: absolute; z-index: 1; margin: 0; width: 42%; aspect-ratio: 4 / 5; inset-block-end: -6%; inset-inline-start: -14%; overflow: hidden; background: var(--color-surface-muted); border: 6px solid var(--color-surface, var(--color-bg)); box-shadow: 0 24px 48px rgba(0, 0, 0, .08); }
    .edh.l-image_left .edh-second { inset-inline-start: auto; inset-inline-end: -14%; }
    .edh-second img { display: block; width: 100%; height: 100%; object-fit: cover; }
    .edh-caption { position: absolute; inset-block-start: 0; inset-inline-end: -32px; margin: 0; writing-mode: vertical-rl; font-size: 11px; letter-spacing: .24em; text-transform: uppercase; color: var(--color-text-muted); white-space: nowrap; }
    .edh.l-image_left .edh-caption { inset-inline-end: auto; inset-inline-start: -32px; transform: rotate(180deg); }
    .edh-copy { position: relative; z-index: 2; }
    .edh-eyebrow { display: flex; align-items: center; gap: 14px; margin: 0; }
    .edh-eyebrow::before { content: ''; flex: none; width: 40px; height: 1px; background: var(--color-accent); }
    .edh-heading { font-family: var(--font-heading); font-weight: 400; line-height: 1.02; letter-spacing: -.02em; margin: 20px 0 26px; color: var(--color-text); overflow-wrap: break-word; }
    .edh.hs-xl .edh-heading { font-size: clamp(48px, 7vw, 112px); }
    .edh.hs-l .edh-heading { font-size: clamp(40px, 5.2vw, 80px); }
    .edh.l-overlap .edh-heading { margin-inline-end: -42%; }
    .edh-text { max-width: 40ch; margin: 0 0 34px; font-size: 17px; line-height: 1.75; color: var(--color-text-muted); white-space: pre-line; }
    .edh-link { display: inline-block; padding-bottom: 6px; border-bottom: 1px solid currentColor; color: var(--color-text); font-size: 12px; font-weight: 500; letter-spacing: .24em; text-transform: uppercase; text-decoration: none; transition: color .25s, border-color .25s; }
    .edh-link:hover { color: var(--color-primary); border-color: var(--color-accent); text-decoration: none; }
    @media (max-width: 760px) {
        .edh-inner, .edh.l-image_left .edh-inner, .edh.l-overlap .edh-inner { grid-template-columns: minmax(0, 1fr); gap: 32px; }
        .edh.h-large .edh-inner, .edh.h-full .edh-inner { min-height: 0; }
        .edh.l-image_right .edh-media, .edh.l-overlap .edh-media { order: 0; }
        .edh.has-second .edh-media { margin-bottom: 8%; }
        .edh-second { width: 38%; inset-inline-start: auto; inset-inline-end: 4%; inset-block-end: -8%; border-width: 4px; }
        .edh.l-image_left .edh-second { inset-inline-end: 4%; }
        .edh-caption, .edh.l-image_left .edh-caption { position: static; writing-mode: horizontal-tb; transform: none; margin-top: 12px; }
        .edh.l-overlap .edh-heading { margin-inline-end: 0; }
        .edh-heading { margin: 16px 0 20px; }
    }
    @media (prefers-reduced-motion: reduce) { .edh-link { transition: none; } }
</style>
@endpush
@endonce
