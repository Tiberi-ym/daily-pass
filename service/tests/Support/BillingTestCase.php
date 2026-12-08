<?php

declare(strict_types=1);

namespace Tests\Support;

use app\components\BillingService;
use Closure;
use Codeception\Test\Unit;
use Yii;
use yii\db\Query;

/**
 * Billing tests run on committed data (see Unit.suite.yml). Every test starts from empty
 * tables, so the first subscriber has id 1 and its transaction id is DP-1-YYYYMMDD.
 */
abstract class BillingTestCase extends Unit
{
    protected const DAY = '2026-12-08';
    protected const TRX = 'DP-1-20261208';
    protected const REF = 'tel:1000000001';

    protected FakePlatformClient $platform;
    /** @var list<int> every backoff the job asked for, in microseconds */
    protected array $sleeps = [];

    protected function _before(): void
    {
        $db = Yii::$app->db;
        $db->createCommand('SET FOREIGN_KEY_CHECKS = 0')->execute();
        foreach (['sms_log', 'notification_event', 'charge_attempt', 'billing_day', 'subscriber'] as $table) {
            $db->createCommand()->truncateTable($table)->execute();
        }
        $db->createCommand('SET FOREIGN_KEY_CHECKS = 1')->execute();

        // Fixed here so the expectations do not depend on the compose/.env values.
        Yii::$app->params['billing'] = [
            'dailyFee' => '5.00',
            'currency' => 'XTS',
            'timezone' => 'UTC',
            'graceDaysLimit' => 3,
            'insufficientBalanceMaxAttempts' => 3,
            'throttledMaxAttempts' => 3,
        ];
        $this->platform = new FakePlatformClient();
    }

    protected function billing(?Closure $beforeLock = null, ?Closure $beforeCharge = null): BillingService
    {
        return new BillingService($this->platform, function (int $microseconds): void {
            $this->sleeps[] = $microseconds;
        }, $beforeLock, $beforeCharge);
    }

    /** @param string $createdAt UTC; before every billing day the tests use, unless a test is about it */
    protected function createSubscriber(
        string $status = 'ACTIVE',
        int $graceDays = 0,
        string $ref = self::REF,
        string $createdAt = '2026-12-01 00:00:00',
    ): int {
        $db = Yii::$app->db;
        $db->createCommand()->insert('subscriber', [
            'subscriber_ref' => $ref,
            'status' => $status,
            'grace_days' => $graceDays,
            'created_at' => $createdAt,
        ])->execute();

        return (int) $db->getLastInsertID();
    }

    protected function subscriber(int $id): array
    {
        return (new Query())->from('subscriber')->where(['id' => $id])->one();
    }

    /** @return array|false */
    protected function billingDay(int $subscriberId, string $date = self::DAY): array|false
    {
        return (new Query())->from('billing_day')
            ->where(['subscriber_id' => $subscriberId, 'billing_date' => $date])
            ->one();
    }

    protected function attempts(int $subscriberId, string $date = self::DAY): array
    {
        return (new Query())->from('charge_attempt')
            ->where(['subscriber_id' => $subscriberId, 'billing_date' => $date])
            ->orderBy('attempt_no')
            ->all();
    }

    /** @return list<string> */
    protected function debitTrxIds(): array
    {
        return array_column($this->platform->debitCalls, 'externalTrxId');
    }
}
