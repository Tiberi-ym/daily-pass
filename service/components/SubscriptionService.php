<?php

declare(strict_types=1);

namespace app\components;

use DateTimeImmutable;
use DateTimeZone;
use Yii;
use yii\db\IntegrityException;
use yii\db\Query;

/**
 * Opt-in (F1), subscription notifications (F2), opt-out by STOP (F4) and the subscriber's state (F5).
 * Every status change happens under SELECT ... FOR UPDATE of the subscriber row — the lock
 * billing and opt-out take too.
 */
final class SubscriptionService
{
    /** Statuses that are subscribed: a new opt-in is refused, a REGISTERED event changes nothing. */
    private const SUBSCRIBED = ['ACTIVE', 'GRACE'];
    /** last_event_at is stored in UTC with milliseconds, so it compares as a string. */
    private const EVENT_TIME_FORMAT = 'Y-m-d H:i:s.v';

    private readonly SmsService $sms;

    public function __construct(private readonly PlatformClient $platform)
    {
        $this->sms = new SmsService($platform);
    }

    /**
     * F1. Keeps grace_days: only a successful charge resets them (В7). If today was closed unpaid,
     * its single billing_day row is reopened once with the same externalTrxId and the next billing
     * run charges it; a day that cannot be reopened refuses the opt-in (В26–В28). Never charges.
     */
    public function optIn(string $msisdn): OptInResult
    {
        $db = Yii::$app->db;
        [$id] = $this->ensureSubscriber($msisdn);
        $result = $db->transaction(function () use ($db, $id, $msisdn): OptInResult {
            // The lock billing takes: a run sees either the old day or the reopened one.
            if (in_array($this->lock($id)['status'], self::SUBSCRIBED, true)) {
                return OptInResult::AlreadyActive;
            }

            $day = (new Query())
                ->from('billing_day')
                ->where(['subscriber_id' => $id, 'billing_date' => BillingService::today()])
                ->one();
            $reopen = $day !== false && in_array($day['outcome'], ['NOT_CHARGED', 'SKIPPED'], true);
            if ($reopen && ($day['reopened_from'] !== null || self::failedPermanently($day['external_trx_id']))) {
                Yii::info("opt-in of subscriber #$id refused: today's payment failed", __CLASS__);

                return OptInResult::PaymentFailedToday;
            }

            $code = $this->platform->subscription($msisdn, true)->statusCode();
            if ($code !== 'S1000') {
                Yii::warning("opt-in of subscriber #$id rejected: " . ($code ?? 'no response'), __CLASS__);

                return OptInResult::PlatformRejected;
            }

            $db->createCommand()->update('subscriber', [
                'status' => 'ACTIVE',
                // A notification sent before this moment must not undo the opt-in.
                'last_event_at' => self::now(),
            ], ['id' => $id])->execute();

            if ($reopen) {
                // The same row and id: an earlier call that may have charged is answered E1337 (В26).
                $db->createCommand()->update('billing_day', [
                    'outcome' => 'IN_PROGRESS',
                    'reopened_from' => $day['outcome'],
                    'reopened_after_attempt_no' => (int) (new Query())
                        ->from('charge_attempt')
                        ->where(['external_trx_id' => $day['external_trx_id']])
                        ->max('attempt_no'),
                ], ['id' => $day['id']])->execute();
                Yii::info("{$day['external_trx_id']} reopened ({$day['outcome']} -> IN_PROGRESS)", __CLASS__);
            }

            return OptInResult::Activated;
        });

        if ($result === OptInResult::Activated) {
            Yii::info("subscriber #$id opted in", __METHOD__);
            $billing = Yii::$app->params['billing'];
            $this->sms->send($id, $msisdn, 'WELCOME', sprintf(
                'Welcome to Daily Pass! You will be charged %s %s per day. Text STOP to unsubscribe.',
                $billing['dailyFee'],
                $billing['currency'],
            ));
        }

        return $result;
    }

