{{--
    Materials & care: up to four cards (925 sterling silver, 18K gold plated, hypoallergenic…), each with a picture or a
    colour swatch, a name and a short note; "care_list" shows them as a quiet list beside the heading.
--}}
@php
    $cards = collect($section['blocks'] ?? [])->map(fn ($b) => [
        'id' => $b['id'], 'image' => $b['settings']['image'] ?? null,
        'img' => $theme->image($b['settings']['image'] ?? null), 'swatch' => ($b['settings']['swatch'] ?? '') ?: '#D4AF6A',
        'title' => (string) ($b['settings']['title'] ?? ''), 'text' => (string) ($b['settings']['text'] ?? ''), 'link' => (string) ($b['settings']['link'] ?? ''),
    ])->filter(fn ($c) => $c['title'] !== '')->values();
    $list = ($s['style'] ?? 'cards') === 'care_list';
@endphp
@if ($cards->isNotEmpty())
<section class="section materials {{ $list ? 'mt-list' : 'mt-cards' }}" data-section-id="{{ $section['id'] }}">
    <div class="wrap {{ $list ? 'mt-split' : '' }}">
        @if ($s['eyebrow'] || $s['heading'])
            <div class="section-head" data-reveal>
                @if ($s['eyebrow'])<div class="eyebrow"{!! $theme->editable('eyebrow') !!}>{{ $s['eyebrow'] }}</div>@endif
                @if ($s['heading'])<h2 class="display"{!! $theme->editable('heading') !!}>{{ $s['heading'] }}</h2>@endif
            </div>
        @endif
        <ul class="mt-items n-{{ $cards->count() }}" role="list">
            @foreach ($cards as $c)
                @php($tag = $c['link'] ? 'a' : 'div')
                <li data-block-id="{{ $c['id'] }}" data-reveal>
                    <{{ $tag }} class="mt-item" @if ($c['link']) href="{{ $c['link'] }}" @endif>
                        @if ($c['img'])
                            <span class="mt-media"><img {{ \App\Media\Img::attrs($c['img'], 'thumb') }} alt="{{ $theme->imageAlt($c['image']) }}" @if ($focal = $theme->focalStyle($c['image'])) style="{{ $focal }}" @endif loading="lazy"></span>
                        @else
                            {{-- The swatch is a validated #RRGGBB colour (ThemeService) --}}
                            <span class="mt-media mt-swatch" style="--sw: {{ $c['swatch'] }}" aria-hidden="true"></span>
                        @endif
                        <span class="mt-body">
                            <span class="mt-title"{!! $theme->editable('title') !!}>{{ $c['title'] }}</span>
                            @if ($c['text'])<span class="mt-text"{!! $theme->editable('text', true) !!}>{{ $c['text'] }}</span>@endif
                        </span>
                    </{{ $tag }}>
                </li>
            @endforeach
        </ul>
    </div>
</section>
@endif

@once
@push('head')
<style>
    .mt-items { list-style: none; margin: 0; padding: 0; }
    .mt-item { display: block; height: 100%; }
    .mt-title { display: block; font-family: var(--font-display); font-size: 20px; line-height: 1.3; color: var(--ink); }
    .mt-text { display: block; margin-top: 8px; font-size: 13.5px; line-height: 1.7; color: var(--ink-muted); white-space: pre-line; }
    .mt-swatch { background: radial-gradient(circle at 32% 28%, color-mix(in srgb, var(--sw) 35%, #fff) 0%, var(--sw) 48%, color-mix(in srgb, var(--sw) 78%, #000) 100%); }

    /* Cards: a row of centred cards with a round picture / swatch */
    .mt-cards .mt-items { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 20px; }
    .mt-cards .mt-items.n-3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .mt-cards .mt-items.n-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); max-width: 760px; margin-inline: auto; }
    .mt-cards .mt-items.n-1 { grid-template-columns: minmax(0, 420px); justify-content: center; }
    .mt-cards .mt-item { padding: 32px 24px 28px; text-align: center; border: 1px solid var(--border); border-radius: var(--radius-card); background: var(--surface); transition: border-color .2s; }
    .mt-cards a.mt-item:hover { border-color: var(--ink); }
    .mt-cards .mt-media { display: block; width: 72px; height: 72px; margin: 0 auto 20px; border-radius: 50%; overflow: hidden; }
    .mt-cards .mt-media img { width: 100%; height: 100%; object-fit: cover; display: block; }

    /* Care list: heading on one side, a hairline list on the other */
    .mt-split { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 3fr); gap: clamp(32px, 6vw, 96px); align-items: start; }
    .mt-split .section-head { text-align: start; margin-bottom: 0; position: sticky; top: 120px; }
    .mt-split .section-head h2::after { margin-inline: 0; }
    .mt-list .mt-items li + li { border-top: 1px solid var(--border); }
    .mt-list .mt-item { display: flex; gap: 20px; align-items: flex-start; padding: 22px 0; }
    .mt-list .mt-media { flex: none; width: 40px; height: 40px; border-radius: 50%; overflow: hidden; }
    .mt-list .mt-media img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .mt-list a.mt-item:hover .mt-title { text-decoration: underline; text-underline-offset: 4px; text-decoration-thickness: 1px; }
    @media (max-width: 860px) {
        .mt-cards .mt-items, .mt-cards .mt-items.n-3 { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        .mt-cards .mt-item { padding: 24px 14px 20px; }
        .mt-cards .mt-media { width: 56px; height: 56px; margin-bottom: 14px; }
        .mt-title { font-size: 17px; }
        .mt-split { grid-template-columns: 1fr; gap: 24px; }
        .mt-split .section-head { position: static; text-align: center; }
        .mt-split .section-head h2::after { margin-inline: auto; }
    }
</style>
@endpush
@endonce
