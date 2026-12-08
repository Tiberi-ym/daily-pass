<?php

declare(strict_types=1);

namespace Tests\Unit;

use app\components\SubscriptionService;
use Tests\Support\BillingTestCase;
use Yii;
use yii\db\Exception;
use yii\db\Query;

/** Opt-out vs an in-flight charging job. */
final class BillingRaceTest extends BillingTestCase
{
    /** MySQL error for NOWAIT on a row locked by another transaction. */
    private const ER_LOCK_NOWAIT = 3572;

    /**
     * К13: the job has already selected the subscriber as a candidate when a STOP from another
     * process commits. The job must re-check the status under the row lock and skip.
     */
    public function testOptOutBetweenSelectAndLockSkipsCharge(): void
    {
        $id = $this->createSubscriber();

        $this->billing(fn () => $this->optOutElsewhere())->runForDate(self::DAY);

        $this->assertSame([], $this->platform->debitCalls);
        $this->assertSame(0, $this->platform->successfulCharges());
        $this->assertSame('INACTIVE', $this->subscriber($id)['status']);
        $this->assertFalse(
            (new Query())->from('charge_attempt')->where(['status' => 'SUCCESS'])->exists(),
        );
        $this->assertOptedOutOnce();
    }

    /**
     * К13 / В13: the STOP commits after the intent (billing_day + PENDING attempt) is recorded and
     * before the row is locked for Direct Debit. The second transaction sees it: the platform is
     * not called, so the attempt is CANCELLED (known not sent) and the day SKIPPED.
     */
    public function testOptOutBetweenIntentAndChargeCancels(): void
    {
        $id = $this->createSubscriber();

        $this->billing(beforeCharge: fn () => $this->optOutElsewhere())->runForDate(self::DAY);

        $this->assertSame([], $this->platform->debitCalls);
        $this->assertSame('SKIPPED', $this->billingDay($id)['outcome']);
        $this->assertSame(['CANCELLED'], array_column($this->attempts($id), 'status'));
        $this->assertSame('INACTIVE', $this->subscriber($id)['status']);
        $this->assertOptedOutOnce();
    }

    /**
     * Two runs at once (scheduler and the admin endpoint): the second one exits without touching
     * anything. Otherwise it would find the first run's PENDING attempt between its two
     * transactions, take it for a crashed one and record a false UNKNOWN for reconciliation.
     */
    public function testConcurrentRunExitsWithoutTouchingTheDay(): void
    {
        $id = $this->createSubscriber();

        $secondRun = function (): void {
            static $started = false;
            if ($started) {
                return;
            }
            $started = true;
            // Another process: its own connection, so the run lock is really contended.
            $main = Yii::$app->db;
            Yii::$app->set('db', clone $main);
            try {
                $this->billing()->runForDate(self::DAY);
            } finally {
                Yii::$app->db->close();
                Yii::$app->set('db', $main);
            }
        };
        $this->billing(beforeCharge: $secondRun)->runForDate(self::DAY);

        $this->assertSame([self::TRX], $this->debitTrxIds());
        $this->assertSame(['SUCCESS'], array_column($this->attempts($id), 'status'));
        $this->assertSame('CHARGED', $this->billingDay($id)['outcome']);
        $status = (new SubscriptionService($this->platform))->status(self::REF);
        $this->assertSame([], $status['reconciliationDays']);
    }

    /**
     * К13, second half: the subscriber row stays locked while Direct Debit is in flight, so an
     * opt-out cannot commit between the status re-check and the charge. Probed from another
     * connection with NOWAIT, which fails at once instead of waiting for the lock.
     */
    public function testSubscriberRowIsLockedDuringDirectDebit(): void
    {
        $id = $this->createSubscriber();

        $lockedDuringDebit = [];
        $this->platform->onDebit = static function () use ($id, &$lockedDuringDebit): void {
            $other = clone Yii::$app->db;
            try {
                $other->createCommand('SELECT id FROM subscriber WHERE id = :id FOR UPDATE NOWAIT', [':id' => $id])
                    ->queryScalar();
                $lockedDuringDebit[] = false;
            } catch (Exception $e) {
                $lockedDuringDebit[] = ($e->errorInfo[1] ?? null) === self::ER_LOCK_NOWAIT;
            } finally {
                $other->close();
            }
        };
        $this->billing()->runForDate(self::DAY);

        $this->assertSame([true], $lockedDuringDebit);
        $this->assertSame(1, $this->platform->successfulCharges());
    }

    /**
     * Invariant 2 / В13: the intent is committed before the HTTP call, so a crash during Direct
     * Debit leaves an open day and a PENDING attempt for the next run. Read from another
     * connection, which sees only committed rows.
     */
    public function testIntentIsCommittedBeforeDirectDebit(): void
    {
        $this->createSubscriber();

        $seenDuringDebit = [];
        $this->platform->onDebit = static function (string $trxId) use (&$seenDuringDebit): void {
            $other = clone Yii::$app->db;
            try {
                $seenDuringDebit[] = [
                    (new Query())->select('outcome')->from('billing_day')->where(['external_trx_id' => $trxId])->scalar($other),
                    (new Query())->select('status')->from('charge_attempt')->where(['external_trx_id' => $trxId])->column($other),
                ];
            } finally {
                $other->close();
            }
        };
        $this->billing()->runForDate(self::DAY);

        $this->assertSame([['IN_PROGRESS', ['PENDING']]], $seenDuringDebit);
    }

    /**
     * A real STOP from another process: SubscriptionService::optOut on its own connection, so it
     * commits independently of the job and takes the same subscriber row lock.
     */
    private function optOutElsewhere(): void
    {
        $main = Yii::$app->db;
        Yii::$app->set('db', clone $main);
        try {
            $this->assertTrue((new SubscriptionService($this->platform))->optOut(self::REF));
        } finally {
            Yii::$app->db->close();
            Yii::$app->set('db', $main);
        }
    }

    /** The platform was told once and the only SMS is the goodbye: no receipt, nothing charged. */
    private function assertOptedOutOnce(): void
    {
        $this->assertSame([['subscriberRef' => self::REF, 'optIn' => false]], $this->platform->subscriptionCalls);
        $this->assertCount(1, $this->platform->sms);
        $this->assertSame(['GOODBYE'], (new Query())->select('type')->from('sms_log')->column());
    }
}
