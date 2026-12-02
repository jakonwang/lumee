@extends($theme->view('layout'))

@section('title', __('Our lines').' – '.$store->name)

@section('content')
    <div class="wrap" style="padding-bottom:72px">
        <div style="text-align:center;padding:56px 0 40px">
            <div class="eyebrow">{{ __('Shop by') }}</div>
            <h1 class="display" style="font-size:clamp(32px,5vw,52px);margin:8px 0 0">{{ __('Our lines') }}</h1>
        </div>
        @if ($lines->isEmpty())
            <p style="text-align:center;color:var(--ink-muted)">{{ __('Product lines are coming soon.') }} <a href="/collections/all" style="text-decoration:underline">{{ __('Browse all products') }}</a>.</p>
        @else
            @include($theme->view('partials.line-grid'), ['lines' => $lines, 'columns' => 3])
            @php($withSeries = $lines->filter(fn ($l) => $l->children->isNotEmpty()))
            @foreach ($withSeries as $l)
                <section style="margin-top:64px">
                    <div class="section-head" style="text-align:start;margin-bottom:24px">
                        <div class="eyebrow">{{ __('Series') }}</div>
                        <h2 class="display"><a href="{{ $l->url() }}">{{ $l->title }}</a></h2>
                    </div>
                    @include($theme->view('partials.line-grid'), ['lines' => $l->children, 'columns' => 4])
                </section>
            @endforeach
        @endif
    </div>
@endsection
