<?php

declare(strict_types=1);

namespace Tests\Unit;

use Codeception\Attribute\DataProvider;
use Tests\Support\BillingTestCase;
use Tests\Support\FakePlatformClient;
use Yii;
use yii\db\Query;

/** Money paths of the daily job (PLAN.md §4). */
final class BillingServiceTest extends BillingTestCase
{
    /** К3: S1000 closes the day CHARGED, stores the referenceId and sends it in the receipt. */
    public function testSuccessChargesOnceAndSendsReceipt(): void
    {
        $id = $this->createSubscriber();

        $this->billing()->runForDate(self::DAY);

        $this->assertSame(1, $this->platform->successfulCharges());
        $this->assertSame([[
            'externalTrxId' => self::TRX,
            'subscriberRef' => self::REF,
            'amount' => '5.00',
            'currency' => 'XTS',
        ]], $this->platform->debitCalls);
        $day = $this->billingDay($id);
        $this->assertSame('CHARGED', $day['outcome']);
        $this->assertSame(self::TRX, $day['external_trx_id']);

        $reference = $this->platform->referenceFor(self::TRX);
        $attempts = $this->attempts($id);
        $this->assertCount(1, $attempts);
        $this->assertSame('SUCCESS', $attempts[0]['status']);
        $this->assertSame('S1000', $attempts[0]['status_code']);
        $this->assertSame(self::TRX, $attempts[0]['external_trx_id']);
        $this->assertSame('5.00', $attempts[0]['amount']);
        $this->assertSame('XTS', $attempts[0]['currency']);
        $this->assertSame('INT-' . self::TRX, $attempts[0]['internal_trx_id']);
        $this->assertSame($reference, $attempts[0]['reference_id']);
        $this->assertSame([], $this->sleeps, 'no backoff without a retry');

        $subscriber = $this->subscriber($id);
        $this->assertSame('ACTIVE', $subscriber['status']);
        $this->assertSame(0, (int) $subscriber['grace_days']);

        $this->assertCount(1, $this->platform->sms);
        $this->assertStringContainsString($reference, $this->platform->sms[0]['message']);
        $receipt = (new Query())->from('sms_log')->where(['subscriber_id' => $id, 'type' => 'RECEIPT'])->one();
        $this->assertNotFalse($receipt);
        $this->assertStringContainsString($reference, $receipt['message']);
    }

    /** К4: a second run on the same day finds the day closed: no call, no new attempt. */
    public function testSecondRunSameDayDoesNotCharge(): void
    {
        $id = $this->createSubscriber();

        $this->billing()->runForDate(self::DAY);
        $this->billing()->runForDate(self::DAY);

        $this->assertSame(1, $this->platform->successfulCharges());
        $this->assertCount(1, $this->platform->debitCalls);
        $this->assertCount(1, $this->attempts($id));
        $this->assertCount(1, $this->platform->sms, 'one receipt only');
    }

    /** К6: E1326 is retried within the run with backoff and the same externalTrxId until S1000. */
    public function testInsufficientBalanceRetriesWithSameTrxId(): void
    {
        $id = $this->createSubscriber();
        $this->platform->queueDebit('E1326', 'E1326', 'S1000');

        $this->billing()->runForDate(self::DAY);

        $this->assertSame([self::TRX, self::TRX, self::TRX], $this->debitTrxIds());
        $this->assertSame(1, $this->platform->successfulCharges());
        $this->assertSame('CHARGED', $this->billingDay($id)['outcome']);
        $attempts = $this->attempts($id);
        $this->assertSame([1, 2, 3], array_map('intval', array_column($attempts, 'attempt_no')));
        $this->assertSame(['FAILED_TRANSIENT', 'FAILED_TRANSIENT', 'SUCCESS'], array_column($attempts, 'status'));
        $this->assertBackoff(2);
        $subscriber = $this->subscriber($id);
        $this->assertSame('ACTIVE', $subscriber['status']);
        $this->assertSame(0, (int) $subscriber['grace_days']);
    }