    /**
     * F4, an MO "STOP". Under the subscriber row lock billing takes, so a charge either finished
     * before the STOP or sees INACTIVE. A subscriber already INACTIVE (a redelivered MO, which §C
     * cannot identify) is left alone. A STOP from a ref we do not know yet may precede the
     * platform's REGISTERED: it is kept as an INACTIVE row, which REGISTERED never activates (В18),
     * and gets no goodbye SMS, as it was never welcomed (В22). The STOP takes effect even if the
     * platform refuses action "0" or does not answer (В23).
     *
     * @return bool whether this call opted the subscriber out
     */
    public function optOut(string $subscriberRef): bool
    {
        $db = Yii::$app->db;
        [$id, $created] = $this->ensureSubscriber($subscriberRef);
        $previous = $db->transaction(function () use ($db, $id, $created, $subscriberRef): ?string {
            $status = $this->lock($id)['status'];
            if ($status === 'INACTIVE' && !$created) {
                return null;
            }

            $response = $this->platform->subscription($subscriberRef, false);
            $code = $response->statusCode();
            if ($response->isConfigurationError()) {
                Yii::error("opt-out of subscriber #$id: platform refused the request ($code): check the platform configuration", __CLASS__);
            } elseif ($code !== 'S1000') {
                Yii::warning("opt-out of subscriber #$id not confirmed by the platform: " . ($code ?? 'no response'), __CLASS__);
            }

            $db->createCommand()->update('subscriber', [
                'status' => 'INACTIVE',
                // Audit of the last status change; a later notification is compared with it.
                'last_event_at' => self::now(),
            ], ['id' => $id])->execute();

            return $created ? 'unknown' : $status;
        });

        if ($previous === null) {
            Yii::info("STOP from subscriber #$id ignored: already INACTIVE", __CLASS__);

            return false;
        }
        Yii::info("subscriber #$id opted out ($previous -> INACTIVE)", __CLASS__);
        if (!$created) {
            $this->sms->send($id, $subscriberRef, 'GOODBYE', 'You have unsubscribed from Daily Pass and will not be charged again.');
        }

        return true;
    }

    /**
     * §B. The same (subscriber, status, timeStamp) is processed once; an event not newer than the
     * subscriber's last status change is stale and ignored. REGISTERED activates only a subscriber
     * it creates; UNREGISTERED deactivates. Never charges and never sends SMS.
     */
    public function handleNotification(
        string $subscriberRef,
        string $status,
        DateTimeImmutable $eventAt,
        string $rawTimestamp,
        array $payload,
    ): void {
        $db = Yii::$app->db;
        $db->transaction(function () use ($db, $subscriberRef, $status, $eventAt, $rawTimestamp, $payload): void {
            try {
                $db->createCommand()->insert('notification_event', [
                    'subscriber_ref' => $subscriberRef,
                    'status' => $status,
                    'event_timestamp' => $rawTimestamp,
                    'payload' => $payload,
                ])->execute();
            } catch (IntegrityException) {
                Yii::info("duplicate $status notification ignored", __CLASS__);

                return;
            }
            // PENDING and CHARGE are only recorded: a notification never starts a charge.
            if (!in_array($status, ['REGISTERED', 'UNREGISTERED'], true)) {
                return;
            }

            [$id, $created] = $this->ensureSubscriber($subscriberRef);
            $subscriber = $this->lock($id);
            $at = $eventAt->setTimezone(new DateTimeZone('UTC'))->format(self::EVENT_TIME_FORMAT);
            if ($subscriber['last_event_at'] !== null && $at <= $subscriber['last_event_at']) {
                Yii::info("stale $status notification for subscriber #$id ignored", __CLASS__);

                return;
            }

            $columns = ['last_event_at' => $at];
            if ($status === 'UNREGISTERED') {
                $columns['status'] = 'INACTIVE';
            } elseif ($created) {
                // Only a subscriber we have never seen (В18). An INACTIVE or SUSPENDED one comes back
                // through our own opt-in only: the platform's clock and the non-secret applicationId
                // cannot prove that a REGISTERED is newer than a STOP, or genuine.
                $columns['status'] = 'ACTIVE';
            }
            $db->createCommand()->update('subscriber', $columns, ['id' => $id])->execute();
            Yii::info(sprintf(
                '%s notification: subscriber #%d %s -> %s',
                $status,
                $id,
                $subscriber['status'],
                $columns['status'] ?? $subscriber['status'],
            ), __CLASS__);
        });
    }

