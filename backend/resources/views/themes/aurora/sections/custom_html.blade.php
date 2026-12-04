{{-- Custom HTML: the merchant's own markup, already cleaned by App\Support\SafeHtml (strict allowlist) when saved and read.
    The styles are pushed even while the block is empty, so the editor's single-section refresh can fill it in. --}}
@once
@push('head')
<style>
    .custom-html { padding-block: 40px; }
    .custom-html img, .custom-html iframe { max-width: 100%; height: auto; }
    .custom-html iframe { aspect-ratio: 16 / 9; width: 100%; border: 0; }
    .custom-html table { border-collapse: collapse; width: 100%; }
    .custom-html th, .custom-html td { padding: 8px 10px; border-bottom: 1px solid var(--border); text-align: start; }
</style>
@endpush
@endonce
@if (trim((string) ($s['html'] ?? '')) !== '')
<div class="wrap custom-html" data-section-id="{{ $section['id'] }}">{!! $s['html'] !!}</div>
@endif