    /** К9: E1308 is permanent: one attempt, SUSPENDED, and the next run skips the subscriber. */
    public function testPermanentErrorSuspendsWithoutRetry(): void
    {
        $id = $this->createSubscriber();
        $this->platform->defaultDebitCode = 'E1308';

        $this->billing()->runForDate(self::DAY);

        $this->assertCount(1, $this->platform->debitCalls, 'E1308 is never retried');
        $this->assertSame([], $this->sleeps);
        $this->assertSame(0, $this->platform->successfulCharges());
        $this->assertSame('SUSPENDED', $this->subscriber($id)['status']);
        $this->assertSame('NOT_CHARGED', $this->billingDay($id)['outcome']);
        $attempts = $this->attempts($id);
        $this->assertCount(1, $attempts);
        $this->assertSame('FAILED_PERMANENT', $attempts[0]['status']);
        $this->assertSame('E1308', $attempts[0]['status_code']);
        $this->assertSame([], $this->platform->sms, 'no receipt without a charge');

        $this->billing()->runForDate('2026-12-09');

        $this->assertCount(1, $this->platform->debitCalls, 'a suspended subscriber is not charged');
    }

    /** К10: the platform charged, our side got a timeout (UNKNOWN); the retry gets E1337. */
    public function testDuplicateAfterLostResponseMarksCharged(): void
    {
        $id = $this->createSubscriber();
        $this->platform->queueDebit(FakePlatformClient::CHARGED_THEN_TIMEOUT);

        $this->billing()->runForDate(self::DAY);

        $this->assertSame([self::TRX], $this->debitTrxIds(), 'an unknown outcome is not retried within the run');
        $this->assertSame('IN_PROGRESS', $this->billingDay($id)['outcome'], 'unknown is not "not charged"');
        $this->assertSame(['UNKNOWN'], array_column($this->attempts($id), 'status'));

        $this->billing()->runForDate(self::DAY);

        $this->assertSame([self::TRX, self::TRX], $this->debitTrxIds());
        $this->assertSame(1, $this->platform->successfulCharges());
        $this->assertSame('CHARGED', $this->billingDay($id)['outcome']);
        $this->assertSame(['UNKNOWN', 'DUPLICATE'], array_column($this->attempts($id), 'status'), 'kept for reconciliation');

        // В16: money was taken, so grace is reset; the receipt goes out without a referenceId.
        $subscriber = $this->subscriber($id);
        $this->assertSame('ACTIVE', $subscriber['status']);
        $this->assertSame(0, (int) $subscriber['grace_days']);
        $this->assertCount(1, $this->platform->sms);
    }

    /** К19: E1318 is retried within the run with growing backoff and the same externalTrxId. */
    public function testThrottledRetriesWithBackoff(): void
    {
        $id = $this->createSubscriber(graceDays: 1, status: 'GRACE');
        $this->platform->queueDebit('E1318', 'E1318', 'S1000');

        $this->billing()->runForDate(self::DAY);

        $this->assertSame([self::TRX, self::TRX, self::TRX], $this->debitTrxIds());
        $this->assertSame(1, $this->platform->successfulCharges());
        $this->assertSame('CHARGED', $this->billingDay($id)['outcome']);
        $this->assertBackoff(2);
    }

    /** К19: throttling says nothing about the subscriber, so the day stays open and grace is untouched (В15). */
    public function testThrottledExhaustedLeavesDayOpen(): void
    {
        $id = $this->createSubscriber();
        $this->platform->queueDebit('E1318', 'E1318', 'E1318');

        $this->billing()->runForDate(self::DAY);

        $this->assertSame([self::TRX, self::TRX, self::TRX], $this->debitTrxIds());
        $this->assertSame(0, $this->platform->successfulCharges());
        $this->assertSame('IN_PROGRESS', $this->billingDay($id)['outcome']);
        $subscriber = $this->subscriber($id);
        $this->assertSame('ACTIVE', $subscriber['status']);
        $this->assertSame(0, (int) $subscriber['grace_days']);

        $this->billing()->runForDate(self::DAY);

        $this->assertSame(array_fill(0, 4, self::TRX), $this->debitTrxIds());
        $this->assertSame(1, $this->platform->successfulCharges());
        $this->assertSame('CHARGED', $this->billingDay($id)['outcome']);
    }

