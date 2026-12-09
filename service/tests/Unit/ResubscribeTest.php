<?php

declare(strict_types=1);

namespace Tests\Unit;

use app\components\BillingService;
use app\components\OptInResult;
use app\components\SubscriptionService;
use Tests\Support\BillingTestCase;
use Tests\Support\FakePlatformClient;
use yii\db\Query;

/**
 * A new opt-in on a day that was already closed without payment (PLAN.md В7, В26–В29, К21–К27).
 * The day keeps its single billing_day row and its externalTrxId: a reopened day continues the
 * same transaction, so the platform's E1337 still guards it. Opt-in uses the real billing day.
 */
final class ResubscribeTest extends BillingTestCase
{
    private string $today;
    private string $trx;

    protected function _before(): void
    {
        parent::_before();
        $this->today = BillingService::today();
        $this->trx = 'DP-1-' . str_replace('-', '', $this->today);
    }

    /** К21: a new opt-in reopens today's unpaid day; the next run charges it with the same externalTrxId. */
    public function testResubscribeReopensUnpaidDayWithSameTrxId(): void
    {
        $id = $this->createSubscriber('ACTIVE', 2);
        $this->platform->queueDebit('E1326', 'E1326', 'E1326');
        $this->billing()->runForDate($this->today);
        $this->assertSame('SUSPENDED', $this->subscriber($id)['status']);
        $this->assertSame('NOT_CHARGED', $this->billingDay($id, $this->today)['outcome']);

        $this->assertSame(OptInResult::Activated, $this->subscriptions()->optIn(self::REF));

        $subscriber = $this->subscriber($id);
        $this->assertSame('ACTIVE', $subscriber['status']);
        $this->assertSame(3, (int) $subscriber['grace_days'], 'only a successful charge resets grace (В7)');
        $this->assertSame('IN_PROGRESS', $this->billingDay($id, $this->today)['outcome'], 'reopened, not a new row');
        $this->assertCount(3, $this->platform->debitCalls, 'opt-in itself does not charge (В30)');

        $this->billing()->runForDate($this->today);

        $this->assertSame(array_fill(0, 4, $this->trx), $this->debitTrxIds(), 'the same externalTrxId all day');
        $this->assertSame(1, $this->platform->successfulCharges());
        $attempts = $this->attempts($id, $this->today);
        $this->assertSame([1, 2, 3, 4], array_map('intval', array_column($attempts, 'attempt_no')));
        $this->assertSame('SUCCESS', $attempts[3]['status']);
        $this->assertSame('CHARGED', $this->billingDay($id, $this->today)['outcome']);
        $this->assertSame(1, (int) (new Query())->from('billing_day')->count(), 'one row per day');
        $subscriber = $this->subscriber($id);
        $this->assertSame('ACTIVE', $subscriber['status']);
        $this->assertSame(0, (int) $subscriber['grace_days']);
    }

    /**
     * К22: the reopened day gets its own E1326 limit (В27), and the day, already counted as
     * unpaid, does not raise grace_days a second time (В29).
     */
    public function testReopenedDayFailsAgainWithoutSecondGraceIncrement(): void
    {
        $id = $this->createSubscriber();
        $this->platform->defaultDebitCode = 'E1326';
        $this->billing()->runForDate($this->today);
        $this->assertSame('GRACE', $this->subscriber($id)['status']);
        $this->assertSame(1, (int) $this->subscriber($id)['grace_days']);

        $this->subscriptions()->optOut(self::REF);
        $this->assertSame(OptInResult::Activated, $this->subscriptions()->optIn(self::REF));
        $this->billing()->runForDate($this->today);

        $this->assertSame(array_fill(0, 6, $this->trx), $this->debitTrxIds(), '3 attempts per opening of the day');
        $this->assertSame(0, $this->platform->successfulCharges());
        $this->assertSame('NOT_CHARGED', $this->billingDay($id, $this->today)['outcome']);
        $subscriber = $this->subscriber($id);
        $this->assertSame('GRACE', $subscriber['status']);
        $this->assertSame(1, (int) $subscriber['grace_days'], 'one billing day raises grace at most once');

        $this->billing()->runForDate($this->today);

        $this->assertCount(6, $this->platform->debitCalls, 'a closed day is not retried by a run');
    }

