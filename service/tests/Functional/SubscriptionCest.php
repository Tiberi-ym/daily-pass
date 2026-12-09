<?php

declare(strict_types=1);

namespace Tests\Functional;

use app\components\BillingService;
use Codeception\Attribute\DataProvider;
use Codeception\Example;
use DateTimeImmutable;
use DateTimeZone;
use Tests\Support\FakePlatformClient;
use Tests\Support\FunctionalTester;
use Yii;

/** F1 opt-in and F5 status (PLAN.md К1, К2, К11, К15). */
class SubscriptionCest
{
    private const MSISDN = 'tel:1000000001';

    private FakePlatformClient $platform;

    public function _before(FunctionalTester $I): void
    {
        $this->platform = $I->startWithFakePlatform();
    }

    /** К1: opt-in subscribes on the platform, activates and sends one welcome SMS, but does not charge. */
    public function optInActivatesAndSendsWelcome(FunctionalTester $I): void
    {
        $I->sendPost('/subscriptions', ['msisdn' => self::MSISDN]);

        $I->seeResponseCodeIs(201);
        $I->seeResponseContainsJson(['subscriberRef' => self::MSISDN, 'status' => 'ACTIVE', 'graceDays' => 0]);
        $I->assertSame([['subscriberRef' => self::MSISDN, 'optIn' => true]], $this->platform->subscriptionCalls);
        $I->assertCount(1, $this->platform->sms);
        $I->assertSame(self::MSISDN, $this->platform->sms[0]['subscriberRef']);
        $I->assertStringContainsString('STOP', $this->platform->sms[0]['message']);
        $I->assertCount(1, $I->grabRows('sms_log', ['type' => 'WELCOME', 'status_code' => 'S1000']));
        $I->assertSame([], $this->platform->debitCalls, 'opt-in does not charge (В6)');
    }

    /** К2: a repeated opt-in of an active subscriber is refused; no platform call, no second welcome SMS. */
    public function repeatedOptInIsNoop(FunctionalTester $I): void
    {
        $I->sendPost('/subscriptions', ['msisdn' => self::MSISDN]);
        $I->sendPost('/subscriptions', ['msisdn' => self::MSISDN]);

        $I->seeResponseCodeIs(409);
        $I->seeResponseContainsJson(['status' => 'ACTIVE']);
        $I->assertCount(1, $this->platform->subscriptionCalls);
        $I->assertCount(1, $this->platform->sms);
        $I->assertSame(1, $I->countRows('subscriber'));
    }

    /** К2 for a subscriber in grace: still subscribed, so nothing is sent. */
    public function optInInGraceIsNoop(FunctionalTester $I): void
    {
        $I->haveRow('subscriber', ['subscriber_ref' => self::MSISDN, 'status' => 'GRACE', 'grace_days' => 2]);

        $I->sendPost('/subscriptions', ['msisdn' => self::MSISDN]);

        $I->seeResponseCodeIs(409);
        $I->seeResponseContainsJson(['status' => 'GRACE', 'graceDays' => 2]);
        $I->assertSame([], $this->platform->subscriptionCalls);
        $I->assertSame([], $this->platform->sms);
    }

    /**
     * В7: a new opt-in brings back an unsubscribed or suspended subscriber. Only a successful
     * charge resets the grace counter, so a new opt-in cannot hand out fresh grace days.
     */
    #[DataProvider('unsubscribedStatuses')]
    public function optInReactivates(FunctionalTester $I, Example $example): void
    {
        $I->haveRow('subscriber', ['subscriber_ref' => self::MSISDN, 'status' => $example[0], 'grace_days' => 3]);

        $I->sendPost('/subscriptions', ['msisdn' => self::MSISDN]);

        $I->seeResponseCodeIs(201);
        $I->seeResponseContainsJson(['status' => 'ACTIVE', 'graceDays' => 3]);
        $I->assertCount(1, $this->platform->subscriptionCalls);
        $I->assertCount(1, $this->platform->sms);
    }

    protected function unsubscribedStatuses(): array
    {
        return [['INACTIVE'], ['SUSPENDED']];
    }

    /** К24 (В28): today was closed by E1308 and cannot be reopened, so the opt-in is refused. */
    public function optInRefusedWhenTodayUnpaid(FunctionalTester $I): void
    {
        $today = BillingService::today();
        $trx = 'DP-X-' . str_replace('-', '', $today);
        $id = $I->haveRow('subscriber', ['subscriber_ref' => self::MSISDN, 'status' => 'SUSPENDED', 'grace_days' => 0]);
        $I->haveRow('billing_day', [
            'subscriber_id' => $id,
            'billing_date' => $today,
            'external_trx_id' => $trx,
            'outcome' => 'NOT_CHARGED',
        ]);
        $I->haveRow('charge_attempt', [
            'subscriber_id' => $id,
            'billing_date' => $today,
            'external_trx_id' => $trx,
            'attempt_no' => 1,
            'amount' => '5.00',
            'currency' => 'XTS',
            'status' => 'FAILED_PERMANENT',
            'status_code' => 'E1308',
        ]);

        $I->sendPost('/subscriptions', ['msisdn' => self::MSISDN]);

        $I->seeResponseCodeIs(409);
        $I->seeResponseContainsJson(['status' => 'SUSPENDED']);
        $I->seeResponseJsonMatchesJsonPath('$.reason');
        $I->assertSame([], $this->platform->subscriptionCalls);
        $I->assertSame([], $this->platform->sms);
        $I->assertSame('NOT_CHARGED', $I->grabRows('billing_day', ['subscriber_id' => $id])[0]['outcome']);
    }

