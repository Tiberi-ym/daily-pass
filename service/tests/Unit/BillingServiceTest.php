<?php

declare(strict_types=1);

namespace Tests\Unit;

use Codeception\Attribute\DataProvider;
use Codeception\Attribute\Group;
use Tests\Support\BillingTestCase;
use Tests\Support\FakePlatformClient;
use Yii;
use yii\db\Query;

/** Money paths of the daily job (PLAN.md §4). Red until billing exists (stage 5). */
#[Group('pending-billing')]
final class BillingServiceTest extends BillingTestCase
{
    /** К3 */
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

    /** К4 */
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

    /** К6 */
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

    /** К9 */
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

    /** К19 */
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

    /** К20 */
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

        $this->assertNotEmpty($this->platform->debitCalls);
        $this->assertSame([self::TRX], array_values(array_unique($this->debitTrxIds())));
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
