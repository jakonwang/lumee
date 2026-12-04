<?php

/*
| Theme schemas. Each theme declares:
|  - settings: global groups (colors, typography, header, footer…) → fields
|  - sections: section types merchants can add to the home page → fields
|  - default_sections: the home page a new store starts with
|
| Field types: text, textarea, url, color, select, range, checkbox, image, collection
| The admin editor renders its forms from this schema, and ThemeService
| sanitizes every saved value against it — so nothing outside the schema is stored.
*/

$headingFonts = [
    'Cormorant Garamond' => 'Cormorant Garamond（优雅衬线）',
    'Playfair Display' => 'Playfair Display（杂志感）',
    'Cinzel' => 'Cinzel（古典大写）',
    'Marcellus' => 'Marcellus（柔和罗马体）',
    'Noto Serif SC' => '思源宋体',
    'Fraunces' => 'Fraunces（复古柔和衬线）',
    'Libre Baskerville' => 'Libre Baskerville（经典书卷）',
    'Bodoni Moda' => 'Bodoni Moda（高对比衬线）',
    'Italiana' => 'Italiana（纤细时装体）',
    'Gilda Display' => 'Gilda Display（轻盈典雅）',
    'EB Garamond' => 'EB Garamond（古典书卷）',
    'Tenor Sans' => 'Tenor Sans（细长无衬线）',
];
$bodyFonts = [
    'Inter' => 'Inter（清晰现代）',
    'Jost' => 'Jost（几何感）',
    'Lato' => 'Lato（圆润友好）',
    'Noto Sans SC' => '思源黑体',
    'Montserrat' => 'Montserrat（现代几何）',
    'Nunito Sans' => 'Nunito Sans（柔和易读）',
    'Karla' => 'Karla（轻巧个性）',
    'DM Sans' => 'DM Sans（简洁利落）',
    'Manrope' => 'Manrope（科技感）',
    'Figtree' => 'Figtree（清爽圆润）',
    'Hanken Grotesk' => 'Hanken Grotesk（精致无衬线）',
];

/** Default colours of a theme's four colour schemes: ['s1' => [background, text, button, button text], …]. */
$schemeDefaults = function (array $schemes): array {
    $fields = [];
    foreach ($schemes as $n => [$bg, $text, $button, $buttonText]) {
        $fields += ["{$n}_background" => ['default' => $bg], "{$n}_text" => ['default' => $text],
            "{$n}_button" => ['default' => $button], "{$n}_button_text" => ['default' => $buttonText]];
    }

    return ['fields' => $fields];
};

