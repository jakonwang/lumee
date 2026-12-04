{{-- Numbers that build trust (countries, customers, rating…). "auto" replaces the first three with the store's real figures (SectionData::storeStats). --}}
@php
    $statItems = [];
    $real = ($s['auto'] ?? false) ? app(\App\Themes\SectionData::class)->storeStats() : [];
    foreach (array_values($section['blocks'] ?? []) as $i => $b) {
        $value = trim((string) ($b['settings']['value'] ?? ''));
        $label = trim((string) ($b['settings']['label'] ?? ''));
        if (! empty($real[$i]['value'])) {   // positions 1–3: the store's real figures
            [$value, $label] = [$real[$i]['value'], $real[$i]['label']];
        }
        if ($value !== '') {
            $statItems[] = ['id' => $b['id'], 'value' => $value, 'label' => $label];
        }
    }
@endphp
@if ($statItems)
<section class="section stats-band tone-{{ $s['tone'] ?? 'plain' }}" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        @if ($s['heading'])<h2 class="display stats-h">{{ $s['heading'] }}</h2>@endif
        <dl class="stats cols-{{ count($statItems) }}">
            @foreach ($statItems as $st)
                <div class="stat" data-block-id="{{ $st['id'] }}"><dt>{{ $st['label'] }}</dt><dd class="display">{{ $st['value'] }}</dd></div>
            @endforeach
        </dl>
    </div>
</section>
@once
@push('head')
<style>
    .stats-band.tone-muted { background: var(--surface-muted); }
    .stats-band.tone-dark { background: #16120F; color: #F5EFE9; }
    .stats-band.tone-dark dt { color: rgba(245,239,233,.7); }
    .stats-h { text-align: center; font-size: clamp(26px, 3.4vw, 36px); margin: 0 0 36px; }
    .stats { display: grid; grid-template-columns: repeat(4, 1fr); margin: 0; }
    .stats.cols-1 { grid-template-columns: 1fr; } .stats.cols-2 { grid-template-columns: repeat(2, 1fr); } .stats.cols-3 { grid-template-columns: repeat(3, 1fr); }
    .stat { display: flex; flex-direction: column-reverse; align-items: center; text-align: center; gap: 6px; padding: 8px 16px; }
    .stat + .stat { border-inline-start: 1px solid var(--border); }
    .stats-band.tone-dark .stat + .stat { border-color: rgba(255,255,255,.15); }
    .stat dd { margin: 0; font-size: clamp(36px, 5vw, 56px); line-height: 1; letter-spacing: -.01em; }
    .stat dt { font-size: 12px; letter-spacing: .14em; text-transform: uppercase; color: var(--ink-muted); }
    @media (max-width: 720px) {
        .stats, .stats.cols-3 { grid-template-columns: repeat(2, 1fr); row-gap: 28px; }
        .stat:nth-child(odd) { border-inline-start: 0; }
    }
</style>
@endpush
@endonce
@endif