    /** К23: one reopening per billing day (В27); a refused opt-in changes nothing (В28). */
    public function testSecondReopenSameDayIsRefused(): void
    {
        $id = $this->createSubscriber('ACTIVE', 2);
        $this->platform->defaultDebitCode = 'E1326';
        $this->billing()->runForDate($this->today);
        $this->assertSame(OptInResult::Activated, $this->subscriptions()->optIn(self::REF));
        $this->billing()->runForDate($this->today);
        $this->assertSame('SUSPENDED', $this->subscriber($id)['status']);
        $subscriptionCalls = count($this->platform->subscriptionCalls);
        $sms = count($this->platform->sms);

        $this->assertSame(OptInResult::PaymentFailedToday, $this->subscriptions()->optIn(self::REF));

        $subscriber = $this->subscriber($id);
        $this->assertSame('SUSPENDED', $subscriber['status']);
        $this->assertSame(3, (int) $subscriber['grace_days']);
        $this->assertSame('NOT_CHARGED', $this->billingDay($id, $this->today)['outcome']);
        $this->assertCount($subscriptionCalls, $this->platform->subscriptionCalls, 'the platform is not called');
        $this->assertCount($sms, $this->platform->sms, 'no welcome SMS');

        $this->billing()->runForDate($this->today);

        $this->assertCount(6, $this->platform->debitCalls);
    }

    /** К24: E1308 is permanent, so its day is never reopened (В26, В28). */
    public function testPermanentFailureDayIsNotReopened(): void
    {
        $id = $this->createSubscriber();
        $this->platform->queueDebit('E1308');
        $this->billing()->runForDate($this->today);
        $this->assertSame('SUSPENDED', $this->subscriber($id)['status']);

        $this->assertSame(OptInResult::PaymentFailedToday, $this->subscriptions()->optIn(self::REF));

        $this->assertSame('SUSPENDED', $this->subscriber($id)['status']);
        $this->assertSame('NOT_CHARGED', $this->billingDay($id, $this->today)['outcome']);
        $this->assertSame([], $this->platform->subscriptionCalls);
        $this->assertSame([], $this->platform->sms);

        $this->billing()->runForDate($this->today);

        $this->assertCount(1, $this->platform->debitCalls);
    }

    /** К25: STOP closed the day as SKIPPED before any call; a new opt-in reopens it with the same id. */
    public function testResubscribeAfterStopReopensSkippedDay(): void
    {
        $id = $this->createSubscriber();
        $stop = function (): void {
            $this->subscriptions()->optOut(self::REF);
        };
        $this->billing(beforeCharge: $stop)->runForDate($this->today);
        $this->assertSame('SKIPPED', $this->billingDay($id, $this->today)['outcome']);
        $this->assertSame([], $this->platform->debitCalls);

        $this->assertSame(OptInResult::Activated, $this->subscriptions()->optIn(self::REF));
        $this->assertSame('IN_PROGRESS', $this->billingDay($id, $this->today)['outcome']);
        $this->billing()->runForDate($this->today);

        $this->assertSame([$this->trx], $this->debitTrxIds());
        $this->assertSame(1, $this->platform->successfulCharges());
        $this->assertSame('CHARGED', $this->billingDay($id, $this->today)['outcome']);
        $this->assertSame(['CANCELLED', 'SUCCESS'], array_column($this->attempts($id, $this->today), 'status'));
        $this->assertSame('ACTIVE', $this->subscriber($id)['status']);
    }

    /** К26: today is paid; a STOP and a new opt-in do not reopen it, and nothing is charged again. */
    public function testResubscribeOnChargedDayDoesNotChargeAgain(): void
    {
        $id = $this->createSubscriber();
        $this->billing()->runForDate($this->today);
        $this->subscriptions()->optOut(self::REF);

        $this->assertSame(OptInResult::Activated, $this->subscriptions()->optIn(self::REF));
        $this->billing()->runForDate($this->today);

        $this->assertCount(1, $this->platform->debitCalls);
        $this->assertSame(1, $this->platform->successfulCharges());
        $this->assertSame('CHARGED', $this->billingDay($id, $this->today)['outcome']);
        $this->assertSame('ACTIVE', $this->subscriber($id)['status']);
    }

