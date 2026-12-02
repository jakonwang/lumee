{{-- Product page › details & specifications: highlights, grouped spec table, materials & care, certification badges, public downloads. See App\Catalog\ProductSpecs. --}}
@php
    $specSvc = app(\App\Catalog\ProductSpecs::class);
    $specGroups = $specSvc->groupedFor($product);
    $specHighlights = ($s['show_highlights'] ?? true) ? $specSvc->highlights($product) : [];
    $specMaterials = ($s['show_materials'] ?? true) ? trim((string) $product->materials) : '';
    $specCare = ($s['show_materials'] ?? true) ? trim((string) $product->care) : '';
    $specCerts = ($s['show_certifications'] ?? true) ? $specSvc->certifications($product) : [];
    $specFiles = ($s['show_downloads'] ?? true) ? \App\Models\ProductFile::where('product_id', $product->id)->where('public', true)->orderBy('id')->get(['id', 'filename', 'label', 'size']) : collect();
    $specAny = $specGroups || $specHighlights || $specMaterials !== '' || $specCare !== '' || $specCerts || $specFiles->isNotEmpty();
    $specSize = fn (int $b) => $b >= 1048576 ? round($b / 1048576, 1).' MB' : max(1, (int) round($b / 1024)).' KB';
@endphp
@if ($specAny)
<section class="wrap specs" id="specs" data-section-id="{{ $section['id'] }}" aria-labelledby="specs-h">
    <div class="specs-head">
        <div class="eyebrow">{{ $product->product_type ?: __('Specifications') }}</div>
        <h2 class="display" id="specs-h">{{ $s['heading'] ?: __('Details & specifications') }}</h2>
        @if ($s['show_compare'] ?? true)
            <button type="button" class="cmp-toggle" data-compare="{{ $product->id }}" aria-pressed="false">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M8 3v18M16 3v18M3 8h5M16 16h5"/></svg>
                <span data-on="{{ __('Added to compare') }}" data-off="{{ __('Add to compare') }}">{{ __('Add to compare') }}</span>
            </button>
        @endif
    </div>

    <div class="specs-body">
        @if ($specHighlights)
            <ul class="specs-hl">
                @foreach ($specHighlights as $h)
                    <li><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg><span>{{ $h }}</span></li>
                @endforeach
            </ul>
        @endif

        @if ($specGroups)
            <div class="specs-table">
                @foreach ($specGroups as $g)
                    <table>
                        <caption>{{ $g['group'] }}</caption>
                        <tbody>
                            @foreach ($g['rows'] as $r)
                                <tr><th scope="row">{{ $r['name'] }}</th><td>{{ $r['value'] }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                @endforeach
            </div>
        @endif
    </div>

    @if ($specMaterials !== '' || $specCare !== '')
        <div class="specs-cards">
            @if ($specMaterials !== '')
                <div class="specs-card"><h3>{{ __('Materials') }}</h3><p>{{ $specMaterials }}</p></div>
            @endif
            @if ($specCare !== '')
                <div class="specs-card"><h3>{{ __('Care') }}</h3><p>{{ $specCare }}</p></div>
            @endif
        </div>
    @endif

    @if ($specCerts)
        <div class="specs-certs" aria-label="{{ __('Certifications') }}">
            <h3>{{ __('Certifications') }}</h3>
            <ul>
                @foreach ($specCerts as $c)
                    <li class="cert" title="{{ $c['label'] }}">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                            @if ($c['known'])<path d="M12 2.8l7 2.7v5.6c0 4.6-2.9 8.4-7 10.1-4.1-1.7-7-5.5-7-10.1V5.5l7-2.7z"/><path d="M8.6 12.2l2.4 2.4 4.6-4.8"/>@else<circle cx="12" cy="12" r="8.5"/><path d="M8.6 12.2l2.4 2.4 4.6-4.8"/>@endif
                        </svg>
                        <span>{{ $c['label'] }}</span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($specFiles->isNotEmpty())
        <div class="specs-files">
            <h3>{{ __('Downloads') }}</h3>
            <ul>
                @foreach ($specFiles as $f)
                    <li>
                        <a href="/products/{{ $product->handle }}/files/{{ $f->id }}" rel="nofollow">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M12 3v12m0 0l-4.5-4.5M12 15l4.5-4.5M4 17v3h16v-3"/></svg>
                            <span>{{ $f->label ?: $f->filename }}</span>
                            <em>{{ strtoupper(pathinfo($f->filename, PATHINFO_EXTENSION)) }} · {{ $specSize((int) $f->size) }}</em>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</section>
@if ($s['show_compare'] ?? true)
    @include($theme->view('partials.compare-tray'))
@endif
@once
@push('head')
<style>
    .specs { padding-block: 48px; border-top: 1px solid var(--border); }
    .specs-head { display: flex; flex-wrap: wrap; align-items: end; gap: 8px 24px; margin-bottom: 28px; }
    .specs-head .eyebrow { flex-basis: 100%; }
    .specs-head h2 { font-size: clamp(26px, 3vw, 34px); margin: 0; flex: 1; }
    .cmp-toggle { display: inline-flex; align-items: center; gap: 8px; padding: 8px 16px; border: 1px solid var(--border); border-radius: 999px; background: transparent; color: inherit; font: inherit; font-size: 13px; cursor: pointer; }
    .cmp-toggle[aria-pressed="true"] { border-color: var(--ink); background: var(--ink); color: var(--bg, #fff); }
    .specs-body { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.4fr); gap: 48px; align-items: start; }
    .specs-body:has(> :only-child) { grid-template-columns: 1fr; }
    .specs-hl { list-style: none; margin: 0; padding: 0; display: grid; gap: 14px; }
    .specs-hl li { display: flex; gap: 12px; line-height: 1.6; }
    .specs-hl svg { flex: none; margin-top: 3px; color: var(--rose-gold-600, var(--rose-gold-500, currentColor)); }
    .specs-table { display: grid; gap: 24px; }
    .specs-table table { width: 100%; border-collapse: collapse; font-size: 14px; }
    .specs-table caption { text-align: start; font-size: 12px; letter-spacing: .14em; text-transform: uppercase; color: var(--ink-muted); padding-bottom: 8px; }
    .specs-table th, .specs-table td { text-align: start; padding: 11px 0; border-bottom: 1px solid var(--border); vertical-align: top; }
    .specs-table th { width: 42%; font-weight: 500; color: var(--ink-muted); padding-inline-end: 16px; }
    .specs-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 16px; margin-top: 36px; }
    .specs-card { padding: 20px 22px; border: 1px solid var(--border); border-radius: var(--radius-card, 12px); }
    .specs-card h3, .specs-certs h3, .specs-files h3 { font-size: 13px; letter-spacing: .12em; text-transform: uppercase; margin: 0 0 10px; font-weight: 600; }
    .specs-card p { margin: 0; color: var(--ink-muted); line-height: 1.75; white-space: pre-line; }
    .specs-certs, .specs-files { margin-top: 36px; }
    .specs-certs ul { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 10px; }
    .cert { display: inline-flex; align-items: center; gap: 8px; padding: 8px 14px 8px 10px; border: 1px solid var(--border); border-radius: 10px; font-size: 13px; font-weight: 600; letter-spacing: .04em; }
    .specs-files ul { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 10px; }
    .specs-files a { display: flex; align-items: center; gap: 10px; padding: 12px 16px; border: 1px solid var(--border); border-radius: 10px; text-decoration: none; color: inherit; transition: border-color .2s; }
    .specs-files a:hover { border-color: var(--ink); }
    .specs-files em { margin-inline-start: auto; font-style: normal; font-size: 12px; color: var(--ink-muted); white-space: nowrap; }
    @media (max-width: 860px) { .specs { padding-block: 32px; } .specs-body { grid-template-columns: 1fr; gap: 28px; } }
</style>
@endpush
@endonce
@endif
