<?php

/*
| Blocks shared by every theme (merged into each theme's schema by config/themes.php), page
| templates, and style kits. See docs/STOREFRONT-DESIGN-PLAN.md (phase B).
|
| Each block's "on" lists where it can be placed: home, page (campaign landing pages), product,
| collection, cart. Every block also gets a "visibility" field (all / desktop / mobile) from
| ThemeService::schema(). Templates with a "fixed" block always contain it (the page's own content).
*/

$slides = [];
foreach ([1, 2, 3] as $n) {
    $slides += [
        "slide{$n}_image" => ['type' => 'image', 'label' => "第 {$n} 张 · 图片（电脑）"],
        "slide{$n}_mobile_image" => ['type' => 'image', 'label' => "第 {$n} 张 · 图片（手机，可选，竖图更好）"],
        "slide{$n}_heading" => ['type' => 'text', 'label' => "第 {$n} 张 · 标题", 'max' => 100, 'default' => $n === 1 ? 'New Season' : ''],
        "slide{$n}_text" => ['type' => 'text', 'label' => "第 {$n} 张 · 说明", 'max' => 160, 'default' => $n === 1 ? 'Fresh styles just landed.' : ''],
        "slide{$n}_button" => ['type' => 'text', 'label' => "第 {$n} 张 · 按钮文字", 'max' => 40, 'default' => $n === 1 ? 'Shop now' : ''],
        "slide{$n}_link" => ['type' => 'url', 'label' => "第 {$n} 张 · 链接", 'default' => $n === 1 ? '/collections/all' : ''],
    ];
}
$circles = [];
foreach (range(1, 8) as $n) {
    $circles["collection_{$n}"] = ['type' => 'collection', 'label' => $n === 1 ? '分类 1（都不选则自动显示前 8 个分类）' : "分类 {$n}"];
}
$tabs = [];
foreach ([1, 2, 3] as $n) {
    $tabs += [
        "tab{$n}_label" => ['type' => 'text', 'label' => "第 {$n} 个标签 · 名称", 'max' => 30, 'default' => [1 => 'New in', 2 => 'Best sellers', 3 => 'On sale'][$n]],
        "tab{$n}_source" => ['type' => 'select', 'label' => "第 {$n} 个标签 · 商品", 'options' => ['newest' => '最新上架', 'for_market' => '适合本市场', 'bestsellers' => '本市场热卖', 'sale' => '正在打折', 'collection' => '某个分类'], 'default' => [1 => 'newest', 2 => 'bestsellers', 3 => 'sale'][$n]],
        "tab{$n}_collection" => ['type' => 'collection', 'label' => "第 {$n} 个标签 · 分类（选「某个分类」时）"],
    ];
}
$coupons = [];
foreach ([1, 2, 3] as $n) {
    $coupons += [
        "code{$n}" => ['type' => 'text', 'label' => "折扣码 {$n}", 'max' => 40, 'default' => ''],
        "label{$n}" => ['type' => 'text', 'label' => "折扣码 {$n} · 说明（留空自动显示优惠内容）", 'max' => 60, 'default' => ''],
    ];
}
$points = [];
foreach ([1, 2, 3] as $n) {
    $points += [
        "point{$n}_product" => ['type' => 'product', 'label' => "热点 {$n} · 商品"],
        "point{$n}_x" => ['type' => 'range', 'label' => "热点 {$n} · 横向位置", 'min' => 0, 'max' => 100, 'step' => 1, 'unit' => '%', 'default' => [1 => 30, 2 => 55, 3 => 75][$n]],
        "point{$n}_y" => ['type' => 'range', 'label' => "热点 {$n} · 纵向位置", 'min' => 0, 'max' => 100, 'step' => 1, 'unit' => '%', 'default' => [1 => 40, 2 => 60, 3 => 35][$n]],
    ];
}
$grid = [
    'columns' => ['type' => 'select', 'label' => '每行几个（电脑）', 'options' => ['3' => '3 个', '4' => '4 个', '5' => '5 个'], 'default' => '4'],
    'mobile_columns' => ['type' => 'select', 'label' => '每行几个（手机）', 'options' => ['1' => '1 个', '2' => '2 个'], 'default' => '2'],
];
$everywhere = ['home', 'page', 'product', 'collection', 'line', 'cart'];
$stats = [];
foreach ([1, 2, 3, 4] as $n) {
    $stats += [
        "stat{$n}_value" => ['type' => 'text', 'label' => "数字 {$n}（例如 120+、50k）", 'max' => 16, 'default' => [1 => '120+', 2 => '50k', 3 => '4.9', 4 => '30'][$n]],
        "stat{$n}_label" => ['type' => 'text', 'label' => "数字 {$n} · 说明", 'max' => 60, 'default' => [1 => 'Countries shipped to', 2 => 'Happy customers', 3 => 'Average rating', 4 => 'Day returns'][$n]],
    ];
}
$press = [];
foreach (range(1, 6) as $n) {
    $press += [
        "logo{$n}" => ['type' => 'image', 'label' => "媒体 {$n} · Logo"],
        "name{$n}" => ['type' => 'text', 'label' => "媒体 {$n} · 名称（没有 Logo 时显示文字）", 'max' => 40, 'default' => ''],
        "link{$n}" => ['type' => 'url', 'label' => "媒体 {$n} · 报道链接（可选）", 'default' => ''],
    ];
}
$showcase = [];
foreach (range(1, 8) as $n) {
    $showcase["line_{$n}"] = ['type' => 'line', 'label' => $n === 1 ? '产品线 1（都不选则显示全部产品线 / 品牌）' : "产品线 {$n}"];
}
// Premium jewelry blocks (gift guide, promo grid, materials). Numbered fields for now; phase 2 moves them to blocks.
$giftTiles = [];
foreach ([1, 2, 3, 4] as $n) {
    $giftTiles += [
        "tile{$n}_image" => ['type' => 'image', 'label' => "卡片 {$n} · 图片（不上传则用店铺商品图）"],
        "tile{$n}_label" => ['type' => 'text', 'label' => "卡片 {$n} · 名称（留空则不显示这张）", 'max' => 60, 'default' => [1 => 'Gifts under $50', 2 => 'Gifts under $100', 3 => 'For Her', 4 => 'Anniversary'][$n]],
        "tile{$n}_sub" => ['type' => 'text', 'label' => "卡片 {$n} · 说明", 'max' => 80, 'default' => [1 => 'Little luxuries', 2 => 'Treasured pieces', 3 => 'Everyday favourites', 4 => 'Mark the moment'][$n]],
        "tile{$n}_link" => ['type' => 'url', 'label' => "卡片 {$n} · 链接", 'default' => '/collections/all'],
    ];
}
$positions = ['top_left' => '左上', 'center' => '居中', 'bottom_left' => '左下', 'bottom_center' => '底部居中'];
$promoCells = [];
foreach ([1, 2, 3] as $n) {
    $promoCells += [
        "cell{$n}_image" => ['type' => 'image', 'label' => "第 {$n} 格 · 图片（不上传则用店铺商品图）"],
        "cell{$n}_mobile_image" => ['type' => 'image', 'label' => "第 {$n} 格 · 手机图片（可选）"],
        "cell{$n}_eyebrow" => ['type' => 'text', 'label' => "第 {$n} 格 · 小标题", 'max' => 60, 'default' => [1 => 'New in', 2 => 'Bestsellers', 3 => 'Gifting'][$n]],
        "cell{$n}_heading" => ['type' => 'text', 'label' => "第 {$n} 格 · 标题（留空则不显示这格）", 'max' => 100, 'default' => [1 => 'The Gold Edit', 2 => 'Everyday Essentials', 3 => 'Ready to Gift'][$n]],
        "cell{$n}_button" => ['type' => 'text', 'label' => "第 {$n} 格 · 按钮文字", 'max' => 40, 'default' => [1 => 'Shop now', 2 => 'Discover', 3 => 'Shop gifts'][$n]],
        "cell{$n}_link" => ['type' => 'url', 'label' => "第 {$n} 格 · 链接", 'default' => '/collections/all'],
        "cell{$n}_position" => ['type' => 'select', 'label' => "第 {$n} 格 · 文字位置", 'options' => $positions, 'default' => 'bottom_left'],
    ];
}
$materialCards = [];
foreach ([1, 2, 3, 4] as $n) {
    $materialCards += [
        "card{$n}_image" => ['type' => 'image', 'label' => "卡片 {$n} · 图片（不上传则显示色块）"],
        "card{$n}_swatch" => ['type' => 'color', 'label' => "卡片 {$n} · 色块颜色", 'default' => [1 => '#C9CCD1', 2 => '#D4AF6A', 3 => '#EADBC8', 4 => '#B9A58A'][$n]],
        "card{$n}_title" => ['type' => 'text', 'label' => "卡片 {$n} · 名称（留空则不显示这张）", 'max' => 60, 'default' => [1 => '925 Sterling Silver', 2 => '18K Gold Plated', 3 => 'Hypoallergenic', 4 => 'Tarnish-resistant'][$n]],
        "card{$n}_text" => ['type' => 'textarea', 'label' => "卡片 {$n} · 说明（建议两行以内）", 'max' => 200, 'default' => [
            1 => 'Solid sterling silver at the core: strong, bright and made to last.',
            2 => 'A generous layer of 18K gold over sterling silver for a warm, lasting glow.',
            3 => 'Nickel-free and gentle on sensitive skin, from morning to night.',
            4 => 'A protective finish keeps the shine. Store dry and wipe with a soft cloth.',
        ][$n]],
        "card{$n}_link" => ['type' => 'url', 'label' => "卡片 {$n} · 链接（可选）", 'default' => ''],
    ];
}
$moreCollections = [];
foreach (range(5, 8) as $n) {
    $moreCollections["collection_{$n}"] = ['type' => 'collection', 'label' => "分类 {$n}"];
}

