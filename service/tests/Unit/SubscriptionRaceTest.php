<?php

declare(strict_types=1);

namespace Tests\Unit;

use app\components\InputValidator;
use app\components\OptInResult;
use app\components\SubscriptionService;
use Tests\Support\BillingTestCase;
use Yii;
use yii\db\Exception;

/**
 * Concurrent requests for one subscriber, on committed data with a second connection — the
 * functional suite runs inside one rolled-back transaction and cannot show these.
 */
final class SubscriptionRaceTest extends BillingTestCase
{
    /** MySQL error for NOWAIT on a row locked by another transaction. */
    private const ER_LOCK_NOWAIT = 3572;

    /**
     * Two first notifications for a new ref arrive together. Ours took its read view (any plain
     * SELECT; here explicitly) before the other one committed the subscriber row, so a plain
     * SELECT cannot see that row. The id must still be found and the event applied.
     */
    public function testNotificationFindsRowCommittedByConcurrentRequest(): void
    {
        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();
        $db->createCommand('SELECT COUNT(*) FROM subscriber')->queryScalar();

        $other = clone $db;
        $other->createCommand()->insert('subscriber', [
            'subscriber_ref' => self::REF,
            'status' => 'ACTIVE',
            'last_event_at' => '2026-12-08 10:00:00.000',
        ])->execute();
        $otherId = (int) $other->getLastInsertID();
        $other->close();

        (new SubscriptionService($this->platform))->handleNotification(
            self::REF,
            'UNREGISTERED',
            InputValidator::parseTimestamp('2026-12-08T10:00:01Z'),
            '2026-12-08T10:00:01Z',
            [],
        );
        $transaction->commit();

        $subscriber = $this->subscriber($otherId);
        $this->assertSame('INACTIVE', $subscriber['status']);
        $this->assertSame('2026-12-08 10:00:01.000', $subscriber['last_event_at']);
    }

    /**
     * Opt-in holds the subscriber row lock while it calls the platform, so a second opt-in (or a
     * STOP, or billing) for the same subscriber waits and then sees ACTIVE.
     */
    public function testOptInHoldsRowLockDuringPlatformCall(): void
    {
        $lockedDuringCall = [];
        $this->platform->onSubscription = static function () use (&$lockedDuringCall): void {
            $other = clone Yii::$app->db;
            try {
                $other->createCommand(
                    'SELECT id FROM subscriber WHERE subscriber_ref = :ref FOR UPDATE NOWAIT',
                    [':ref' => self::REF],
                )->queryScalar();
                $lockedDuringCall[] = false;
            } catch (Exception $e) {
                $lockedDuringCall[] = ($e->errorInfo[1] ?? null) === self::ER_LOCK_NOWAIT;
            } finally {
                $other->close();
            }
        };

        $service = new SubscriptionService($this->platform);
        $this->assertSame(OptInResult::Activated, $service->optIn(self::REF));
        $this->assertSame([true], $lockedDuringCall);

        // The waiting request, once the lock is released.
        $this->assertSame(OptInResult::AlreadyActive, (new SubscriptionService($this->platform))->optIn(self::REF));
        $this->assertCount(1, $this->platform->subscriptionCalls);
        $this->assertCount(1, $this->platform->sms, 'one welcome SMS');
    }

    /**
     * STOP holds the subscriber row lock while it tells the platform, the same lock billing takes:
     * no Direct Debit for this subscriber can start until INACTIVE is committed.
     */
    public function testOptOutHoldsRowLockDuringPlatformCall(): void
    {
        $id = $this->createSubscriber();
        $lockedDuringCall = [];
        $this->platform->onSubscription = static function () use ($id, &$lockedDuringCall): void {
            $other = clone Yii::$app->db;
            try {
                $other->createCommand('SELECT id FROM subscriber WHERE id = :id FOR UPDATE NOWAIT', [':id' => $id])
                    ->queryScalar();
                $lockedDuringCall[] = false;
            } catch (Exception $e) {
                $lockedDuringCall[] = ($e->errorInfo[1] ?? null) === self::ER_LOCK_NOWAIT;
            } finally {
                $other->close();
            }
        };

        $this->assertTrue((new SubscriptionService($this->platform))->optOut(self::REF));

        $this->assertSame([true], $lockedDuringCall);
        $this->assertSame('INACTIVE', $this->subscriber($id)['status']);
    }
}
