# Golden snapshots: designs saved before section blocks

These files are the storefront HTML of sections whose settings use the **old numbered fields**
(`slide1_*`, `item1_*`, `q1`/`a1`, `quote1`, `stat1_*`, `name1`, `point1_*`, `tile1_*`, `cell1_*`,
`card1_*`, `show_perks`), rendered by the code of commit `f4e75aa` (phase 1, before blocks existed).

`ThemeStorefrontBlocksTest::test_legacy_configs_render_exactly_as_the_golden_snapshots` publishes the
same raw config (straight into the live theme row, bypassing the save sanitizer, exactly as an older
store has it in the database), renders the home page and two product pages, and compares every
section with its file here. The comparison ignores `data-block-id` / `data-init` attributes and HTML
comments, collapses whitespace and blanks the CSRF token (`ThemeStorefrontBlocksTest::normalize()`).

| file | section |
|---|---|
| `ss.html` | slideshow: slide 1 with picture, slide 2 heading only, slide 3 empty |
| `ft.html` | features: item 2 empty (dot colours stay by slot) |
| `fq.html` | faq: q1, q2 (no answer), q4; q3 has only an answer |
| `tm.html` | testimonials: two quotes, one without author |
| `st.html` | stats band: auto off, stat 3 empty |
| `pl.html` | press logos: names, one link, quote |
| `hs.html` | hotspots: one product point near the bottom right |
| `gg.html` | gift guide: three tiles, one picture |
| `pg2.html` / `pg3.html` | promo grid 2_equal (cell 3 ignored) and 3_equal (pooled product picture) |
| `mt.html` | materials: picture, swatch with link, empty slot, plain card |
| `product-*.html` | product info: single-variant and two-option product, perks on and off |

## Regenerating

Only regenerate on the commit the snapshots describe (never to make a failing comparison pass):

```
cd backend
LUMEE_WRITE_GOLDEN=1 php -d extension_dir=D:/phpstudy_pro/Extensions/php/php8.2.9nts/ext -d extension=pdo_sqlite \
  vendor/phpunit/phpunit/phpunit --filter=test_legacy_configs_render_exactly_as_the_golden_snapshots
```
