<?php

declare(strict_types=1);

namespace app\components;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use Yii;
use yii\base\InvalidConfigException;
use yii\db\Query;

/**
 * Daily charging (F3): at most one charge per subscriber per billing day.
 *
 * Every Direct Debit call is made in two transactions, both under SELECT ... FOR UPDATE of the
 * subscriber row (the lock opt-out takes too):
 *  1. the intent: the billing_day row and a PENDING attempt are committed before any HTTP call,
 *     so a crash during the call leaves a trace that the next run resolves with the same id;
 *  2. the call: the status is checked again, Direct Debit runs while the lock is held, and its
 *     outcome is written before the lock is released.
 */
final class BillingService
{
    private const BILLABLE = ['ACTIVE', 'GRACE'];
    /** 1 s, 2 s, ... plus jitter: a short window for a top-up or a throttle reset, fine for a demo. */
    private const BACKOFF_BASE_MICROSECONDS = 1_000_000;
    private const BACKOFF_JITTER_MICROSECONDS = 500_000;
    /** Platform-supplied values are stored in VARCHAR(64) columns of charge_attempt. */
    private const MAX_PLATFORM_VALUE_LENGTH = 64;

    private readonly SmsService $sms;
    /** @var Closure(int $microseconds): void */
    private readonly Closure $sleep;

    /**
     * @param Closure(int $microseconds): void|null $sleep backoff between retries; tests pass a no-op
     * @param Closure(): void|null $beforeLock test seam: runs once after the candidates are
     *        selected and before the first subscriber row is locked (opt-out race, PLAN.md К13)
     * @param Closure(): void|null $beforeCharge test seam: runs after the intent is committed and
     *        before the subscriber row is locked again for Direct Debit (opt-out between the two)
     */
    public function __construct(
        private readonly PlatformClient $platform,
        ?Closure $sleep = null,
        private readonly ?Closure $beforeLock = null,
        private readonly ?Closure $beforeCharge = null,
    ) {
        $this->sleep = $sleep ?? static function (int $microseconds): void {
            usleep($microseconds);
        };
        $this->sms = new SmsService($platform);
    }

    /** Today's billing day (Y-m-d) in BILLING_TZ, not in the server's time zone. */
    public static function today(): string
    {
        $timezone = new DateTimeZone(Yii::$app->params['billing']['timezone']);

        return (new DateTimeImmutable('now', $timezone))->format('Y-m-d');
    }

    /**
     * Charges every ACTIVE/GRACE subscriber at most once for $billingDate (Y-m-d in BILLING_TZ).
     * Days left open by earlier runs (unknown outcome, throttling, a crash) are finished first,
     * with their own externalTrxId (PLAN.md В14). A subscriber created after $billingDate is not
     * charged for it (В20).
     *
     * @return bool false when another run is in progress and this one did nothing
     */
    public function runForDate(string $billingDate): bool
    {
        // The fee goes to the platform as text: a malformed DAILY_FEE stops the run before any charge.
        if (!InputValidator::isAmount(Yii::$app->params['billing']['dailyFee'])) {
            throw new InvalidConfigException('DAILY_FEE must be a positive amount with two decimals, e.g. 5.00');
        }

        // One run at a time (scheduler, console, admin endpoint). Then a PENDING attempt found under
        // the row lock can only be left by a process that died; MySQL frees the lock with its connection.
        $db = Yii::$app->db;
        $lock = "CONCAT('daily-pass-billing:', DATABASE())";
        if ((int) $db->createCommand("SELECT GET_LOCK($lock, 0)")->queryScalar() !== 1) {
            Yii::warning("billing run for $billingDate not started: another run is in progress", __CLASS__);

            return false;
        }
        try {
            $this->chargeAll($billingDate);
        } finally {
            $db->createCommand("SELECT RELEASE_LOCK($lock)")->execute();
        }

        return true;
    }