    /** F5: the subscriber, today's charge (billing day in BILLING_TZ) and every charge attempt. */
    public function status(string $subscriberRef): ?array
    {
        $subscriber = (new Query())->from('subscriber')->where(['subscriber_ref' => $subscriberRef])->one();
        if ($subscriber === false) {
            return null;
        }

        $today = BillingService::today();
        // A day closed by E1337 (DUPLICATE) was charged too, but its referenceId is not known (В16).
        $day = (new Query())
            ->select(['d.outcome', 'd.external_trx_id', 'a.reference_id', 'charged_at' => 'a.created_at'])
            ->from(['d' => 'billing_day'])
            ->leftJoin(
                ['a' => 'charge_attempt'],
                "a.external_trx_id = d.external_trx_id AND a.status IN ('SUCCESS', 'DUPLICATE')",
            )
            ->where(['d.subscriber_id' => $subscriber['id'], 'd.billing_date' => $today])
            ->one();
        $attempts = (new Query())
            ->from('charge_attempt')
            ->where(['subscriber_id' => $subscriber['id']])
            ->orderBy(['id' => SORT_DESC])
            ->all();
        $outcomes = (new Query())
            ->select(['outcome', 'billing_date'])
            ->from('billing_day')
            ->where(['subscriber_id' => $subscriber['id']])
            ->indexBy('billing_date')
            ->column();
        $statusesByDay = [];
        foreach ($attempts as $a) {
            $statusesByDay[$a['billing_date']][] = $a['status'];
        }
        $reconciliationDays = [];
        foreach ($statusesByDay as $date => $statuses) {
            if (self::needsReconciliation($statuses, $outcomes[$date] ?? null)) {
                $reconciliationDays[] = $date;
            }
        }

        return [
            'subscriberRef' => $subscriber['subscriber_ref'],
            'status' => $subscriber['status'],
            'graceDays' => (int) $subscriber['grace_days'],
            'today' => [
                'billingDate' => $today,
                'charged' => $day !== false && $day['outcome'] === 'CHARGED',
                'outcome' => $day['outcome'] ?? null,
                'externalTrxId' => $day['external_trx_id'] ?? null,
                'referenceId' => $day['reference_id'] ?? null,
                'chargedAt' => $day['charged_at'] ?? null,
                'needsReconciliation' => in_array($today, $reconciliationDays, true),
            ],
            // Billing days, newest first, whose charge must be checked against the platform's records.
            'reconciliationDays' => $reconciliationDays,
            'charges' => array_map(static fn (array $a): array => [
                'billingDate' => $a['billing_date'],
                'externalTrxId' => $a['external_trx_id'],
                'attemptNo' => (int) $a['attempt_no'],
                'amount' => $a['amount'],
                'currency' => $a['currency'],
                'status' => $a['status'],
                'statusCode' => $a['status_code'],
                'referenceId' => $a['reference_id'],
                'createdAt' => $a['created_at'],
            ], $attempts),
        ];
    }

    /**
     * Derived from the journal, no flag is stored: a DUPLICATE (charged, the answer was lost), or an
     * UNKNOWN on a day that will not be retried. An S1000 for the same id after an UNKNOWN proves the
     * earlier call had not charged: the platform would have answered E1337.
     *
     * @param list<string> $statuses the day's attempt statuses
     */
    private static function needsReconciliation(array $statuses, ?string $outcome): bool
    {
        return in_array('DUPLICATE', $statuses, true)
            || (in_array('UNKNOWN', $statuses, true) && !in_array('SUCCESS', $statuses, true) && $outcome !== 'IN_PROGRESS');
    }

    /** E1308 closed the day: a permanent refusal is never retried, not even after a new opt-in. */
    private static function failedPermanently(string $trxId): bool
    {
        return (new Query())
            ->from('charge_attempt')
            ->where(['external_trx_id' => $trxId, 'status' => 'FAILED_PERMANENT'])
            ->exists();
    }

    /**
     * Returns the subscriber's id, creating an INACTIVE row if there is none. The row exists
     * before it is locked, so concurrent first requests serialize on it instead of on gap locks.
     *
     * The id comes from LAST_INSERT_ID(id), not from a SELECT: inside a transaction a plain SELECT
     * reads the transaction's snapshot, which may predate a row another request has just committed.
     *
     * @return array{int, bool} the id, and whether this call created the row (1 affected row;
     *         an existing row is left unchanged, which MySQL reports as 0)
     */
    private function ensureSubscriber(string $subscriberRef): array
    {
        $db = Yii::$app->db;
        $affected = $db->createCommand(
            "INSERT INTO subscriber (subscriber_ref, status) VALUES (:ref, 'INACTIVE')
                ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)",
            [':ref' => $subscriberRef],
        )->execute();

        return [(int) $db->getLastInsertID(), $affected === 1];
    }

    /** Our own status change, as last_event_at stores it. */
    private static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(self::EVENT_TIME_FORMAT);
    }

    /** @return array{status: string, last_event_at: string|null} */
    private function lock(int $id): array
    {
        return Yii::$app->db
            ->createCommand('SELECT status, last_event_at FROM subscriber WHERE id = :id FOR UPDATE', [':id' => $id])
            ->queryOne();
    }
}
