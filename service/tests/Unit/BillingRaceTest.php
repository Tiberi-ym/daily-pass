<?php

declare(strict_types=1);

namespace Tests\Unit;

use Codeception\Attribute\Group;
use Tests\Support\BillingTestCase;
use Yii;
use yii\db\Exception;
use yii\db\Query;

/** Opt-out vs an in-flight charging job. Red until billing exists (stage 5). */
#[Group('pending-billing')]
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

        $commitStopElsewhere = static function () use ($id): void {
            // A separate connection: its UPDATE is committed before the job takes the lock.
            $other = clone Yii::$app->db;
            $other->createCommand()->update('subscriber', ['status' => 'INACTIVE'], ['id' => $id])->execute();
            $other->close();
        };
        $this->billing($commitStopElsewhere)->runForDate(self::DAY);

        $this->assertSame([], $this->platform->debitCalls);
        $this->assertSame(0, $this->platform->successfulCharges());
        $this->assertSame('INACTIVE', $this->subscriber($id)['status']);
        $this->assertFalse(
            (new Query())->from('charge_attempt')->where(['status' => 'SUCCESS'])->exists(),
        );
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
}