    private function chargeAll(string $billingDate): void
    {
        // created_at is UTC (the connection's time zone); the day ends at midnight in BILLING_TZ.
        $timezone = new DateTimeZone(Yii::$app->params['billing']['timezone']);
        $dayEnd = (new DateTimeImmutable($billingDate, $timezone))
            ->modify('+1 day')
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');

        $days = (new Query())
            ->select(['subscriber_id', 'billing_date'])
            ->from('billing_day')
            ->where(['outcome' => 'IN_PROGRESS'])
            ->andWhere(['<=', 'billing_date', $billingDate])
            ->orderBy(['billing_date' => SORT_ASC, 'subscriber_id' => SORT_ASC])
            ->all();
        $newSubscribers = (new Query())
            ->select('s.id')
            ->from(['s' => 'subscriber'])
            ->where(['s.status' => self::BILLABLE])
            ->andWhere(['<', 's.created_at', $dayEnd])
            ->andWhere(['not exists', (new Query())
                ->from(['d' => 'billing_day'])
                ->where('d.subscriber_id = s.id')
                ->andWhere(['d.billing_date' => $billingDate])])
            ->orderBy('s.id')
            ->column();
        foreach ($newSubscribers as $subscriberId) {
            $days[] = ['subscriber_id' => $subscriberId, 'billing_date' => $billingDate];
        }

        if ($this->beforeLock !== null) {
            ($this->beforeLock)();
        }

        foreach ($days as $day) {
            try {
                $this->chargeDay((int) $day['subscriber_id'], $day['billing_date']);
            } catch (Throwable $e) {
                // One subscriber must not stop the others. An attempt left PENDING is resolved
                // as UNKNOWN by the next run and retried with the same id.
                // The exception itself, not its message: the log target strips SQL values from it.
                Yii::error(sprintf('billing of subscriber #%d for %s failed', $day['subscriber_id'], $day['billing_date']), __CLASS__);
                Yii::error($e, __CLASS__);
            }
        }
    }

    /**
     * Retries with backoff and the same externalTrxId: E1326 until the limit of this opening of the
     * day (attempts of every run count; a reopening by a new opt-in starts a fresh limit, В21, В27),
     * E1318 up to its own limit within this run.
     */
    private function chargeDay(int $subscriberId, string $billingDate): void
    {
        $retries = 0;
        $throttled = 0;
        while (($attempt = $this->openAttempt($subscriberId, $billingDate)) !== null) {
            if ($this->beforeCharge !== null) {
                ($this->beforeCharge)();
            }
            [$class, $dayOpen] = $this->charge($attempt);
            if ($class === ChargeClass::Throttled) {
                $throttled++;
            }
            // $class is null only when the platform was not called, and then the day is closed.
            $retry = $dayOpen && $class?->isRetryable()
                && ($class !== ChargeClass::Throttled
                    || $throttled < Yii::$app->params['billing']['throttledMaxAttempts']);
            if (!$retry) {
                return;
            }
            $retries++;
            ($this->sleep)(self::BACKOFF_BASE_MICROSECONDS * 2 ** ($retries - 1)
                + random_int(0, self::BACKOFF_JITTER_MICROSECONDS));
        }
    }

    /**
     * First transaction: records the intent to call Direct Debit.
     *
     * @return array|null the PENDING attempt to send, or null when nothing is to be sent
     */
    private function openAttempt(int $subscriberId, string $billingDate): ?array
    {
        $db = Yii::$app->db;

        return $db->transaction(function () use ($db, $subscriberId, $billingDate): ?array {
            $subscriber = $this->lock($subscriberId);
            $day = (new Query())
                ->from('billing_day')
                ->where(['subscriber_id' => $subscriberId, 'billing_date' => $billingDate])
                ->one();
            if ($day !== false && $day['outcome'] !== 'IN_PROGRESS') {
                return null;
            }

            if ($day !== false) {
                // Runs are serialized, so a PENDING attempt here belongs to a process that died
                // during the call. It may have reached the platform: not "not charged" (invariant 4).
                $interrupted = $db->createCommand()->update(
                    'charge_attempt',
                    ['status' => 'UNKNOWN', 'status_detail' => 'Interrupted before the outcome was recorded'],
                    ['external_trx_id' => $day['external_trx_id'], 'status' => 'PENDING'],
                )->execute();
                if ($interrupted > 0) {
                    Yii::warning("interrupted attempt of {$day['external_trx_id']} marked UNKNOWN", __CLASS__);
                }
            }

            if (!in_array($subscriber['status'], self::BILLABLE, true)) {
                if ($day !== false) {
                    // Opted out or suspended since the day was opened: never retried (PLAN.md В17).
                    $this->closeDay($day['external_trx_id'], 'SKIPPED');
                    Yii::info("{$day['external_trx_id']} skipped: subscriber is {$subscriber['status']}", __CLASS__);
                }

                return null;
            }

            if ($day === false) {
                $trxId = self::externalTrxId($subscriberId, $billingDate);
                $db->createCommand()->insert('billing_day', [
                    'subscriber_id' => $subscriberId,
                    'billing_date' => $billingDate,
                    'external_trx_id' => $trxId,
                    'outcome' => 'IN_PROGRESS',
                ])->execute();
            } else {
                $trxId = $day['external_trx_id'];
            }

            $billing = Yii::$app->params['billing'];
            $attempt = [
                'subscriber_id' => $subscriberId,
                'billing_date' => $billingDate,
                'external_trx_id' => $trxId,
                'attempt_no' => 1 + (int) (new Query())
                    ->from('charge_attempt')
                    ->where(['external_trx_id' => $trxId])
                    ->max('attempt_no'),
                'amount' => $billing['dailyFee'],
                'currency' => $billing['currency'],
                'status' => 'PENDING',
            ];
            $db->createCommand()->insert('charge_attempt', $attempt)->execute();
            $attempt['id'] = (int) $db->getLastInsertID();

            return $attempt;
        });
    }

