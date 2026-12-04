{{--
    Mega menu (header region › "mega menu" block whose menu title matches a top-level menu item): a full-width panel
    under the header with the item's links in columns, a picture tile and a promo card. Opens on hover and keyboard
    focus, Escape closes it; aria-expanded follows. $item = the menu item, $mega = the region block.
    $megaMobile: the same content as an accordion inside the phone menu drawer.
--}}
@php
    $mg = $mega['settings'] ?? [];
    $mgImageId = $mg['image'] ?? null;
    $mgImg = $theme->image($mgImageId);
    $mgLink = (string) ($mg['image_link'] ?? '');
    $mgPromo = trim((string) ($mg['promo_heading'] ?? '')) !== '' || trim((string) ($mg['promo_text'] ?? '')) !== '';
    $mgPanelId = 'mega-'.$mega['id'];
@endphp
@if (! empty($megaMobile))
    <li class="dm-mega" data-block-id="{{ $mega['id'] }}">
        <details>
            <summary>{{ $item['title'] }}</summary>
            <ul>
                <li><a href="{{ $item['href'] }}">{{ __('View all') }}</a></li>
                @foreach ($item['children'] as $child)
                    <li><a href="{{ $child['href'] }}">{{ $child['title'] }}</a></li>
                @endforeach
                @if ($mgPromo && ($mg['promo_link'] ?? '') !== '' && ($mg['promo_button'] ?? '') !== '')
                    <li><a href="{{ $mg['promo_link'] }}">{{ $mg['promo_button'] }}</a></li>
                @endif
            </ul>
        </details>
    </li>
@else
    <div class="has-sub has-mega" data-block-id="{{ $mega['id'] }}">
        <a href="{{ $item['href'] }}" aria-haspopup="true" aria-expanded="false" aria-controls="{{ $mgPanelId }}">{{ $item['title'] }} <span class="caret" aria-hidden="true">▾</span></a>
        <div class="mega" id="{{ $mgPanelId }}">
            <div class="wrap mega-inner">
                @if ($item['children'])
                    <ul class="mega-links" role="list">
                        @foreach ($item['children'] as $child)
                            <li><a href="{{ $child['href'] }}">{{ $child['title'] }}</a></li>
                        @endforeach
                    </ul>
                @endif
                @if ($mgImg)
                    @php($mgTag = $mgLink !== '' ? 'a' : 'div')
                    <{{ $mgTag }} class="mega-tile" @if ($mgLink !== '') href="{{ $mgLink }}" @endif>
                        <span class="mega-img"><img {{ \App\Media\Img::attrs($mgImg, 'card') }} alt="{{ $theme->imageAlt($mgImageId, (string) ($mg['image_caption'] ?? '')) }}" @if ($focal = $theme->focalStyle($mgImageId)) style="{{ $focal }}" @endif loading="lazy"></span>
                        @if (($mg['image_caption'] ?? '') !== '')<span class="mega-cap">{{ $mg['image_caption'] }}</span>@endif
                    </{{ $mgTag }}>
                @endif
                @if ($mgPromo)
                    <div class="mega-promo">
                        @if (($mg['promo_heading'] ?? '') !== '')<p class="mega-promo-h display">{{ $mg['promo_heading'] }}</p>@endif
                        @if (($mg['promo_text'] ?? '') !== '')<p class="mega-promo-t">{{ $mg['promo_text'] }}</p>@endif
                        @if (($mg['promo_button'] ?? '') !== '' && ($mg['promo_link'] ?? '') !== '')<a class="btn btn-ghost" href="{{ $mg['promo_link'] }}">{{ $mg['promo_button'] }}</a>@endif
                    </div>
                @endif
            </div>
        </div>
    </div>
@endif
@once
{{-- Printed inline: this partial is part of the layout, after the head's style stack --}}
<style>
    nav.main .has-mega { position: static; }
    .mega { position: absolute; inset-inline: 0; top: 100%; display: none; background: var(--surface); color: var(--ink); border-top: 1px solid var(--border); border-bottom: 1px solid var(--border); box-shadow: 0 24px 40px rgba(0,0,0,.08); text-transform: none; letter-spacing: normal; font-size: 14px; z-index: 20; }
    .mega::before { content: ''; position: absolute; inset-inline: 0; top: -12px; height: 12px; }
    .has-mega:hover > .mega, .has-mega:focus-within > .mega { display: block; }
    .has-mega.mega-open > .mega { display: block; }
    .has-mega.mega-off > .mega { display: none !important; }
    .mega-inner { display: grid; grid-template-columns: minmax(0, 1.2fr) minmax(0, 1fr) minmax(0, 1fr); gap: 40px; padding-block: 32px 36px; align-items: start; }
    .mega-links { list-style: none; margin: 0; padding: 0; columns: 2 160px; column-gap: 32px; }
    .mega-links a { display: inline-block; padding: 7px 0; }
    .mega-links a:hover { color: var(--rose-gold-500); }
    .mega-tile { display: grid; gap: 10px; }
    .mega-img { display: block; aspect-ratio: 4 / 3; border-radius: var(--radius-card); overflow: hidden; background: var(--surface-muted); }
    .mega-img img { width: 100%; height: 100%; object-fit: cover; display: block; transition: transform .8s cubic-bezier(.2,.6,.2,1); }
    a.mega-tile:hover .mega-img img { transform: scale(1.03); }
    .mega-cap { font-size: 12px; letter-spacing: .14em; text-transform: uppercase; }
    .mega-promo { padding: 24px; border-radius: var(--radius-card); background: var(--surface-muted); display: grid; gap: 10px; justify-items: start; }
    .mega-promo-h { margin: 0; font-size: 22px; line-height: 1.2; }
    .mega-promo-t { margin: 0; color: var(--ink-muted); line-height: 1.6; }
    .drawer .dm-mega summary { list-style: none; cursor: pointer; font-family: var(--font-display); font-size: 22px; display: flex; justify-content: space-between; align-items: center; }
    .drawer .dm-mega summary::-webkit-details-marker { display: none; }
    .drawer .dm-mega summary::after { content: '+'; font-family: var(--font-body); font-size: 18px; }
    .drawer .dm-mega details[open] summary::after { content: '\2212'; }
    @media (prefers-reduced-motion: no-preference) { .has-mega:hover > .mega, .has-mega:focus-within > .mega { animation: mega-in .2s ease; } }
    @keyframes mega-in { from { opacity: 0; } to { opacity: 1; } }
</style>
@endonce