/*
| Phase 2: repeated items are blocks ("blocks" of a section type; ThemeService / SectionBlocks). The numbered
| fields above stay as each section's "legacy_blocks": how a config saved before blocks becomes blocks (with
| the old defaults, so it renders exactly as before). "default_blocks" are derived from them (config/themes.php).
*/
$legacy = fn (string $block, int|array $count, array $map, array $presentIf, array $fields) => [
    'block' => $block, 'count' => $count, 'map' => $map, 'present_if' => $presentIf, 'fields' => $fields,
];
$slideBlock = ['label' => '幻灯片', 'title_field' => 'heading', 'fields' => [
    'image' => ['type' => 'image', 'label' => '图片（电脑）'],
    'mobile_image' => ['type' => 'image', 'label' => '图片（手机，可选，竖图更好）'],
    'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => ''],
    'text' => ['type' => 'text', 'label' => '说明', 'max' => 160, 'default' => ''],
    'button' => ['type' => 'text', 'label' => '按钮文字', 'max' => 40, 'default' => ''],
    'link' => ['type' => 'url', 'label' => '链接', 'default' => ''],
]];
$pointBlock = ['label' => '热点', 'fields' => [
    'product' => ['type' => 'product', 'label' => '商品'],
    'x' => ['type' => 'range', 'label' => '横向位置', 'min' => 0, 'max' => 100, 'step' => 1, 'unit' => '%', 'default' => 50],
    'y' => ['type' => 'range', 'label' => '纵向位置', 'min' => 0, 'max' => 100, 'step' => 1, 'unit' => '%', 'default' => 50],
]];
$statBlock = ['label' => '数字', 'title_field' => 'value', 'fields' => [
    'value' => ['type' => 'text', 'label' => '数字（例如 120+、50k）', 'max' => 16, 'default' => ''],
    'label' => ['type' => 'text', 'label' => '说明', 'max' => 60, 'default' => ''],
]];
$logoBlock = ['label' => '媒体', 'title_field' => 'name', 'fields' => [
    'logo' => ['type' => 'image', 'label' => 'Logo'],
    'name' => ['type' => 'text', 'label' => '名称（没有 Logo 时显示文字）', 'max' => 40, 'default' => ''],
    'link' => ['type' => 'url', 'label' => '报道链接（可选）', 'default' => ''],
]];
$tileBlock = ['label' => '礼物卡片', 'title_field' => 'label', 'fields' => [
    'image' => ['type' => 'image', 'label' => '图片（不上传则用店铺商品图）'],
    'label' => ['type' => 'text', 'label' => '名称', 'max' => 60, 'default' => ''],
    'sub' => ['type' => 'text', 'label' => '说明', 'max' => 80, 'default' => ''],
    'link' => ['type' => 'url', 'label' => '链接', 'default' => '/collections/all'],
]];
$cellBlock = ['label' => '推广格', 'title_field' => 'heading', 'fields' => [
    'image' => ['type' => 'image', 'label' => '图片（不上传则用店铺商品图）'],
    'mobile_image' => ['type' => 'image', 'label' => '手机图片（可选）'],
    'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => ''],
    'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => ''],
    'button' => ['type' => 'text', 'label' => '按钮文字', 'max' => 40, 'default' => ''],
    'link' => ['type' => 'url', 'label' => '链接', 'default' => '/collections/all'],
    'position' => ['type' => 'select', 'label' => '文字位置', 'options' => $positions, 'default' => 'bottom_left'],
]];
$materialBlock = ['label' => '材质卡片', 'title_field' => 'title', 'fields' => [
    'image' => ['type' => 'image', 'label' => '图片（不上传则显示色块）'],
    'swatch' => ['type' => 'color', 'label' => '色块颜色', 'default' => '#D4AF6A'],
    'title' => ['type' => 'text', 'label' => '名称', 'max' => 60, 'default' => ''],
    'text' => ['type' => 'textarea', 'label' => '说明（建议两行以内）', 'max' => 200, 'default' => ''],
    'link' => ['type' => 'url', 'label' => '链接（可选）', 'default' => ''],
]];

