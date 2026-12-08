<?php

declare(strict_types=1);

namespace Tests\Support;

use Codeception\Actor;
use Yii;
use yii\db\Query;

class FunctionalTester extends Actor
{
    use _generated\FunctionalTesterActions;

    /**
     * Empty tables and a programmable platform for one test. DELETE, not TRUNCATE: the test runs
     * inside a transaction that is rolled back afterwards, and unit tests leave committed rows.
     */
    public function startWithFakePlatform(): FakePlatformClient
    {
        $db = Yii::$app->db;
        foreach (['sms_log', 'notification_event', 'charge_attempt', 'billing_day', 'subscriber'] as $table) {
            $db->createCommand()->delete($table)->execute();
        }
        $platform = new FakePlatformClient();
        Yii::$app->set('platform', $platform);
        $this->haveHttpHeader('Content-Type', 'application/json');

        return $platform;
    }

    /** @return array|false */
    public function grabSubscriber(string $subscriberRef): array|false
    {
        return (new Query())->from('subscriber')->where(['subscriber_ref' => $subscriberRef])->one();
    }

    /** @return int the new row's id */
    public function haveRow(string $table, array $columns): int
    {
        $db = Yii::$app->db;
        $db->createCommand()->insert($table, $columns)->execute();

        return (int) $db->getLastInsertID();
    }

    public function grabRows(string $table, array $where = []): array
    {
        return (new Query())->from($table)->where($where)->orderBy('id')->all();
    }

    public function countRows(string $table): int
    {
        return (int) (new Query())->from($table)->count();
    }
}
