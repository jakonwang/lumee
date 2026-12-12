{{--
    Before / after: two pictures of the same framing with a draggable divider (a range input, so it works with
    touch and the keyboard). Without pictures the two halves are tinted, so the block is visible while designing.
--}}
@php
    $before = $theme->image($s['before_image'] ?? null);
    $after = $theme->image($s['after_image'] ?? null);
    $start = max(10, min(90, (int) ($s['start'] ?? 50)));
@endphp
@if ($before || $after || $theme->preview)
<section class="section before-after" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        @if ($s['eyebrow'] || $s['heading'] || $s['text'])
            <div class="section-head" data-reveal>
                @if ($s['eyebrow'])<div class="eyebrow"{!! $theme->editable('eyebrow') !!}>{{ $s['eyebrow'] }}</div>@endif
                @if ($s['heading'])<h2 class="display"{!! $theme->editable('heading') !!}>{{ $s['heading'] }}</h2>@endif
                @if ($s['text'])<p class="ba-text"{!! $theme->editable('text', true) !!}>{{ $s['text'] }}</p>@endif
            </div>
        @endif
        <div class="ba" style="--ba: {{ $start }}%" data-reveal>
            <div class="ba-pane ba-after">
                @if ($after)<img {{ \App\Media\Img::attrs($after, 'hero') }} alt="{{ $theme->imageAlt($s['after_image'] ?? null, $s['after_label']) }}" loading="lazy">@endif
                @if ($s['after_label'])<span class="ba-tag ba-tag-after">{{ $s['after_label'] }}</span>@endif
            </div>
            <div class="ba-pane ba-before">
                @if ($before)<img {{ \App\Media\Img::attrs($before, 'hero') }} alt="{{ $theme->imageAlt($s['before_image'] ?? null, $s['before_label']) }}" loading="lazy">@endif
                @if ($s['before_label'])<span class="ba-tag ba-tag-before">{{ $s['before_label'] }}</span>@endif
            </div>
            <span class="ba-line" aria-hidden="true"><span class="ba-knob"></span></span>
            <input class="ba-range" type="range" min="0" max="100" step="1" value="{{ $start }}" aria-label="{{ __('Drag to compare before and after') }}"
                   oninput="this.parentNode.style.setProperty('--ba', this.value + '%')">
        </div>
    </div>
</section>
@once
@push('head')
<style>
    .ba-text { max-width: 60ch; margin: 14px auto 0; color: var(--ink-muted); line-height: 1.7; }
    .ba { position: relative; max-width: 960px; margin-inline: auto; aspect-ratio: 3 / 2; border-radius: var(--radius-card); overflow: hidden; background: var(--surface-muted); user-select: none; }
    .ba-pane { position: absolute; inset: 0; }
    .ba-pane img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .ba-after { background: color-mix(in srgb, var(--rose-gold-500) 22%, var(--surface-muted)); }
    .ba-before { background: color-mix(in srgb, var(--ink) 16%, var(--surface-muted)); clip-path: inset(0 calc(100% - var(--ba)) 0 0); }
    [dir="rtl"] .ba-before { clip-path: inset(0 0 0 calc(100% - var(--ba))); }
    .ba-tag { position: absolute; bottom: 14px; padding: 5px 12px; border-radius: 999px; background: rgba(0, 0, 0, .55); color: #fff; font-size: 11px; letter-spacing: .12em; text-transform: uppercase; }
    .ba-tag-before { inset-inline-start: 14px; } .ba-tag-after { inset-inline-end: 14px; }
    .ba-line { position: absolute; top: 0; bottom: 0; inset-inline-start: var(--ba); width: 2px; margin-inline-start: -1px; background: #fff; box-shadow: 0 0 0 1px rgba(0, 0, 0, .15); pointer-events: none; }
    .ba-knob { position: absolute; top: 50%; left: 50%; width: 40px; height: 40px; margin: -20px 0 0 -20px; border-radius: 50%; background: #fff; box-shadow: 0 2px 10px rgba(0, 0, 0, .25); }
    .ba-knob::before, .ba-knob::after { content: ""; position: absolute; top: 50%; width: 7px; height: 7px; border: solid #222; border-width: 0 0 2px 2px; margin-top: -4px; }
    .ba-knob::before { left: 11px; transform: rotate(45deg); } .ba-knob::after { right: 11px; transform: rotate(-135deg); }
    .ba-range { position: absolute; inset: 0; width: 100%; height: 100%; margin: 0; opacity: 0; cursor: ew-resize; }
    .ba:has(.ba-range:focus-visible) .ba-knob { outline: 2px solid var(--ink); outline-offset: 3px; }
    @media (max-width: 720px) { .ba { aspect-ratio: 4 / 5; } }
</style>
@endpush
@endonce
@endif
