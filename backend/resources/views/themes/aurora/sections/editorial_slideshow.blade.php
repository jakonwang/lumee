{{--
    Editorial slideshow: large full-bleed slides (fade or slide), each with its own phone picture, copy position and
    text colour, over an adjustable shade. A thin progress bar at the bottom fills over the interval and restarts on
    every slide; it pauses on hover, on keyboard focus, while the tab is hidden and with the pause button. Counter
    "01 / 03" (announced as "Slide 1 of 3"), Previous / Next buttons, swipe on touch screens, arrow keys when focused.
    Autoplay only when it's on and the shopper hasn't asked for reduced motion.
    Slides without a picture borrow product photos, else are left out for shoppers (the whole block when none is left); the editor preview shows
    a placeholder. Shopper-facing file: English only.
--}}
@php
    $edsSlides = collect($section['blocks'] ?? [])->map(fn ($b) => [
        'id' => $b['id'], 'image' => $b['settings']['image'] ?? null,
        'img' => $theme->image($b['settings']['image'] ?? null), 'mobile' => $theme->image($b['settings']['mobile_image'] ?? null),
        'eyebrow' => (string) ($b['settings']['eyebrow'] ?? ''), 'heading' => (string) ($b['settings']['heading'] ?? ''),
        'text' => (string) ($b['settings']['text'] ?? ''), 'button' => (string) ($b['settings']['button_label'] ?? ''),
        'link' => (string) ($b['settings']['button_link'] ?? ''),
        'pos' => in_array($b['settings']['text_position'] ?? 'bottom_left', ['bottom_left', 'bottom_center', 'middle_left', 'middle_center'], true) ? ($b['settings']['text_position'] ?? 'bottom_left') : 'bottom_left',
        'tone' => ($b['settings']['text_color'] ?? 'light') === 'dark' ? 'dark' : 'light',
    ])->values();
    // Tiles without an uploaded picture borrow the store's best-selling product photos (one each, in order);
    // only what is still empty after that is left out for shoppers
    if ($edsSlides->contains(fn ($x) => ! $x['img'])) {
        $pool = app(\App\Themes\SectionData::class)->products('bestsellers', null, 8)->pluck('featured_image')->filter()->unique()->values();
        $poolAt = 0;
        $edsSlides = $edsSlides->map(function ($x) use ($pool, &$poolAt) {
            if (! $x['img'] && isset($pool[$poolAt])) {
                $x['img'] = $pool[$poolAt++];
            }

            return $x;
        });
    }
    $edsSlides = $edsSlides->filter(fn ($x) => $x['img'] || $theme->preview)->values();
    $edsCount = $edsSlides->count();
    $edsHeight = in_array($s['height'] ?? 'full', ['l', 'xl', 'full'], true) ? ($s['height'] ?? 'full') : 'full';
    $edsTransition = ($s['transition'] ?? 'fade') === 'slide' ? 'slide' : 'fade';
    $edsInterval = max(4, min(12, (int) ($s['interval'] ?? 6)));
    $edsAuto = (bool) ($s['autoplay'] ?? true) && $edsCount > 1;
    $edsOverlay = max(0, min(70, (int) ($s['overlay'] ?? 20)));
    $edsPad = fn (int $n) => str_pad((string) $n, 2, '0', STR_PAD_LEFT);