    /**
     * Second transaction: calls Direct Debit under the lock and records the outcome.
     *
     * @return array{ChargeClass|null, bool} the outcome (null: the platform was not called) and
     *         whether the day is still open
     */
    private function charge(array $attempt): array
    {
        $db = Yii::$app->db;
        [$class, $dayOpen, $subscriberRef, $referenceId] = $db->transaction(function () use ($db, $attempt): array {
            $subscriber = $this->lock($attempt['subscriber_id']);
            $trxId = $attempt['external_trx_id'];

            if (!in_array($subscriber['status'], self::BILLABLE, true)) {
                // Opted out after the intent was recorded; the platform has certainly not been called.
                $db->createCommand()->update('charge_attempt', ['status' => 'CANCELLED'], ['id' => $attempt['id']])->execute();
                $this->closeDay($trxId, 'SKIPPED');
                Yii::info("$trxId cancelled: subscriber is {$subscriber['status']}", __CLASS__);

                return [null, false, null, null];
            }

            $response = $this->platform->directDebit(
                $trxId,
                $subscriber['subscriber_ref'],
                $attempt['amount'],
                $attempt['currency'],
            );
            $class = ChargeCodeClassifier::classify($response);
            $charged = $class === ChargeClass::Charged;
            $referenceId = $charged ? self::text($response->data, 'referenceId', self::MAX_PLATFORM_VALUE_LENGTH) : null;

            $db->createCommand()->update('charge_attempt', [
                'status' => match ($class) {
                    ChargeClass::Charged => 'SUCCESS',
                    ChargeClass::Duplicate => 'DUPLICATE',
                    ChargeClass::Permanent => 'FAILED_PERMANENT',
                    ChargeClass::InsufficientBalance, ChargeClass::Throttled => 'FAILED_TRANSIENT',
                    ChargeClass::Unknown => 'UNKNOWN',
                },
                'status_code' => self::text($response->data, 'statusCode', self::MAX_PLATFORM_VALUE_LENGTH),
                'status_detail' => self::text($response->data, 'statusDetail') ?? $response->error,
                'internal_trx_id' => $charged ? self::text($response->data, 'internalTrxId', self::MAX_PLATFORM_VALUE_LENGTH) : null,
                'reference_id' => $referenceId,
            ], ['id' => $attempt['id']])->execute();

            $subscriberId = $attempt['subscriber_id'];
            $dayOpen = false;
            switch ($class) {
                case ChargeClass::Charged:
                case ChargeClass::Duplicate:
                    // E1337 on our own retry: the id was charged and the first answer was lost (В16).
                    $this->closeDay($trxId, 'CHARGED');
                    $this->updateSubscriber($subscriberId, 'ACTIVE', 0);
                    break;
                case ChargeClass::Permanent:
                    $this->closeDay($trxId, 'NOT_CHARGED');
                    $this->updateSubscriber($subscriberId, 'SUSPENDED', (int) $subscriber['grace_days']);
                    break;
                case ChargeClass::InsufficientBalance:
                    // The limit is per opening of the day, whichever runs made the attempts (В21, В27).
                    $day = (new Query())
                        ->select(['reopened_from', 'reopened_after_attempt_no'])
                        ->from('billing_day')
                        ->where(['external_trx_id' => $trxId])
                        ->one();
                    $balanceFailures = (int) (new Query())
                        ->from('charge_attempt')
                        ->where(['external_trx_id' => $trxId, 'status_code' => 'E1326'])
                        ->andWhere(['>', 'attempt_no', (int) $day['reopened_after_attempt_no']])
                        ->count();
                    $dayOpen = $balanceFailures < Yii::$app->params['billing']['insufficientBalanceMaxAttempts'];
                    if (!$dayOpen) {
                        // Every balance attempt failed: grace, and after GRACE_DAYS_LIMIT days suspension.
                        // A day reopened after NOT_CHARGED was counted already: once per billing day (В29).
                        $graceDays = (int) $subscriber['grace_days'] + ($day['reopened_from'] === 'NOT_CHARGED' ? 0 : 1);
                        $limit = Yii::$app->params['billing']['graceDaysLimit'];
                        $this->closeDay($trxId, 'NOT_CHARGED');
                        $this->updateSubscriber($subscriberId, $graceDays >= $limit ? 'SUSPENDED' : 'GRACE', $graceDays);
                    }
                    break;
                case ChargeClass::Throttled:
                    // Says nothing about the subscriber: the day stays open, at worst for the next run (В15).
                    $dayOpen = true;
                    break;
                case ChargeClass::Unknown:
                    // Retried by the next run with the same id, never within this one (В15).
                    $dayOpen = true;
                    $code = $response->statusCode();
                    if ($response->isConfigurationError()) {
                        Yii::error("$trxId: platform refused the request ($code): check the platform configuration", __CLASS__);
                    } else {
                        Yii::warning("$trxId: unknown outcome (" . ($code ?? 'no valid response') . ')', __CLASS__);
                    }
                    break;
            }
            Yii::info("$trxId attempt {$attempt['attempt_no']}: {$class->name}", __CLASS__);

            return [$class, $dayOpen, $subscriber['subscriber_ref'], $referenceId];
        });

        // After the commit and outside the lock: the charge is recorded whether or not the SMS goes out.
        if ($class === ChargeClass::Charged || $class === ChargeClass::Duplicate) {
            $this->sms->send($attempt['subscriber_id'], $subscriberRef, 'RECEIPT', sprintf(
                'Daily Pass: %s %s charged for %s. %s Text STOP to unsubscribe.',
                $attempt['amount'],
                $attempt['currency'],
                $attempt['billing_date'],
                $referenceId !== null ? "Reference: $referenceId." : 'The reference number will follow.',
            ));
        }

        return [$class, $dayOpen];
    }

