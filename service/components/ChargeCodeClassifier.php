<?php

declare(strict_types=1);

namespace app\components;

final class ChargeCodeClassifier
{
    public static function classify(PlatformResponse $response): ChargeClass
    {
        // A failed or 5xx response proves nothing about the charge, whatever its body says.
        if ($response->httpStatus === null || $response->httpStatus >= 500) {
            return ChargeClass::Unknown;
        }

        $isSuccessStatus = $response->httpStatus >= 200 && $response->httpStatus < 300;

        return match ($response->statusCode()) {
            // Money is counted as taken only on an unambiguous success: a success code on 3xx/4xx is not one.
            'S1000' => $isSuccessStatus ? ChargeClass::Charged : ChargeClass::Unknown,
            'E1326' => ChargeClass::InsufficientBalance,
            'E1318' => ChargeClass::Throttled,
            'E1308' => ChargeClass::Permanent,
            'E1337' => ChargeClass::Duplicate,
            default => ChargeClass::Unknown,
        };
    }
}
