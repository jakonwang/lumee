{{--
    Testimonials: quote blocks, or the store's real published reviews (source "reviews", App\Themes\SectionData::reviewQuotes;
    falls back to the quote blocks while there are none). Layouts: grid (cards, the original look), quote_carousel
    (one large quote at a time with dots; autoplay paused on hover / focus and for reduced motion), photo_cards
    (cards with a picture: the block's own, else the review's photo).
--}}
@php
    $tmLayout = in_array($s['layout'] ?? 'grid', ['grid', 'quote_carousel', 'photo_cards'], true) ? ($s['layout'] ?? 'grid') : 'grid';
    $quotes = collect();
    if (($s['source'] ?? 'manual') === 'reviews') {
        $quotes = collect(app(\App\Themes\SectionData::class)->reviewQuotes((int) ($s['limit'] ?? 6), (int) ($s['min_rating'] ?? 5)))
            ->map(fn ($r, $i) => [...$r, 'id' => 'review-'.($i + 1), 'block' => false]);
    }
    if ($quotes->isEmpty()) {
        $quotes = collect($section['blocks'] ?? [])->map(fn ($b) => [
            'id' => $b['id'], 'block' => true, 'quote' => (string) ($b['settings']['quote'] ?? ''), 'author' => (string) ($b['settings']['author'] ?? ''),
            'rating' => (int) ($b['settings']['rating'] ?? 5), 'image' => $b['settings']['image'] ?? null, 'photo' => $theme->image($b['settings']['image'] ?? null),
            'product_title' => null, 'product_url' => null,
        ])->filter(fn ($x) => $x['quote'] !== '')->values();
    }
    $stars = fn (int $r) => str_repeat('★', max(0, min(5, $r))).str_repeat('☆', 5 - max(0, min(5, $r)));
@endphp
<section class="section testimonials-section{{ $tmLayout !== 'grid' ? ' tm-'.$tmLayout : '' }}" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        @if ($s['heading'])
            <div class="section-head"><h2 class="display"{!! $theme->editable('heading') !!}>{{ $s['heading'] }}</h2></div>
        @endif
        @if ($tmLayout === 'quote_carousel')
            @if ($quotes->isNotEmpty())
                <div class="tm-carousel" data-interval="{{ $quotes->count() > 1 ? 7 : 0 }}" aria-roledescription="carousel">
                    <div class="tm-track">
                        @foreach ($quotes as $i => $q)
                            <figure class="tm-slide" data-block-id="{{ $q['id'] }}" role="group" aria-roledescription="slide" aria-label="{{ $i + 1 }} / {{ $quotes->count() }}">
                                @if ($q['rating'] >= 1)<div class="stars" role="img" aria-label="{{ __(':rating out of 5 stars', ['rating' => $q['rating']]) }}">{{ $stars($q['rating']) }}</div>@endif
                                <blockquote class="display">“{{ $q['quote'] }}”</blockquote>
                                @if ($q['author'])<figcaption{!! $q['block'] ? $theme->editable('author') : '' !!}>{{ $q['author'] }}@if ($q['product_title']) · <a href="{{ $q['product_url'] }}">{{ $q['product_title'] }}</a>@endif</figcaption>@endif
                            </figure>
                        @endforeach
                    </div>
                    @if ($quotes->count() > 1)
                        <div class="tm-dots">
                            @foreach ($quotes as $i => $q)
                                <button type="button" aria-label="{{ __('Go to slide :n', ['n' => $i + 1]) }}" @if ($i === 0) aria-current="true" @endif></button>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endif
        @elseif ($tmLayout === 'photo_cards')
            <div class="tm-cards">
                @foreach ($quotes as $q)
                    <figure class="tm-card" data-block-id="{{ $q['id'] }}">
                        @if ($q['photo'])
                            @php
                                // A review's photo on another host is shown as is (no resize lookup per picture)
                                $tmHost = $q['block'] ? null : parse_url((string) $q['photo'], PHP_URL_HOST);
                                $tmOwn = ! $tmHost || in_array(strtolower($tmHost), array_map('strtolower', array_filter([request()->getHost(), parse_url((string) config('app.url'), PHP_URL_HOST)])), true);
                            @endphp
                            <div class="tm-photo"><img @if ($tmOwn){{ \App\Media\Img::attrs($q['photo'], 'card') }}@else src="{{ $q['photo'] }}"@endif alt="{{ $q['block'] ? $theme->imageAlt($q['image']) : '' }}" @if ($q['block'] && ($focal = $theme->focalStyle($q['image']))) style="{{ $focal }}" @endif loading="lazy"></div>
                        @endif
                        <div class="tm-body">
                            @if ($q['rating'] >= 1)<div class="stars" role="img" aria-label="{{ __(':rating out of 5 stars', ['rating' => $q['rating']]) }}">{{ $stars($q['rating']) }}</div>@endif
                            <blockquote{!! $q['block'] ? $theme->editable('quote', true) : '' !!}>{{ $q['quote'] }}</blockquote>
                            @if ($q['author'])<figcaption>— {{ $q['author'] }}@if ($q['product_title']) · <a href="{{ $q['product_url'] }}">{{ $q['product_title'] }}</a>@endif</figcaption>@endif
                        </div>
                    </figure>
                @endforeach
            </div>
        @else
        <div class="testimonials">
            @foreach ($quotes as $q)
                <figure class="testimonial" data-block-id="{{ $q['id'] }}">
                    <div class="stars" aria-hidden="true">★★★★★</div>
                    <blockquote{!! $q['block'] ? $theme->editable('quote', true) : '' !!}>{{ $q['quote'] }}</blockquote>
                    @if ($q['author'])<figcaption>— {{ $q['author'] }}</figcaption>@endif
                </figure>
            @endforeach
        </div>
        @endif
    </div>