    /** К23 (В27, В28): today was reopened once and closed unpaid again, so the opt-in is refused. */
    public function optInRefusedWhenTodayAlreadyReopened(FunctionalTester $I): void
    {
        $today = BillingService::today();
        $trx = 'DP-X-' . str_replace('-', '', $today);
        $id = $I->haveRow('subscriber', ['subscriber_ref' => self::MSISDN, 'status' => 'INACTIVE', 'grace_days' => 1]);
        $I->haveRow('billing_day', [
            'subscriber_id' => $id,
            'billing_date' => $today,
            'external_trx_id' => $trx,
            'outcome' => 'SKIPPED',
            'reopened_from' => 'NOT_CHARGED',
            'reopened_after_attempt_no' => 3,
        ]);

        $I->sendPost('/subscriptions', ['msisdn' => self::MSISDN]);

        $I->seeResponseCodeIs(409);
        $I->seeResponseContainsJson(['status' => 'INACTIVE', 'graceDays' => 1]);
        $I->seeResponseJsonMatchesJsonPath('$.reason');
        $I->assertSame([], $this->platform->subscriptionCalls);
        $I->assertSame([], $this->platform->sms);
        $I->assertSame('SKIPPED', $I->grabRows('billing_day', ['subscriber_id' => $id])[0]['outcome']);
    }

    public function optInRejectedByPlatform(FunctionalTester $I): void
    {
        $this->platform->subscriptionCode = 'E1312';

        $I->sendPost('/subscriptions', ['msisdn' => self::MSISDN]);

        $I->seeResponseCodeIs(502);
        $I->seeResponseContainsJson(['status' => 'INACTIVE']);
        $I->assertSame([], $this->platform->sms);
        $I->assertSame(0, $I->countRows('sms_log'));
    }

    /** К15: a malformed MSISDN is rejected before anything reaches the platform. */
    #[DataProvider('invalidMsisdns')]
    public function invalidMsisdnRejected(FunctionalTester $I, Example $example): void
    {
        $I->sendPost('/subscriptions', $example[0]);

        $I->seeResponseCodeIs(422);
        $I->assertSame([], $this->platform->subscriptionCalls);
        $I->assertSame([], $this->platform->sms);
        $I->assertSame(0, $I->countRows('subscriber'));
    }

    protected function invalidMsisdns(): array
    {
        return [
            [['msisdn' => '1000000001']],
            [['msisdn' => 'tel:12ab']],
            [['msisdn' => '']],
            [['msisdn' => 1000000001]],
            [[]],
        ];
    }

    /** К11: today's charge with its referenceId, plus the attempt history. */
    public function statusShowsTodayCharge(FunctionalTester $I): void
    {
        $id = $I->haveRow('subscriber', ['subscriber_ref' => self::MSISDN, 'status' => 'ACTIVE']);
        $today = (new DateTimeImmutable('now', new DateTimeZone(Yii::$app->params['billing']['timezone'])));
        $yesterday = $today->modify('-1 day');
        foreach ([[$yesterday, 'E1326', 'FAILED_TRANSIENT', null], [$today, 'S1000', 'SUCCESS', 'REF-1']] as [$day, $code, $status, $reference]) {
            $trx = "DP-$id-" . $day->format('Ymd');
            $I->haveRow('billing_day', [
                'subscriber_id' => $id,
                'billing_date' => $day->format('Y-m-d'),
                'external_trx_id' => $trx,
                'outcome' => $reference === null ? 'NOT_CHARGED' : 'CHARGED',
            ]);
            $I->haveRow('charge_attempt', [
                'subscriber_id' => $id,
                'billing_date' => $day->format('Y-m-d'),
                'external_trx_id' => $trx,
                'attempt_no' => 1,
                'amount' => '5.00',
                'currency' => 'XTS',
                'status' => $status,
                'status_code' => $code,
                'reference_id' => $reference,
            ]);
        }

        $I->sendGet('/subscriptions/' . rawurlencode(self::MSISDN));

        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson([
            'subscriberRef' => self::MSISDN,
            'status' => 'ACTIVE',
            'graceDays' => 0,
            'today' => [
                'billingDate' => $today->format('Y-m-d'),
                'charged' => true,
                'outcome' => 'CHARGED',
                'externalTrxId' => "DP-$id-" . $today->format('Ymd'),
                'referenceId' => 'REF-1',
                'needsReconciliation' => false,
            ],
        ]);
        $charges = $I->grabDataFromResponseByJsonPath('$.charges')[0];
        $I->assertSame(['SUCCESS', 'FAILED_TRANSIENT'], array_column($charges, 'status'), 'newest first');
        $I->assertSame('5.00', $charges[0]['amount']);
    }

