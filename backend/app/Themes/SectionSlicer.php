<?php

namespace App\Themes;

/**
 * One section out of a rendered page (theme editor: swap a single section in the preview without
 * reloading). In preview the storefront marks each section, and the header / footer regions, with
 * <!--lumee:section:{id}--> … <!--/lumee:section:{id}-->.
 */
final class SectionSlicer
{
    public const ID = '/^[a-z0-9_-]{1,40}$/';

    /** The markup strictly between the section's markers, or null when it isn't on the page. */
    public static function slice(string $html, string $id): ?string
    {
        if (! preg_match(self::ID, $id)) {
            return null;
        }
        $open = "<!--lumee:section:$id-->";
        $close = "<!--/lumee:section:$id-->";
        $start = strpos($html, $open);
        if ($start === false) {
            return null;
        }
        $start += strlen($open);
        $end = strpos($html, $close, $start);

        return $end === false ? null : substr($html, $start, $end - $start);
    }
}
