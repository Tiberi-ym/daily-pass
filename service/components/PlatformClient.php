<?php

declare(strict_types=1);

namespace app\components;

/** The Carrier Platform API (ASSIGNMENT_SHORT.md, appendix). Tests use a programmable fake. */
interface PlatformClient
{
    /** §A: opt-in (`action:"1"`) or opt-out (`action:"0"`). */
    public function subscription(string $subscriberRef, bool $optIn): PlatformResponse;

    /** §C: MT SMS to one subscriber. */
    public function sendSms(string $subscriberRef, string $message): PlatformResponse;

    /** §D: the same externalTrxId must be reused for every retry of one billing day. */
    public function directDebit(
        string $externalTrxId,
        string $subscriberRef,
        string $amount,
        string $currency,
    ): PlatformResponse;
}