$aurora = [
        'name' => 'Aurora',
        'placeholder' => '/brand/logo-mark.png',   // shown for products without a photo
        'description' => '轻奢珠宝风格：玫瑰金、象牙白、宝石色点缀',

        'settings' => [
            'colors' => [
                'label' => '颜色',
                'fields' => [
                    'primary' => ['type' => 'color', 'label' => '主色（按钮、链接、价格）', 'default' => '#B08A78'],
                    'background' => ['type' => 'color', 'label' => '页面背景', 'default' => '#FDFBF9'],
                    'text' => ['type' => 'color', 'label' => '文字颜色', 'default' => '#3E3330'],
                    'accent' => ['type' => 'color', 'label' => '点缀色（促销标签）', 'default' => '#F2B5BC'],
                ],
            ],
            'typography' => [
                'label' => '字体',
                'fields' => [
                    'heading_font' => ['type' => 'select', 'label' => '标题字体', 'options' => $headingFonts, 'default' => 'Cormorant Garamond'],
                    'body_font' => ['type' => 'select', 'label' => '正文字体', 'options' => $bodyFonts, 'default' => 'Inter'],
                    // "theme" / "100" / "normal" keep the theme's own sizes, weights and spacing (ThemeContext::styleCss)
                    'heading_scale' => ['type' => 'select', 'label' => '标题大小', 'options' => ['90' => '小（90%）', '100' => '标准（100%）', '115' => '大（115%）', '130' => '特大（130%）'], 'default' => '100'],
                    'heading_weight' => ['type' => 'select', 'label' => '标题粗细', 'options' => ['theme' => '主题默认', '300' => '细', '400' => '常规', '500' => '中等', '600' => '粗'], 'default' => 'theme'],
                    'heading_case' => ['type' => 'select', 'label' => '标题大小写', 'options' => ['normal' => '主题默认', 'uppercase' => '全部大写'], 'default' => 'normal'],
                    'body_size' => ['type' => 'select', 'label' => '正文字号', 'options' => ['theme' => '主题默认', '14' => '14 px', '15' => '15 px', '16' => '16 px'], 'default' => 'theme'],
                    'label_tracking' => ['type' => 'select', 'label' => '小标题字距', 'options' => ['normal' => '主题默认', 'wide' => '宽', 'wider' => '更宽'], 'default' => 'normal'],
                ],
            ],
            // Colour schemes a block can pick (block setting "color_scheme"; "default" = the page colours above)
            'schemes' => [
                'label' => '配色方案',
                'fields' => [
                    's1_background' => ['type' => 'color', 'label' => '配色 1 · 背景', 'default' => '#FDFBF9'],
                    's1_text' => ['type' => 'color', 'label' => '配色 1 · 文字', 'default' => '#3E3330'],
                    's1_button' => ['type' => 'color', 'label' => '配色 1 · 按钮', 'default' => '#B08A78'],
                    's1_button_text' => ['type' => 'color', 'label' => '配色 1 · 按钮文字', 'default' => '#FFFFFF'],
                    's2_background' => ['type' => 'color', 'label' => '配色 2 · 背景', 'default' => '#F5ECE6'],
                    's2_text' => ['type' => 'color', 'label' => '配色 2 · 文字', 'default' => '#3E3330'],
                    's2_button' => ['type' => 'color', 'label' => '配色 2 · 按钮', 'default' => '#3E3330'],
                    's2_button_text' => ['type' => 'color', 'label' => '配色 2 · 按钮文字', 'default' => '#FFFFFF'],
                    's3_background' => ['type' => 'color', 'label' => '配色 3 · 背景', 'default' => '#2E2624'],
                    's3_text' => ['type' => 'color', 'label' => '配色 3 · 文字', 'default' => '#F7EFEA'],
                    's3_button' => ['type' => 'color', 'label' => '配色 3 · 按钮', 'default' => '#E2C4B6'],
                    's3_button_text' => ['type' => 'color', 'label' => '配色 3 · 按钮文字', 'default' => '#2E2624'],
                    's4_background' => ['type' => 'color', 'label' => '配色 4 · 背景', 'default' => '#8E6A5B'],
                    's4_text' => ['type' => 'color', 'label' => '配色 4 · 文字', 'default' => '#FFFFFF'],
                    's4_button' => ['type' => 'color', 'label' => '配色 4 · 按钮', 'default' => '#FFFFFF'],
                    's4_button_text' => ['type' => 'color', 'label' => '配色 4 · 按钮文字', 'default' => '#5E4438'],
                ],
            ],
            'header' => [
                'label' => '页头',
                'fields' => [
                    'logo' => ['type' => 'image', 'label' => 'Logo 图片（不上传则显示店铺名称）'],
                    'logo_height' => ['type' => 'range', 'label' => 'Logo 高度', 'min' => 24, 'max' => 80, 'step' => 2, 'unit' => 'px', 'default' => 40],
                    'announcement_enabled' => ['type' => 'checkbox', 'label' => '显示顶部公告栏', 'default' => true],
                    'announcement_text' => ['type' => 'text', 'label' => '公告内容', 'max' => 120, 'default' => 'Free worldwide shipping on orders over $99'],
                    'announcement_link' => ['type' => 'url', 'label' => '公告链接（可选）'],
                ],
            ],
            'product' => [
                'label' => '商品页',
                'fields' => [
                    'perks' => ['type' => 'textarea', 'label' => '购买保障（每行一条）', 'max' => 400, 'default' => "Free worldwide shipping over \$99\n30-day easy returns\nGift-ready packaging"],
                ],
            ],
            'footer' => [
                'label' => '页脚',
                'fields' => [
                    'tagline' => ['type' => 'text', 'label' => '页脚标语', 'max' => 120, 'default' => ''],
                    'show_powered_by' => ['type' => 'checkbox', 'label' => '显示 “Powered by Lumée”', 'default' => true],
                ],
            ],
        ],

        'sections' => [
            'hero' => [
                'label' => '首屏大图',
                'max_per_page' => 3,
                'fields' => [
                    'image' => ['type' => 'image', 'label' => '背景图片（不上传则使用品牌渐变）'],
                    'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'New Collection'],
                    'heading' => ['type' => 'text', 'label' => '主标题（留空显示店铺名）', 'max' => 100, 'default' => ''],
                    'text' => ['type' => 'textarea', 'label' => '描述', 'max' => 300, 'default' => 'Delicate pieces crafted to catch the light — designed to be worn every day and treasured for a lifetime.'],
                    'button_label' => ['type' => 'text', 'label' => '按钮文字', 'max' => 40, 'default' => 'Shop Now'],
                    'button_link' => ['type' => 'url', 'label' => '按钮链接', 'default' => '#shop'],
                    'height' => ['type' => 'select', 'label' => '高度', 'options' => ['small' => '小', 'medium' => '中', 'large' => '大'], 'default' => 'medium'],
                    'overlay' => ['type' => 'range', 'label' => '图片遮罩（让文字更清晰）', 'min' => 0, 'max' => 70, 'step' => 5, 'unit' => '%', 'default' => 35],
                ],
            ],
            'featured_products' => [
                'label' => '精选商品',
                'fields' => [
                    'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'Featured'],
                    'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'Best Sellers'],
                    'collection' => ['type' => 'collection', 'label' => '商品来源（不选则显示最新商品）'],
                    'limit' =>['type' => 'range', 'label' => '显示数量', 'min' => 2, 'max' => 16, 'step' => 1, 'default' => 8],
                    'columns' => ['type' => 'select', 'label' => '每行几个（电脑端）', 'options' => ['3' => '3 个', '4' => '4 个'], 'default' => '4'],
                ],
            ],
            'collection_list' => [
                'label' => '分类展示',
                'fields' => [
                    'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'Shop by'],
                    'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'Collections'],
                    'collection_1' => ['type' => 'collection', 'label' => '分类 1（都不选则自动显示前 4 个分类）'],
                    'collection_2' => ['type' => 'collection', 'label' => '分类 2'],
                    'collection_3' => ['type' => 'collection', 'label' => '分类 3'],
                    'collection_4' => ['type' => 'collection', 'label' => '分类 4'],
                ],
            ],
            'image_text' => [
                'label' => '图文介绍',
                'fields' => [
                    'image' => ['type' => 'image', 'label' => '图片'],
                    'image_position' => ['type' => 'select', 'label' => '图片位置', 'options' => ['left' => '左侧', 'right' => '右侧'], 'default' => 'left'],
                    'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => 'Our Story'],
                    'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'Made to be treasured'],
                    'text' => ['type' => 'textarea', 'label' => '正文', 'max' => 1200, 'default' => 'Every piece is designed in-house and finished by hand with ethically sourced gemstones.'],
                    'button_label' => ['type' => 'text', 'label' => '按钮文字（可选）', 'max' => 40, 'default' => ''],
                    'button_link' => ['type' => 'url', 'label' => '按钮链接'],
                ],
            ],
            'rich_text' => [
                'label' => '文字段落',
                'fields' => [
                    'eyebrow' => ['type' => 'text', 'label' => '小标题', 'max' => 60, 'default' => ''],
                    'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'Talk about your brand'],
                    'text' => ['type' => 'textarea', 'label' => '正文', 'max' => 2000, 'default' => 'Share the story behind your jewelry, your materials and what makes each piece special.'],
                    'align' => ['type' => 'select', 'label' => '对齐', 'options' => ['center' => '居中', 'left' => '左对齐'], 'default' => 'center'],
                ],
            ],
            'newsletter' => [
                'label' => '邮件订阅',
                'fields' => [
                    'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'Join our newsletter'],
                    'text' => ['type' => 'textarea', 'label' => '说明', 'max' => 300, 'default' => 'Be the first to hear about new arrivals and members-only offers.'],
                    'button_label' => ['type' => 'text', 'label' => '按钮文字', 'max' => 40, 'default' => 'Subscribe'],
                ],
            ],
            'features' => [
                'label' => '服务亮点（三栏）',
                'fields' => [
                    'heading' => ['type' => 'text', 'label' => '标题（可选）', 'max' => 100, 'default' => ''],
                ],
                'blocks' => ['feature' => ['label' => '亮点', 'title_field' => 'title', 'fields' => [
                    'title' => ['type' => 'text', 'label' => '标题', 'max' => 60, 'default' => ''],
                    'text' => ['type' => 'text', 'label' => '说明', 'max' => 140, 'default' => ''],
                ]]],
                'max_blocks' => 6,
                'legacy_blocks' => ['block' => 'feature', 'count' => 3, 'map' => ['title' => 'item{n}_title', 'text' => 'item{n}_text'], 'present_if' => [], 'fields' => [
                    'item1_title' => ['type' => 'text', 'label' => '第 1 栏标题', 'max' => 60, 'default' => 'Free Shipping'],
                    'item1_text' => ['type' => 'text', 'label' => '第 1 栏说明', 'max' => 140, 'default' => 'On all orders over $99, worldwide.'],
                    'item2_title' => ['type' => 'text', 'label' => '第 2 栏标题', 'max' => 60, 'default' => '30-Day Returns'],
                    'item2_text' => ['type' => 'text', 'label' => '第 2 栏说明', 'max' => 140, 'default' => 'Not in love? Send it back, no questions asked.'],
                    'item3_title' => ['type' => 'text', 'label' => '第 3 栏标题', 'max' => 60, 'default' => 'Gift Ready'],
                    'item3_text' => ['type' => 'text', 'label' => '第 3 栏说明', 'max' => 140, 'default' => 'Every piece arrives in our signature box.'],
                ]],
            ],
            'faq' => [
                'label' => '常见问题（折叠）',
                'fields' => [
                    'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'Frequently asked questions'],
                ],
                'blocks' => ['question' => ['label' => '问题', 'title_field' => 'question', 'fields' => [
                    'question' => ['type' => 'text', 'label' => '问题', 'max' => 160, 'default' => ''],
                    'answer' => ['type' => 'textarea', 'label' => '回答', 'max' => 800, 'default' => ''],
                ]]],
                'max_blocks' => 20,
                'legacy_blocks' => ['block' => 'question', 'count' => 5, 'map' => ['question' => 'q{n}', 'answer' => 'a{n}'], 'present_if' => ['question'], 'fields' => [
                    'q1' => ['type' => 'text', 'label' => '问题 1', 'max' => 160, 'default' => 'How long does shipping take?'],
                    'a1' => ['type' => 'textarea', 'label' => '回答 1', 'max' => 800, 'default' => 'Orders ship within 1–2 business days and usually arrive in 5–10 days.'],
                    'q2' => ['type' => 'text', 'label' => '问题 2', 'max' => 160, 'default' => 'Can I return my order?'],
                    'a2' => ['type' => 'textarea', 'label' => '回答 2', 'max' => 800, 'default' => 'Yes — you have 30 days to return unworn items for a full refund.'],
                    'q3' => ['type' => 'text', 'label' => '问题 3', 'max' => 160, 'default' => ''],
                    'a3' => ['type' => 'textarea', 'label' => '回答 3', 'max' => 800, 'default' => ''],
                    'q4' => ['type' => 'text', 'label' => '问题 4', 'max' => 160, 'default' => ''],
                    'a4' => ['type' => 'textarea', 'label' => '回答 4', 'max' => 800, 'default' => ''],
                    'q5' => ['type' => 'text', 'label' => '问题 5', 'max' => 160, 'default' => ''],
                    'a5' => ['type' => 'textarea', 'label' => '回答 5', 'max' => 800, 'default' => ''],
                ]],
            ],
            'video' => [
                'label' => '视频',
                'fields' => [
                    'heading' => ['type' => 'text', 'label' => '标题（可选）', 'max' => 100, 'default' => ''],
                    'video_url' => ['type' => 'url', 'label' => 'YouTube 或 Vimeo 视频链接', 'default' => ''],
                    'text' => ['type' => 'textarea', 'label' => '说明（可选）', 'max' => 400, 'default' => ''],
                    'width' => ['type' => 'select', 'label' => '宽度', 'options' => ['narrow' => '居中', 'full' => '通栏'], 'default' => 'narrow'],
                ],
            ],
            'testimonials' => [
                'label' => '顾客评价',
                'fields' => [
                    'heading' => ['type' => 'text', 'label' => '标题', 'max' => 100, 'default' => 'What our customers say'],
                    'layout' => ['type' => 'select', 'label' => '版式', 'options' => ['grid' => '三栏卡片', 'quote_carousel' => '大字引言轮播', 'photo_cards' => '带照片的卡片'], 'default' => 'grid'],
                    'source_header' => ['type' => 'header', 'label' => '评价来源'],
                    'source' => ['type' => 'select', 'label' => '显示哪些评价', 'options' => ['manual' => '下面手动填写的', 'reviews' => '店铺里的真实商品评价'], 'default' => 'manual'],
                    'min_rating' => ['type' => 'select', 'label' => '只显示几星以上', 'options' => ['4' => '4 星', '5' => '5 星'], 'default' => '5', 'visible_if' => ['source' => ['reviews']]],
                    'limit' => ['type' => 'range', 'label' => '最多显示', 'min' => 3, 'max' => 12, 'step' => 1, 'default' => 6, 'visible_if' => ['source' => ['reviews']]],
                ],
                'blocks' => ['quote' => ['label' => '评价', 'title_field' => 'author', 'fields' => [
                    'quote' => ['type' => 'textarea', 'label' => '评价内容', 'max' => 400, 'default' => ''],
                    'author' => ['type' => 'text', 'label' => '评价人', 'max' => 60, 'default' => ''],
                    'rating' => ['type' => 'select', 'label' => '星级', 'options' => ['1' => '1 星', '2' => '2 星', '3' => '3 星', '4' => '4 星', '5' => '5 星'], 'default' => '5'],
                    'image' => ['type' => 'image', 'label' => '照片（可选）'],
                ]]],
                'max_blocks' => 12,
                'legacy_blocks' => ['block' => 'quote', 'count' => 3, 'map' => ['quote' => 'quote{n}', 'author' => 'author{n}'], 'present_if' => ['quote'], 'fields' => [
                    'quote1' => ['type' => 'textarea', 'label' => '评价 1', 'max' => 400, 'default' => 'Beautiful quality and it arrived so quickly. Already ordered another one!'],
                    'author1' => ['type' => 'text', 'label' => '评价人 1', 'max' => 60, 'default' => 'Emma, London'],
                    'quote2' => ['type' => 'textarea', 'label' => '评价 2', 'max' => 400, 'default' => 'Exactly as pictured. The packaging made it the perfect gift.'],
                    'author2' => ['type' => 'text', 'label' => '评价人 2', 'max' => 60, 'default' => 'Sofia, Madrid'],
                    'quote3' => ['type' => 'textarea', 'label' => '评价 3', 'max' => 400, 'default' => 'Great customer service and easy returns. Highly recommend.'],
                    'author3' => ['type' => 'text', 'label' => '评价人 3', 'max' => 60, 'default' => 'Liam, New York'],
                ]],
            ],
        ],

        'max_sections' => 20,

        'default_sections' => [
            ['type' => 'hero'],
            ['type' => 'featured_products'],
            ['type' => 'features'],
        ],
];

