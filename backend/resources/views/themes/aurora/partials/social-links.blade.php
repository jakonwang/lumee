{{-- Footer social links (theme settings › footer). Expects $socials (key => URL, already sanitized) and $icons (key => [name, svg paths]). --}}
@if ($socials)
    <ul class="social" role="list">
        @foreach ($socials as $key => $url)
            <li><a href="{{ $url }}" target="_blank" rel="noopener" aria-label="{{ $icons[$key][0] }}" title="{{ $icons[$key][0] }}">
                <svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true">{!! $icons[$key][1] !!}</svg>
            </a></li>
        @endforeach
    </ul>
@endif
