<?php

namespace App\Support;

/**
 * Long marketplace-style product titles ("Starry Hoops – 925 Silver 18K Gold Plated | Minimalist") split at the first
 * dash or bar: the name, and the tail (bars shown as middle dots), or null when there is nothing to split.
 */
class ProductTitle
{
    /** @return array{0: string, 1: ?string} */
    public static function split(string $title): array
    {
        $parts = preg_split('/\s+[–—|]\s+/u', $title, 2);
        if (count($parts) < 2 || trim($parts[0]) === '' || trim($parts[1]) === '') {
            return [$title, null];
        }

        return [$parts[0], str_replace(' | ', ' · ', $parts[1])];
    }
}
