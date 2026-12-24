<?php

namespace App\Services\Messaging\Group;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;

class PhoneNumbers
{
    /** Loose +digits form for matching stored and webhook numbers (NANP aware). */
    public static function canonical(?string $number): string
    {
        $digits = preg_replace('/\D+/', '', (string) $number);

        if (strlen($digits) === 10) {
            $digits = '1' . $digits;
        }

        return $digits === '' ? '' : '+' . $digits;
    }

    /** E.164 for a US/Canadian number that could be a mobile, otherwise null. */
    public static function recipient(?string $number): ?string
    {
        $util = PhoneNumberUtil::getInstance();

        try {
            $parsed = $util->parse(trim((string) $number), 'US');
        } catch (NumberParseException) {
            return null;
        }

        if (! $util->isValidNumber($parsed)
            || ! in_array($util->getRegionCodeForNumber($parsed), ['US', 'CA'], true)
            || ! in_array($util->getNumberType($parsed), [PhoneNumberType::MOBILE, PhoneNumberType::FIXED_LINE_OR_MOBILE], true)) {
            return null;
        }

        return $util->format($parsed, PhoneNumberFormat::E164);
    }

    public static function setHash(array $numbers): string
    {
        $numbers = array_values(array_unique($numbers));
        sort($numbers, SORT_STRING);

        return hash('sha256', implode(',', $numbers));
    }
}
