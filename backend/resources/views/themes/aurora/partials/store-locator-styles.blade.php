@once
<style>
    .sl-page { padding-bottom: 72px; }
    .sl-head { text-align: center; padding: 56px 0 36px; }
    .sl-head h1 { font-size: clamp(32px, 5vw, 52px); margin: 8px 0 0; }
    .sl-sub { margin: 12px 0 0; color: var(--ink-muted); font-size: 15px; }
    .sl-empty { text-align: center; color: var(--ink-muted); }
    .sl-empty a { text-decoration: underline; }
    .sl-grid { display: grid; gap: 28px; }
    .sl-grid.has-map { grid-template-columns: minmax(0, 1fr) minmax(0, 1.15fr); align-items: start; }
    .sl-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 14px; }
    .sl-card { border: 1px solid var(--border); border-radius: var(--radius-card, 12px); padding: 20px 22px; background: var(--surface, #fff); transition: border-color .2s, box-shadow .2s; }
    .sl-card.is-active { border-color: var(--ink); box-shadow: 0 10px 30px rgba(0, 0, 0, .06); }
    .sl-card-top { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; flex-wrap: wrap; }
    .sl-name { margin: 0; font-family: var(--font-display); font-size: 22px; font-weight: 500; }
    .sl-open { font-size: 12px; letter-spacing: .04em; white-space: nowrap; }
    .sl-open::before { content: ''; display: inline-block; width: 7px; height: 7px; border-radius: 50%; margin-inline-end: 6px; vertical-align: 1px; background: currentColor; }
    .sl-open.is-open { color: #1F7A4D; }
    .sl-open.is-closed { color: var(--ink-muted); }
    .sl-addr, .sl-hours, .sl-pickup { margin: 8px 0 0; font-size: 14px; line-height: 1.55; }
    .sl-hours { color: var(--ink-muted); }
    .sl-pickup { color: var(--ink); }
    .sl-actions { display: flex; flex-wrap: wrap; gap: 6px 18px; margin-top: 14px; font-size: 13px; }
    .sl-link { background: none; border: 0; padding: 0; font: inherit; color: var(--ink); text-decoration: underline; text-underline-offset: 3px; cursor: pointer; }
    .sl-link:hover { color: var(--rose-gold-500); }
    .sl-map { position: sticky; top: 96px; }
    .sl-map iframe { width: 100%; height: min(70vh, 560px); border: 1px solid var(--border); border-radius: var(--radius-card, 12px); display: block; background: var(--surface-alt, #f4f4f4); }
    .sl-map-credit { margin: 6px 0 0; font-size: 11px; color: var(--ink-muted); text-align: end; }
    .sl-detail { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.2fr); gap: 40px; align-items: start; }
    .sl-week { width: 100%; border-collapse: collapse; font-size: 14px; margin-top: 8px; }
    .sl-week td { padding: 9px 0; border-bottom: 1px solid var(--border); }
    .sl-week td:last-child { text-align: end; font-variant-numeric: tabular-nums; }
    .sl-week tr.is-today td { font-weight: 600; }
    .sl-block-title { font-size: 12px; letter-spacing: .14em; text-transform: uppercase; color: var(--ink-muted); margin: 28px 0 6px; }
    .sl-detail .btn { margin-top: 20px; }
    @media (max-width: 860px) {
        .sl-grid.has-map, .sl-detail { grid-template-columns: 1fr; }
        .sl-grid.has-map .sl-map { order: -1; position: static; }
        .sl-map iframe { height: 300px; }
    }
</style>
@endonce