    /** К20: an unknown outcome is not "not charged": the day stays open and only the next run retries it. */
    public function testUnknownOutcomeRetriedOnlyInNextRun(): void
    {
        $id = $this->createSubscriber();
        $this->platform->queueDebit(FakePlatformClient::TIMEOUT);

        $this->billing()->runForDate(self::DAY);

        $this->assertSame([self::TRX], $this->debitTrxIds());
        $this->assertSame([], $this->sleeps);
        $this->assertSame('IN_PROGRESS', $this->billingDay($id)['outcome']);
        $this->assertSame(['UNKNOWN'], array_column($this->attempts($id), 'status'));
        $this->assertSame([], $this->platform->sms);

        $this->billing()->runForDate(self::DAY);

        $this->assertSame([self::TRX, self::TRX], $this->debitTrxIds());
        $this->assertSame(1, $this->platform->successfulCharges());
        $this->assertSame('CHARGED', $this->billingDay($id)['outcome']);
        $this->assertCount(1, $this->platform->sms);
    }

    /** В21: throttling has its own counter and does not use up the day's balance attempts. */
    public function testThrottlingDoesNotUseBalanceAttempts(): void
    {
        $id = $this->createSubscriber();
        $this->platform->queueDebit('E1318', 'E1318', 'E1326', 'S1000');

        $this->billing()->runForDate(self::DAY);

        $this->assertSame(array_fill(0, 4, self::TRX), $this->debitTrxIds());
        $this->assertSame('CHARGED', $this->billingDay($id)['outcome']);
        $subscriber = $this->subscriber($id);
        $this->assertSame('ACTIVE', $subscriber['status']);
        $this->assertSame(0, (int) $subscriber['grace_days']);
    }

    /** В21: E1326_MAX_ATTEMPTS counts every E1326 of the day's opening, whichever run made it. */
    public function testBalanceAttemptLimitCoversTheWholeDay(): void
    {
        $id = $this->createSubscriber();
        $this->platform->queueDebit('E1326', 'E1326', FakePlatformClient::TIMEOUT);
        $this->billing()->runForDate(self::DAY);
        $this->assertSame('IN_PROGRESS', $this->billingDay($id)['outcome']);

        $this->platform->queueDebit('E1326', 'E1326', 'E1326');
        $this->billing()->runForDate(self::DAY);

        $codes = array_column($this->attempts($id), 'status_code');
        $this->assertSame(['E1326', 'E1326', null, 'E1326'], $codes, 'one more balance attempt, then the day is closed');
        $this->assertSame('NOT_CHARGED', $this->billingDay($id)['outcome']);
        $subscriber = $this->subscriber($id);
        $this->assertSame('GRACE', $subscriber['status']);
        $this->assertSame(1, (int) $subscriber['grace_days']);
    }

    /** The result is written after the money moved: an oversized platform value must not fail that write. */
    public function testOversizedReferenceIsStoredTruncated(): void
    {
        $id = $this->createSubscriber();
        $this->platform->referencePrefix = str_repeat('R', 100);

        $this->billing()->runForDate(self::DAY);

        $this->assertSame('CHARGED', $this->billingDay($id)['outcome']);
        $attempt = $this->attempts($id)[0];
        $this->assertSame('SUCCESS', $attempt['status']);
        $this->assertSame(str_repeat('R', 64), $attempt['reference_id']);
    }

    /** В20: a subscriber is billed from the billing day of the opt-in on, not for earlier days. */
    public function testSubscriberCreatedAfterBillingDayIsNotCharged(): void
    {
        $this->createSubscriber(createdAt: '2026-12-09 10:00:00');

        $this->billing()->runForDate(self::DAY);
        $this->assertSame([], $this->platform->debitCalls);
        $this->assertFalse((new Query())->from('billing_day')->exists());

        $this->billing()->runForDate('2026-12-09');
        $this->assertSame(['DP-1-20261209'], $this->debitTrxIds());
    }

    /** В20: the creation day is taken in BILLING_TZ: 20:00 UTC on the 8th is already the 9th at UTC+5. */
    public function testCreationDayFollowsBillingTimezone(): void
    {
        Yii::$app->params['billing']['timezone'] = 'Asia/Tashkent';
        $this->createSubscriber(createdAt: '2026-12-08 20:00:00');

        $this->billing()->runForDate(self::DAY);
        $this->assertSame([], $this->platform->debitCalls);

        $this->billing()->runForDate('2026-12-09');
        $this->assertSame(['DP-1-20261209'], $this->debitTrxIds());
    }

