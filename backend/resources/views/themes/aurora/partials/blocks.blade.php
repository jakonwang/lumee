{{--
    Renders a list of blocks (home page, a page template or a campaign page). Each block can be
    limited to computers or phones (its "visibility" setting); the wrapper has display: contents,
    so it doesn't change the layout.
    Block style (ThemeService::SECTION_STYLE_FIELDS): a colour scheme, top / bottom spacing and width become
    classes on the wrapper, styled by ThemeContext::styleCss(); the CSS variables they set still reach the
    block. Values at their default add no class, so older designs render exactly as before.
--}}
@foreach ($blocks as $section)
    @php
        $bs = $section['settings'];
        $blkClass = 'blk vis-'.($bs['visibility'] ?? 'all');
        if (in_array($bs['color_scheme'] ?? null, ['s1', 's2', 's3', 's4'], true)) {
            $blkClass .= ' scheme-'.$bs['color_scheme'];
        }
        foreach (['padding_top' => 'pt', 'padding_bottom' => 'pb'] as $padKey => $padClass) {
            if (in_array((string) ($bs[$padKey] ?? ''), ['0', 's', 'm', 'l', 'xl'], true)) {
                $blkClass .= " $padClass-".$bs[$padKey];
            }
        }
        if (($bs['width'] ?? null) === 'full') {
            $blkClass .= ' w-full';
        }
    @endphp
    <div class="{{ $blkClass }}">
        @includeIf($theme->view('sections.'.$section['type']), ['section' => $section, 's' => $section['settings']])
    </div>
@endforeach