/*
| Blocks every theme shares (slideshow, flash sale, trust bar…, product / collection / cart page
| blocks), page templates, the "style" settings group and regional style kits: config/theme_blocks.php.
*/
$blocks = require __DIR__.'/theme_blocks.php';
foreach ($blocks['placement'] as $type => $on) {
    $aurora['sections'][$type]['on'] = $on;
}
$aurora['sections'] += $blocks['sections'];
$aurora['settings']['style'] = $blocks['style'];
// Page width and button look (ThemeContext::styleCss); the defaults are today's look
$aurora['settings']['style']['fields'] += [
    'page_width' => ['type' => 'select', 'label' => '页面宽度', 'options' => ['1200' => '标准（1200 px）', '1440' => '宽（1440 px）', 'full' => '全宽'], 'default' => '1200'],
    'button_variant' => ['type' => 'select', 'label' => '按钮样式', 'options' => ['solid' => '实心', 'outline' => '描边', 'underline' => '下划线文字'], 'default' => 'solid'],
];
// Header / footer / product card / motion fields and extra fields of Aurora's own blocks (theme_blocks.php)
foreach ($blocks['settings_extra'] ?? [] as $g => $def) {
    $aurora['settings'][$g] = isset($aurora['settings'][$g])
        ? ['label' => $aurora['settings'][$g]['label'], 'fields' => $aurora['settings'][$g]['fields'] + $def['fields']]
        : $def;
}
foreach ($blocks['section_fields'] ?? [] as $type => $fields) {
    if (isset($aurora['sections'][$type])) {   // a field it redefines (e.g. hero "height" + full) keeps its place
        $aurora['sections'][$type]['fields'] = array_replace($aurora['sections'][$type]['fields'], $fields);
    }
}
$aurora['templates'] = $blocks['templates'];
$aurora['regions'] = $blocks['regions'];
$aurora['kits'] = $blocks['kits'];

