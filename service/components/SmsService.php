<?php

declare(strict_types=1);

namespace app\components;

use Yii;

/** Outgoing MT SMS; every message and the platform's answer are kept in sms_log for audit. */
final class SmsService
{
    public function __construct(private readonly PlatformClient $platform)
    {
    }

    /** A failed SMS is logged, not thrown: the state change it reports has already been committed. */
    public function send(int $subscriberId, string $subscriberRef, string $type, string $message): void
    {
        $statusCode = $this->platform->sendSms($subscriberRef, $message)->statusCode();
        Yii::$app->db->createCommand()->insert('sms_log', [
            'subscriber_id' => $subscriberId,
            'type' => $type,
            'message' => $message,
            'status_code' => $statusCode,
        ])->execute();

        if ($statusCode !== 'S1000') {
            Yii::warning("sms $type to subscriber #$subscriberId failed: " . ($statusCode ?? 'no response'), __METHOD__);
        }
    }
}
