<?php

namespace App\Services\PatchbayChange;

use Illuminate\Support\Str;

/** Decides whether a greeting says what it should. */
final class Transcript
{
    private const UNITS = ['zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten',
        'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen'];
    private const TENS = [2 => 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];

    /**
     * Every digit must match (phone numbers, menu keys, hours). The words may differ a little,
     * because a transcriber spells names its own way.
     */
    public static function matches(string $text, string $heard): bool
    {
        $text = self::normalise($text);
        $heard = self::normalise($heard);
        if ($text === '' || $heard === '') {
            return false;
        }
        similar_text($text, $heard, $percent);

        return preg_replace('/\D/', '', $text) === preg_replace('/\D/', '', $heard) && $percent >= 90;
    }

    private static function normalise(string $text): string
    {
        $text = strtolower(Str::ascii($text));
        $text = str_replace(['&', '#', '*', '+'], [' and ', ' pound ', ' star ', ' plus '], $text);
        $text = preg_replace('/\b([ap])\.\s?m\b\.?/', '$1m', $text);
        // "9:00" is read out, and written back, as "9".
        $text = preg_replace('/\b(\d{1,2}):00\b/', '$1', $text);
        $tens = implode('|', self::TENS);
        $units = implode('|', array_slice(self::UNITS, 1, 9));
        $text = preg_replace_callback("/\b({$tens})(?:[\s-]+({$units}))?\b/", fn ($match) => (string) (
            array_search($match[1], self::TENS, true) * 10
            + (isset($match[2]) ? array_search($match[2], self::UNITS, true) : 0)
        ), $text);
        $text = preg_replace_callback(
            '/\b(' . implode('|', self::UNITS) . ')\b/',
            fn ($match) => (string) array_search($match[1], self::UNITS, true),
            $text
        );

        return preg_replace('/[^a-z0-9]/', '', $text);
    }
}
