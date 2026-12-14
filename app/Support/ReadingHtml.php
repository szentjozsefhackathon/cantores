<?php

namespace App\Support;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * Cleans the HTML of liturgical reading texts for display and shortens it
 * for previews without leaving formatting tags open.
 */
class ReadingHtml
{
    private const ALLOWED_TAGS = '<b><br><sup><small><i><em><strong>';

    /**
     * Keep only the allowed formatting tags and close any tag left open.
     */
    public static function sanitize(string $html): string
    {
        return self::wrapper(strip_tags($html, self::ALLOWED_TAGS))->innerHTML;
    }

    /**
     * The number of visible characters, markup excluded.
     */
    public static function visibleLength(string $html): int
    {
        return mb_strlen(self::wrapper(strip_tags($html, self::ALLOWED_TAGS))->textContent ?? '');
    }

    /**
     * Sanitize and cut after the given number of visible characters, closing
     * every tag that was open at the cut.
     */
    public static function truncate(string $html, int $limit, string $ellipsis = '...'): string
    {
        $wrapper = self::wrapper(strip_tags($html, self::ALLOWED_TAGS));

        if (mb_strlen($wrapper->textContent ?? '') <= $limit) {
            return $wrapper->innerHTML;
        }

        $remaining = $limit;
        self::cut($wrapper, $remaining);

        return $wrapper->innerHTML.$ellipsis;
    }

    private static function wrapper(string $html): Element
    {
        $document = HTMLDocument::createFromString(
            '<!DOCTYPE html><body><div>'.$html.'</div></body>',
            LIBXML_NOERROR,
            'UTF-8',
        );

        return $document->body->firstElementChild;
    }

    /**
     * Keep the first $remaining visible characters of the node, dropping the rest.
     */
    private static function cut(Node $node, int &$remaining): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($remaining <= 0) {
                $node->removeChild($child);

                continue;
            }

            if ($child instanceof Text) {
                $length = mb_strlen($child->data);

                if ($length > $remaining) {
                    $child->data = mb_substr($child->data, 0, $remaining);
                }

                $remaining -= min($length, $remaining);

                continue;
            }

            self::cut($child, $remaining);
        }
    }
}
