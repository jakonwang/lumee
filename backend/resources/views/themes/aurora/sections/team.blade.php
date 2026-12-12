{{-- Team: the people behind the brand (photo or initials, name, role, a line about them). --}}
@php
    $members = collect($section['blocks'] ?? [])->filter(fn ($b) => trim((string) ($b['settings']['name'] ?? '')) !== '')->values();
    $initials = fn (string $name) => collect(preg_split('/\s+/u', trim($name)))->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode('');
@endphp
@if ($members->isNotEmpty())
<section class="section team" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        @if ($s['eyebrow'] || $s['heading'] || $s['text'])
            <div class="section-head" data-reveal>
                @if ($s['eyebrow'])<div class="eyebrow"{!! $theme->editable('eyebrow') !!}>{{ $s['eyebrow'] }}</div>@endif
                @if ($s['heading'])<h2 class="display"{!! $theme->editable('heading') !!}>{{ $s['heading'] }}</h2>@endif
                @if ($s['text'])<p class="team-text"{!! $theme->editable('text', true) !!}>{{ $s['text'] }}</p>@endif
            </div>
        @endif
        <ul class="team-grid n-{{ min(4, $members->count()) }}" role="list">
            @foreach ($members as $b)
                @php($img = $theme->image($b['settings']['image'] ?? null))
                <li class="team-card" data-block-id="{{ $b['id'] }}" data-reveal>
                    <div class="team-photo">
                        @if ($img)
                            <img {{ \App\Media\Img::attrs($img, 'card') }} alt="{{ $theme->imageAlt($b['settings']['image'], $b['settings']['name']) }}" @if ($focal = $theme->focalStyle($b['settings']['image'])) style="{{ $focal }}" @endif loading="lazy">
                        @else
                            <span class="display" aria-hidden="true">{{ $initials($b['settings']['name']) }}</span>
                        @endif
                    </div>
                    <div class="team-name">{{ $b['settings']['name'] }}</div>
                    @if (! empty($b['settings']['role']))<div class="team-role">{{ $b['settings']['role'] }}</div>@endif
                    @if (! empty($b['settings']['bio']))<p class="team-bio">{{ $b['settings']['bio'] }}</p>@endif
                </li>
            @endforeach
        </ul>
    </div>
</section>
@once
@push('head')
<style>
    .team-text { max-width: 60ch; margin: 14px auto 0; color: var(--ink-muted); line-height: 1.7; }
    .team-grid { list-style: none; margin: 0 auto; padding: 0; display: grid; gap: 36px 28px; grid-template-columns: repeat(4, minmax(0, 1fr)); }
    .team-grid.n-1 { grid-template-columns: minmax(0, 280px); justify-content: center; }
    .team-grid.n-2 { grid-template-columns: repeat(2, minmax(0, 280px)); justify-content: center; }
    .team-grid.n-3 { grid-template-columns: repeat(3, minmax(0, 1fr)); max-width: 960px; }
    .team-card { text-align: center; }
    .team-photo { aspect-ratio: 4 / 5; border-radius: var(--radius-card); overflow: hidden; background: var(--surface-muted); display: grid; place-items: center; margin-bottom: 16px; }
    .team-photo img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .team-photo span { font-size: 44px; color: var(--ink-muted); letter-spacing: .04em; }
    .team-name { font-weight: 600; font-size: 16px; }
    .team-role { margin-top: 4px; font-size: 12px; letter-spacing: .12em; text-transform: uppercase; color: var(--ink-muted); }
    .team-bio { margin: 10px 0 0; font-size: 14px; line-height: 1.65; color: var(--ink-muted); }
    @media (max-width: 860px) { .team-grid, .team-grid.n-3 { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 28px 16px; } }
</style>
@endpush
@endonce
@endif
