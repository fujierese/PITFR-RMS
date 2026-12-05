<?php

namespace App\Support;

/**
 * FIX-02-DEC: Philippine mobile numbers. Accepts 09XXXXXXXXX, +639XXXXXXXXX, 639XXXXXXXXX
 * and 9XXXXXXXXX, with optional spaces, dashes, dots or parentheses, and stores every
 * number the same way: 09XXXXXXXXX.
 */
class PhilippineMobile
{
    public const MESSAGE = 'Enter a valid Philippine mobile number, e.g. 09171234567 or +63 917 123 4567.';

    public static function normalize(?string $value): ?string
    {
        $digits = preg_replace('/[\s\-().]/', '', trim((string) $value));
        if ($digits === null || $digits === '') {
            return null;
        }

        return match (true) {
            (bool) preg_match('/^\+639\d{9}$/', $digits) => '0' . substr($digits, 3),
            (bool) preg_match('/^639\d{9}$/', $digits) => '0' . substr($digits, 2),
            (bool) preg_match('/^09\d{9}$/', $digits) => $digits,
            (bool) preg_match('/^9\d{9}$/', $digits) => '0' . $digits,
            default => null,
        };
    }

    /** Validation rule (closure) for a Philippine mobile number. */
    public static function rule(): \Closure
    {
        return function (string $attribute, $value, \Closure $fail): void {
            if ($value !== null && $value !== '' && self::normalize((string) $value) === null) {
                $fail(self::MESSAGE);
            }
        };
    }
}
