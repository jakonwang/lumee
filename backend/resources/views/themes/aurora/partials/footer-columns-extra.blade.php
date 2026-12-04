{{--
    Footer region blocks (theme editor › footer): text columns (rich text, cleaned by App\Support\SafeHtml) and picture
    columns, after the menu columns (footer layout "columns") or in a row under the links (centred footer).
    $footBlocks = $theme->region('footer'); $footColumns = the layout is "columns".
--}}
@foreach ($footBlocks as $fb)
    @php($fs = $fb['settings'] ?? [])
    @if ($fb['type'] === 'text' && (trim((string) ($fs['heading'] ?? '')) !== '' || trim(strip_tags((string) ($fs['text'] ?? ''))) !== ''))
        @if ($footColumns)
            <details class="fcol fcol-extra" data-block-id="{{ $fb['id'] }}" open>
                <summary>{{ $fs['heading'] ?? '' }}</summary>
                <div class="fx-text">{!! $fs['text'] ?? '' !!}</div>
            </details>
        @else
            <div class="fx-col" data-block-id="{{ $fb['id'] }}">
                @if (($fs['heading'] ?? '') !== '')<div class="fx-h">{{ $fs['heading'] }}</div>@endif
                <div class="fx-text">{!! $fs['text'] ?? '' !!}</div>
            </div>
        @endif
    @elseif ($fb['type'] === 'image' && ($fxImg = $theme->image($fs['image'] ?? null)))
        @php($fxTag = ($fs['link'] ?? '') !== '' ? 'a' : 'div')
        <div class="{{ $footColumns ? 'fcol' : 'fx-col' }} fcol-img" data-block-id="{{ $fb['id'] }}">
            <{{ $fxTag }} class="fx-img" @if (($fs['link'] ?? '') !== '') href="{{ $fs['link'] }}" @endif>
                <img {{ \App\Media\Img::attrs($fxImg, 'thumb') }} alt="{{ $theme->imageAlt($fs['image'] ?? null, (string) ($fs['caption'] ?? '')) }}" @if ($focal = $theme->focalStyle($fs['image'] ?? null)) style="{{ $focal }}" @endif loading="lazy">
                @if (($fs['caption'] ?? '') !== '')<span class="fx-cap">{{ $fs['caption'] }}</span>@endif
            </{{ $fxTag }}>
        </div>
    @endif
@endforeach
@once
<style>
    .fx-text { line-height: 1.7; }
    .fx-text > :first-child { margin-top: 0; } .fx-text > :last-child { margin-bottom: 0; }
    .fx-text a { text-decoration: underline; text-underline-offset: 3px; }
    .fx-img { display: grid; gap: 8px; }
    .fx-img img { width: 100%; max-width: 260px; aspect-ratio: 4 / 3; object-fit: cover; border-radius: var(--radius-card); display: block; }
    .fx-cap { font-size: 12px; letter-spacing: .12em; text-transform: uppercase; color: var(--footer-heading, var(--ink)); }
    .footer-extra { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 260px)); justify-content: center; gap: 24px 40px; width: 100%; text-align: center; }
    .footer-extra .fx-h { margin-bottom: 10px; font-size: 11px; letter-spacing: .2em; text-transform: uppercase; font-weight: 600; color: var(--footer-heading, var(--ink)); }
    .footer-extra .fx-img img { margin-inline: auto; }
    @media (max-width: 720px) { .fcol-img { padding: 16px 0; } }
</style>
@endonce
