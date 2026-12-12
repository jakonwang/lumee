{{-- Brand timeline: milestones down a line (year, title, a few words, optionally a picture). --}}
@php
    $items = collect($section['blocks'] ?? [])->filter(fn ($b) => trim((string) ($b['settings']['title'] ?? '')) !== '')->values();
@endphp
@if ($items->isNotEmpty())
<section class="section timeline" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        @if ($s['eyebrow'] || $s['heading'])
            <div class="section-head" data-reveal>
                @if ($s['eyebrow'])<div class="eyebrow"{!! $theme->editable('eyebrow') !!}>{{ $s['eyebrow'] }}</div>@endif
                @if ($s['heading'])<h2 class="display"{!! $theme->editable('heading') !!}>{{ $s['heading'] }}</h2>@endif
            </div>
        @endif
        <ol class="tl" role="list">
            @foreach ($items as $b)
                @php($img = $theme->image($b['settings']['image'] ?? null))
                <li class="tl-item" data-block-id="{{ $b['id'] }}" data-reveal>
                    <div class="tl-year display">{{ $b['settings']['year'] ?? '' }}</div>
                    <div class="tl-body">
                        <h3>{{ $b['settings']['title'] }}</h3>
                        @if (! empty($b['settings']['text']))<p>{{ $b['settings']['text'] }}</p>@endif
                        @if ($img)<img class="tl-img" {{ \App\Media\Img::attrs($img, 'half') }} alt="{{ $theme->imageAlt($b['settings']['image'], $b['settings']['title']) }}" loading="lazy">@endif
                    </div>
                </li>
            @endforeach
        </ol>
    </div>
</section>
@once
@push('head')
<style>
    .tl { list-style: none; margin: 0 auto; padding: 0; max-width: 760px; }
    .tl-item { display: grid; grid-template-columns: 120px minmax(0, 1fr); gap: 0 32px; position: relative; padding-bottom: 44px; }
    .tl-item:last-child { padding-bottom: 0; }
    .tl-year { text-align: end; font-size: 26px; line-height: 1.2; color: var(--rose-gold-500); }
    .tl-body { position: relative; padding-inline-start: 32px; border-inline-start: 1px solid var(--border); margin-bottom: -44px; padding-bottom: 44px; }
    .tl-item:last-child .tl-body { margin-bottom: 0; padding-bottom: 0; }
    .tl-body::before { content: ""; position: absolute; top: 10px; inset-inline-start: -5px; width: 9px; height: 9px; border-radius: 50%; background: var(--ink); }
    .tl-body h3 { margin: 2px 0 8px; font-size: 18px; font-weight: 600; }
    .tl-body p { margin: 0; color: var(--ink-muted); line-height: 1.7; }
    .tl-img { display: block; width: 100%; max-width: 420px; margin-top: 16px; border-radius: var(--radius-card); aspect-ratio: 3 / 2; object-fit: cover; }
    @media (max-width: 640px) {
        .tl-item { grid-template-columns: 1fr; padding-inline-start: 0; }
        .tl-year { text-align: start; font-size: 20px; padding-inline-start: 32px; border-inline-start: 1px solid var(--border); padding-bottom: 4px; }
        .tl-body::before { top: -22px; }
    }
</style>
@endpush
@endonce
@endif
