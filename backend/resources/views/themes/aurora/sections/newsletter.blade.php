@php
    $img = ($s['layout'] ?? 'centered') === 'split' ? $theme->image($s['image'] ?? null) : null;
    // Split without a picture: shoppers get the centred form; only the editor preview shows the empty frame
    $split = ($s['layout'] ?? 'centered') === 'split' && ($img || $theme->preview);
@endphp
<section class="section" data-section-id="{{ $section['id'] }}" id="newsletter-{{ $section['id'] }}">
    <div class="wrap {{ $split ? 'nl-split' : '' }}">
        @if ($split)
            <div class="nl-media" data-reveal>
                @if ($img)
                    <img {{ \App\Media\Img::attrs($img, 'half') }} alt="{{ $theme->imageAlt($s['image'] ?? null) }}" @if ($focal = $theme->focalStyle($s['image'] ?? null)) style="{{ $focal }}" @endif loading="lazy">
                @else
                    <div class="nl-ph"><img src="{{ $theme->placeholderUrl() }}" alt=""></div>
                @endif
            </div>
        @endif
        <div class="newsletter" data-reveal>
            @if ($s['incentive'] ?? '')<div class="eyebrow nl-incentive"{!! $theme->editable('incentive') !!}>{{ $s['incentive'] }}</div>@endif
            @if ($s['heading'])<h2 class="display"{!! $theme->editable('heading') !!}>{{ $s['heading'] }}</h2>@endif
            @if ($s['text'])<p class="prose"{!! $theme->editable('text', true) !!}>{{ $s['text'] }}</p>@endif
            @if (session('newsletter_status'))
                <p class="nl-done" role="status">{{ session('newsletter_status') }}</p>
            @else
                <form method="post" action="/newsletter#newsletter-{{ $section['id'] }}" class="nl-inline">
                    @csrf
                    <input type="hidden" name="source" value="form">
                    <input type="text" name="website" tabindex="-1" autocomplete="off" class="nl-hp" aria-hidden="true">
                    <input class="field" type="email" name="email" required placeholder="{{ __('Email') }}" autocomplete="email" aria-label="{{ __('Email') }}" value="{{ old('email') }}">
                    <button class="btn" type="submit">{{ $s['button_label'] ?: __('Subscribe') }}</button>
                </form>
                @error('email')<p class="nl-error">{{ $message }}</p>@enderror
            @endif
            @if ($s['disclaimer'] ?? '')<p class="nl-disclaimer"{!! $theme->editable('disclaimer') !!}>{{ $s['disclaimer'] }}</p>@endif
        </div>
    </div>
</section>

@once
@push('head')
<style>
    .newsletter { max-width: 620px; text-align: center; }
    .wrap > .newsletter:only-child { margin-inline: auto; }
    .newsletter h2 { font-size: clamp(26px, 4vw, 36px); margin: 0 0 12px; }
    .newsletter .prose { color: var(--ink-muted); margin: 0 0 22px; }
    .nl-inline { display: flex; gap: 10px; max-width: 480px; margin: 0 auto; }
    .nl-inline .field { flex: 1; }
    .nl-done { font-size: 16px; color: var(--rose-gold-700); }
    .nl-error { color: #B42318; font-size: 13px; margin: 8px 0 0; }
    .nl-hp { position: absolute; inset-inline-start: -9999px; width: 1px; height: 1px; opacity: 0; }
    .nl-incentive { margin-bottom: 12px; }
    .nl-disclaimer { font-size: 12px; color: var(--ink-muted); margin: 14px auto 0; max-width: 480px; line-height: 1.6; }
    @media (max-width: 560px) { .nl-inline { flex-direction: column; } }

    /* Split: picture on one side, the form on the other */
    .nl-split { display: grid; grid-template-columns: 1fr 1fr; gap: clamp(32px, 6vw, 88px); align-items: center; }
    .nl-split .newsletter { max-width: 520px; text-align: start; }
    .nl-split .nl-inline, .nl-split .nl-disclaimer { margin-inline: 0; }
    .nl-media > img, .nl-ph { display: block; width: 100%; aspect-ratio: 4 / 5; object-fit: cover; border-radius: var(--radius-card); }
    .nl-ph { background: var(--surface-muted); display: flex; align-items: center; justify-content: center; }
    .nl-ph img { width: 30%; opacity: .4; }
    @media (max-width: 860px) {
        .nl-split { grid-template-columns: 1fr; }
        .nl-media > img, .nl-ph { aspect-ratio: 16 / 10; }
        .nl-split .newsletter { text-align: center; margin-inline: auto; }
        .nl-split .nl-inline, .nl-split .nl-disclaimer { margin-inline: auto; }
    }
</style>
@endpush
@endonce
