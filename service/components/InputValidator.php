<?php

declare(strict_types=1);

namespace app\components;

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

    /** A positive amount as text with exactly two decimals; fits DECIMAL(10,2). Never a float. */
    public static function isAmount(string $value): bool
    {
        return preg_match('/^(?!0+\.00$)\d{1,8}\.\d{2}$/D', $value) === 1;
    }
}