    /** К27: a new opt-in keeps the unpaid-day counter; the next unpaid day suspends (В7). */
    public function testOptInKeepsGraceDays(): void
    {
        $id = $this->createSubscriber('INACTIVE', 2);

        $this->assertSame(OptInResult::Activated, $this->subscriptions()->optIn(self::REF));

        $subscriber = $this->subscriber($id);
        $this->assertSame('ACTIVE', $subscriber['status']);
        $this->assertSame(2, (int) $subscriber['grace_days']);

        $this->platform->defaultDebitCode = 'E1326';
        $this->billing()->runForDate($this->today);

        $subscriber = $this->subscriber($id);
        $this->assertSame('SUSPENDED', $subscriber['status']);
        $this->assertSame(3, (int) $subscriber['grace_days']);
    }

    /**
     * К28: why the reopened day keeps its id. The platform charged but the answer was lost (UNKNOWN),
     * then a STOP closed the day as SKIPPED. After the reopening the retry gets E1337, not a second charge.
     */
    public function testReopenedDayAfterLostAnswerGetsDuplicateNotSecondCharge(): void
    {
        $id = $this->createSubscriber();
        $this->platform->queueDebit(FakePlatformClient::CHARGED_THEN_TIMEOUT);
        $this->billing()->runForDate($this->today);
        $this->subscriptions()->optOut(self::REF);
        $this->billing()->runForDate($this->today);
        $this->assertSame('SKIPPED', $this->billingDay($id, $this->today)['outcome']);
        $this->assertSame(['UNKNOWN'], array_column($this->attempts($id, $this->today), 'status'));

        $this->assertSame(OptInResult::Activated, $this->subscriptions()->optIn(self::REF));
        $this->billing()->runForDate($this->today);

        $this->assertSame([$this->trx, $this->trx], $this->debitTrxIds(), 'the same externalTrxId after the reopening');
        $this->assertSame(1, $this->platform->successfulCharges());
        $this->assertSame(['UNKNOWN', 'DUPLICATE'], array_column($this->attempts($id, $this->today), 'status'));
        $this->assertSame('CHARGED', $this->billingDay($id, $this->today)['outcome']);
        $this->assertSame('ACTIVE', $this->subscriber($id)['status']);
    }

    /** К29: a SKIPPED day was never counted towards grace, so failing after its reopening counts once (В29). */
    public function testReopenedSkippedDayFailsAndRaisesGraceOnce(): void
    {
        $id = $this->createSubscriber();
        $stop = function (): void {
            $this->subscriptions()->optOut(self::REF);
        };
        $this->billing(beforeCharge: $stop)->runForDate($this->today);
        $this->assertSame(OptInResult::Activated, $this->subscriptions()->optIn(self::REF));
        $this->platform->defaultDebitCode = 'E1326';

        $this->billing()->runForDate($this->today);

        $this->assertSame(array_fill(0, 3, $this->trx), $this->debitTrxIds());
        $this->assertSame('NOT_CHARGED', $this->billingDay($id, $this->today)['outcome']);
        $subscriber = $this->subscriber($id);
        $this->assertSame('GRACE', $subscriber['status']);
        $this->assertSame(1, (int) $subscriber['grace_days']);
    }

    /** К30: the platform refuses the opt-in, so today's unpaid day is not reopened. */
    public function testPlatformRefusalDoesNotReopenDay(): void
    {
        $id = $this->createSubscriber();
        $this->platform->defaultDebitCode = 'E1326';
        $this->billing()->runForDate($this->today);
        $this->subscriptions()->optOut(self::REF);
        $this->platform->subscriptionCode = 'E1312';

        $this->assertSame(OptInResult::PlatformRejected, $this->subscriptions()->optIn(self::REF));

        $day = $this->billingDay($id, $this->today);
        $this->assertSame('NOT_CHARGED', $day['outcome']);
        $this->assertNull($day['reopened_from']);
        $this->assertSame('INACTIVE', $this->subscriber($id)['status']);

        $this->billing()->runForDate($this->today);

        $this->assertCount(3, $this->platform->debitCalls);
    }

    private function subscriptions(): SubscriptionService
    {
        return new SubscriptionService($this->platform);
    }
}