</section>

@once
@push('head')
<style>
    .testimonials-section { background: var(--rose-gold-50); }
    .testimonials { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 24px; }
    .testimonial { margin: 0; padding: 28px; background: var(--ivory, #fff); border: 1px solid var(--border); border-radius: var(--radius-card, 12px); }
    .testimonial .stars { color: var(--rose-gold-500); letter-spacing: 2px; font-size: 14px; }
    .testimonial blockquote { margin: 12px 0 16px; font-size: 16px; line-height: 1.7; }
    .testimonial figcaption { color: var(--ink-muted); font-size: 14px; }

    /* Quote carousel: one large serif quote at a time */
    .tm-carousel { position: relative; max-width: 880px; margin: 0 auto; text-align: center; }
    .tm-track { display: flex; overflow-x: auto; scroll-snap-type: x mandatory; scrollbar-width: none; }
    .tm-track::-webkit-scrollbar { display: none; }
    .tm-slide { flex: 0 0 100%; margin: 0; padding: 0 clamp(8px, 4vw, 48px); scroll-snap-align: start; }
    .tm-slide .stars, .tm-card .stars { color: var(--rose-gold-500); letter-spacing: 3px; font-size: 14px; }
    .tm-slide blockquote { margin: 18px 0 22px; font-size: clamp(22px, 3vw, 34px); line-height: 1.4; font-weight: 400; }
    .tm-slide figcaption { font-size: 12px; letter-spacing: .16em; text-transform: uppercase; color: var(--ink-muted); }
    .tm-slide figcaption a, .tm-card figcaption a { text-decoration: underline; text-underline-offset: 3px; }
    .tm-dots { display: flex; justify-content: center; margin-top: 28px; }
    .tm-dots button { position: relative; width: 24px; height: 24px; border: 0; padding: 0; background: none; cursor: pointer; }
    .tm-dots button::before { content: ""; position: absolute; inset: 9px; border-radius: 50%; background: var(--border); }
    .tm-dots button[aria-current="true"]::before { background: var(--ink); }

    /* Photo cards */
    .tm-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 24px; }
    .tm-card { margin: 0; display: flex; flex-direction: column; background: var(--ivory, #fff); border: 1px solid var(--border); border-radius: var(--radius-card, 12px); overflow: hidden; }
    .tm-photo { aspect-ratio: 4 / 3; background: var(--surface-muted); }
    .tm-photo img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .tm-body { padding: 22px 24px 26px; }
    .tm-card blockquote { margin: 10px 0 14px; font-size: 15.5px; line-height: 1.7; }
    .tm-card figcaption { color: var(--ink-muted); font-size: 14px; }
</style>
@endpush
@push('scripts')
<script>
lumeeSection('.tm-carousel', function (box) {
    var track = box.querySelector('.tm-track'), slides = track.children, dots = box.querySelectorAll('.tm-dots button'), current = 0, timer;
    function go(i, instant) { current = (i + slides.length) % slides.length; track.scrollBy({ left: slides[current].getBoundingClientRect().left - track.getBoundingClientRect().left, behavior: instant ? 'auto' : 'smooth' }); }
    var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (e) { if (e.isIntersecting && e.intersectionRatio > .6) { current = [].indexOf.call(slides, e.target); dots.forEach(function (d, j) { d.toggleAttribute('aria-current', j === current); }); } });
    }, { root: track, threshold: [.6] });
    [].forEach.call(slides, function (s) { io.observe(s); });
    dots.forEach(function (d, j) { d.addEventListener('click', function () { go(j); }); });
    var every = +box.dataset.interval;
    function stop() { clearInterval(timer); timer = null; }
    function start() { stop(); timer = setInterval(function () { if (!document.hidden) go(current + 1); }, every * 1000); }
    if (every && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
        box.addEventListener('mouseenter', stop);
        box.addEventListener('mouseleave', start);
        box.addEventListener('focusin', stop);
        start();
    }
    box.lumeeSelect = function (slide) { stop(); var i = [].indexOf.call(slides, slide); if (i >= 0) go(i, true); };
    return function () { stop(); io.disconnect(); };
}, { select: function (box, slide) { if (box.lumeeSelect) box.lumeeSelect(slide); } });
</script>
@endpush
@endonce