return [
    'sections' => [
        // ── Home and campaign pages ──
        'slideshow' => [
            'label' => '轮播横幅', 'on' => ['home', 'page'],
            'fields' => [
                'height' => ['type' => 'select', 'label' => '高度', 'options' => ['small' => '小', 'medium' => '中', 'large' => '大'], 'default' => 'medium'],
                'autoplay' => ['type' => 'checkbox', 'label' => '自动播放', 'default' => true],
                'interval' => ['type' => 'range', 'label' => '切换间隔', 'min' => 3, 'max' => 10, 'step' => 1, 'unit' => '秒', 'default' => 5],
                'overlay' => ['type' => 'range', 'label' => '图片遮罩', 'min' => 0, 'max' => 70, 'step' => 5, 'unit' => '%', 'default' => 25],
            ],
            'blocks' => ['slide' => $slideBlock], 'min_blocks' => 1, 'max_blocks' => 8,
            'legacy_blocks' => $legacy('slide', 3, ['image' => 'slide{n}_image', 'mobile_image' => 'slide{n}_mobile_image', 'heading' => 'slide{n}_heading',
                'text' => 'slide{n}_text', 'button' => 'slide{n}_button', 'link' => 'slide{n}_link'], ['image', 'heading'], $slides),
        ],
        'category_circles' => [
            'label' => '圆形分类入口', 'on' => $everywhere,
            'fields' => [
                'heading' => ['type' => 'text', 'label' => '标题（可选）', 'max' => 100, 'default' => ''],
                ...$circles,
                'shape' => ['type' => 'select', 'label' => '形状', 'options' => ['circle' => '圆形', 'rounded' => '圆角方形'], 'default' => 'circle'],
            ],
        ],
        'flash_sale' => [
            'label' => '限时抢购', 'on' => ['home', 'page'],
            'fields' => [
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'Flash sale'],
                'ends_at' => ['type' => 'datetime', 'label' => '结束时间（店铺时区；不填则用正在进行的自动折扣的结束时间）'],
                'collection' => ['type' => 'collection', 'label' => '商品来源（不选则显示正在打折的商品）'],
                'limit' => ['type' => 'range', 'label' => '显示数量', 'min' => 2, 'max' => 12, 'step' => 1, 'default' => 8],
            ],
        ],
        'coupon_bar' => [
            'label' => '优惠券条', 'on' => $everywhere,
            'fields' => [
                'heading' => ['type' => 'text', 'label' => '标题（可选）', 'max' => 100, 'default' => 'Exclusive coupons'],
                ...$coupons,
            ],
        ],
        'product_tabs' => [
            'label' => '标签页商品', 'on' => ['home', 'page'],
            'fields' => [
                'heading' => ['type' => 'text', 'label' => '标题（可选）', 'max' => 100, 'default' => ''],
                ...$tabs,
                'limit' => ['type' => 'range', 'label' => '每个标签显示几个', 'min' => 2, 'max' => 16, 'step' => 1, 'default' => 8],
                ...$grid,
            ],
        ],
        'market_bestsellers' => [
            'label' => '本市场热卖', 'on' => $everywhere,
            'fields' => [
                'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'Trending'],
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'Best sellers'],
                'days' => ['type' => 'select', 'label' => '按最近多少天的销量', 'options' => ['7' => '7 天', '14' => '14 天', '30' => '30 天', '90' => '90 天'], 'default' => '30'],
                'limit' => ['type' => 'range', 'label' => '显示数量', 'min' => 2, 'max' => 16, 'step' => 1, 'default' => 8],
                ...$grid,
            ],
        ],
        'marquee' => [
            'label' => '跑马灯', 'on' => $everywhere,
            'fields' => [
                'text' => ['type' => 'textarea', 'label' => '文字（每行一条）', 'max' => 400, 'default' => "Free shipping over \$49\nEasy 30-day returns\nSecure checkout"],
                'speed' => ['type' => 'select', 'label' => '速度', 'options' => ['slow' => '慢', 'normal' => '中', 'fast' => '快'], 'default' => 'normal'],
                'style' => ['type' => 'select', 'label' => '颜色', 'options' => ['primary' => '主色', 'accent' => '点缀色', 'dark' => '深色'], 'default' => 'dark'],
            ],
        ],
        'trust_bar' => [
            'label' => '当地信任条', 'on' => $everywhere,
            'fields' => [
                'show_payments' => ['type' => 'checkbox', 'label' => '显示这个市场能用的支付方式', 'default' => true],
                'show_shipping' => ['type' => 'checkbox', 'label' => '显示免邮门槛（按运费设置自动计算）', 'default' => true],
                'show_duties' => ['type' => 'checkbox', 'label' => '显示关税说明（按市场的关税方式）', 'default' => true],
                'returns' => ['type' => 'text', 'label' => '退货说明（留空不显示）', 'max' => 80, 'default' => '30-day returns'],
            ],
        ],
        'ugc_wall' => [
            'label' => '买家秀墙', 'on' => $everywhere,
            'fields' => [
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'From our customers'],
                'limit' => ['type' => 'range', 'label' => '显示几张', 'min' => 3, 'max' => 24, 'step' => 1, 'default' => 8],
                'min_rating' => ['type' => 'select', 'label' => '只显示几星以上', 'options' => ['3' => '3 星', '4' => '4 星', '5' => '5 星'], 'default' => '4'],
            ],
        ],
        'hotspots' => [
            'label' => '场景图热点', 'on' => ['home', 'page'],
            'fields' => [
                'heading' => ['type' => 'text', 'label' => '标题（可选）', 'max' => 100, 'default' => 'Shop the look'],
                'image' => ['type' => 'image', 'label' => '场景图'],
            ],
            'blocks' => ['point' => $pointBlock], 'max_blocks' => 6,
            'default_blocks' => [['type' => 'point', 'settings' => ['x' => 30, 'y' => 40]], ['type' => 'point', 'settings' => ['x' => 55, 'y' => 60]], ['type' => 'point', 'settings' => ['x' => 75, 'y' => 35]]],
            'legacy_blocks' => $legacy('point', 3, ['product' => 'point{n}_product', 'x' => 'point{n}_x', 'y' => 'point{n}_y'], ['product'], $points),
        ],
        'gift_guide' => [
            'label' => '礼物指南（按预算、对象、场合挑礼物）', 'on' => ['home', 'page'],
            'fields' => [
                'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'Gifting'],
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'Find the perfect gift'],
                'style' => ['type' => 'select', 'label' => '样式', 'options' => ['tiles' => '图片卡片', 'pills' => '文字胶囊'], 'default' => 'tiles'],
            ],
            'blocks' => ['tile' => $tileBlock], 'max_blocks' => 6,
            'legacy_blocks' => $legacy('tile', 4, ['image' => 'tile{n}_image', 'label' => 'tile{n}_label', 'sub' => 'tile{n}_sub', 'link' => 'tile{n}_link'], ['label'], $giftTiles),
        ],
        'promo_grid' => [
            'label' => '图片拼贴（大图推广格）', 'on' => ['home', 'page'],
            'fields' => [
                'layout' => ['type' => 'select', 'label' => '版式', 'options' => ['1_large_2_stacked' => '左边一大格 + 右边两小格', '3_equal' => '三格等宽', '2_equal' => '两格等宽'], 'default' => '1_large_2_stacked'],
            ],
            'blocks' => ['cell' => $cellBlock], 'max_blocks' => 3,
            'legacy_blocks' => $legacy('cell', ['field' => 'layout', 'map' => ['2_equal' => 2], 'default' => 3], ['image' => 'cell{n}_image', 'mobile_image' => 'cell{n}_mobile_image',
                'eyebrow' => 'cell{n}_eyebrow', 'heading' => 'cell{n}_heading', 'button' => 'cell{n}_button', 'link' => 'cell{n}_link', 'position' => 'cell{n}_position'], ['heading', 'image'], $promoCells),
        ],
        'materials' => [
            'label' => '材质与保养（925 银、18K 镀金、防过敏…）', 'on' => ['home', 'page'],
            'fields' => [
                'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'Materials & care'],
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'Made to be worn every day'],
                'style' => ['type' => 'select', 'label' => '样式', 'options' => ['cards' => '卡片', 'care_list' => '保养清单'], 'default' => 'cards'],
            ],
            'blocks' => ['material' => $materialBlock], 'max_blocks' => 6,
            'legacy_blocks' => $legacy('material', 4, ['image' => 'card{n}_image', 'swatch' => 'card{n}_swatch', 'title' => 'card{n}_title', 'text' => 'card{n}_text', 'link' => 'card{n}_link'], ['title'], $materialCards),
        ],
        // ── Template library phase 3: the blocks brand sites use to explain and prove (all optional, English defaults) ──
        'before_after' => [
            'label' => '前后对比（拖动滑块）', 'on' => ['home', 'page', 'product'],
            'fields' => [
                'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'Real results'],
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'See the difference'],
                'text' => ['type' => 'textarea', 'label' => '说明（可选）', 'max' => 300, 'default' => ''],
                'before_image' => ['type' => 'image', 'label' => '使用前的图片'],
                'after_image' => ['type' => 'image', 'label' => '使用后的图片（和前一张同样的构图和尺寸）'],
                'before_label' => ['type' => 'text', 'label' => '左侧标签', 'max' => 30, 'default' => 'Before'],
                'after_label' => ['type' => 'text', 'label' => '右侧标签', 'max' => 30, 'default' => 'After'],
                'start' => ['type' => 'range', 'label' => '滑块初始位置', 'min' => 10, 'max' => 90, 'step' => 5, 'unit' => '%', 'default' => 50],
            ],
        ],
        'comparison_table' => [
            'label' => '对比表格（我们 vs 其他）', 'on' => $everywhere,
            'fields' => [
                'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'Why choose us'],
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'How we compare'],
                'ours_label' => ['type' => 'text', 'label' => '我们这一列的名称（留空则用店铺名）', 'max' => 40, 'default' => ''],
                'theirs_label' => ['type' => 'text', 'label' => '对比列的名称', 'max' => 40, 'default' => 'Others'],
            ],
            'blocks' => ['row' => ['label' => '对比项', 'title_field' => 'feature', 'fields' => [
                'feature' => ['type' => 'text', 'label' => '对比项', 'max' => 80, 'default' => ''],
                'ours' => ['type' => 'text', 'label' => '我们（填 yes 显示 ✓，填 no 显示 ✗，也可以填文字）', 'max' => 40, 'default' => 'yes'],
                'theirs' => ['type' => 'text', 'label' => '其他（填 yes / no 或文字）', 'max' => 40, 'default' => 'no'],
            ]]],
            'max_blocks' => 10,
            'default_blocks' => [
                ['type' => 'row', 'settings' => ['feature' => 'Free shipping over $99', 'ours' => 'yes', 'theirs' => 'no']],
                ['type' => 'row', 'settings' => ['feature' => '30-day returns', 'ours' => 'yes', 'theirs' => '14 days']],
                ['type' => 'row', 'settings' => ['feature' => 'Warranty', 'ours' => '1 year', 'theirs' => 'no']],
                ['type' => 'row', 'settings' => ['feature' => 'Support from real people', 'ours' => 'yes', 'theirs' => 'no']],
            ],
        ],
        'timeline' => [
            'label' => '品牌时间线（发展历程）', 'on' => ['home', 'page'],
            'fields' => [
                'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'Our journey'],
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'How we got here'],
            ],
            'blocks' => ['milestone' => ['label' => '节点', 'title_field' => 'title', 'fields' => [
                'year' => ['type' => 'text', 'label' => '年份或阶段', 'max' => 20, 'default' => ''],
                'title' => ['type' => 'text', 'label' => '标题', 'max' => 80, 'default' => ''],
                'text' => ['type' => 'textarea', 'label' => '说明', 'max' => 300, 'default' => ''],
                'image' => ['type' => 'image', 'label' => '图片（可选）'],
            ]]],
            'max_blocks' => 8,
            'default_blocks' => [
                ['type' => 'milestone', 'settings' => ['year' => '2019', 'title' => 'It started with one idea', 'text' => 'We set out to make something we could not find anywhere else.']],
                ['type' => 'milestone', 'settings' => ['year' => '2021', 'title' => 'Our first collection', 'text' => 'Made in small batches and sold out within weeks.']],
                ['type' => 'milestone', 'settings' => ['year' => 'Today', 'title' => 'Shipping worldwide', 'text' => 'Loved by customers in more than 40 countries.']],
            ],
        ],
        'team' => [
            'label' => '团队介绍', 'on' => ['home', 'page'],
            'fields' => [
                'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'The team'],
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'The people behind the brand'],
                'text' => ['type' => 'textarea', 'label' => '说明（可选）', 'max' => 300, 'default' => ''],
            ],
            'blocks' => ['member' => ['label' => '成员', 'title_field' => 'name', 'fields' => [
                'image' => ['type' => 'image', 'label' => '照片（不上传则显示姓名首字母）'],
                'name' => ['type' => 'text', 'label' => '姓名', 'max' => 60, 'default' => ''],
                'role' => ['type' => 'text', 'label' => '职位', 'max' => 60, 'default' => ''],
                'bio' => ['type' => 'textarea', 'label' => '一句话介绍（可选）', 'max' => 200, 'default' => ''],
            ]]],
            'max_blocks' => 8,
            'default_blocks' => [
                ['type' => 'member', 'settings' => ['name' => 'Alex Morgan', 'role' => 'Founder & Designer']],
                ['type' => 'member', 'settings' => ['name' => 'Sam Rivera', 'role' => 'Production']],
                ['type' => 'member', 'settings' => ['name' => 'Jamie Chen', 'role' => 'Customer Care']],
            ],
        ],
        'blog_posts' => [
            'label' => '博客文章（最新几篇）', 'on' => $everywhere,
            'fields' => [
                'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'Journal'],
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'Stories & guides'],
                'limit' => ['type' => 'range', 'label' => '显示几篇', 'min' => 2, 'max' => 6, 'step' => 1, 'default' => 3],
                'show_excerpt' => ['type' => 'checkbox', 'label' => '显示摘要', 'default' => true],
                'button_label' => ['type' => 'text', 'label' => '「全部文章」按钮文字（留空不显示）', 'max' => 40, 'default' => 'Read all stories'],
            ],
        ],
        'featured_product' => [
            'label' => '单品聚焦', 'on' => ['home', 'page'],
            'fields' => [
                'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'Featured'],
                'featured_product' => ['type' => 'product', 'label' => '商品（不选则显示最新商品）'],
                'layout' => ['type' => 'select', 'label' => '版式', 'options' => ['image_left' => '左图右文', 'image_right' => '左文右图'], 'default' => 'image_left'],
                'show_description' => ['type' => 'checkbox', 'label' => '显示商品描述', 'default' => true],
                'button_label' => ['type' => 'text', 'label' => '按钮文字', 'max' => 40, 'default' => 'Add to bag'],
            ],
        ],
        'custom_html' => [
            'label' => '自定义 HTML', 'on' => ['home', 'page', 'product', 'collection', 'line', 'cart'],
            'fields' => [
                'html_help' => ['type' => 'paragraph', 'label' => '可以用常见的排版标签、图片（https）和 YouTube / Vimeo 视频；脚本、表单和样式属性会被自动去掉。'],
                'html' => ['type' => 'html', 'label' => 'HTML', 'max' => 20000, 'default' => ''],
            ],
        ],

        // ── Editorial sections (phase 3: Maison's own page structure; every theme can use them) ──
        'editorial_hero' => [
            'label' => '编辑式大图', 'on' => ['home', 'page'],
            'fields' => [
                'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'The new collection'],
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 120, 'default' => 'Made to be treasured'],
                'text' => ['type' => 'textarea', 'label' => '描述', 'max' => 400, 'default' => 'Demi-fine pieces in 925 sterling silver, finished in 18K gold.'],
                'button_label' => ['type' => 'text', 'label' => '按钮文字', 'max' => 40, 'default' => 'Discover'],
                'button_link' => ['type' => 'url', 'label' => '按钮链接', 'default' => '/collections/all'],
                'image' => ['type' => 'image', 'label' => '图片'],
                'image_secondary' => ['type' => 'image', 'label' => '第二张图（可选，与主图错位叠放）'],
                'mobile_image' => ['type' => 'image', 'label' => '手机图片（可选）'],
                'caption' => ['type' => 'text', 'label' => '图片旁的竖排小字（可选）', 'max' => 80, 'default' => ''],
                'layout' => ['type' => 'select', 'label' => '版式', 'options' => ['image_right' => '左文右图', 'image_left' => '左图右文', 'overlap' => '大图压字（标题压在图片边缘）'], 'default' => 'image_right'],
                'height' => ['type' => 'select', 'label' => '高度', 'options' => ['large' => '大', 'full' => '整屏'], 'default' => 'large'],
                'heading_size' => ['type' => 'select', 'label' => '标题大小', 'options' => ['l' => '大', 'xl' => '特大'], 'default' => 'xl'],
            ],
        ],
        'offset_collage' => [
            'label' => '错位拼贴', 'on' => ['home', 'page'],
            'fields' => [
                'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'The edit'],
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'Styled together'],
                'text' => ['type' => 'textarea', 'label' => '说明（可选）', 'max' => 300, 'default' => ''],
                'layout' => ['type' => 'select', 'label' => '版式', 'options' => ['staggered' => '错落排列', 'offset_left' => '左侧大图', 'offset_right' => '右侧大图'], 'default' => 'staggered'],
                'gap' => ['type' => 'select', 'label' => '图片间距', 'options' => ['s' => '小', 'm' => '中', 'l' => '大'], 'default' => 'm'],
            ],
            'blocks' => ['tile' => ['label' => '拼贴图', 'title_field' => 'heading', 'fields' => [
                'image' => ['type' => 'image', 'label' => '图片'],
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 80, 'default' => ''],
                'caption' => ['type' => 'text', 'label' => '说明', 'max' => 120, 'default' => ''],
                'link' => ['type' => 'url', 'label' => '链接', 'default' => ''],
                'size' => ['type' => 'select', 'label' => '图片形状', 'options' => ['tall' => '竖长', 'square' => '方形', 'wide' => '横宽'], 'default' => 'tall'],
            ]]],
            'min_blocks' => 2, 'max_blocks' => 6,
            'default_blocks' => [
                ['type' => 'tile', 'settings' => ['size' => 'tall', 'heading' => 'Necklaces', 'link' => '/collections/all']],
                ['type' => 'tile', 'settings' => ['size' => 'square', 'heading' => 'Earrings', 'link' => '/collections/all']],
                ['type' => 'tile', 'settings' => ['size' => 'wide', 'heading' => 'Rings', 'link' => '/collections/all']],
            ],
        ],
        'image_band' => [
            'label' => '整屏横向图片带', 'on' => ['home', 'page', 'collection'],
            'fields' => [
                'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => ''],
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'In the details'],
                'image_height' => ['type' => 'select', 'label' => '图片高度', 'options' => ['m' => '中', 'l' => '大', 'xl' => '特大'], 'default' => 'l'],
                'tile_width' => ['type' => 'select', 'label' => '图片宽度', 'options' => ['narrow' => '窄（竖图）', 'wide' => '宽（横图）'], 'default' => 'narrow'],
                'show_arrows' => ['type' => 'checkbox', 'label' => '显示左右箭头', 'default' => true],
                'show_captions' => ['type' => 'checkbox', 'label' => '显示图片说明', 'default' => true],
            ],
            'blocks' => ['image' => ['label' => '图片', 'title_field' => 'caption', 'fields' => [
                'image' => ['type' => 'image', 'label' => '图片'],
                'caption' => ['type' => 'text', 'label' => '说明', 'max' => 80, 'default' => ''],
                'link' => ['type' => 'url', 'label' => '链接', 'default' => ''],
            ]]],
            'min_blocks' => 0, 'max_blocks' => 12,
            'default_blocks' => [
                ['type' => 'image', 'settings' => ['caption' => 'Layered']],
                ['type' => 'image', 'settings' => ['caption' => 'Stacked']],
                ['type' => 'image', 'settings' => ['caption' => 'Gifted']],
                ['type' => 'image', 'settings' => ['caption' => 'Everyday']],
            ],
        ],
        'editorial_slideshow' => [
            'label' => '大幅幻灯片（带进度条）', 'on' => ['home', 'page'], 'max_per_page' => 1,
            'fields' => [
                'height' => ['type' => 'select', 'label' => '高度', 'options' => ['l' => '大', 'xl' => '特大', 'full' => '整屏'], 'default' => 'full'],
                'autoplay' => ['type' => 'checkbox', 'label' => '自动播放', 'default' => true],
                'interval' => ['type' => 'range', 'label' => '切换间隔', 'min' => 4, 'max' => 12, 'step' => 1, 'unit' => '秒', 'default' => 6],
                'transition' => ['type' => 'select', 'label' => '切换效果', 'options' => ['fade' => '淡入淡出', 'slide' => '滑动'], 'default' => 'fade'],
                'overlay' => ['type' => 'range', 'label' => '图片遮罩', 'min' => 0, 'max' => 70, 'step' => 5, 'unit' => '%', 'default' => 20],
                'show_counter' => ['type' => 'checkbox', 'label' => '显示页码（01 / 03）', 'default' => true],
            ],
            'blocks' => ['slide' => ['label' => '幻灯片', 'title_field' => 'heading', 'fields' => [
                'image' => ['type' => 'image', 'label' => '图片（电脑）'],
                'mobile_image' => ['type' => 'image', 'label' => '图片（手机，可选，竖图更好）'],
                'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => ''],
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 120, 'default' => ''],
                'text' => ['type' => 'textarea', 'label' => '说明', 'max' => 300, 'default' => ''],
                'button_label' => ['type' => 'text', 'label' => '按钮文字', 'max' => 40, 'default' => ''],
                'button_link' => ['type' => 'url', 'label' => '按钮链接', 'default' => ''],
                'text_position' => ['type' => 'select', 'label' => '文字位置', 'options' => ['bottom_left' => '左下', 'bottom_center' => '底部居中', 'middle_left' => '左侧居中', 'middle_center' => '正中'], 'default' => 'bottom_left'],
                'text_color' => ['type' => 'select', 'label' => '文字颜色', 'options' => ['light' => '白色', 'dark' => '深色'], 'default' => 'light'],
            ]]],
            'min_blocks' => 1, 'max_blocks' => 8,
            'default_blocks' => [
                ['type' => 'slide', 'settings' => ['heading' => 'The Gold Edit', 'button_label' => 'Shop now', 'button_link' => '/collections/all']],
                ['type' => 'slide', 'settings' => ['heading' => 'Pearls, reimagined', 'button_label' => 'Shop now', 'button_link' => '/collections/all']],
                ['type' => 'slide', 'settings' => ['heading' => 'Made for gifting', 'button_label' => 'Shop now', 'button_link' => '/collections/all']],
            ],
        ],

        // ── Product page ──
        'main_product' => [
            'label' => '商品信息（图片、价格、购买）', 'on' => ['product'], 'max_per_page' => 1,
            'fields' => [
                'blocks_help' => ['type' => 'paragraph', 'label' => '商品信息由下面的内容块组成：可以调整顺序、隐藏，或加入自定义文字、折叠说明和搭配推荐。'],
                'gallery_layout' => ['type' => 'select', 'label' => '图片排列', 'options' => ['thumbs_below' => '缩略图在下方', 'thumbs_left' => '缩略图在左侧（竖排）', 'stacked' => '大图依次排列'], 'default' => 'thumbs_below'],
                // Phase 3: "editorial" = the image column stays put while the details scroll ("standard" = today's page)
                'page_layout' => ['type' => 'select', 'label' => '页面版式', 'options' => ['standard' => '标准（图片和信息并排）', 'editorial' => '编辑式（大图列固定，信息随页面滚动）'], 'default' => 'standard'],
            ],
            'blocks' => [
                'title' => ['label' => '标题', 'limit' => 1, 'fields' => [
                    'show_eyebrow' => ['type' => 'checkbox', 'label' => '显示标题上方的小字（品牌 / 分类）', 'default' => true],
                    'show_rating' => ['type' => 'checkbox', 'label' => '显示评分', 'default' => true],
                ]],
                'price' => ['label' => '价格', 'limit' => 1, 'fields' => []],
                'variant_picker' => ['label' => '规格选择', 'limit' => 1, 'required' => true, 'fields' => []],
                'buy_buttons' => ['label' => '购买按钮', 'limit' => 1, 'required' => true, 'fields' => []],
                'perks' => ['label' => '购买保障', 'limit' => 1, 'fields' => [
                    'perks_help' => ['type' => 'paragraph', 'label' => '保障文字在「主题设置 › 商品页 › 购买保障」里修改。'],
                ]],
                'description' => ['label' => '商品描述', 'limit' => 1, 'fields' => []],
                'custom_text' => ['label' => '自定义文字', 'title_field' => 'text', 'fields' => [
                    'text' => ['type' => 'richtext', 'label' => '文字', 'max' => 1000, 'default' => '<p>Material: 925 sterling silver, 18K gold plated</p>'],
                    'style' => ['type' => 'select', 'label' => '样式', 'options' => ['plain' => '普通文字', 'boxed' => '带底色的提示框'], 'default' => 'plain'],
                ]],
                'accordion' => ['label' => '折叠说明', 'title_field' => 'heading', 'fields' => [
                    'heading' => ['type' => 'text', 'label' => '标题', 'max' => 80, 'default' => 'Size & fit'],
                    'source' => ['type' => 'select', 'label' => '内容', 'options' => ['custom' => '自己填写', 'description' => '商品描述'], 'default' => 'custom'],
                    'content' => ['type' => 'richtext', 'label' => '内容', 'max' => 4000, 'default' => '', 'visible_if' => ['source' => ['custom']]],
                    'open' => ['type' => 'checkbox', 'label' => '默认展开', 'default' => false],
                ]],
                'complementary' => ['label' => '搭配推荐', 'limit' => 1, 'fields' => [
                    'heading' => ['type' => 'text', 'label' => '标题', 'max' => 80, 'default' => 'Complete the look'],
                    'limit' => ['type' => 'range', 'label' => '显示数量', 'min' => 2, 'max' => 4, 'step' => 1, 'default' => 3],
                ]],
            ],
            'min_blocks' => 2, 'max_blocks' => 16,
            'default_blocks' => [['type' => 'title'], ['type' => 'price'], ['type' => 'variant_picker'], ['type' => 'buy_buttons'], ['type' => 'perks']],
            'legacy_blocks' => ['special' => 'main_product', 'fields' => ['show_perks' => ['type' => 'checkbox', 'label' => '显示购买保障', 'default' => true]]],
        ],
        'product_specs' => [
            'label' => '规格参数（卖点、参数表、材质、认证、资料下载）', 'on' => ['product'], 'max_per_page' => 1,
            'fields' => [
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'Details & specifications'],
                'show_highlights' => ['type' => 'checkbox', 'label' => '显示卖点', 'default' => true],
                'show_materials' => ['type' => 'checkbox', 'label' => '显示材质和保养', 'default' => true],
                'show_certifications' => ['type' => 'checkbox', 'label' => '显示认证标志', 'default' => true],
                'show_downloads' => ['type' => 'checkbox', 'label' => '显示资料下载', 'default' => true],
                'show_compare' => ['type' => 'checkbox', 'label' => '显示“加入对比”', 'default' => true],
            ],
        ],
        'shipping_eta' => [
            'label' => '预计送达', 'on' => ['product'], 'max_per_page' => 1,
            'fields' => [
                'per_country' => ['type' => 'checkbox', 'label' => '按买家所在国家计算（用「设置 → 运费」里的运输天数和截单时间）', 'default' => true],
                'processing' => ['type' => 'range', 'label' => '备货天数（没有国家设置时用）', 'min' => 0, 'max' => 10, 'step' => 1, 'unit' => '天', 'default' => 1],
                'transit_min' => ['type' => 'range', 'label' => '运输最少天数', 'min' => 1, 'max' => 40, 'step' => 1, 'unit' => '天', 'default' => 5],
                'transit_max' => ['type' => 'range', 'label' => '运输最多天数', 'min' => 1, 'max' => 60, 'step' => 1, 'unit' => '天', 'default' => 10],
                'note' => ['type' => 'text', 'label' => '补充说明（可选）', 'max' => 120, 'default' => ''],
            ],
        ],
        'product_reviews' => [
            'label' => '商品评价', 'on' => ['product'], 'max_per_page' => 1,
            'fields' => [],
        ],
        'product_qa' => [
            'label' => '商品问答', 'on' => ['product'], 'max_per_page' => 1,
            'fields' => [
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'Questions & answers'],
                'limit' => ['type' => 'range', 'label' => '先显示几条', 'min' => 2, 'max' => 20, 'step' => 1, 'default' => 5],
                'show_form' => ['type' => 'checkbox', 'label' => '显示提问表单', 'default' => true],
                'show_search' => ['type' => 'checkbox', 'label' => '显示搜索框（问答多于 5 条时）', 'default' => true],
            ],
        ],
        'frequently_bought' => [
            'label' => '搭配购买', 'on' => ['product'], 'max_per_page' => 1,
            'fields' => [],
        ],
        'recently_viewed' => [
            'label' => '最近浏览', 'on' => $everywhere,
            'fields' => [
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'Recently viewed'],
                'limit' => ['type' => 'range', 'label' => '最多显示', 'min' => 2, 'max' => 12, 'step' => 1, 'default' => 6],
                ...$grid,
            ],
        ],
        'related_products' => [
            'label' => '相关推荐', 'on' => ['product'],
            'fields' => [
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'You may also like'],
                'source' => ['type' => 'select', 'label' => '推荐哪些商品', 'options' => ['related' => '同分类的商品', 'bestsellers' => '本市场热卖', 'newest' => '最新上架'], 'default' => 'related'],
                'limit' => ['type' => 'range', 'label' => '显示数量', 'min' => 2, 'max' => 12, 'step' => 1, 'default' => 4],
                ...$grid,
            ],
        ],

        // ── Brand story & trust (premium home pages) ──
        'brand_story' => [
            'label' => '品牌故事（大图 + 创始人寄语 + 签名）', 'on' => ['home', 'page', 'line'],
            'fields' => [
                'image' => ['type' => 'image', 'label' => '大图（工坊、创始人或产品场景）'],
                'image_position' => ['type' => 'select', 'label' => '图片位置', 'options' => ['left' => '左边', 'right' => '右边', 'full' => '通栏背景'], 'default' => 'left'],
                'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'Our story'],
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 120, 'default' => 'Made with intention, worn for a lifetime'],
                'text' => ['type' => 'textarea', 'label' => '品牌故事（空一行分段）', 'max' => 1500, 'default' => "We started in a small studio with one belief: beautiful things should be made honestly and built to last.\n\nEvery piece is designed in-house, made in small batches and checked by hand before it reaches you."],
                'signature' => ['type' => 'text', 'label' => '签名（例如创始人名字）', 'max' => 60, 'default' => ''],
                'signature_title' => ['type' => 'text', 'label' => '签名下方的头衔', 'max' => 80, 'default' => 'Founder'],
                'button_label' => ['type' => 'text', 'label' => '按钮文字（可选）', 'max' => 40, 'default' => ''],
                'button_link' => ['type' => 'url', 'label' => '按钮链接', 'default' => '/pages/about'],
                'tone' => ['type' => 'select', 'label' => '背景', 'options' => ['plain' => '页面背景', 'muted' => '浅色底', 'dark' => '深色底'], 'default' => 'muted'],
            ],
        ],
        'stats_band' => [
            'label' => '数字背书（国家数、客户数、评分…）', 'on' => $everywhere,
            'fields' => [
                'heading' => ['type' => 'text', 'label' => '标题（可选）', 'max' => 100, 'default' => ''],
                'auto' => ['type' => 'checkbox', 'label' => '用店铺真实数据替换前三个数字（销往国家数、客户数、平均评分）', 'default' => false],
                'tone' => ['type' => 'select', 'label' => '背景', 'options' => ['plain' => '页面背景', 'muted' => '浅色底', 'dark' => '深色底'], 'default' => 'plain'],
            ],
            'blocks' => ['stat' => $statBlock], 'max_blocks' => 6,
            'legacy_blocks' => $legacy('stat', 4, ['value' => 'stat{n}_value', 'label' => 'stat{n}_label'], [], $stats),
        ],
        'certifications_bar' => [
            'label' => '认证标志条', 'on' => $everywhere,
            'fields' => [
                'heading' => ['type' => 'text', 'label' => '标题（可选）', 'max' => 100, 'default' => 'Certified quality'],
                'source' => ['type' => 'select', 'label' => '显示哪些认证', 'options' => ['products' => '在售商品上填写的全部认证', 'manual' => '只显示下面填写的', 'both' => '两者都显示'], 'default' => 'products'],
                'manual' => ['type' => 'textarea', 'label' => '手动填写的认证（每行一个，例如 ISO 9001、SGS Tested）', 'max' => 400, 'default' => ''],
                'note' => ['type' => 'text', 'label' => '补充说明（可选）', 'max' => 160, 'default' => ''],
            ],
        ],
        'press_logos' => [
            'label' => '媒体报道 Logo 墙', 'on' => $everywhere,
            'fields' => [
                'heading' => ['type' => 'text', 'label' => '标题（可选）', 'max' => 100, 'default' => 'As seen in'],
                'quote' => ['type' => 'text', 'label' => '引用一句报道（可选）', 'max' => 200, 'default' => ''],
                'quote_source' => ['type' => 'text', 'label' => '引用出处', 'max' => 60, 'default' => ''],
                'grayscale' => ['type' => 'checkbox', 'label' => 'Logo 显示为灰色（悬停变彩色）', 'default' => true],
            ],
            'blocks' => ['logo' => $logoBlock], 'max_blocks' => 12,
            'legacy_blocks' => $legacy('logo', 6, ['logo' => 'logo{n}', 'name' => 'name{n}', 'link' => 'link{n}'], ['logo', 'name'], $press),
        ],

        // ── Product lines / brands ──
        'line_showcase' => [
            'label' => '产品线 / 品牌展示', 'on' => ['home', 'page', 'product', 'collection'],
            'fields' => [
                'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'Our lines'],
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'Shop by line'],
                'style' => ['type' => 'select', 'label' => '样式', 'options' => ['cards' => '大图卡片', 'logos' => '品牌 Logo 墙'], 'default' => 'cards'],
                ...$showcase,
                'columns' => ['type' => 'select', 'label' => '每行几个（电脑）', 'options' => ['2' => '2 个', '3' => '3 个', '4' => '4 个'], 'default' => '3'],
                'show_tagline' => ['type' => 'checkbox', 'label' => '显示一句话介绍', 'default' => true],
                'show_count' => ['type' => 'checkbox', 'label' => '显示商品数量', 'default' => true],
            ],
        ],
        'line_hero' => [
            'label' => '产品线横幅（图片、Logo、故事、卖点）', 'on' => ['line'], 'max_per_page' => 1,
            'fields' => [
                'height' => ['type' => 'select', 'label' => '横幅高度', 'options' => ['small' => '小', 'medium' => '中', 'large' => '大'], 'default' => 'medium'],
                'overlay' => ['type' => 'range', 'label' => '图片遮罩', 'min' => 0, 'max' => 70, 'step' => 5, 'unit' => '%', 'default' => 35],
                'show_story' => ['type' => 'checkbox', 'label' => '显示品牌故事', 'default' => true],
                'show_highlights' => ['type' => 'checkbox', 'label' => '显示卖点', 'default' => true],
                'show_series' => ['type' => 'checkbox', 'label' => '显示子系列入口', 'default' => true],
            ],
        ],

        // ── Physical stores (门店地图) ──
        'store_locator' => [
            'label' => '门店地图（营业时间、地址、导航）', 'on' => ['home', 'page', 'product', 'collection', 'line'],
            'fields' => [
                'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'Visit us'],
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'Our stores'],
                'text' => ['type' => 'text', 'label' => '说明（可选）', 'max' => 200, 'default' => ''],
                'limit' => ['type' => 'select', 'label' => '最多显示几家', 'options' => ['2' => '2 家', '3' => '3 家', '4' => '4 家', '6' => '6 家'], 'default' => '3'],
                'show_map' => ['type' => 'checkbox', 'label' => '显示地图（OpenStreetMap，无需密钥）', 'default' => true],
            ],
        ],

        // ── Collection page ──
        'collection_banner' => [
            'label' => '分类标题和介绍', 'on' => ['collection'], 'max_per_page' => 1,
            'fields' => [
                'show_image' => ['type' => 'checkbox', 'label' => '显示分类图片作为横幅', 'default' => false],
                'show_description' => ['type' => 'checkbox', 'label' => '显示分类介绍', 'default' => true],
                'align' => ['type' => 'select', 'label' => '对齐', 'options' => ['center' => '居中', 'left' => '左对齐'], 'default' => 'center'],
            ],
        ],
        'collection_grid' => [
            'label' => '商品列表（筛选、排序、分页）', 'on' => ['collection', 'line'], 'max_per_page' => 1,
            'fields' => [
                ...$grid,
                'show_sort' => ['type' => 'checkbox', 'label' => '显示排序', 'default' => true],
                'show_filters' => ['type' => 'checkbox', 'label' => '显示筛选（尺码、颜色、价格、有货）', 'default' => true],
            ],
        ],

        // ── Cart ──
        'cart_main' => [
            'label' => '购物车商品和结算', 'on' => ['cart'], 'max_per_page' => 1,
            'fields' => [],
        ],
        'cart_upsell' => [
            'label' => '凑单推荐', 'on' => ['cart'], 'max_per_page' => 1,
            'fields' => [
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'You might also like'],
                'limit' => ['type' => 'range', 'label' => '显示数量', 'min' => 2, 'max' => 8, 'step' => 1, 'default' => 4],
            ],
        ],
    ],

    // Where each of the theme's own blocks can go (blocks without an entry: home and campaign pages)
    'placement' => [
        'hero' => ['home', 'page'], 'collection_list' => ['home', 'page', 'collection', 'line'], 'featured_products' => $everywhere,
        'image_text' => $everywhere, 'rich_text' => $everywhere, 'newsletter' => $everywhere, 'features' => $everywhere,
        'faq' => $everywhere, 'video' => ['home', 'page', 'product', 'collection'], 'testimonials' => $everywhere,
    ],

    'templates' => [
        'product' => ['label' => '商品页', 'fixed' => 'main_product', 'default' => ['main_product', 'shipping_eta', 'product_specs', 'product_reviews', 'product_qa', 'frequently_bought', 'related_products', 'recently_viewed']],
        'collection' => ['label' => '分类页', 'fixed' => 'collection_grid', 'default' => ['collection_banner', 'collection_grid']],
        'line' => ['label' => '产品线页', 'fixed' => 'collection_grid', 'default' => ['line_hero', 'collection_grid']],
        'cart' => ['label' => '购物车', 'fixed' => 'cart_main', 'default' => ['cart_main', 'cart_upsell']],
        'page' => ['label' => '活动页', 'default' => ['hero', 'featured_products']],
    ],

    // Shape and spacing settings every theme gets (settings group "style")
    'style' => [
        'label' => '版式风格',
        'fields' => [
            'radius' => ['type' => 'select', 'label' => '圆角', 'options' => ['theme' => '主题默认', '0' => '直角', '6' => '小', '12' => '中', '20' => '大'], 'default' => 'theme'],
            'buttons' => ['type' => 'select', 'label' => '按钮形状', 'options' => ['theme' => '主题默认', 'square' => '方形', 'rounded' => '圆角', 'pill' => '胶囊'], 'default' => 'theme'],
            'cards' => ['type' => 'select', 'label' => '商品卡片', 'options' => ['theme' => '主题默认', 'plain' => '无边框', 'bordered' => '描边', 'shadow' => '阴影'], 'default' => 'theme'],
            'image_ratio' => ['type' => 'select', 'label' => '商品图片比例', 'options' => ['4/5' => '4:5 竖图', '3/4' => '3:4 竖图', '1/1' => '1:1 方图', '4/3' => '4:3 横图'], 'default' => '4/5'],
            'density' => ['type' => 'select', 'label' => '模块间距', 'options' => ['compact' => '紧凑（适合促销）', 'regular' => '标准', 'airy' => '宽松（适合品牌）'], 'default' => 'regular'],
            'animation' => ['type' => 'select', 'label' => '滚动动效', 'options' => ['none' => '无', 'subtle' => '轻柔渐显', 'expressive' => '明显（错落入场）'], 'default' => 'none'],
        ],
    ],

    /*
     | Extra fields for the theme's own settings groups (header, footer) and a new "cards" group, merged into
     | every theme by config/themes.php. Every new field defaults to today's look ("theme" = what the theme does).
     */
    'settings_extra' => [
        'header' => [
            'label' => '页头',
            'fields' => [
                'layout' => ['type' => 'select', 'label' => '页头布局', 'options' => ['theme' => '主题默认', 'logo_left' => 'Logo 居左', 'logo_center' => 'Logo 居中（菜单在左）', 'logo_center_menu_below' => 'Logo 居中，菜单在下方'], 'default' => 'theme'],
                'sticky' => ['type' => 'select', 'label' => '滚动时页头', 'options' => ['always' => '始终固定在顶部', 'scroll_up' => '往上滚时出现', 'none' => '不固定'], 'default' => 'always'],
                'transparent_on_home' => ['type' => 'checkbox', 'label' => '首页首屏页头透明（叠在首屏大图或轮播上）', 'default' => false],
                'logo_inverse' => ['type' => 'image', 'label' => '透明页头时的 Logo（浅色版，可选）', 'visible_if' => ['transparent_on_home' => [true]]],
                'announcement_messages' => ['type' => 'textarea', 'label' => '轮播公告（每行一条，填写后代替上面的公告内容）', 'max' => 600, 'default' => ''],
                'announcement_style' => ['type' => 'select', 'label' => '公告栏颜色', 'options' => ['theme' => '主题默认', 'ink' => '深色', 'primary' => '主色', 'accent' => '点缀色', 'soft' => '浅色'], 'default' => 'theme'],
                'search_style' => ['type' => 'select', 'label' => '搜索方式', 'options' => ['page' => '打开搜索页', 'overlay' => '在当前页弹出搜索框（边输入边出结果）'], 'default' => 'page'],
            ],
        ],
        'footer' => [
            'label' => '页脚',
            'fields' => [
                'layout' => ['type' => 'select', 'label' => '页脚布局', 'options' => ['centered' => '居中', 'columns' => '分栏（菜单按一级分栏）'], 'default' => 'centered'],
                'instagram' => ['type' => 'url', 'label' => 'Instagram 链接', 'default' => ''],
                'tiktok' => ['type' => 'url', 'label' => 'TikTok 链接', 'default' => ''],
                'pinterest' => ['type' => 'url', 'label' => 'Pinterest 链接', 'default' => ''],
                'facebook' => ['type' => 'url', 'label' => 'Facebook 链接', 'default' => ''],
                'youtube' => ['type' => 'url', 'label' => 'YouTube 链接', 'default' => ''],
                'show_newsletter' => ['type' => 'checkbox', 'label' => '页脚显示订阅框', 'default' => false],
                'newsletter_heading' => ['type' => 'text', 'label' => '订阅框标题', 'max' => 80, 'default' => 'Join our newsletter', 'visible_if' => ['show_newsletter' => [true]]],
                'newsletter_text' => ['type' => 'text', 'label' => '订阅框说明', 'max' => 160, 'default' => 'New arrivals, restocks and members-only offers.', 'visible_if' => ['show_newsletter' => [true]]],
                'show_payment_icons' => ['type' => 'checkbox', 'label' => '显示可用的支付方式', 'default' => false],
            ],
        ],
        'cards' => [
            'label' => '商品卡片',
            'fields' => [
                'hover' => ['type' => 'select', 'label' => '鼠标悬停', 'options' => ['zoom' => '图片轻微放大', 'second_image' => '切换到第二张图', 'none' => '无变化'], 'default' => 'zoom'],
                'price_color' => ['type' => 'select', 'label' => '价格颜色', 'options' => ['theme' => '主题默认', 'ink' => '文字色（黑色）', 'primary' => '主色'], 'default' => 'theme'],
                'badge_style' => ['type' => 'select', 'label' => '角标样式', 'options' => ['theme' => '主题默认', 'solid' => '实底', 'outline' => '描边', 'text' => '纯文字'], 'default' => 'theme'],
                'show_new_badge' => ['type' => 'range', 'label' => '新品角标（上架多少天内显示，0 = 不显示）', 'min' => 0, 'max' => 90, 'step' => 1, 'unit' => '天', 'default' => 0],
                'quick_add' => ['type' => 'checkbox', 'label' => '卡片上显示「快速加购」（不用进商品页就能选规格加入购物袋）', 'default' => false],
            ],
        ],
        'cart' => [
            'label' => '购物袋',
            'fields' => [
                'type' => ['type' => 'select', 'label' => '加入购物袋后', 'options' => ['page' => '打开购物车页面', 'drawer' => '从侧边滑出购物袋'], 'default' => 'page'],
                'free_shipping_bar' => ['type' => 'checkbox', 'label' => '侧边购物袋里显示「还差多少免运费」进度条', 'default' => true, 'visible_if' => ['type' => ['drawer']]],
            ],
        ],
        'custom' => [
            'label' => '自定义代码',
            'fields' => [
                'css_help' => ['type' => 'paragraph', 'label' => '写在这里的 CSS 作用于整个店铺。为了安全，外部 @import、脚本和 < 符号会被自动去掉。'],
                'css' => ['type' => 'css', 'label' => '自定义 CSS（整个店铺）', 'max' => 20000, 'default' => ''],
            ],
        ],
    ],

    /*
     | Header / footer regions: blocks the merchant adds to the page header (mega menu panels) and footer (extra
     | columns). Every theme gets them; old configs have none.
     */
    'regions' => [
        'header' => ['label' => '页头', 'settings_group' => 'header', 'max_blocks' => 8, 'blocks' => [
            'mega_menu' => ['label' => '大图菜单', 'title_field' => 'menu_title', 'fields' => [
                'menu_title' => ['type' => 'text', 'label' => '挂在哪个一级菜单下（填写菜单名称）', 'max' => 60, 'default' => ''],
                'image' => ['type' => 'image', 'label' => '图片'],
                'image_link' => ['type' => 'url', 'label' => '图片链接', 'default' => ''],
                'image_caption' => ['type' => 'text', 'label' => '图片说明', 'max' => 60, 'default' => ''],
                'promo_heading' => ['type' => 'text', 'label' => '推广标题', 'max' => 80, 'default' => ''],
                'promo_text' => ['type' => 'text', 'label' => '推广说明', 'max' => 160, 'default' => ''],
                'promo_button' => ['type' => 'text', 'label' => '推广按钮文字', 'max' => 40, 'default' => ''],
                'promo_link' => ['type' => 'url', 'label' => '推广链接', 'default' => ''],
            ]],
        ]],
        'footer' => ['label' => '页脚', 'settings_group' => 'footer', 'max_blocks' => 4, 'blocks' => [
            'text' => ['label' => '文字栏', 'title_field' => 'heading', 'fields' => [
                'heading' => ['type' => 'text', 'label' => '标题', 'max' => 60, 'default' => ''],
                'text' => ['type' => 'richtext', 'label' => '文字', 'max' => 600, 'default' => ''],
            ]],
            'image' => ['label' => '图片栏', 'title_field' => 'caption', 'fields' => [
                'image' => ['type' => 'image', 'label' => '图片'],
                'link' => ['type' => 'url', 'label' => '链接', 'default' => ''],
                'caption' => ['type' => 'text', 'label' => '说明', 'max' => 80, 'default' => ''],
            ]],
        ]],
    ],

    /* Extra fields for the theme's own blocks (hero, collection list…), appended by config/themes.php. Defaults = today's look. */
    'section_fields' => [
        'hero' => [
            // Redefined in place (config/themes.php replaces existing keys): adds the full-screen height
            'height' => ['type' => 'select', 'label' => '高度', 'options' => ['small' => '小', 'medium' => '中', 'large' => '大', 'full' => '整屏'], 'default' => 'medium'],
            'layout' =>['type' => 'select', 'label' => '版式', 'options' => ['full' => '通栏大图', 'boxed' => '居中卡片大图', 'split_left' => '左图右文', 'split_right' => '左文右图'], 'default' => 'full'],
            'content_position' => ['type' => 'select', 'label' => '文字位置', 'options' => [
                'top_left' => '左上', 'top_center' => '顶部居中', 'top_right' => '右上',
                'middle_left' => '左侧居中', 'middle_center' => '正中', 'middle_right' => '右侧居中',
                'bottom_left' => '左下', 'bottom_center' => '底部居中', 'bottom_right' => '右下',
            ], 'default' => 'middle_center', 'visible_if' => ['layout' => ['full', 'boxed']]],
            'text_color' => ['type' => 'select', 'label' => '文字颜色', 'options' => ['auto' => '自动', 'light' => '白色', 'dark' => '深色'], 'default' => 'auto'],
            'mobile_image' => ['type' => 'image', 'label' => '手机图片（可选，竖图更好）'],
            'video_url' => ['type' => 'url', 'label' => '背景视频（MP4 链接，可选；图片作为封面）', 'default' => '', 'visible_if' => ['layout' => ['full', 'boxed']]],
            'button2_label' => ['type' => 'text', 'label' => '第二个按钮文字（可选）', 'max' => 40, 'default' => ''],
            'button2_link' => ['type' => 'url', 'label' => '第二个按钮链接', 'default' => ''],
            'overlay_style' => ['type' => 'select', 'label' => '遮罩样式', 'options' => ['flat' => '整图均匀', 'gradient' => '底部渐变'], 'default' => 'flat'],
        ],
        'collection_list' => [
            ...$moreCollections,
            'style' => ['type' => 'select', 'label' => '卡片样式', 'options' => ['below' => '名称在图片下方', 'overlay' => '名称叠在图片上', 'mosaic' => '大小拼贴', 'rail' => '横向滑动'], 'default' => 'below'],
            'ratio' => ['type' => 'select', 'label' => '图片比例', 'options' => ['theme' => '主题默认', '1/1' => '1:1 方图', '3/4' => '3:4 竖图', '4/5' => '4:5 竖图'], 'default' => 'theme'],
        ],
        'featured_products' => [
            'layout' => ['type' => 'select', 'label' => '排列方式', 'options' => ['grid' => '网格', 'carousel' => '横向滑动（带箭头）'], 'default' => 'grid'],
            'heading_align' => ['type' => 'select', 'label' => '标题对齐', 'options' => ['center' => '居中', 'left' => '左对齐'], 'default' => 'center'],
        ],
        'newsletter' => [
            'layout' => ['type' => 'select', 'label' => '版式', 'options' => ['centered' => '居中', 'split' => '左图右文'], 'default' => 'centered'],
            'image' => ['type' => 'image', 'label' => '图片', 'visible_if' => ['layout' => ['split']]],
            'incentive' => ['type' => 'text', 'label' => '优惠提示（可选，例如 Get 10% off your first order）', 'max' => 80, 'default' => ''],
            'disclaimer' => ['type' => 'text', 'label' => '表单下方的小字（可选，例如隐私说明）', 'max' => 200, 'default' => ''],
        ],
    ],

    /*
     | Style kits: a starting look for a region. Applying one sets these settings in the editor (in a
     | market, they become the market's own). Colours keep the merchant's primary (brand) colour;
     | fonts only apply when the theme offers them.
     */
    'kits' => [
        'us_clean' => [
            'name' => '美国 · 大图简洁', 'description' => '白底黑字、留白多、粗体无衬线，突出品牌和大图',
            'settings' => ['colors.background' => '#FFFFFF', 'colors.text' => '#111111', 'colors.accent' => '#E8E8E8',
                'typography.heading_font' => ['Plus Jakarta Sans', 'Playfair Display'], 'typography.body_font' => 'Inter',
                'style.radius' => '6', 'style.buttons' => 'square', 'style.cards' => 'plain', 'style.image_ratio' => '3/4', 'style.density' => 'airy'],
        ],
        'eu_minimal' => [
            'name' => '欧洲 · 极简可信', 'description' => '低饱和、细字体、小圆角，信息克制，适合含税和退货说明',
            'settings' => ['colors.background' => '#FAFAF7', 'colors.text' => '#2B2B2B', 'colors.accent' => '#E9E4DA',
                'typography.heading_font' => ['DM Sans', 'Cormorant Garamond'], 'typography.body_font' => ['Inter', 'Lato'],
                'style.radius' => '0', 'style.buttons' => 'square', 'style.cards' => 'plain', 'style.image_ratio' => '4/5', 'style.density' => 'airy'],
        ],
        'latam_promo' => [
            'name' => '拉美 · 热闹促销', 'description' => '高饱和点缀色、大圆角胶囊按钮，适合优惠券、分期和限时抢购',
            'settings' => ['colors.background' => '#FFFFFF', 'colors.text' => '#1C1C1C', 'colors.accent' => '#FFD43B',
                'typography.heading_font' => ['Poppins', 'Playfair Display'], 'typography.body_font' => ['Jost', 'Inter'],
                'style.radius' => '20', 'style.buttons' => 'pill', 'style.cards' => 'shadow', 'style.image_ratio' => '1/1', 'style.density' => 'compact'],
        ],
        'sea_mobile' => [
            'name' => '东南亚 · 高密度移动端', 'description' => '红橙点缀、紧凑卡片、方图，首屏就能看到商品',
            'settings' => ['colors.background' => '#F6F6F6', 'colors.text' => '#222222', 'colors.accent' => '#FF5A36',
                'typography.heading_font' => ['Poppins', 'Playfair Display'], 'typography.body_font' => 'Inter',
                'style.radius' => '6', 'style.buttons' => 'rounded', 'style.cards' => 'bordered', 'style.image_ratio' => '1/1', 'style.density' => 'compact'],
        ],
        'me_luxe' => [
            'name' => '中东 · 深色金调', 'description' => '深底金色点缀、衬线标题，适合礼品和高客单价商品（配合阿语从右到左排版）',
            'settings' => ['colors.background' => '#FFFDF8', 'colors.text' => '#1F1A14', 'colors.accent' => '#C9A24B',
                'typography.heading_font' => ['Playfair Display', 'Cinzel'], 'typography.body_font' => ['Lato', 'Inter'],
                'style.radius' => '0', 'style.buttons' => 'square', 'style.cards' => 'plain', 'style.image_ratio' => '3/4', 'style.density' => 'airy'],
        ],
        'jewelry_luxe' => [
            'name' => '高端饰品 · 金调极简', 'description' => '象牙白底、墨黑文字、金色细线点缀、高对比衬线标题，4:5 竖图大留白，适合金饰、耳环、项链（推荐配合 Luxe 主题）',
            'settings' => ['colors.background' => '#FAF8F4', 'colors.text' => '#1A1A1A', 'colors.accent' => '#C2A36B',
                'typography.heading_font' => ['Bodoni Moda', 'Cormorant Garamond', 'Playfair Display'], 'typography.body_font' => ['Jost', 'Inter'],
                'style.radius' => '0', 'style.buttons' => 'square', 'style.cards' => 'plain', 'style.image_ratio' => '4/5', 'style.density' => 'airy'],
        ],
    ],
];
