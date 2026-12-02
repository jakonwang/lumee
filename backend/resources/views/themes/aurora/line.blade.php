@extends($theme->view('layout'))

@section('title', ($line->seo['title'] ?? null) ?: $line->title.' – '.$store->name)
@section('description', ($line->seo['description'] ?? null) ?: (\App\Support\Seo::text($line->tagline ?: $line->story) ?: $line->title))
@if ($line->heroUrl())
    @section('og_image', $line->heroUrl())
@endif

@push('head')
<style>
    .toolbar { display: flex; justify-content: space-between; align-items: center; gap: 16px; margin-bottom: 24px; font-size: 13px; color: var(--ink-muted); flex-wrap: wrap; }
    .toolbar select { padding: 8px 12px; border-radius: 999px; border: 1px solid var(--border); background: var(--surface); }
    .pager { display: flex; justify-content: center; gap: 8px; margin-top: 48px; }
    .pager a, .pager span { min-width: 40px; padding: 8px 12px; text-align: center; border-radius: 999px; border: 1px solid var(--border); font-size: 14px; }
    .pager .current { background: var(--rose-gold-500); color: var(--on-primary); border-color: var(--rose-gold-500); }
    .pager .disabled { opacity: .4; }
    .line-page { padding-bottom: 72px; }
</style>
@php
    $lineLd = [
        '@context' => 'https://schema.org',
        '@type' => $line->kind === 'brand' ? 'Brand' : 'CollectionPage',
        'name' => $line->title,
        'description' => \App\Support\Seo::text($line->tagline ?: $line->story, 500) ?: null,
        'url' => $store->storefrontUrl().$line->url(),
    ];
    if ($line->logoUrl()) {
        $lineLd['logo'] = str_starts_with($line->logoUrl(), '/') ? $store->storefrontUrl().$line->logoUrl() : $line->logoUrl();
    }
@endphp
<script type="application/ld+json">{!! json_encode(array_filter($lineLd), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
@endpush

@section('content')
    <div class="line-page" @if ($line->accent) style="--line-accent: {{ $line->accent }}" @endif>
        {{-- Blocks of the product line template (theme editor › 产品线页); the product grid is always there --}}
        @include($theme->view('partials.blocks'), ['blocks' => $theme->templateSections('line')])
    </div>
@endsection
