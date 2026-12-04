# Lumée 装修（主题编辑器 + 模板）升级规划

> 这是只读调研，没有改任何文件。三份审计里我依赖的结论都已对照代码核实，例如：
> - 每次改动都会整页重载预览（ThemeEditorView.vue 的 `saveDraft` 调用 `reloadPreview()`，用 `frameKey++` 重建 iframe）。
> - 重复内容是写死的编号字段：`item1..3`、`collection_1..4`、`slide1..3` 等。
> - 页头和页脚各只有约 3 个字段。
> - `.wrap` 最大宽度写死 1200px（aurora/layout.blade.php 第 68 行）。
> - 商品卡片只取 `featured_image`（SectionData::VARIANTS 不带图片）。
> - bold/fresh/luxe 三套主题都只 `@extends('themes.aurora.layout')` 再加一层 CSS。
> - 预览只允许 `config('lumee.admin_url')` 这一个后台来源嵌入，见 SecurityHeaders.php 的 frame-ancestors。

## 1. 现状一句话

**编辑器的“流程”已经做全了**：多页面模板、拖拽、撤销/重做、草稿与发布分开、版本历史、按市场单独装修、AI 设计、A/B 测试、41 个行业模板。**“设计能力”还很薄**：4 套主题其实是同一套 Aurora 页面结构换配色。模块不能逐个设置背景、间距和配色方案；页头、页脚几乎不能配置；重复内容数量写死；每改一次都要整页重载预览。所以用起来“慢”，做出来“普通”。

### 和主流 SaaS 的主要差距

| 能力 | 我们 | Shopify / Shopline / Shoplazza | 优先级 |
|---|---|---|---|
| 预览加载失败的处理 | 后台不是从 `admin_url` 这个来源打开时，预览被浏览器拒绝，显示空白；也没有超时或错误提示 | 有加载失败提示和“新标签打开” | P0 |
| 实时预览 | 每次改动先保存，再整页重载 iframe，会白屏闪一下 | 改颜色、字体立即生效，只重绘改动的模块 | P0 |
| 模块级样式 | 无，只有全店一个“模块间距” | 每个模块都能选配色方案、上下间距、全宽/居中 | P0 |
| 配色方案 | 只有 4 个全局颜色 | 3–5 套配色方案，每个模块单独选 | P0 |
| 页头 | Logo、高度、一条公告 | 透明叠在首屏大图上、吸顶、多条轮播公告、Logo 居中/居左 | P0 |
| 页脚 | 标语加一排平铺链接 | 分栏链接、社交图标、订阅框、支付图标 | P0 |
| 商品卡片 | 单图放大，价格用主色 | 悬停换第二张图、角标样式、黑色价格、快速加购 | P0（加购放第二期） |
| 动效 | 只有悬停放大 | 滚动渐显、错落入场 | P0 |
| 排版 | 只能选两种字体 | 字号比例、标题字重、大写字距、更多高端字体 | P0 |
| 添加模块面板 | 纯文字列表，约 40 项 | 分类、搜索、缩略图、同一模块多种版式 | P0 |
| 首屏大图版式 | 只有“居中文字 + 整图遮罩” | 左右分栏、文字九宫格定位、手机单独配图、视频 | P0 |
| 珠宝专用模块 | 没有礼物指南、图片拼贴、材质说明 | 高端主题标配 | P0 |
| 高端旗舰主题和预设 | Luxe 只是 CSS 换肤；珠宝预设只换配色和模块顺序 | Prestige 等主题有独立版式和多种风格 | P0（新主题第一期，独立页面结构放第三期） |
| 模块内可增删、可排序的子内容（blocks） | 无，数量写死 | OS 2.0 核心能力 | P1 |
| 图片库选择、焦点、alt 文本 | 每次都要重新上传 | 有 | P1 |
| 富文本、链接选择器、条件显示字段 | 纯文本框，手填 URL | 有 | 条件显示 P0，其余 P1 |
| 购物袋抽屉、搜索浮层、大图菜单 | 跳转到新页面，下拉菜单只有文字 | 有 | P1 |
| 自定义 CSS、自定义 HTML 模块 | 无 | 有 | P1 |
| 同类页面多套模板（例如礼盒商品页） | 每类页面只有 1 套 | 有 | P2 |
| 平板预览、全屏、上移/下移、预览内悬浮工具条 | 只有电脑和手机预览，只能拖拽 | 有 | P0 |

