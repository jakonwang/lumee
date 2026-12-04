{{-- Newsletter signup in the footer (theme settings › footer); same endpoint and spam trap as the newsletter block --}}
<div class="foot-nl" id="footer-newsletter">
    @if ($theme->setting('footer.newsletter_heading'))<h2>{{ $theme->setting('footer.newsletter_heading') }}</h2>@endif
    @if ($theme->setting('footer.newsletter_text'))<p>{{ $theme->setting('footer.newsletter_text') }}</p>@endif
    @if (session('newsletter_status'))
        <p class="nl-done" role="status">{{ session('newsletter_status') }}</p>
    @else
        <form method="post" action="/newsletter#footer-newsletter">
            @csrf
            <input type="hidden" name="source" value="form">
            <input type="text" name="website" tabindex="-1" autocomplete="off" class="nl-hp" aria-hidden="true" style="position:absolute;inset-inline-start:-9999px;width:1px;height:1px;opacity:0">
            <input class="field" type="email" name="email" required placeholder="{{ __('Email') }}" autocomplete="email" aria-label="{{ __('Email') }}">
            <button class="btn" type="submit">{{ __('Subscribe') }}</button>
        </form>
    @endif
</div>