    /** В16: today's day closed by E1337 after a lost answer — charged, no reference, flagged for reconciliation. */
    public function statusShowsDuplicateChargeForReconciliation(FunctionalTester $I): void
    {
        $id = $I->haveRow('subscriber', ['subscriber_ref' => self::MSISDN, 'status' => 'ACTIVE']);
        $today = (new DateTimeImmutable('now', new DateTimeZone(Yii::$app->params['billing']['timezone'])));
        $trx = "DP-$id-" . $today->format('Ymd');
        $I->haveRow('billing_day', [
            'subscriber_id' => $id,
            'billing_date' => $today->format('Y-m-d'),
            'external_trx_id' => $trx,
            'outcome' => 'CHARGED',
        ]);
        foreach ([1 => ['UNKNOWN', null], 2 => ['DUPLICATE', 'E1337']] as $attemptNo => [$status, $code]) {
            $I->haveRow('charge_attempt', [
                'subscriber_id' => $id,
                'billing_date' => $today->format('Y-m-d'),
                'external_trx_id' => $trx,
                'attempt_no' => $attemptNo,
                'amount' => '5.00',
                'currency' => 'XTS',
                'status' => $status,
                'status_code' => $code,
            ]);
        }

        $I->sendGet('/subscriptions/' . rawurlencode(self::MSISDN));

        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['today' => [
            'charged' => true,
            'outcome' => 'CHARGED',
            'externalTrxId' => $trx,
            'referenceId' => null,
            'needsReconciliation' => true,
        ]]);
        $I->assertNotNull($I->grabDataFromResponseByJsonPath('$.today.chargedAt')[0]);
        $I->seeResponseContainsJson(['reconciliationDays' => [$today->format('Y-m-d')]]);
    }

    /**
     * A day needs reconciliation for good: an E1337 of a past day stays listed. An UNKNOWN followed by
     * S1000 on the same id does not: the S1000 proves the earlier call had not charged (it would be E1337).
     */
    public function reconciliationListsUnresolvedDays(FunctionalTester $I): void
    {
        $id = $I->haveRow('subscriber', ['subscriber_ref' => self::MSISDN, 'status' => 'ACTIVE']);
        $days = [
            '2026-12-06' => [['UNKNOWN', null], ['SUCCESS', 'S1000']],
            '2026-12-07' => [['UNKNOWN', null], ['DUPLICATE', 'E1337']],
        ];
        foreach ($days as $date => $attempts) {
            $trx = "DP-$id-" . str_replace('-', '', $date);
            $I->haveRow('billing_day', [
                'subscriber_id' => $id,
                'billing_date' => $date,
                'external_trx_id' => $trx,
                'outcome' => 'CHARGED',
            ]);
            foreach ($attempts as $i => [$status, $code]) {
                $I->haveRow('charge_attempt', [
                    'subscriber_id' => $id,
                    'billing_date' => $date,
                    'external_trx_id' => $trx,
                    'attempt_no' => $i + 1,
                    'amount' => '5.00',
                    'currency' => 'XTS',
                    'status' => $status,
                    'status_code' => $code,
                ]);
            }
        }

        $I->sendGet('/subscriptions/' . rawurlencode(self::MSISDN));

        $I->seeResponseCodeIs(200);
        $I->assertSame(['2026-12-07'], $I->grabDataFromResponseByJsonPath('$.reconciliationDays')[0]);
    }

    /** К11 before today's charge. */
    public function statusWithoutChargeToday(FunctionalTester $I): void
    {
        $I->sendPost('/subscriptions', ['msisdn' => self::MSISDN]);

        $I->sendGet('/subscriptions/' . rawurlencode(self::MSISDN));

        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson([
            'status' => 'ACTIVE',
            'today' => ['charged' => false, 'outcome' => null, 'referenceId' => null],
            'charges' => [],
        ]);
    }

    /** Any valid alias opens when percent-encoded, including "/", "+" and "%" (Apache side: AllowEncodedSlashes). */
    #[DataProvider('aliasesWithReservedCharacters')]
    public function statusForAliasWithReservedCharacters(FunctionalTester $I, Example $example): void
    {
        $I->haveRow('subscriber', ['subscriber_ref' => $example[0], 'status' => 'ACTIVE']);

        $I->sendGet('/subscriptions/' . rawurlencode($example[0]));

        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['subscriberRef' => $example[0]]);
    }

    protected function aliasesWithReservedCharacters(): array
    {
        return [['tel:a/b'], ['tel:a+b'], ['tel:a%2Fb'], ['tel:a?b#c']];
    }

    public function unknownSubscriberIs404(FunctionalTester $I): void
    {
        $I->sendGet('/subscriptions/' . rawurlencode('tel:1999999999'));

        $I->seeResponseCodeIs(404);
    }
}