---

## 2. 三期规划

### 第一期（3 人并行，一轮完成）：去掉“空白”和“卡顿”，并且做出高级感
- WP1：编辑器体验
  - 修复预览空白（多后台来源都允许嵌入，加超时和错误提示）
  - 改颜色、字体、版式时预览即时生效，刷新改成无闪烁双缓冲
  - 可视化的“添加模块”面板
  - 平板预览、全屏、上移/下移、预览内悬浮工具条
  - 条件显示字段，“模块样式”折叠分组，配色方案用色块选择
- WP2：店面视觉
  - 透明/吸顶页头、轮播公告、分栏页脚
  - 商品卡片悬停换第二张图、黑色价格、角标
  - 滚动渐显
  - 首屏大图支持分栏、文字定位、手机图、视频
  - 分类卡片多种样式
  - 新增 3 个珠宝模块：礼物指南、图片拼贴、材质与保养
- WP3：设计系统和旗舰主题
  - 4–5 套配色方案，每个模块可选配色、间距、宽度
  - 排版比例和字重、页面宽度、按钮样式
  - 新主题 **Maison**，带 3 种风格
  - 4 个高端珠宝预设，文案针对 925 银镀 18K 金

### 第二期：补齐“和其他 SaaS 一样齐全”
1. **模块内子内容（blocks）**：定义 `blocks` 结构（最少/最多数量），编辑器里树状显示，子项可拖拽、复制、隐藏。旧的编号字段自动迁移，涉及幻灯片、FAQ、好评、亮点、热点、数据、媒体 Logo，以及第一期新增的 3 个模块。商品信息区拆成可排序的子块：标题、价格、规格、按钮、自定义文字（如“材质：925 银镀 18K 金”）、折叠说明（尺码、保养、配送）。AiDesigner、AutoDesigner、DesignCheck、ThemePackage、ShopifyThemeConverter 同步读写。
2. **页头和页脚变成可编辑的区域**：固定显示在模块列表的最上方和最下方，在预览里也能点选。加入大图菜单（菜单项可带图片和推广卡片）。
3. **单模块重绘**：新增只渲染一个模块的接口（`?_section=id`），改模块内容时只替换这个模块的 HTML。
4. **图片库选择器**：从已有媒体和商品图里挑选，支持焦点（`object-position`）、alt 文本、手机端单独裁切。
5. 富文本（只允许安全标签）、链接选择器（商品/分类/页面搜索）、说明文字和分隔标题字段。
6. 购物袋右侧抽屉（加 JSON 接口和免邮进度条）、搜索浮层、商品卡片快速加购。
7. 新模块“单品聚焦”（featured_product）。商品详情页增加竖排图库和折叠说明，以及“搭配推荐”。
8. 好评改成大字引言轮播，或带照片的卡片，可以读取真实五星评价；订阅模块加分栏图片版式。
9. 主题级和模块级的自定义 CSS（限定在 `[data-section-id]` 作用域内），自定义 HTML 模块（白名单过滤）。
10. 草稿检查点：定时自动快照和手动“存档”，在版本抽屉里分“草稿”和“已发布”两栏。

### 第三期：做出差异化
1. Maison 拥有自己的模块页面结构，不再只是覆盖 Aurora 的 CSS：编辑式大图、错位拼贴、整屏横向图片带、带进度条的大幻灯片、图片固定滚动的商品页。
2. 同类页面多套模板（如 `product.gift`、`collection.bridal`），在商品和分类编辑页里选择使用哪一套。
3. 收藏模块，可跨页面复用；预览里可以直接改文字。
4. 模板库显示真实截图，替代现在的色块；每个主题的“风格”在主题库里一键切换。
5. CSS 变量改用中性命名（`--color-bg` 等，旧名保留为别名）；ShopifyThemeConverter 把对方的 color_schemes 对应到我们的配色方案。

---

## 3. 第一期工作包（三个包的文件互不重叠）

### 文件归属总表（每个文件只归一个包）