@endphp
@if ($edsCount > 0)
<section class="section eds h-{{ $edsHeight }} tr-{{ $edsTransition }}" data-section-id="{{ $section['id'] }}" data-interval="{{ $edsAuto ? $edsInterval : 0 }}" data-tone="{{ $edsSlides[0]['tone'] }}" style="--eds-dur: {{ $edsInterval }}s" aria-roledescription="carousel">
    <div class="eds-stage">
        @foreach ($edsSlides as $i => $sl)
            <div class="eds-slide pos-{{ $sl['pos'] }} tc-{{ $sl['tone'] }}{{ $i === 0 ? ' is-active' : '' }}" data-block-id="{{ $sl['id'] }}" data-tone="{{ $sl['tone'] }}" style="--d: {{ $i }}" role="group" aria-roledescription="slide" aria-label="{{ $i + 1 }} / {{ $edsCount }}" @if ($i > 0) aria-hidden="true" inert @endif>
                <div class="eds-media">
                    @if ($sl['img'])
                        <picture>
                            @if ($sl['mobile'])<source media="(max-width: 760px)" srcset="{{ \App\Media\Img::url($sl['mobile'], 960) }}">@endif
                            <img {{ \App\Media\Img::attrs($sl['img'], 'hero') }} alt="{{ $theme->imageAlt($sl['image'], $sl['heading']) }}" @if ($focal = $theme->focalStyle($sl['image'])) style="{{ $focal }}" @endif @if ($i === 0) fetchpriority="high" @else loading="lazy" @endif>
                        </picture>
                    @else
                        <img class="eds-ph" src="{{ $theme->placeholderUrl() }}" alt="">
                    @endif
                </div>
                @if ($edsOverlay > 0)<div class="eds-shade" style="opacity: {{ $edsOverlay / 100 }}"></div>@endif
                @if ($sl['eyebrow'] !== '' || $sl['heading'] !== '' || $sl['text'] !== '' || ($sl['button'] !== '' && $sl['link'] !== ''))
                    <div class="eds-copy">
                        @if ($sl['eyebrow'] !== '')<div class="eyebrow eds-eyebrow"><span{!! $theme->editable('eyebrow') !!}>{{ $sl['eyebrow'] }}</span></div>@endif
                        @if ($sl['heading'] !== '')<h2 class="display eds-heading"{!! $theme->editable('heading') !!}>{{ $sl['heading'] }}</h2>@endif
                        @if ($sl['text'] !== '')<p class="eds-text"{!! $theme->editable('text', true) !!}>{{ $sl['text'] }}</p>@endif
                        @if ($sl['button'] !== '' && $sl['link'] !== '')<a class="eds-link" href="{{ $sl['link'] }}"{!! $theme->editable('button_label') !!}>{{ $sl['button'] }}</a>@endif
                    </div>
                @endif
            </div>
        @endforeach
    </div>
    @if ($edsCount > 1)
        <div class="eds-ui">
            @if ($s['show_counter'] ?? true)
                <div class="eds-counter">
                    <span class="eds-sr" aria-live="polite" aria-atomic="true" data-label="{{ __('Slide :n of :total', ['n' => '__N__', 'total' => $edsCount]) }}">{{ __('Slide :n of :total', ['n' => 1, 'total' => $edsCount]) }}</span>
                    <span aria-hidden="true"><span class="eds-cur">{{ $edsPad(1) }}</span><span class="eds-sep">/</span>{{ $edsPad($edsCount) }}</span>
                </div>
            @endif
            <div class="eds-progress" aria-hidden="true"><span class="eds-fill" style="--p: {{ 1 / $edsCount }}"></span></div>
            <div class="eds-nav">
                <button type="button" class="eds-btn eds-prev" aria-label="{{ __('Previous') }}"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg></button>
                @if ($edsAuto)
                    <button type="button" class="eds-btn eds-toggle" aria-label="{{ __('Pause') }}" data-pause="{{ __('Pause') }}" data-play="{{ __('Play') }}"><svg class="i-pause" width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><rect x="6" y="5" width="4" height="14"/><rect x="14" y="5" width="4" height="14"/></svg><svg class="i-play" width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5.5v13l11-6.5z"/></svg></button>
                @endif
                <button type="button" class="eds-btn eds-next" aria-label="{{ __('Next') }}"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" aria-hidden="true"><path d="M9 5l7 7-7 7"/></svg></button>
            </div>
        </div>
    @endif
</section>