    /**
     * The row lock is the first read of each transaction. Under REPEATABLE READ the snapshot of
     * the plain reads that follow is taken only then, so they see everything committed before
     * the lock was granted.
     *
     * @return array{status: string, grace_days: int|string, subscriber_ref: string}
     */
    private function lock(int $subscriberId): array
    {
        return Yii::$app->db->createCommand(
            'SELECT status, grace_days, subscriber_ref FROM subscriber WHERE id = :id FOR UPDATE',
            [':id' => $subscriberId],
        )->queryOne();
    }

    private function closeDay(string $trxId, string $outcome): void
    {
        Yii::$app->db->createCommand()->update('billing_day', ['outcome' => $outcome], ['external_trx_id' => $trxId])->execute();
    }

    private function updateSubscriber(int $subscriberId, string $status, int $graceDays): void
    {
        Yii::$app->db->createCommand()->update(
            'subscriber',
            ['status' => $status, 'grace_days' => $graceDays],
            ['id' => $subscriberId],
        )->execute();
    }

    /**
     * One id per subscriber and billing day: every retry of the day reuses it, so the platform
     * (E1337) and billing_day both block a second charge. The internal id, never the alias.
     */
    private static function externalTrxId(int $subscriberId, string $billingDate): string
    {
        return sprintf('DP-%d-%s', $subscriberId, str_replace('-', '', $billingDate));
    }

    /**
     * A platform-supplied scalar as text; anything else is treated as missing. A value longer than
     * its column is cut, not rejected: the write runs after the money may have moved and must not fail.
     */
    private static function text(array $data, string $key, ?int $maxLength = null): ?string
    {
        $value = $data[$key] ?? null;
        if (!is_scalar($value)) {
            return null;
        }
        $value = (string) $value;
        // Characters, as VARCHAR counts them; json_decode has already rejected invalid UTF-8.
        if ($maxLength !== null && mb_strlen($value, 'UTF-8') > $maxLength) {
            Yii::warning("platform $key longer than $maxLength characters, stored truncated", __CLASS__);
            $value = mb_substr($value, 0, $maxLength, 'UTF-8');
        }

        return $value;
    }
}
