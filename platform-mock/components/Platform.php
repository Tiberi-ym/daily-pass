<?php

declare(strict_types=1);

namespace app\components;

/** Small helpers shared by the platform and admin endpoints. */
final class Platform
{
    /** Timestamp in the format the contract shows (§D): 2013-08-01T08:43:34.344+05:30. */
    public static function now(): string
    {
        return (new \DateTimeImmutable())->format('Y-m-d\TH:i:s.vP');
    }

    /** For logs: subscriber ids are personal data (an MSISDN or its alias). */
    public static function mask(string $subscriberId): string
    {
        if (strlen($subscriberId) <= 8) {
            return '***';
        }

        return substr($subscriberId, 0, 6) . '***' . substr($subscriberId, -2);
    }

    /** A string field of a decoded JSON body; anything else (missing, number, array) is ''. */
    public static function str(array $body, string $key): string
    {
        $value = $body[$key] ?? '';

        return is_string($value) ? $value : '';
    }
}