/*
| Fresh — clean green & white, suits any kind of store.
| "extends" => 'aurora': any template Fresh doesn't provide falls back to Aurora's
| (ThemeContext::view). Fresh only overrides the layouts' styling.
*/
$fresh = array_replace_recursive($aurora, [
    'name' => 'Fresh',
    'description' => '清爽绿白风格：白色为主、绿色点缀，适合各类商品',
    'extends' => 'aurora',
    'placeholder' => '/brand/placeholder.svg',
    'settings' => [
        'colors' => ['fields' => [
            'primary' => ['default' => '#0E8A5F'],
            'background' => ['default' => '#FFFFFF'],
            'text' => ['default' => '#1C2621'],
            'accent' => ['label' => '点缀色（促销标签背景）', 'default' => '#E3F5EC'],
        ]],
        'typography' => ['fields' => [
            'heading_font' => ['default' => 'Plus Jakarta Sans'],
            'body_font' => ['default' => 'Inter'],
        ]],
        'schemes' => $schemeDefaults([
            's1' => ['#FFFFFF', '#1C2621', '#0E8A5F', '#FFFFFF'], 's2' => ['#EEF7F2', '#1C2621', '#0E8A5F', '#FFFFFF'],
            's3' => ['#16302A', '#F1F7F4', '#FFFFFF', '#16302A'], 's4' => ['#0B6E4C', '#FFFFFF', '#FFFFFF', '#0B6E4C'],
        ]),
        'product' => ['fields' => [
            'perks' => ['default' => implode("\n", ['Free shipping on orders over $99', '30-day easy returns', 'Secure checkout'])],
        ]],
    ],
    'sections' => [
        'hero' => ['fields' => [
            'image' => ['label' => '背景图片（不上传则使用浅绿背景）'],
            'eyebrow' => ['default' => 'New Arrivals'],
            'text' => ['default' => 'Quality everyday essentials, thoughtfully made and shipped worldwide.'],
            'overlay' => ['default' => 30],
        ]],
        'image_text' => ['fields' => [
            'heading' => ['default' => 'Made with care'],
            'text' => ['default' => 'Tell customers what makes your products special — materials, craftsmanship, or the story behind your brand.'],
        ]],
        'rich_text' => ['fields' => [
            'text' => ['default' => 'Share the story behind your store and what makes your products special.'],
        ]],
        // Fresh's own third feature (also what a Fresh config saved before blocks falls back to)
        'features' => ['legacy_blocks' => ['fields' => [
            'item3_title' => ['default' => 'Secure Checkout'],
            'item3_text' => ['default' => 'Pay safely with all major cards.'],
        ]]],
    ],
]);
// Sans-serif font choices (replace, don't merge, Aurora's serif list)
$fresh['settings']['typography']['fields']['heading_font']['options'] = [
    'Plus Jakarta Sans' => 'Plus Jakarta Sans（现代友好）',
    'Poppins' => 'Poppins（圆润几何）',
    'DM Sans' => 'DM Sans（简洁利落）',
    'Noto Sans SC' => '思源黑体',
    'Nunito' => 'Nunito（圆润可爱）',
    'Fredoka' => 'Fredoka（童趣圆体）',
    'Space Grotesk' => 'Space Grotesk（科技极客）',
    'Outfit' => 'Outfit（清爽几何）',
    'Manrope' => 'Manrope（现代科技）',
];

