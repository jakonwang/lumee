{{-- Comparison table: the store against "others", row by row. A cell that says yes / no is drawn as a tick / cross. --}}
@php
    $rows = collect($section['blocks'] ?? [])->filter(fn ($b) => trim((string) ($b['settings']['feature'] ?? '')) !== '')->values();
    $cell = function (string $v) {
        $k = strtolower(trim($v));

        return in_array($k, ['yes', 'y', '✓', 'true'], true) ? 'yes' : (in_array($k, ['no', 'n', '✗', 'x', 'false', ''], true) ? 'no' : null);
    };
    $ours = trim((string) ($s['ours_label'] ?? '')) ?: $theme->store->name;
@endphp
@if ($rows->isNotEmpty())
<section class="section cmp-table" data-section-id="{{ $section['id'] }}">
    <div class="wrap">
        @if ($s['eyebrow'] || $s['heading'])
            <div class="section-head" data-reveal>
                @if ($s['eyebrow'])<div class="eyebrow"{!! $theme->editable('eyebrow') !!}>{{ $s['eyebrow'] }}</div>@endif
                @if ($s['heading'])<h2 class="display"{!! $theme->editable('heading') !!}>{{ $s['heading'] }}</h2>@endif
            </div>
        @endif
        <div class="ct-scroll" data-reveal>
            <table class="ct">
                <thead>
                    <tr>
                        <td></td>
                        <th scope="col" class="ct-ours">{{ $ours }}</th>
                        <th scope="col">{{ $s['theirs_label'] }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $b)
                        <tr data-block-id="{{ $b['id'] }}">
                            <th scope="row">{{ $b['settings']['feature'] }}</th>
                            @foreach (['ours', 'theirs'] as $col)
                                @php($v = (string) ($b['settings'][$col] ?? ''))
                                <td @class(['ct-ours' => $col === 'ours'])>
                                    @if ($cell($v) === 'yes')
                                        <span class="ct-mark ct-yes" role="img" aria-label="{{ __('Yes') }}">✓</span>
                                    @elseif ($cell($v) === 'no')
                                        <span class="ct-mark ct-no" role="img" aria-label="{{ __('No') }}">✕</span>
                                    @else
                                        {{ $v }}
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</section>
@once
@push('head')
<style>
    .ct-scroll { max-width: 820px; margin-inline: auto; overflow-x: auto; }
    .ct { width: 100%; border-collapse: separate; border-spacing: 0; font-size: 15px; }
    .ct th, .ct td { padding: 16px 18px; text-align: center; border-bottom: 1px solid var(--border); }
    .ct tbody th { text-align: start; font-weight: 500; }
    .ct thead th { font-size: 12px; letter-spacing: .12em; text-transform: uppercase; color: var(--ink-muted); font-weight: 600; }
    .ct thead td { border-bottom: 0; }
    .ct .ct-ours { background: color-mix(in srgb, var(--rose-gold-500) 10%, transparent); font-weight: 600; }
    .ct thead .ct-ours { color: var(--ink); border-radius: var(--radius-card) var(--radius-card) 0 0; }
    .ct tbody tr:last-child :is(th, td) { border-bottom: 0; }
    .ct-mark { display: inline-grid; place-items: center; width: 26px; height: 26px; border-radius: 50%; font-size: 13px; line-height: 1; }
    .ct-yes { background: var(--ink); color: var(--ivory, #fff); }
    .ct-no { color: var(--ink-muted); border: 1px solid var(--border); }
    @media (max-width: 560px) { .ct { font-size: 13.5px; } .ct th, .ct td { padding: 12px 10px; } }
</style>
@endpush
@endonce
@endif