| 文件 | 归属 |
|---|---|
| admin/src/views/ThemeEditorView.vue、admin/src/components/theme/FieldInput.vue、admin/src/components/theme/SectionPicker.vue（新）、admin/src/api/theme.ts、admin/src/i18n/en.json、admin/src/views/online-store/ThemesView.vue、admin/src/views/online-store/ThemeTemplatesView.vue | WP1 |
| backend/app/Http/Middleware/SecurityHeaders.php、backend/config/lumee.php、backend/app/Http/Controllers/Admin/ThemeController.php、backend/routes/api.php、backend/resources/views/themes/aurora/partials/preview.blade.php | WP1 |
| backend/config/theme_blocks.php、backend/app/Themes/SectionData.php | WP2 |
| backend/resources/views/themes/aurora/layout.blade.php、luxe/layout.blade.php、bold/layout.blade.php、fresh/layout.blade.php | WP2 |
| backend/resources/views/themes/aurora/sections/*.blade.php（含新增）、aurora/partials/*（**blocks.blade.php 和 preview.blade.php 除外**） | WP2 |
| 店面翻译文件（backend/lang/*，如果有新增的 `__()` 文案） | WP2 |
| **backend/config/themes.php（只归 WP3）**、backend/config/theme_presets.php | WP3 |
| backend/app/Themes/ThemeService.php、ThemeContext.php、ThemePresets.php | WP3 |
| backend/resources/views/themes/aurora/partials/blocks.blade.php、backend/resources/views/themes/maison/layout.blade.php（新） | WP3 |
| backend/tests/Feature/ThemeSwitchTest.php（第 63 行断言了主题列表，需要加上 maison） | WP3 |

### 三个包之间的约定（开工前先定死，避免互相等待）

**C1：config/themes.php 只归 WP3。** WP2 要加的字段全部写在 theme_blocks.php 里，WP3 在 themes.php 现有的 `$blocks` 合并处（约第 211–218 行，在 fresh/bold/luxe 之前）加一段合并代码：

```php
foreach ($blocks['settings_extra'] ?? [] as $g => $def) {      // WP2: 页头/页脚/卡片/动效字段
    $aurora['settings'][$g] = isset($aurora['settings'][$g])
        ? ['label' => $aurora['settings'][$g]['label'], 'fields' => $aurora['settings'][$g]['fields'] + $def['fields']]
        : $def;
}
foreach ($blocks['section_fields'] ?? [] as $type => $fields) { // WP2: 给 hero/collection_list/newsletter 等 Aurora 自带模块追加字段
    $aurora['sections'][$type]['fields'] += $fields;
}
```

有了 `?? []`，WP2 还没合入时这段代码也能正常运行。

**C2：谁渲染就谁定义字段。**
- WP2 定义：`header.*`、`footer.*` 的新字段，`cards` 分组，`style.animation`，以及各模块自己的字段。
- WP3 定义：`schemes` 分组、`typography` 新字段、`style.page_width`、`style.button_variant`、注入每个模块的样式字段。

**C3：注入每个模块的样式字段。** WP3 在 ThemeService::schema() 里，用和 VISIBILITY_FIELD 一样的方式加入以下字段，每个都带 `'group' => 'style'`：
- `color_scheme`：select，取值 `default|s1|s2|s3|s4`，带 `'ui' => 'scheme'`
- `padding_top`、`padding_bottom`：select，取值 `theme|0|s|m|l|xl`
- `width`：select，取值 `contained|full`

WP1 遇到 `group === 'style'` 的字段，收进“模块样式”折叠面板；遇到 `ui === 'scheme'`，从 `settings.schemes` 读出颜色渲染成色块选择。

**C4：条件显示。** 字段可以带 `'visible_if' => ['<同模块字段>' => [允许的值...]]`。后端只把它原样放进 schema，不参与清洗；WP1 在条件不满足时隐藏该字段。WP2、WP3 定义字段时可以直接使用。

**C5：配色方案字段名。** 分组为 `settings.schemes`，字段为 `s{1..4}_background`、`s{1..4}_text`、`s{1..4}_button`、`s{1..4}_button_text`，类型都是 color。`default` 表示沿用页面全局颜色。

**C6：新模块的 type 名。** `gift_guide`、`promo_grid`、`materials`。WP1 的模块分类和提示文案、WP3 的预设都按这三个名字引用。预设里遇到不存在的模块会被跳过（ThemePresets::config 第 48 行有 `isset` 判断），所以并行开发时不会出错。

---

### WP1：编辑器体验 + 预览空白修复

**目标**：预览不再出现无提示的空白；改颜色、字体、版式立即可见；刷新不白屏；添加模块用可视化面板；操作习惯向 Shopify 看齐。

**修改 / 新建文件**
- `backend/app/Http/Middleware/SecurityHeaders.php`：frame-ancestors 改为允许 `'self'`、`admin_url` 的来源，再加上新配置 `lumee.admin_origins`（逗号分隔的多个来源）。非 HTML 页面和非店面请求仍然是 `'none'`。
- `backend/config/lumee.php`：新增 `'admin_origins' => env('LUMEE_ADMIN_ORIGINS', '')`。只加这一项，不改任何部署文件。
- `backend/app/Http/Controllers/Admin/ThemeController.php`：新增 `previewCss(Request)`。
  - 请求体为 `{settings}`，加上当前的主题 id 和市场。
  - 用 `ThemeService::sanitize(theme, ['settings'=>...], checkMedia:false)` 清洗后，`new ThemeContext($store, $config, [], true, $theme)`。
  - 返回 `{css: ':root{'.cssVariables().'}'."\n".styleCss(), fonts_url}`。
  - 只调用 ThemeService 和 ThemeContext，不修改这两个文件。
- `backend/routes/api.php`：在 theme 路由组里（约第 366 行）加 `Route::post('theme/preview-css', ...)->middleware('throttle:theme-save')`。
- `backend/resources/views/themes/aurora/partials/preview.blade.php`：
  - 收到 `lumee:css` 时，替换（没有就新建）body 末尾的 `<style id="lumee-live-css">`；字体 URL 变了就加载新的 `<link>`。
  - 鼠标悬停模块时，在模块右上角显示悬浮工具条：模块名、上移、下移、复制、隐藏、删除，点击后用 `postMessage({type:'lumee:section-action', id, action})` 通知编辑器。
  - 只用 `__()` 或英文。这个文件只在带预览 token 时渲染，但仍然出现在店面页面里，不能有中文。
- `admin/src/views/ThemeEditorView.vue`：
  1. 只改了 `colors`、`typography`、`style`、`schemes` 这几组设置时，立即 POST /theme/preview-css，把结果 postMessage 给 iframe（150ms 防抖）。草稿照常自动保存，保存成功后**不重载**预览。
  2. 结构或模块内容变化时，改为**双缓冲**刷新：在旧 iframe 下面加载新 iframe，收到 `lumee:preview-ready` 后再替换，不再出现白屏。
  3. 加载超时（10 秒没有收到 ready）时显示错误卡片：“预览加载失败”，并提供“在新标签页打开”和“重试”两个按钮。
  4. 新增平板预览（820px）和全屏切换（隐藏侧栏）。
  5. 模块列表每行加上移和下移按钮，并处理 `lumee:section-action` 消息。
  6. 字段渲染支持 C3 的“模块样式”折叠分组和 C4 的 `visible_if`。
  7. 补上 3 个新模块的 `sectionHints`。
  8. 原来的 NPopover 添加列表改为调用 SectionPicker。
- `admin/src/components/theme/SectionPicker.vue`（新）：右侧抽屉。
  - 顶部有搜索框，可按名称和提示文字过滤。
  - 分类：首屏大图、商品、分类、品牌故事、信任背书、促销、媒体、页面。分类表写在前端，以模块 type 为键，包括 C6 的三个新模块。
  - 每个模块配一张内联 SVG 线框缩略图，不需要图片资源。
  - 达到上限或当前页面不可用的模块显示为灰色并注明原因。
- `admin/src/components/theme/FieldInput.vue`：`ui==='scheme'` 时渲染色块单选（显示背景色和文字色的预览），其余字段类型不变。
- `admin/src/api/theme.ts`：Field 类型加上 `group?`、`ui?`、`visible_if?`，新增 `previewCss()` 方法。
- `admin/src/views/online-store/ThemesView.vue`：在线缩略图 iframe 加超时兜底。超时后显示主题配色占位和“打开预览”链接，不再是空白卡片。
- `admin/src/views/online-store/ThemeTemplatesView.vue`：预览弹窗加同样的超时和错误提示。
- `admin/src/i18n/en.json`：所有新加的中文 `t()` 文案都补上英文。

**验收标准**
- 从 `LUMEE_ADMIN_ORIGINS` 里配置的另一个后台域名或端口打开编辑器、主题库缩略图、模板预览，都能正常显示。从未配置的来源打开时，10 秒内显示错误卡片，而不是无提示的空白。
- 拖动主色或改字体，预览在 0.5 秒内变化，iframe 不重新加载，滚动位置不变。
- 添加、删除、排序模块后，预览刷新没有白屏。
- 添加模块面板能按分类筛选、能搜索；超出上限的模块显示为灰色。
- 预览里悬浮工具条的上移、下移、复制、隐藏、删除，和左侧列表的操作效果一致，可以撤销。
- 平板和全屏模式可用；条件字段会按条件隐藏或显示。
- 管理后台保持白底、单一绿色强调色；`npm run build`（vue-tsc 加 vite）通过。

**新增测试**
- `backend/tests/Feature/ThemePreviewFrameTest.php`：
  - 店面 HTML 响应的 CSP 包含 `admin_url` 的来源，也包含 `LUMEE_ADMIN_ORIGINS` 里的每个来源。
  - API 响应和平台页面的 CSP 仍是 `frame-ancestors 'none'`。
  - `admin_origins` 里的非法值（如 `javascript:` 或带路径的地址）被忽略。
- `backend/tests/Feature/ThemePreviewCssTest.php`：
  - 提交一组合法颜色，返回的 css 包含 `--rose-gold-500: #XXXXXX`。
  - 非法颜色或非法 select 值回退到默认值，不出现在输出里，确认不会注入 CSS。
  - 未登录请求返回 401；其他店铺的主题 id 返回 404。
- 前端（可选）：在 `admin` 里用 vitest 测 SectionPicker 的过滤逻辑和 `visible_if` 的判断函数。

---

### WP2：店面视觉升级 + 新增高端模块

**目标**：同样的内容，看起来接近 Mejuri、Missoma 的水准，并提供珠宝站首页必备的模块。店面上不能出现任何中文；新字段的默认文案一律用英文。

**修改 / 新建文件**
- `backend/config/theme_blocks.php`（WP2 独占）：
  - 新键 `settings_extra`（按 C1 合并）：
    - `header`：`layout`（logo_left / logo_center / logo_center_menu_below）、`transparent_on_home`（勾选）、`sticky`（none / always / scroll_up）、`logo_inverse`（图片，透明页头时使用，带 visible_if）、`announcement_messages`（textarea，每行一条，轮播）、`announcement_style`（ink / primary / accent / soft）。保留旧的 `announcement_text`：新字段为空时显示旧字段。
    - `footer`：`layout`（centered / columns）、`instagram`、`tiktok`、`pinterest`、`facebook`、`youtube`（url）、`show_newsletter`、`newsletter_heading`、`newsletter_text`、`show_payment_icons`。
    - `cards` 分组（label：“商品卡片”）：`hover`（none / zoom / second_image）、`price_color`（ink / primary）、`badge_style`（solid / outline / text）、`show_new_badge`（新品天数）。
    - `style`：`animation`（none / subtle / expressive）。
  - 新键 `section_fields`：
    - `hero`：`layout`（full / split_left / split_right / boxed）、`content_position`（9 个位置）、`text_color`（light / dark）、`mobile_image`、`video_url`（mp4，带 visible_if）、`button2_label`、`button2_link`、`overlay_style`（flat / gradient）、`height` 增加 `full`。
    - `collection_list`：`style`（below / overlay / mosaic / rail）、`ratio`（1/1、3/4、4/5）、`collection_5` 到 `collection_8`。
    - `featured_products`：`layout`（grid / carousel）、`heading_align`（center / left）。
    - `newsletter`：`layout`（centered / split）、`image`、`incentive`、`disclaimer`。
  - `sections` 新增，`placement` 为 home 和 page：
    - `gift_guide`：标题，最多 4 个卡片，每个有 `tileN_image`、`tileN_label`、`tileN_sub`、`tileN_link`；`style` 可选 tiles / pills。默认文案示例：Gifts under $50/$100、For Her、Anniversary。
    - `promo_grid`：`layout`（1_large_2_stacked / 3_equal / 2_equal），最多 3 格，每格有图片、手机图、小标题、标题、按钮、链接、文字位置。
    - `materials`：最多 4 张材质卡片（色块或图片、名称、两行说明、链接），`style` 可选 cards / care_list。默认内容示例：925 Sterling Silver / 18K Gold Plated / Hypoallergenic / Tarnish-resistant。
  - 第一期暂用编号字段，第二期迁移到 blocks。
- `backend/app/Themes/SectionData.php`：所有商品列表查询都预加载 `images:id,product_id,url,position`，为第二张图做准备。注意不要引入 N+1 查询。
- `backend/resources/views/themes/aurora/partials/product-grid.blade.php`：
  - 渲染 `.img-alt` 第二张图，悬停时 400ms 淡入切换；触屏设备不切换。
  - `price_color=ink` 时价格用 `var(--ink)`。
  - 新品角标、售罄角标按 `badge_style` 显示。
- `backend/resources/views/themes/aurora/layout.blade.php`：
  - 页头三种布局、透明叠加（`body.has-overlay-header`，用 IntersectionObserver 监测第一个 hero 或 slideshow，离开后加 `.is-solid`）、往上滚时显示页头。
  - 公告每 5 秒淡入切换，鼠标悬停时暂停，遵守 `prefers-reduced-motion`。
  - 分栏页脚：footerMenu 的一级菜单作为栏标题，二级菜单列在下面；加社交图标（内联 SVG）、订阅表单（复用现有订阅接口）、支付图标（复用 trust_bar 的数据来源）。
  - 全局 `[data-reveal]` 渐显脚本：`animation=none` 或在编辑器预览里时不启用，遵守 reduced-motion。
  - 不要改 `:root{cssVariables}` 那一行和 `styleCss()` 的输出位置（WP3 依赖它们）。
- `backend/resources/views/themes/aurora/sections/hero.blade.php`：实现上面所有 hero 新字段；视频用 `muted autoplay loop playsinline`，poster 用图片。去掉大号衬线 h1 上的 `.04em` 字距。
- `sections/collection_list.blade.php`、`partials/collection-grid.blade.php`：四种卡片样式和比例。
- `sections/featured_products.blade.php`：横向滚动商品带，带箭头，手机上露出下一张。
- `sections/newsletter.blade.php`：分栏图片版式。
- 新建 `sections/gift_guide.blade.php`、`sections/promo_grid.blade.php`、`sections/materials.blade.php`：根元素带 `data-section-id`；没有上传图片时，用店铺商品图兜底（参考 hero 拼贴的写法）。
- 在主要模块（标题区、卡片、图片）加上 `data-reveal`。
- `luxe/layout.blade.php`、`bold/layout.blade.php`、`fresh/layout.blade.php`：检查新页头、页脚在这三套主题下的样式，确保不错位。

**验收标准**
- 打开 `transparent_on_home` 后，首页首屏页头透明、文字为白色，滚动后变成实底；其他页面不受影响。
- 公告多条时会轮播；系统开启“减少动态效果”时停止轮播。
- 页脚 `columns` 布局正确显示菜单分栏、社交图标、订阅框和支付图标；手机上可以折叠。
- 商品有 2 张及以上图片时，悬停会切换到第二张；只有 1 张时没有任何变化。
- 新模块在 4 套主题下都能添加和渲染；没有图片时不出现空白框。
- 所有店面 HTML 里没有汉字。Lighthouse 无障碍评分不下降，图片都有 alt，按钮可以用键盘操作。

**新增测试**：`backend/tests/Feature/ThemeStorefrontPremiumTest.php`
- 首页加入 gift_guide、promo_grid、materials，返回 200，各自的 `data-section-id` 都存在，HTML 不匹配 `/\p{Han}/u`。
- `header.transparent_on_home=true` 且第一个模块是 hero 时，body 带 `has-overlay-header`；第一个模块不是 hero 时不带。
- `announcement_messages` 有 3 行时渲染出 3 条公告。
- `footer.layout=columns` 时，菜单的二级项出现在一级项的栏下面；社交 URL 填 `javascript:` 时被丢弃（url 字段的清洗规则）。
- 商品有两张图且 `cards.hover=second_image` 时，输出 `.img-alt`。
- 用 `DB::enableQueryLog` 断言首页商品图的查询次数不随商品数量增长。

---

### WP3：设计系统 + 旗舰主题 Maison + 高端珠宝预设

**目标**：让页面能交替出现象牙白、香槟、墨黑等色带，节奏有呼吸感，排版精细；并提供一套开箱即高级的主题和 4 个珠宝预设。

**修改 / 新建文件**
- `backend/config/themes.php`（WP3 独占）：
  - 加入 C1 的合并代码。
  - `typography` 分组新增：
    - `heading_scale`（90 / 100 / 115 / 130%）
    - `body_size`（14 / 15 / 16 px）
    - `heading_weight`（300 / 400 / 500 / 600）
    - `heading_case`（normal / uppercase）
    - `label_tracking`（normal / wide / wider）
  - 标题字体列表加入 Bodoni Moda、Italiana、Gilda Display、EB Garamond、Tenor Sans；正文字体加入 Figtree、Hanken Grotesk。
  - 新分组 `schemes`（按 C5 命名），每个主题自带默认值，例如 s1 象牙白、s2 香槟、s3 墨黑、s4 主色。
  - `style` 分组追加 `page_width`（1200 / 1440 / full）和 `button_variant`（solid / outline / underline）。
  - 新主题 `$maison = array_replace_recursive($aurora, [...])`，`'extends' => 'aurora'`：
    - 描述写“高端珠宝旗舰”；默认颜色为象牙白、墨黑、香槟金；默认字体为 Bodoni Moda 配 Jost。
    - 默认首页：hero（split_right）→ collection_list（overlay）→ featured_products（carousel）→ materials → promo_grid → gift_guide → testimonials → newsletter。WP2 的模块未合入时会被跳过。
    - 新增 `styles` 映射，含 Champagne / Noir / Sterling 三种风格，结构和 kits 相同。
  - 把 `maison` 加进 return 数组。
- `backend/app/Themes/ThemeService.php`：
  - 加 `SECTION_STYLE_FIELDS`（C3），在 `schema()` 里和 visibility 一起注入。
  - 确保旧配置缺这些字段时用默认值补齐，保证 AiDesigner、DesignCheck、ThemePackage 正常。
- `backend/app/Themes/ThemeContext.php`：
  - `cssVariables()` 输出以下变量：
    - `--heading-scale`、`--heading-weight`、`--heading-case`
    - `--label-tracking`、`--body-size`、`--page-width`
    - `--section-pad-{s,m,l,xl}`
  - `styleCss()` 输出：
    - `.wrap{max-width:var(--page-width)}`
    - 标题和 `.display` 使用上述字号比例、字重、大小写变量
    - 按钮的 outline / underline 样式
    - `.blk.scheme-sN { --ivory: …; --ink: …; --rose-gold-500: …; --on-primary: … }`，以及 `.blk[class*="scheme-"] > [data-section-id]{background:var(--ivory);color:var(--ink)}`
    - `.blk.pt-*`、`.blk.pb-* > [data-section-id]` 控制上下间距
    - `.blk.w-full > [data-section-id] .wrap{max-width:none}`
  - 所有取值都来自 select 或 color 字段，不会注入。
  - `fontsUrl()` 补上新字体可用的字重，例如 Italiana、Gilda Display、Tenor Sans 只有 `400`。
- `backend/resources/views/themes/aurora/partials/blocks.blade.php`：wrapper 加上 `scheme-{{ }} pt-{{ }} pb-{{ }} w-{{ }}` 类名。wrapper 仍然是 `display: contents`，CSS 变量照样能继承给模块根元素。
- `backend/resources/views/themes/maison/layout.blade.php`（新）：
  - `@extends('themes.aurora.layout')` 加 `@push('theme-overrides')`。
  - 样式要点：细金线分隔、标签用加宽字距的小号大写、按钮为墨黑实底，悬停变描边。
  - 商品卡片：价格用墨黑，标题字距加大；默认 1440 宽。
  - 透明页头的配色依赖 WP2 的类名 `has-overlay-header` / `is-solid`。
- `backend/app/Themes/ThemePresets.php`：
  - `catalog()` 返回 `theme_styles`（Maison 的三种风格），供后续使用。
  - `config()` 支持在预设里写 `['type', values, 'scheme' => 's2', 'pad' => 'l']`，用来设置模块样式字段。
- `backend/config/theme_presets.php`：珠宝分类新增 4 个 Maison 预设，旧的 Aurum、Argent 等保留。全部用英文文案，突出 925 Sterling Silver 和 18K Gold Plated，**不要写成 vermeil**。模块用配色方案交替出现。
  - `maison_gold_edit` “Gold Edit”：分栏大图 → 图片叠字分类 → 新品商品带 → 墨黑色带的材质模块 → 礼物指南 → 好评 → 订阅
  - `maison_sterling` “Sterling Minimal”：冷白配银灰，1440 宽，标题大写
  - `maison_gifting` “Demi-fine Gifting”：香槟色，礼物指南放在前面，带拼贴
  - `maison_pearl` “Pearl & Bridal”：柔和象牙白，Italiana 标题
  - 不附带外部图片：没有上传图片的模块用店铺商品图兜底，不依赖外部图库，也没有版权问题。
- `backend/tests/Feature/ThemeSwitchTest.php`：第 63 行改为 `['aurora','fresh','bold','luxe','maison']`。

**验收标准**
- 所有主题的每个模块都有“模块样式”（配色、上下间距、宽度）。选择 s3 后，这个模块变成深色带，按钮和文字的对比度仍然足够（DesignCheck 不报对比度错误）。
- 修改排版比例、字重、大小写、页面宽度后，全店立即生效（配合 WP1 的即时预览接口）。
- 主题库和模板库出现 Maison 和 4 个新预设，在本店商品上预览完整，没有空白区块，店面没有中文。
- 旧店铺的配置不迁移也能正常显示，所有新字段默认值都等于现在的效果：默认配色、默认间距、宽度 1200。

**新增测试**：`backend/tests/Feature/ThemeDesignSystemTest.php`
- 4+1 套主题的每个模块都有 `color_scheme`、`padding_top`、`padding_bottom`、`width` 这些字段。sanitize 会把非法值（如 `s9`、`'; }body{'`）回退为默认值。
- `ThemeContext::styleCss()` 包含 `.blk.scheme-s3`，颜色和 settings 一致。`page_width=1440` 时输出 `--page-width: 1440px`。
- 字体 URL 里 Italiana 只请求 `wght@400`。
- `ThemePresets::config()` 对 4 个 Maison 预设都能生成配置，`settings.schemes` 有值，模块的配色方案与预设一致。
- 用 Maison 预设渲染首页（`p-{key}` 预览引用）返回 200，HTML 无汉字。三个包都合入后再跑一次。
- 旧配置（没有新字段的 JSON）经 resolve 后渲染，输出和现在一致：不带 scheme 类名，`.wrap` 宽度为 1200。
- 跑完整的主题测试组：`ThemeTest`、`ThemeBlocksTest`、`ThemePresetsTest`、`ThemeLibraryTest`、`MarketThemesTest`、`ThemeSwitchTest`。

---

### 运行测试（在 backend 目录下）
```
php -d extension_dir=D:/phpstudy_pro/Extensions/php/php8.2.9nts/ext -d extension=pdo_sqlite vendor/phpunit/phpunit/phpunit tests/Feature
```
后台前端在 admin 目录下：`npm run build`，可选 `npm test`。

### 合并顺序和风险
- 三个包可以按任意顺序合入（有 C1 的 `?? []` 和预设跳过不存在模块的机制兜底）。建议顺序是 WP3 → WP2 → WP1，最后整体再跑一次全部测试。
- 合入 main 就会部署到生产，只能通过 Moordesk 部署，不要改 `.makeserver`。
- “这里显示空白”我没有复现。最可能的原因是后台不是从 `LUMEE_ADMIN_URL` 这个来源打开，预览被浏览器拦截（控制台会有 frame-ancestors 报错）。也可能是 iframe 一直没发出 ready 消息，而编辑器没有超时提示。WP1 两种情况都处理了。上线前请商家提供空白处的截图或浏览器控制台信息，确认是不是这个原因。
- 重复内容第一期仍用编号字段（新模块最多 3–4 项）。第二期做 blocks 时，需要把这些编号字段一起迁移，迁移脚本放在 ThemeService 的 sanitize 里，旧字段读出后转换。