/*
| Bold — dense, high-energy promo style (big sale banners, black & white with a strong red accent, square corners).
| Like Fresh it reuses Aurora's templates and only restyles them.
*/
$bold = array_replace_recursive($aurora, [
    'name' => 'Bold',
    'description' => '高密度促销风格：黑白配强烈红色点缀、直角、粗体大写标题，适合快时尚和大促',
    'extends' => 'aurora',
    'placeholder' => '/brand/placeholder.svg',
    'settings' => [
        'colors' => ['fields' => [
            'primary' => ['default' => '#111111'],
            'background' => ['default' => '#FFFFFF'],
            'text' => ['default' => '#111111'],
            'accent' => ['label' => '点缀色（促销标签、限时价）', 'default' => '#E4202C'],
        ]],
        'typography' => ['fields' => [
            'heading_font' => ['default' => 'Oswald'],
            'body_font' => ['default' => 'Inter'],
        ]],
        'schemes' => $schemeDefaults([
            's1' => ['#FFFFFF', '#111111', '#111111', '#FFFFFF'], 's2' => ['#F3F3F3', '#111111', '#E4202C', '#FFFFFF'],
            's3' => ['#111111', '#FFFFFF', '#E4202C', '#FFFFFF'], 's4' => ['#C41923', '#FFFFFF', '#FFFFFF', '#111111'],
        ]),
        'header' => ['fields' => [
            'announcement_text' => ['default' => 'FREE SHIPPING OVER $49 · EXTRA 15% OFF FIRST ORDER'],
        ]],
        'product' => ['fields' => [
            'perks' => ['default' => implode("
", ['Free shipping over $99', 'Free returns within 30 days', 'Secure payment'])],
        ]],
    ],
    'sections' => [
        'hero' => ['fields' => [
            'eyebrow' => ['default' => 'Limited time'],
            'heading' => ['default' => 'UP TO 70% OFF'],
            'text' => ['default' => 'New drops every day. Prices this low won’t last.'],
            'button_label' => ['default' => 'Shop the sale'],
            'overlay' => ['default' => 40],
        ]],
    ],
]);
$bold['settings']['typography']['fields']['heading_font']['options'] = [
    'Oswald' => 'Oswald（窄体粗体）',
    'Archivo Narrow' => 'Archivo Narrow（紧凑现代）',
    'Bebas Neue' => 'Bebas Neue（海报大字）',
    'Noto Sans SC' => '思源黑体',
    'Anton' => 'Anton（超粗海报）',
    'Montserrat' => 'Montserrat（粗体几何）',
];

/*
| Luxe — minimal premium style: lots of white space, fine lines, high-contrast serif, black on ivory.
*/
$luxe = array_replace_recursive($aurora, [
    'name' => 'Luxe',
    'description' => '极简高级风格：大量留白、细线条、高对比衬线字体，适合高端品牌和精品',
    'extends' => 'aurora',
    'placeholder' => '/brand/placeholder.svg',
    'settings' => [
        'colors' => ['fields' => [
            'primary' => ['default' => '#1A1A1A'],
            'background' => ['default' => '#FAF8F4'],
            'text' => ['default' => '#1A1A1A'],
            'accent' => ['label' => '点缀色（标签）', 'default' => '#C8B48A'],
        ]],
        'typography' => ['fields' => [
            'heading_font' => ['default' => 'Bodoni Moda'],
            'body_font' => ['default' => 'Jost'],
        ]],
        'schemes' => $schemeDefaults([
            's1' => ['#FAF8F4', '#1A1A1A', '#1A1A1A', '#FAF8F4'], 's2' => ['#F1EADD', '#1A1A1A', '#1A1A1A', '#F1EADD'],
            's3' => ['#1A1A1A', '#F4EFE6', '#C8B48A', '#1A1A1A'], 's4' => ['#5B4A2F', '#FAF8F4', '#FAF8F4', '#1A1A1A'],
        ]),
        'header' => ['fields' => [
            'announcement_text' => ['default' => 'Complimentary shipping over $99 & 30-day returns'],
        ]],
        'product' => ['fields' => [
            'perks' => ['default' => implode("
", ['Complimentary shipping over $99', 'Returns within 30 days', 'Signature gift box'])],
        ]],
    ],
    'sections' => [
        'hero' => ['fields' => [
            'eyebrow' => ['default' => 'The new collection'],
            'text' => ['default' => 'Considered design, made to last.'],
            'button_label' => ['default' => 'Discover'],
            'overlay' => ['default' => 25],
        ]],
    ],
]);
// One-click looks (shaped like Maison's "styles"); the defaults above stay as they were
$luxe['styles'] = [
    'classic' => [
        'name' => 'Classic', 'description' => '象牙白与墨黑，高对比衬线标题，经典留白',
        'settings' => ['colors.primary' => '#1A1A1A', 'colors.background' => '#FAF8F4', 'colors.text' => '#1A1A1A', 'colors.accent' => '#C8B48A',
            'typography.heading_font' => 'Bodoni Moda', 'typography.body_font' => 'Jost', 'typography.heading_case' => 'normal'],
    ],
    'onyx' => [
        'name' => 'Onyx', 'description' => '纯白与炭黑、古金点缀，大写标题，现代利落',
        'settings' => ['colors.primary' => '#111111', 'colors.background' => '#FFFFFF', 'colors.text' => '#111111', 'colors.accent' => '#B8975A',
            'typography.heading_font' => 'Cinzel', 'typography.body_font' => 'Jost', 'typography.heading_case' => 'uppercase'],
    ],
];
$luxe['settings']['typography']['fields']['heading_font']['options'] = [
    'Bodoni Moda' => 'Bodoni Moda（高对比衬线）',
    'Cormorant Garamond' => 'Cormorant Garamond（优雅衬线）',
    'Playfair Display' => 'Playfair Display（杂志感）',
    'Noto Serif SC' => '思源宋体',
    'Cinzel' => 'Cinzel（古典大写）',
    'Marcellus' => 'Marcellus（柔和罗马体）',
    'Fraunces' => 'Fraunces（复古柔和衬线）',
    'DM Serif Display' => 'DM Serif Display（醒目衬线）',
    'Italiana' => 'Italiana（纤细时装体）',
    'Gilda Display' => 'Gilda Display（轻盈典雅）',
    'EB Garamond' => 'EB Garamond（古典书卷）',
    'Tenor Sans' => 'Tenor Sans（细长无衬线）',
];

/*
| Maison — flagship fine / demi-fine jewelry theme: ivory, ink and champagne gold, a high-contrast
| serif over a geometric sans, 1440 px pages, and colour scheme bands (ivory → champagne → ink) that
| give the home page its rhythm. Like Luxe it reuses Aurora's templates and restyles them
| (themes/maison/layout.blade.php). "styles" are one-click looks for it, shaped like the style kits.
*/
$maison = array_replace_recursive($aurora, [
    'name' => 'Maison',
    'description' => '高端珠宝旗舰：象牙白、墨黑与香槟金，高对比衬线标题、宽版页面和交替色带，适合 925 银镀 18K 金等精品饰品',
    'extends' => 'aurora',
    'placeholder' => '/brand/placeholder.svg',
    'settings' => [
        'colors' => ['fields' => [
            'primary' => ['default' => '#1B1A17'],
            'background' => ['default' => '#FBF8F3'],
            'text' => ['default' => '#1B1A17'],
            'accent' => ['label' => '点缀色（细线、标签）', 'default' => '#C9A96E'],
        ]],
        'typography' => ['fields' => [
            'heading_font' => ['default' => 'Bodoni Moda'],
            'body_font' => ['default' => 'Jost'],
            'heading_weight' => ['default' => '400'],
            'label_tracking' => ['default' => 'wide'],
        ]],
        'schemes' => $schemeDefaults([
            's1' => ['#FBF8F3', '#1B1A17', '#1B1A17', '#FBF8F3'],   // ivory
            's2' => ['#F1E7D6', '#1B1A17', '#1B1A17', '#F1E7D6'],   // champagne
            's3' => ['#1B1A17', '#F5EFE4', '#D8BF8F', '#1B1A17'],   // ink
            's4' => ['#6E5732', '#FBF8F3', '#FBF8F3', '#1B1A17'],   // deep gold
        ]),
        'header' => ['fields' => [
            'announcement_text' => ['default' => 'Complimentary shipping over $99 · 925 sterling silver, 18K gold plated'],
        ]],
        'product' => ['fields' => [
            'perks' => ['default' => implode("\n", ['925 sterling silver, 18K gold plated', 'Complimentary shipping over $99', '30-day returns', 'Signature gift box'])],
        ]],
        'footer' => ['fields' => [
            'tagline' => ['default' => 'Demi-fine jewelry in 925 sterling silver, finished in 18K gold.'],
        ]],
        'style' => ['fields' => [
            'radius' => ['default' => '0'],
            'buttons' => ['default' => 'square'],
            'cards' => ['default' => 'plain'],
            'density' => ['default' => 'airy'],
            'page_width' => ['default' => '1440'],
        ]],
    ],
    'sections' => [
        'hero' => ['fields' => [
            'eyebrow' => ['default' => 'The new collection'],
            'text' => ['default' => 'Demi-fine pieces in 925 sterling silver, finished in 18K gold — made to be layered, gifted and worn every day.'],
            'button_label' => ['default' => 'Discover'],
            'height' => ['default' => 'large'],
            'overlay' => ['default' => 20],
        ]],
        'featured_products' => ['fields' => [
            'eyebrow' => ['default' => 'New in'],
            'heading' => ['default' => 'The latest pieces'],
        ]],
        'testimonials' => ['fields' => [
            'heading' => ['default' => 'Worn and loved'],
        ]],
        'newsletter' => ['fields' => [
            'heading' => ['default' => 'Join the inner circle'],
            'text' => ['default' => 'First access to new collections, private sales and styling notes.'],
        ]],
    ],
    'styles' => [
        'champagne' => [
            'name' => 'Champagne', 'description' => '象牙白与香槟金，Bodoni 高对比衬线，温暖精致',
            'settings' => ['colors.primary' => '#1B1A17', 'colors.background' => '#FBF8F3', 'colors.text' => '#1B1A17', 'colors.accent' => '#C9A96E',
                'typography.heading_font' => 'Bodoni Moda', 'typography.body_font' => 'Jost', 'typography.heading_case' => 'normal',
                'schemes.s2_background' => '#F1E7D6', 'schemes.s3_background' => '#1B1A17', 'schemes.s3_button' => '#D8BF8F'],
        ],
        'noir' => [
            'name' => 'Noir', 'description' => '纯白与墨黑、古金点缀，大写标题，干净利落',
            'settings' => ['colors.primary' => '#111111', 'colors.background' => '#FFFFFF', 'colors.text' => '#111111', 'colors.accent' => '#B8975A',
                'typography.heading_font' => 'Gilda Display', 'typography.body_font' => 'Hanken Grotesk', 'typography.heading_case' => 'uppercase',
                'schemes.s2_background' => '#F4F1EC', 'schemes.s3_background' => '#111111', 'schemes.s3_button' => '#B8975A'],
        ],
        'sterling' => [
            'name' => 'Sterling', 'description' => '冷白与石墨灰、银色点缀，细长无衬线标题，适合 925 银饰',
            'settings' => ['colors.primary' => '#26282B', 'colors.background' => '#FFFFFF', 'colors.text' => '#26282B', 'colors.accent' => '#A7AEB6',
                'typography.heading_font' => 'Tenor Sans', 'typography.body_font' => 'Figtree', 'typography.heading_case' => 'uppercase',
                'schemes.s2_background' => '#EEF0F2', 'schemes.s3_background' => '#26282B', 'schemes.s3_button' => '#D5D9DE'],
        ],
    ],
]);
// The home page a new Maison store starts with: colour bands alternate (ThemeService::defaults reads "scheme" / "pad").
// Blocks this build doesn't have yet are left out.
// Phase 3: Maison's own editorial structure (full-screen slideshow, offset collage, image band, editorial hero).
$maison['default_sections'] = array_values(array_filter([
    ['type' => 'editorial_slideshow'],
    ['type' => 'offset_collage'],
    ['type' => 'featured_products'],
    ['type' => 'image_band', 'scheme' => 's2', 'pad' => 'l'],
    ['type' => 'materials', 'scheme' => 's3', 'pad' => 'l'],
    ['type' => 'editorial_hero'],
    ['type' => 'testimonials'],
    ['type' => 'newsletter', 'scheme' => 's2'],
], fn ($s) => isset($maison['sections'][$s['type']])));
// Product pages made from now on use the editorial layout (pinned image column); saved ones keep "standard"
// (ThemeService::newSection reads "new_default", sanitize() fills a missing value with "default").
if (isset($maison['sections']['main_product']['fields']['page_layout'])) {
    $maison['sections']['main_product']['fields']['page_layout']['new_default'] = 'editorial';
}
// Layout choices of the shared header / footer / product cards / blocks (theme_blocks.php), set only where
// that field and option exist, so Maison works with or without them.
foreach ([
    'settings.header.layout' => 'logo_center', 'settings.header.sticky' => 'scroll_up',
    'settings.footer.layout' => 'columns', 'settings.style.animation' => 'subtle',
    'settings.cards.hover' => 'second_image', 'settings.cards.price_color' => 'ink', 'settings.cards.badge_style' => 'text',
    'settings.cart.type' => 'drawer', 'settings.header.search_style' => 'overlay', 'settings.cards.quick_add' => true,
    'sections.hero.layout' => 'split_right', 'sections.collection_list.style' => 'overlay', 'sections.featured_products.layout' => 'carousel',
] as $path => $value) {
    [$kind, $owner, $field] = explode('.', $path);
    $def = $maison[$kind][$owner]['fields'][$field] ?? null;
    if ($def && (! isset($def['options']) || array_key_exists($value, $def['options']))) {
        $maison[$kind][$owner]['fields'][$field]['default'] = $value;
    }
}

/*
| A new section's blocks ("default_blocks") where the schema doesn't list them: the items its numbered fields
| showed by default (per theme, so Fresh's third feature is its own), the same as migrating an empty section.
*/
$withDefaultBlocks = function (array $theme): array {
    foreach ($theme['sections'] as $type => $def) {
        if (! empty($def['blocks']) && ! isset($def['default_blocks']) && isset($def['legacy_blocks']['map'])) {
            $theme['sections'][$type]['default_blocks'] = array_map(
                fn ($b) => ['type' => $b['type'], 'settings' => $b['settings']],
                \App\Themes\SectionBlocks::migrate($def, [], fn (array $f, $v) => $f['default'] ?? null),
            );
        }
    }

    return $theme;
};

return array_map($withDefaultBlocks, [
    'aurora' => $aurora,
    'fresh' => $fresh,
    'bold' => $bold,
    'luxe' => $luxe,
    'maison' => $maison,
]);
