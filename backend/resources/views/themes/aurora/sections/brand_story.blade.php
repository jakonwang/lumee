{{-- Brand story: a large image, the brand / founder narrative and a signature (premium home and line pages) --}}
@php
    $img = $theme->image($s['image']);
    $paras = array_values(array_filter(array_map('trim', preg_split("/\R{2,}/u", (string) $s['text']))));
    $pos = $s['image_position'] ?? 'left';
    // No picture chosen: shoppers get the story on its own, centred; only the editor preview shows the empty frame
    $media = $img || $theme->preview;
@endphp
@if ($s['heading'] || $paras)
<section class="section bstory tone-{{ $s['tone'] ?? 'muted' }} {{ $pos === 'full' ? 'full' : '' }}" data-section-id="{{ $section['id'] }}"
    @if ($pos === 'full' && $img) style="--bs-img: url('{{ $img }}')" @endif>
    <div class="wrap bstory-grid {{ $pos === 'right' ? 'reverse' : '' }} {{ $media ? '' : 'noimg' }}">
        @if ($pos !== 'full' && $media)
            <div class="bstory-media">
                @if ($img)
                    <img {{ \App\Media\Img::attrs($img, 'half') }} alt="{{ $theme->imageAlt($s['image'] ?? null) }}" @if ($focal = $theme->focalStyle($s['image'] ?? null)) style="{{ $focal }}" @endif loading="lazy">
                @else
                    <div class="bstory-ph"><img src="{{ $theme->placeholderUrl() }}" alt=""></div>
                @endif
            </div>
        @endif
        <div class="bstory-body">
            @if ($s['eyebrow'])<div class="eyebrow">{{ $s['eyebrow'] }}</div>@endif
            @if ($s['heading'])<h2 class="display">{{ $s['heading'] }}</h2>@endif
            @foreach ($paras as $p)
                <p>{{ $p }}</p>
            @endforeach
            @if ($s['signature'])
                <div class="bstory-sign">
                    <span class="bstory-name">{{ $s['signature'] }}</span>
                    @if ($s['signature_title'])<span class="bstory-role">{{ $s['signature_title'] }}</span>@endif
                </div>
            @endif
            @if ($s['button_label'] && $s['button_link'])
                <a class="btn btn-ghost" href="{{ $s['button_link'] }}">{{ $s['button_label'] }}</a>
            @endif
        </div>
    </div>
</section>
@once
@push('head')
<style>
    .bstory.tone-muted { background: var(--surface-muted); }
    .bstory.tone-dark { background: #16120F; color: #F5EFE9; }
    .bstory.tone-dark .eyebrow, .bstory.tone-dark .bstory-role { color: rgba(245,239,233,.7); }
    .bstory-grid { display: grid; grid-template-columns: 1.05fr 1fr; gap: clamp(32px, 6vw, 96px); align-items: center; }
    .bstory-grid.reverse .bstory-media { order: 2; }
    .bstory-media img, .bstory-ph { width: 100%; aspect-ratio: 4 / 5; object-fit: cover; border-radius: var(--radius-card); display: block; }
    .bstory-ph { background: var(--surface); display: flex; align-items: center; justify-content: center; }
    .bstory-ph img { width: 30%; aspect-ratio: auto; opacity: .4; }
    .bstory-body h2 { font-size: clamp(30px, 4.2vw, 48px); line-height: 1.12; margin: 12px 0 24px; }
    .bstory-body p { font-size: 17px; line-height: 1.85; margin: 0 0 18px; max-width: 56ch; opacity: .88; }
    .bstory-sign { display: grid; gap: 2px; margin: 28px 0 8px; }
    .bstory-name { font-family: var(--font-display, serif); font-style: italic; font-size: 30px; line-height: 1.2; }
    .bstory-role { font-size: 12px; letter-spacing: .14em; text-transform: uppercase; color: var(--ink-muted); }
    .bstory-body .btn { margin-top: 20px; }
    .bstory-grid.noimg { grid-template-columns: minmax(0, 760px); justify-content: center; text-align: center; }
    .bstory-grid.noimg .bstory-body p { margin-left: auto; margin-right: auto; }
    .bstory.full { position: relative; background: #16120F var(--bs-img, none) center / cover no-repeat; color: #fff; }
    .bstory.full::before { content: ""; position: absolute; inset: 0; background: linear-gradient(90deg, rgba(0,0,0,.62), rgba(0,0,0,.15)); }
    .bstory.full .bstory-grid { position: relative; grid-template-columns: minmax(0, 640px); min-height: 520px; }
    .bstory.full .eyebrow, .bstory.full .bstory-role { color: rgba(255,255,255,.75); }
    @media (max-width: 860px) {
        .bstory-grid { grid-template-columns: 1fr; gap: 28px; }
        .bstory-grid.reverse .bstory-media { order: 0; }
        .bstory.full .bstory-grid { min-height: 420px; }
    }
</style>
@endpush
@endonce
@endif
