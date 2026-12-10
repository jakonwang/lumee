@extends($theme->view('layout'))

@section('title', ($collection->seo['title'] ?? null) ?: $collection->title.' – '.$store->name)
@section('description', ($collection->seo['description'] ?? null) ?: (\App\Support\Seo::text($collection->description)
    // No text of its own ("All products", a bare collection): name what's in it, so the listing says more than its title
    ?: \App\Support\Seo::text($collection->title.': '.collect($products->items())->take(6)->pluck('title')->implode(', ').'.', 160)))
@if ($products->total() === 0)
    @section('noindex', '1')   {{-- empty collection: nothing to rank --}}
@endif
@push('head')
@php
    // Breadcrumb trail for search results: Home › Collection
    $crumbLd = ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => [
        ['@type' => 'ListItem', 'position' => 1, 'name' => $store->name, 'item' => \App\Markets\Storefront::canonical($store, '/')],
        ['@type' => 'ListItem', 'position' => 2, 'name' => $collection->title, 'item' => \App\Markets\Storefront::canonical($store, '/collections/'.$collection->handle)],
    ]];
@endphp
<script type="application/ld+json">{!! json_encode($crumbLd, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
@endpush
@if (method_exists($collection, 'imageUrl') && $collection->exists && $collection->imageUrl())
    @section('og_image', $collection->imageUrl())
@endif

@push('head')
<style>
    .coll-head { text-align: center; padding: 56px 0 32px; }
    .coll-head h1 { font-size: clamp(32px, 5vw, 52px); margin: 8px 0 12px; }
    .coll-head p { color: var(--ink-muted); max-width: 640px; margin: 0 auto; line-height: 1.7; white-space: pre-line; }
    .toolbar { display: flex; justify-content: space-between; align-items: center; gap: 16px; margin-bottom: 24px; font-size: 13px; color: var(--ink-muted); flex-wrap: wrap; }
    .toolbar select { padding: 8px 12px; border-radius: 999px; border: 1px solid var(--border); background: var(--surface); }
</style>
@endpush

@section('content')
    {{-- Blocks of the collection page template (theme editor › 分类页); the product grid is always there --}}
    @include($theme->view('partials.blocks'), ['blocks' => $theme->templateSections('collection', data_get($collection, 'template_suffix'))])
@endsection