@once
@push('head')
<style>
    .section.eds { position: relative; padding-block: 0; overflow: hidden; color: #fff; outline: none; }
    .eds-stage { position: relative; display: grid; overflow: hidden; height: 100svh; min-height: 480px; }
    .eds.h-l .eds-stage { height: 75vh; } .eds.h-xl .eds-stage { height: 88vh; }
    .eds-slide { grid-area: 1 / 1; position: relative; display: flex; padding: clamp(24px, 5vw, 80px) clamp(20px, 5vw, 80px) clamp(96px, 10vw, 128px); overflow: hidden; }
    .eds.tr-fade .eds-slide { opacity: 0; visibility: hidden; transition: opacity 1s ease, visibility 0s linear 1s; }
    .eds.tr-fade .eds-slide.is-active { opacity: 1; visibility: visible; transition: opacity 1s ease; }
    .eds.tr-slide .eds-slide { transform: translateX(calc(var(--d, 0) * 100%)); transition: transform .9s cubic-bezier(.65, 0, .35, 1); }
    [dir="rtl"] .eds.tr-slide .eds-slide { transform: translateX(calc(var(--d, 0) * -100%)); }
    .eds-media, .eds-media picture, .eds-media picture img { position: absolute; inset: 0; width: 100%; height: 100%; }
    .eds-media { display: flex; align-items: center; justify-content: center; background: var(--color-surface-muted); }
    .eds-media picture img { object-fit: cover; }
    .eds-media img.eds-ph { position: static; width: 20%; height: auto; opacity: .5; }
    .eds-shade { position: absolute; inset: 0; background: #000; pointer-events: none; }
    .eds-copy { position: relative; z-index: 1; max-width: min(720px, 100%); display: flex; flex-direction: column; align-items: flex-start; }
    .eds-slide.pos-bottom_left { align-items: flex-end; justify-content: flex-start; }
    .eds-slide.pos-bottom_center { align-items: flex-end; justify-content: center; }
    .eds-slide.pos-middle_left { align-items: center; justify-content: flex-start; }
    .eds-slide.pos-middle_center { align-items: center; justify-content: center; }
    .eds-slide.pos-bottom_center .eds-copy, .eds-slide.pos-middle_center .eds-copy { align-items: center; text-align: center; }
    .eds-slide.tc-light { color: #fff; }
    .eds-slide.tc-dark { color: var(--color-text); }
    .eds-slide .eds-eyebrow { color: inherit; opacity: .9; display: flex; align-items: center; gap: 12px; }
    .eds-eyebrow::before { content: ''; width: 32px; height: 1px; background: currentColor; opacity: .7; }
    .eds-slide.pos-bottom_center .eds-eyebrow::before, .eds-slide.pos-middle_center .eds-eyebrow::before { display: none; }
    .eds-heading { font-family: var(--font-heading); font-weight: 400; font-size: clamp(40px, 6vw, 96px); line-height: 1.02; letter-spacing: -.015em; margin: 16px 0 18px; color: inherit; }
    .eds-text { max-width: 46ch; margin: 0 0 28px; font-size: 17px; line-height: 1.7; white-space: pre-line; }
    .eds-link { display: inline-block; padding-bottom: 6px; border-bottom: 1px solid currentColor; color: inherit; font-size: 12px; font-weight: 500; letter-spacing: .24em; text-transform: uppercase; text-decoration: none; transition: opacity .2s; }
    .eds-link:hover { opacity: .75; text-decoration: none; }
    .eds-ui { position: absolute; z-index: 2; inset-inline: clamp(20px, 5vw, 80px); bottom: clamp(24px, 3.5vw, 44px); display: flex; align-items: center; gap: clamp(16px, 2.4vw, 32px); color: #fff; transition: color .6s; }
    .eds[data-tone="dark"] .eds-ui { color: var(--color-text); }
    .eds-counter { flex: none; font-size: 12px; letter-spacing: .2em; font-variant-numeric: tabular-nums; }
    .eds-sep { margin-inline: 8px; opacity: .6; }
    .eds-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
    .eds-progress { position: relative; flex: 1; height: 1px; background: color-mix(in srgb, currentColor 35%, transparent); overflow: hidden; }
    .eds-fill { position: absolute; inset: 0; background: currentColor; transform-origin: left center; transform: scaleX(var(--p, 0)); }
    [dir="rtl"] .eds-fill { transform-origin: right center; }
    .eds.is-auto .eds-fill { transform: scaleX(0); }
    .eds.is-auto .eds-fill.run { animation: eds-fill var(--eds-dur, 6s) linear forwards; }
    .eds.is-paused .eds-fill.run { animation-play-state: paused; }
    @keyframes eds-fill { from { transform: scaleX(0); } to { transform: scaleX(1); } }
    .eds-nav { flex: none; display: flex; gap: 6px; }
    .eds-btn { width: 40px; height: 40px; display: inline-flex; align-items: center; justify-content: center; border: 1px solid color-mix(in srgb, currentColor 45%, transparent); border-radius: 50%; background: transparent; color: inherit; cursor: pointer; transition: border-color .2s; }
    .eds-btn:hover, .eds-btn:focus-visible { border-color: currentColor; }
    [dir="rtl"] .eds-prev svg, [dir="rtl"] .eds-next svg { transform: scaleX(-1); }
    .eds-toggle .i-play, .eds.is-stopped .eds-toggle .i-pause { display: none; }
    .eds.is-stopped .eds-toggle .i-play { display: block; }
    @media (max-width: 760px) {
        .eds-stage, .eds.h-l .eds-stage, .eds.h-xl .eds-stage { min-height: 420px; }
        .eds.h-l .eds-stage { height: 70vh; } .eds.h-xl .eds-stage { height: 80vh; } .eds.h-full .eds-stage { height: 88svh; }
        .eds-slide { padding-bottom: 104px; }
        .eds-heading { font-size: clamp(34px, 10vw, 52px); }
        .eds-ui { gap: 14px; }
    }
    @media (prefers-reduced-motion: reduce) {
        .eds.tr-fade .eds-slide, .eds.tr-fade .eds-slide.is-active, .eds.tr-slide .eds-slide, .eds-ui { transition: none; }
    }
</style>
@endpush
@push('scripts')
<script>
lumeeSection('.eds', function (box) {
    var slides = [].slice.call(box.querySelectorAll('.eds-slide')), n = slides.length;
    if (n < 2) return;
    var fill = box.querySelector('.eds-fill'), cur = box.querySelector('.eds-cur'), live = box.querySelector('.eds-sr');
    var toggle = box.querySelector('.eds-toggle'), prev = box.querySelector('.eds-prev'), next = box.querySelector('.eds-next');
    var every = +box.dataset.interval, calm = matchMedia('(prefers-reduced-motion: reduce)').matches;
    var auto = every > 0 && !calm, current = 0;
    var why = { hover: false, focus: false, hidden: document.hidden, user: false };
    var rtl = getComputedStyle(box).direction === 'rtl';
    var pad = function (i) { return (i < 10 ? '0' : '') + i; };
    box.classList.toggle('is-auto', auto);

    function paused() { return why.hover || why.focus || why.hidden || why.user; }
    function sync() { box.classList.toggle('is-paused', auto && paused()); }
    // The fill's animation is the timer: when it ends, the next slide shows (pausing the animation pauses the slideshow)
    function restart() {
        if (!fill) return;
        if (!auto) { fill.style.setProperty('--p', (current + 1) / n); return; }
        fill.classList.remove('run');
        void fill.offsetWidth;
        fill.classList.add('run');
    }
    function go(i) {
        current = (i + n) % n;
        slides.forEach(function (s, j) {
            var on = j === current;
            s.classList.toggle('is-active', on);
            s.style.setProperty('--d', j - current);
            if (on) { s.removeAttribute('aria-hidden'); s.removeAttribute('inert'); } else { s.setAttribute('aria-hidden', 'true'); s.setAttribute('inert', ''); }
        });
        box.dataset.tone = slides[current].dataset.tone || 'light';
        if (cur) cur.textContent = pad(current + 1);
        if (live && live.dataset.label) live.textContent = live.dataset.label.replace('__N__', current + 1);
        restart();
    }
    var onEnd = function (e) { if (e.animationName === 'eds-fill' && auto && !paused()) go(current + 1); };
    if (fill) fill.addEventListener('animationend', onEnd);
    var onPrev = function () { go(current - 1); }, onNext = function () { go(current + 1); };
    if (prev) prev.addEventListener('click', onPrev);
    if (next) next.addEventListener('click', onNext);
    var onToggle = function () {
        why.user = !why.user;
        box.classList.toggle('is-stopped', why.user);
        toggle.setAttribute('aria-label', why.user ? toggle.dataset.play : toggle.dataset.pause);
        sync();
    };
    if (toggle) {
        if (auto) toggle.addEventListener('click', onToggle); else toggle.hidden = true;
    }
    var onEnter = function () { why.hover = true; sync(); }, onLeave = function () { why.hover = false; sync(); };
    var onFocusIn = function () { why.focus = true; sync(); };
    var onFocusOut = function (e) { if (!box.contains(e.relatedTarget)) { why.focus = false; sync(); } };
    var onVis = function () { why.hidden = document.hidden; sync(); };
    box.addEventListener('mouseenter', onEnter);
    box.addEventListener('mouseleave', onLeave);
    box.addEventListener('focusin', onFocusIn);
    box.addEventListener('focusout', onFocusOut);
    document.addEventListener('visibilitychange', onVis);
    // Arrow keys when the slideshow has focus (not while typing in it)
    var onKey = function (e) {
        if (e.target.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName)) return;
        if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') { e.preventDefault(); go(current + ((e.key === 'ArrowRight') !== rtl ? 1 : -1)); }
    };
    box.addEventListener('keydown', onKey);
    // Swipe on touch screens
    var x0 = null, y0 = 0;
    var onStart = function (e) { x0 = e.touches[0].clientX; y0 = e.touches[0].clientY; };
    var onTouchEnd = function (e) {
        if (x0 === null) return;
        var dx = e.changedTouches[0].clientX - x0, dy = e.changedTouches[0].clientY - y0;
        x0 = null;
        if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy)) go(current + ((dx < 0) !== rtl ? 1 : -1));
    };
    var stage = box.querySelector('.eds-stage');
    stage.addEventListener('touchstart', onStart, { passive: true });
    stage.addEventListener('touchend', onTouchEnd, { passive: true });
    go(0);
    sync();
    // Editor: picking a slide shows it and keeps it there
    box.lumeeSelect = function (slide) {
        var i = slides.indexOf(slide);
        if (i < 0) return;
        if (auto && !why.user && toggle) onToggle(); else { why.user = true; sync(); }
        go(i);
    };
    return function () {
        if (fill) { fill.removeEventListener('animationend', onEnd); fill.classList.remove('run'); }
        if (prev) prev.removeEventListener('click', onPrev);
        if (next) next.removeEventListener('click', onNext);
        if (toggle) toggle.removeEventListener('click', onToggle);
        box.removeEventListener('mouseenter', onEnter);
        box.removeEventListener('mouseleave', onLeave);
        box.removeEventListener('focusin', onFocusIn);
        box.removeEventListener('focusout', onFocusOut);
        box.removeEventListener('keydown', onKey);
        document.removeEventListener('visibilitychange', onVis);
        stage.removeEventListener('touchstart', onStart);
        stage.removeEventListener('touchend', onTouchEnd);
        box.lumeeSelect = null;
    };
}, { select: function (box, slide) { if (box.lumeeSelect) box.lumeeSelect(slide); } });
</script>
@endpush
@endonce
@endif
