<?php

namespace App\Storefront;

use App\Content\BrandKit;
use App\Models\Store;

/**
 * Attributes Google Merchant Center asks of apparel & accessories (jewelry included) in the US, UK, DE, FR, JP and BR:
 * google_product_category, gender, age_group and color. Worked out from the product type, title and variant options,
 * only when they clearly say so (nothing is sent rather than a guess).
 */
class GoogleAttributes
{
    /** Google product taxonomy ids, checked in this order ("earring" before "ring") */
    public const CATEGORIES = [
        6463 => '/\b(jewel(?:le)?ry set|earrings? and necklace|necklace and earrings?)\b|套装/i',   // Jewelry Sets
        194 => '/\b(earrings?|huggies?|studs?|hoops?|ear cuffs?|ear climbers?|drop earrings?)\b|耳/iu',   // Earrings
        196 => '/\b(necklaces?|pendants?|chokers?|lockets?|chains?)\b|项链|吊坠/iu',   // Necklaces
        191 => '/\b(bracelets?|bangles?|cuffs?)\b|手链|手镯/iu',   // Bracelets
        189 => '/\banklets?\b|脚链/iu',   // Anklets
        200 => '/\brings?\b|戒指/iu',   // Rings
        197 => '/\b(brooch(?:es)?|lapel pins?)\b|胸针/iu',   // Brooches & Lapel Pins
        201 => '/\bwatch(?:es)?\b|手表/iu',   // Watches
    ];

    public static function category(?string $type, string $title): ?int
    {
        // The product type is the merchant's own word for it: it wins over the title
        foreach ([(string) $type, $title] as $text) {
            foreach (self::CATEGORIES as $id => $re) {
                if ($text !== '' && preg_match($re, $text)) {
                    return $id;
                }
            }
        }

        return null;
    }

    /** The colour option of the variant ("Color: Gold"), else a metal colour named in the title */
    public static function color(array $options, string $title): ?string
    {
        foreach ($options as $name => $value) {
            if (preg_match('/colou?r|颜色|metal|finish|plating/iu', (string) $name) && trim((string) $value) !== '') {
                return mb_substr(trim((string) $value), 0, 40);
            }
        }
        if (preg_match('/\b(rose gold|white gold|yellow gold|gold|silver|black|white)\b/i', $title, $m)) {
            return ucwords(strtolower($m[1]));
        }

        return null;
    }

    /** Who the store sells to, from its brand kit: female when it speaks of women, else unisex */
    public static function gender(Store $store): string
    {
        $k = BrandKit::for($store)->all();

        return preg_match('/\b(women|woman|female|her|ladies)\b|女/iu', $k['audience'].' '.$k['positioning']) ? 'female' : 'unisex';
    }
}
