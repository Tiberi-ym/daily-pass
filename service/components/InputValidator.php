<?php

declare(strict_types=1);

namespace app\components;

use DateTimeImmutable;

/** Checks for values entering the service at its boundary. */
final class InputValidator
{
    /** Only where our own user types a number (opt-in): `tel:` + 8–15 digits. */
    public static function isMsisdn(string $value): bool
    {
        return preg_match('/^tel:\d{8,15}$/D', $value) === 1;
    }

    /**
     * A subscriber id sent by the platform may be a masked alias, so nothing is parsed out of it:
     * only its length and a safe character set (visible ASCII, no spaces) are checked.
     */
    public static function isSubscriberRef(string $value): bool
    {
        return preg_match('/^[\x21-\x7E]{1,255}$/D', $value) === 1;
    }

    /**
     * A notification timeStamp as the contract shows it (2013-08-01T08:43:34.344+05:30): ISO 8601
     * with an explicit offset or Z, optional fraction. Impossible dates (Feb 30) are rejected,
     * not rolled over into the next month.
     */
    public static function parseTimestamp(string $value): ?DateTimeImmutable
    {
        $pattern = '/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d{1,6})?(Z|[+-](0\d|1[0-4]):[0-5]\d)$/D';
        if (preg_match($pattern, $value, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return new DateTimeImmutable($value);
    }

    /** A billing day as Y-m-d; impossible dates are rejected. */
    public static function isDate(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** A positive amount as text with exactly two decimals; fits DECIMAL(10,2). Never a float. */
    public static function isAmount(string $value): bool
    {
        return preg_match('/^(?!0+\.00$)\d{1,8}\.\d{2}$/D', $value) === 1;
    }
}
