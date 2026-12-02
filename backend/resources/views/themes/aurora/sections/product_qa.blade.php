{{-- Product page › questions & answers (App\Catalog\ProductQuestions): published Q&A with search, "ask a question" form, FAQPage structured data --}}
@php
    $qaSvc = app(\App\Catalog\ProductQuestions::class);
    $qaItems = $qaSvc->published($product);
    $qaLimit = (int) ($s['limit'] ?? 5);
    $qaErrs = $errors->getBag('question');
    $qaCustomer = \App\Customers\CustomerSession::user();
    $qaLd = $qaSvc->structured($qaItems);
@endphp
@if ($qaLd)
@push('head')
<script type="application/ld+json">{!! json_encode($qaLd, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
@endpush
@endif
<section class="wrap qa" id="qa" data-section-id="{{ $section['id'] }}" aria-labelledby="qa-h">
    <div class="qa-head">
        <div>
            <h2 class="display" id="qa-h">{{ $s['heading'] ?: __('Questions & answers') }}</h2>
            <p class="qa-sub">{{ $qaItems->isEmpty() ? __('Have a question about this product? Ask us — we answer every question.') : trans_choice(':count answered question|:count answered questions', $qaItems->count(), ['count' => $qaItems->count()]) }}</p>
        </div>
        @if (($s['show_search'] ?? true) && $qaItems->count() > 5)
            <input type="search" class="field qa-search" id="qa-search" placeholder="{{ __('Search questions') }}" aria-label="{{ __('Search questions') }}">
        @endif
    </div>

    @if (session('qa_status'))
        <div class="flash" role="status">{{ session('qa_status') }}</div>
    @endif

    @if ($qaItems->isNotEmpty())
        <ul class="qa-list" id="qa-list" data-handle="{{ $product->handle }}">
            @foreach ($qaItems as $q)
                <li class="qa-item" @if ($loop->index >= $qaLimit) hidden data-more @endif>
                    <div class="qa-q"><span class="qa-mark" aria-hidden="true">Q</span><div><strong>{{ $q->question }}</strong><span class="qa-meta">{{ $q->displayName() }} · {{ $q->created_at->locale(app()->getLocale())->isoFormat('ll') }}</span></div></div>
                    <div class="qa-a"><span class="qa-mark" aria-hidden="true">A</span><div><p>{{ $q->answer }}</p>
                        <span class="qa-meta">{{ __('Answered by :store', ['store' => $store->name]) }}
                            · <button type="button" class="qa-helpful" data-id="{{ $q->id }}" data-done="{{ __('Thanks for your feedback') }}">{{ __('Helpful') }}@if ($q->helpful) ({{ $q->helpful }})@endif</button></span>
                    </div></div>
                </li>
            @endforeach
        </ul>
        <p class="qa-none" id="qa-none" hidden>{{ __('No questions match your search.') }}</p>
        @if ($qaItems->count() > $qaLimit)
            <button type="button" class="btn btn-ghost qa-more" id="qa-more">{{ __('Show all :count questions', ['count' => $qaItems->count()]) }}</button>
        @endif
        <form id="qa-vote" method="post" hidden>@csrf</form>
    @endif

    @if ($s['show_form'] ?? true)
        <details class="qa-ask" @if ($qaErrs->isNotEmpty()) open @endif>
            <summary class="btn btn-outline">{{ __('Ask a question') }}</summary>
            <form method="post" action="/products/{{ $product->handle }}/questions" class="qa-form" novalidate>
                @csrf
                <label>{{ __('Your question') }}<textarea class="field" name="question" rows="3" maxlength="1000" required>{{ old('question') }}</textarea></label>
                @if ($qaErrs->has('question'))<p class="rv-error">{{ $qaErrs->first('question') }}</p>@endif
                <div class="qa-row">
                    <label>{{ __('Name') }}<input class="field" name="name" value="{{ old('name', $qaCustomer?->fullName() ?? '') }}" maxlength="80" required autocomplete="name"></label>
                    <label>{{ __('Email') }} <span class="qa-muted">({{ __('optional — we’ll email you the answer') }})</span><input class="field" type="email" name="email" value="{{ old('email', $qaCustomer?->email ?? '') }}" maxlength="255" autocomplete="email"></label>
                </div>
                @foreach (['name', 'email'] as $f)
                    @if ($qaErrs->has($f))<p class="rv-error">{{ $qaErrs->first($f) }}</p>@endif
                @endforeach
                <input type="text" name="website" value="" tabindex="-1" autocomplete="off" class="qa-hp" aria-hidden="true">
                <p class="qa-muted">{{ __('Questions appear on this page once we’ve answered them. Your email is never shown.') }}</p>
                <button class="btn" type="submit">{{ __('Submit question') }}</button>
            </form>
        </details>
    @endif
</section>
@once
@push('head')
<style>
    .qa { padding-block: 48px; border-top: 1px solid var(--border); }
    .qa-head { display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; flex-wrap: wrap; margin-bottom: 20px; }
    .qa-head h2 { font-size: clamp(26px, 3.2vw, 34px); margin: 0 0 6px; }
    .qa-sub, .qa-muted { color: var(--ink-muted); font-size: 14px; margin: 0; }
    .qa-search { max-width: 280px; }
    .qa-list { list-style: none; margin: 0 0 20px; padding: 0; display: grid; }
    .qa-item { padding: 18px 0; border-bottom: 1px solid var(--border); display: grid; gap: 10px; }
    .qa-q, .qa-a { display: grid; grid-template-columns: 28px 1fr; gap: 10px; align-items: start; }
    .qa-mark { width: 24px; height: 24px; border-radius: 50%; display: grid; place-items: center; font-size: 12px; font-weight: 700; border: 1px solid var(--border); }
    .qa-a .qa-mark { background: var(--rose-gold-50, var(--surface-muted)); color: var(--rose-gold-700); border-color: transparent; }
    .qa-q strong { font-weight: 600; display: block; }
    .qa-a p { margin: 0 0 4px; line-height: 1.7; white-space: pre-line; }
    .qa-meta { display: block; font-size: 12px; color: var(--ink-muted); margin-top: 2px; }
    .qa-helpful { border: 0; background: none; padding: 0; color: inherit; font: inherit; text-decoration: underline; cursor: pointer; }
    .qa-helpful[disabled] { text-decoration: none; cursor: default; }
    .qa-more { margin-bottom: 16px; }
    .qa-ask summary { list-style: none; display: inline-flex; cursor: pointer; }
    .qa-ask summary::-webkit-details-marker { display: none; }
    .qa-form { display: grid; gap: 12px; max-width: 640px; margin-top: 16px; }
    .qa-form label { display: grid; gap: 6px; font-size: 14px; }
    .qa-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
    .qa-hp { position: absolute; left: -9999px; width: 1px; height: 1px; opacity: 0; }
    @media (max-width: 640px) { .qa-row { grid-template-columns: 1fr; } .qa-search { max-width: none; width: 100%; } }
</style>
@endpush
@push('scripts')
<script>
(function () {
    const list = document.getElementById('qa-list');
    if (!list) return;
    const items = Array.from(list.children), more = document.getElementById('qa-more'), none = document.getElementById('qa-none');
    if (more) more.addEventListener('click', () => { items.forEach((li) => { li.hidden = false; delete li.dataset.more; }); more.remove(); });
    const search = document.getElementById('qa-search');
    if (search) search.addEventListener('input', () => {
        const q = search.value.trim().toLowerCase();
        let shown = 0;
        items.forEach((li) => {
            const hit = !q || li.textContent.toLowerCase().includes(q);
            li.hidden = q ? !hit : li.dataset.more !== undefined;
            if (hit) shown++;
        });
        if (more) more.hidden = !!q;
        if (none) none.hidden = shown > 0;
    });
    // "Helpful": once per answer in this browser
    const form = document.getElementById('qa-vote');
    let voted = [];
    try { voted = JSON.parse(localStorage.getItem('lumee_qa_votes') || '[]'); } catch (e) {}
    list.querySelectorAll('.qa-helpful').forEach((b) => {
        if (voted.includes(Number(b.dataset.id))) b.disabled = true;
        b.addEventListener('click', () => {
            b.disabled = true;
            fetch('/products/' + encodeURIComponent(list.dataset.handle) + '/questions/' + b.dataset.id + '/helpful', { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' } })
                .then((r) => r.ok ? r.json() : null).then((d) => { if (d) b.textContent = b.dataset.done + ' (' + d.helpful + ')'; });
            try { voted.push(Number(b.dataset.id)); localStorage.setItem('lumee_qa_votes', JSON.stringify(voted.slice(-200))); } catch (e) {}
        });
    });
})();
</script>
@endpush
@endonce
