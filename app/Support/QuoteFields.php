<?php

namespace App\Support;

/**
 * How a quote picture may be set, and what it is until somebody says: a verse
 * card, its words at the foot of the picture.
 *
 * One table for the booklet and the deck, since the picture is the same picture
 * in both. `shape` and `width` speak to paper alone: a slide is already the
 * shape of its screen. The drawing is done by resources/js/quote-image.js.
 */
class QuoteFields
{
    public const DEFAULTS = [
        'citation' => '',
        'layout' => 'over',
        'position' => 'auto',
        'align' => 'center',
        'font' => 'Merriweather',
        'scale' => 1.0,
        'bold' => false,
        'italic' => false,
        'ink' => 'auto',
        'shade' => 62,
        'fit' => 'cover',
        'focusX' => 50,
        'focusY' => 50,
        'shape' => 'auto',
        'width' => 100,
    ];

    public const MAX_CITATION = 200;

    /** Key => the values it may hold, with the English of their labels. */
    private const CHOICES = [
        'layout' => ['over' => 'Text over the picture', 'above' => 'Picture above the text', 'left' => 'Picture on the left', 'right' => 'Picture on the right'],
        'position' => ['auto' => 'Automatic', 'top' => 'Top', 'middle' => 'Center', 'bottom' => 'Bottom'],
        'align' => ['left' => 'Align left', 'center' => 'Align center', 'right' => 'Align right'],
        'ink' => ['auto' => 'Automatic', 'white' => 'White', 'black' => 'Black', 'gold' => 'Gold'],
        'fit' => ['cover' => 'Fill the frame', 'contain' => 'Show the whole picture'],
        'shape' => ['auto' => 'Automatic', '16/9' => '16:9', '4/3' => '4:3', '1/1' => '1:1', '3/4' => '3:4'],
    ];

    /** Key => [min, max]. */
    private const RANGES = [
        'scale' => [0.4, 3],
        'shade' => [0, 90],
        'focusX' => [0, 100],
        'focusY' => [0, 100],
        'width' => [30, 100],
    ];

    /**
     * Every key, each within its bounds; whatever is missing or not allowed is
     * the default again.
     *
     * @param  array<string, mixed>  $quote
     * @return array<string, mixed>
     */
    public static function sanitize(array $quote): array
    {
        $clean = self::DEFAULTS;

        foreach (self::DEFAULTS as $key => $default) {
            $value = $quote[$key] ?? null;

            if (isset(self::CHOICES[$key])) {
                if (is_string($value) && array_key_exists($value, self::CHOICES[$key])) {
                    $clean[$key] = $value;
                }
            } elseif (isset(self::RANGES[$key])) {
                if (is_numeric($value)) {
                    [$min, $max] = self::RANGES[$key];
                    $clean[$key] = min($max, max($min, $value + 0));
                }
            } elseif (is_bool($default)) {
                $clean[$key] = filter_var($value ?? $default, FILTER_VALIDATE_BOOL);
            } elseif ($key === 'font') {
                if (in_array($value, BookletSettingFields::fontOptions(), true)) {
                    $clean[$key] = $value;
                }
            } elseif (is_string($value)) {
                $clean[$key] = mb_substr($value, 0, self::MAX_CITATION);
            }
        }

        return $clean;
    }

    /**
     * @return array<string, string>
     */
    public static function choices(string $key): array
    {
        return array_map(fn (string $label): string => __($label), self::CHOICES[$key]);
    }
}
