{{-- Product comparison: [data-compare="{id}"] checkboxes / buttons keep up to 4 products in this browser (localStorage) and a tray links to /compare. --}}
@once
<div class="cmp-tray" id="cmp-tray" hidden role="region" aria-label="{{ __('Compare products') }}">
    <span class="cmp-tray-n" id="cmp-tray-n" data-text="{{ __(':count of :max selected to compare', ['count' => '__N__', 'max' => \App\Http\Controllers\Storefront\ProductSpecsController::MAX_COMPARE]) }}"></span>
    <button type="button" class="cmp-tray-clear" id="cmp-tray-clear">{{ __('Clear') }}</button>
    <a class="btn" id="cmp-tray-go" href="{{ route('store.compare', [], false) }}">{{ __('Compare now') }}</a>
</div>
@push('head')
<style>
    .cmp-tray { position: fixed; z-index: 60; inset-inline: 0; bottom: 18px; margin-inline: auto; width: max-content; max-width: calc(100% - 32px); display: flex; align-items: center; gap: 14px; padding: 10px 10px 10px 20px; border-radius: 999px; background: var(--surface, #fff); color: var(--ink); box-shadow: 0 10px 34px rgba(0,0,0,.16); border: 1px solid var(--border); font-size: 14px; }
    .cmp-tray[hidden] { display: none; }
    .cmp-tray .btn { padding: 10px 20px; }
    .cmp-tray-clear { border: 0; background: none; color: var(--ink-muted); font: inherit; font-size: 13px; text-decoration: underline; cursor: pointer; }
</style>
@endpush
@push('scripts')
<script>
    (function () {
        var KEY = 'lumee_compare', MAX = {{ \App\Http\Controllers\Storefront\ProductSpecsController::MAX_COMPARE }};
        var read = function () { try { return JSON.parse(localStorage.getItem(KEY) || '[]').map(Number).filter(Boolean).slice(0, MAX); } catch (e) { return []; } };
        var write = function (ids) { try { localStorage.setItem(KEY, JSON.stringify(ids)); } catch (e) {} };
        var tray = document.getElementById('cmp-tray'), n = document.getElementById('cmp-tray-n'), go = document.getElementById('cmp-tray-go');
        var base = go ? go.getAttribute('href') : '/compare';
        function paint() {
            var ids = read();
            document.querySelectorAll('[data-compare]').forEach(function (el) {
                var on = ids.indexOf(Number(el.dataset.compare)) !== -1;
                if (el.tagName === 'INPUT') { el.checked = on; el.disabled = !on && ids.length >= MAX; }
                else {
                    el.setAttribute('aria-pressed', on ? 'true' : 'false');
                    var label = el.querySelector('[data-on]');
                    if (label) label.textContent = on ? label.dataset.on : label.dataset.off;
                }
            });
            if (!tray) return;
            tray.hidden = ids.length === 0;
            n.textContent = n.dataset.text.replace('__N__', ids.length);
            go.href = base + '?ids=' + ids.join(',');
        }
        function toggle(id, on) {
            var ids = read().filter(function (x) { return x !== id; });
            if (on && ids.length < MAX) ids.push(id);
            write(ids);
            paint();
        }
        document.addEventListener('change', function (e) {
            var el = e.target;
            if (el && el.matches && el.matches('input[data-compare]')) toggle(Number(el.dataset.compare), el.checked);
        });
        document.addEventListener('click', function (e) {
            var el = e.target && e.target.closest ? e.target.closest('button[data-compare]') : null;
            if (el) toggle(Number(el.dataset.compare), el.getAttribute('aria-pressed') !== 'true');
        });
        var clear = document.getElementById('cmp-tray-clear');
        if (clear) clear.addEventListener('click', function () { write([]); paint(); });
        window.addEventListener('storage', function (e) { if (e.key === KEY) paint(); });
        paint();
    })();
</script>
@endpush
@endonce
