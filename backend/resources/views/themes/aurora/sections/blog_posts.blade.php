{{-- The latest blog posts as cards. Nothing is shown while the store has no published post. --}}
@php
    $posts = \App\Models\BlogPost::live()->orderByDesc('published_at')->orderByDesc('id')->limit(max(2, min(6, (int) ($s['limit'] ?? 3))))->get();
@endphp
@if ($posts->isNotEmpty())
<section class="section blog-posts" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        @if ($s['eyebrow'] || $s['heading'])
            <div class="section-head" data-reveal>
                @if ($s['eyebrow'])<div class="eyebrow"{!! $theme->editable('eyebrow') !!}>{{ $s['eyebrow'] }}</div>@endif
                @if ($s['heading'])<h2 class="display"{!! $theme->editable('heading') !!}>{{ $s['heading'] }}</h2>@endif
            </div>
        @endif
        <div class="bp-grid n-{{ min(3, $posts->count()) }}">
            @foreach ($posts as $post)
                <a class="bp-card" href="/blog/{{ $post->handle }}" data-reveal>
                    <div class="bp-cover">
                        @if ($post->cover_image)<img {{ \App\Media\Img::attrs($post->cover_image, 'card') }} alt="" loading="lazy">@endif
                    </div>
                    @if ($post->published_at)<div class="bp-meta">{{ $post->published_at->translatedFormat('j M Y') }}</div>@endif
                    <h3 class="display">{{ $post->title }}</h3>
                    @if ($s['show_excerpt'] ?? true)<p>{{ $post->summary(120) }}</p>@endif
                </a>
            @endforeach
        </div>
        @if ($s['button_label'])
            <div class="bp-more"><a class="btn btn-ghost" href="/blog"{!! $theme->editable('button_label') !!}>{{ $s['button_label'] }}</a></div>
        @endif
    </div>
</section>
@once
@push('head')
<style>
    .bp-grid { display: grid; gap: 40px 28px; grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .bp-grid.n-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); max-width: 860px; margin-inline: auto; }
    .bp-card { display: block; color: inherit; text-decoration: none; }
    .bp-cover { aspect-ratio: 4 / 3; border-radius: var(--radius-card); background: var(--surface-muted); overflow: hidden; margin-bottom: 16px; }
    .bp-cover img { width: 100%; height: 100%; object-fit: cover; display: block; transition: transform .4s; }
    .bp-card:hover .bp-cover img { transform: scale(1.03); }
    .bp-meta { font-size: 12px; letter-spacing: .1em; text-transform: uppercase; color: var(--ink-muted); }
    .bp-card h3 { font-size: 22px; line-height: 1.25; margin: 8px 0; }
    .bp-card p { margin: 0; color: var(--ink-muted); line-height: 1.65; font-size: 14.5px; }
    .bp-more { text-align: center; margin-top: 40px; }
    @media (max-width: 860px) { .bp-grid, .bp-grid.n-2 { grid-template-columns: 1fr; gap: 32px; } }
</style>
@endpush
@endonce
@endif