    /** К16: a previous process stopped after starting the day; the next run finishes it with the same id. */
    #[DataProvider('chargedBeforeCrash')]
    public function testRestartResumesPendingWithSameTrxId(bool $platformCharged): void
    {
        $id = $this->createSubscriber();
        $this->seedInterruptedDay($id);
        if ($platformCharged) {
            $this->platform->markCharged(self::TRX);
        }

        $this->billing()->runForDate(self::DAY);

        $this->assertSame([self::TRX], $this->debitTrxIds(), 'one call with the same id: S1000, or E1337 that is not retried');
        $this->assertSame(1, $this->platform->successfulCharges());
        $this->assertSame('CHARGED', $this->billingDay($id)['outcome']);
        $this->assertSame(1, (int) (new Query())->from('billing_day')->count());

        $attempts = $this->attempts($id);
        $this->assertSame([self::TRX], array_values(array_unique(array_column($attempts, 'external_trx_id'))));
        $this->assertNotContains('PENDING', array_column($attempts, 'status'), 'the interrupted attempt is resolved');
        $this->assertSame($platformCharged ? 'DUPLICATE' : 'SUCCESS', end($attempts)['status']);
        $subscriber = $this->subscriber($id);
        $this->assertSame('ACTIVE', $subscriber['status']);
        $this->assertSame(0, (int) $subscriber['grace_days']);
        $this->assertCount(1, $this->platform->sms, 'one receipt');
    }

    public static function chargedBeforeCrash(): array
    {
        return [
            'platform already charged' => [true],
            'platform not charged yet' => [false],
        ];
    }

    /**
     * К16 / В17: the interrupted request may or may not have reached the platform, and the
     * subscriber has opted out since. A retry could charge someone who left, so the job does not
     * call the platform; the attempt stays UNKNOWN for reconciliation.
     */
    public function testRestartAfterOptOutDoesNotCallPlatform(): void
    {
        $id = $this->createSubscriber();
        $this->seedInterruptedDay($id);
        Yii::$app->db->createCommand()->update('subscriber', ['status' => 'INACTIVE'], ['id' => $id])->execute();

        $this->billing()->runForDate(self::DAY);

        $this->assertSame([], $this->platform->debitCalls);
        $this->assertSame('SKIPPED', $this->billingDay($id)['outcome']);
        $this->assertSame(['UNKNOWN'], array_column($this->attempts($id), 'status'));
        $this->assertSame('INACTIVE', $this->subscriber($id)['status']);
        $this->assertSame([], $this->platform->sms);
    }

    /**
     * В14: a process died around midnight, leaving yesterday's day open. Today's run finishes it
     * with yesterday's id, then charges today with today's id: one charge per billing day.
     */
    public function testRestartResumesPreviousDayWithItsOwnTrxId(): void
    {
        $id = $this->createSubscriber();
        $this->seedInterruptedDay($id);

        $this->billing()->runForDate('2026-12-09');

        $this->assertSame([self::TRX, 'DP-1-20261209'], $this->debitTrxIds());
        $this->assertSame(2, $this->platform->successfulCharges());
        $this->assertSame('CHARGED', $this->billingDay($id)['outcome']);
        $this->assertSame('CHARGED', $this->billingDay($id, '2026-12-09')['outcome']);
        $this->assertSame(['UNKNOWN', 'SUCCESS'], array_column($this->attempts($id), 'status'));
        $this->assertSame([self::TRX], array_values(array_unique(array_column($this->attempts($id), 'external_trx_id'))));
        $this->assertCount(2, $this->platform->sms, 'one receipt per day');

        $this->billing()->runForDate('2026-12-09');

        $this->assertCount(2, $this->platform->debitCalls, 'both days are closed');
    }

    /** What a process leaves behind when it dies after the first transaction, during Direct Debit. */
    private function seedInterruptedDay(int $id): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->insert('billing_day', [
            'subscriber_id' => $id,
            'billing_date' => self::DAY,
            'external_trx_id' => self::TRX,
            'outcome' => 'IN_PROGRESS',
        ])->execute();
        $db->createCommand()->insert('charge_attempt', [
            'subscriber_id' => $id,
            'billing_date' => self::DAY,
            'external_trx_id' => self::TRX,
            'attempt_no' => 1,
            'amount' => '5.00',
            'currency' => 'XTS',
            'status' => 'PENDING',
        ])->execute();
    }

    /** Backoff happened between retries: one positive delay per retry. */
    private function assertBackoff(int $retries): void
    {
        $this->assertCount($retries, $this->sleeps);
        foreach ($this->sleeps as $microseconds) {
            $this->assertGreaterThan(0, $microseconds);
        }
    }
}
