@php($img = $theme->image($s['image']))
{{-- No picture chosen: shoppers get the text on its own, centred; only the editor preview shows the empty frame --}}
@php($media = $img || $theme->preview)
<section class="section" data-section-id="{{ $section['id'] }}">
    <div class="wrap image-text {{ $s['image_position'] === 'right' ? 'reverse' : '' }} {{ $media ? '' : 'noimg' }}">
        @if ($media)
        <div class="it-media">
            @if ($img)
                <img {{ \App\Media\Img::attrs($img, 'half') }} alt="{{ $theme->imageAlt($s['image'] ?? null) }}" @if ($focal = $theme->focalStyle($s['image'] ?? null)) style="{{ $focal }}" @endif loading="lazy">
            @else
                <div class="it-placeholder"><img src="{{ $theme->placeholderUrl() }}" alt=""></div>
            @endif
        </div>
        @endif
        <div class="it-body">
            @if ($s['eyebrow'])<div class="eyebrow"{!! $theme->editable('eyebrow') !!}>{{ $s['eyebrow'] }}</div>@endif
            @if ($s['heading'])<h2 class="display"{!! $theme->editable('heading') !!}>{{ $s['heading'] }}</h2>@endif
            @if ($s['text'])<div class="prose"{!! $theme->editable('text', true) !!}>{{ $s['text'] }}</div>@endif
            @if ($s['button_label'] && $s['button_link'])
                <a class="btn" href="{{ $s['button_link'] }}" style="margin-top: 28px"{!! $theme->editable('button_label') !!}>{{ $s['button_label'] }}</a>
            @endif
        </div>
    </div>
</section>

@once
@push('head')
<style>
    .image-text { display: grid; grid-template-columns: 1fr 1fr; gap: 64px; align-items: center; }
    .image-text.reverse .it-media { order: 2; }
    .image-text.noimg { grid-template-columns: minmax(0, 720px); justify-content: center; text-align: center; }
    .it-media img, .it-placeholder { width: 100%; aspect-ratio: 4 / 5; object-fit: cover; border-radius: var(--radius-card); display: block; }
    .it-placeholder { background: var(--surface-muted); display: flex; align-items: center; justify-content: center; }
    .it-placeholder img { width: 35%; aspect-ratio: auto; opacity: .45; }
    .it-body h2 { font-size: clamp(28px, 4vw, 40px); margin: 10px 0 18px; line-height: 1.15; }
    @media (max-width: 860px) {
        .image-text { grid-template-columns: 1fr; gap: 28px; }
        .image-text.reverse .it-media { order: 0; }
    }
</style>
@endpush
@endonce
