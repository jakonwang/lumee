{{-- Certification marks: the union of the certifications on products on sale here (App\Catalog\ProductSpecs) and/or a manual list --}}
@php
    $certs = app(\App\Themes\SectionData::class)->certifications($s['source'] ?? 'products', (string) ($s['manual'] ?? ''));
@endphp
@if ($certs)
<section class="cert-bar" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        @if ($s['heading'])<div class="eyebrow cert-h">{{ $s['heading'] }}</div>@endif
        <ul class="cert-list">
            @foreach ($certs as $c)
                <li class="cert"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M12 3l7 3v6c0 4.2-3 7.6-7 9-4-1.4-7-4.8-7-9V6z"/><path d="M8.8 12.2l2.2 2.2 4.4-4.6"/></svg>{{ $c }}</li>
            @endforeach
        </ul>
        @if ($s['note'])<p class="cert-note">{{ $s['note'] }}</p>@endif
    </div>
</section>
@once
@push('head')
<style>
    .cert-bar { border-block: 1px solid var(--border); padding-block: 26px; }
    .cert-h { text-align: center; margin-bottom: 14px; }
    .cert-list { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; justify-content: center; gap: 10px 14px; }
    .cert { display: inline-flex; align-items: center; gap: 8px; padding: 8px 16px; border: 1px solid var(--border); border-radius: 999px; font-size: 13px; letter-spacing: .06em; font-weight: 600; }
    .cert svg { color: var(--rose-gold-500); }
    .cert-note { text-align: center; color: var(--ink-muted); font-size: 13px; margin: 14px 0 0; }
</style>
@endpush
@endonce
@endif
