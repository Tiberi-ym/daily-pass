<?php

declare(strict_types=1);

namespace Tests\Functional;

use app\components\BillingService;
use Codeception\Attribute\DataProvider;
use Codeception\Example;
use Tests\Support\FakePlatformClient;
use Tests\Support\FunctionalTester;
use Yii;

/** F2 subscription notification webhook (PLAN.md К5, К14). */
class NotificationCest
{
    private const REF = 'tel:1000000001';

    private FakePlatformClient $platform;

    public function _before(FunctionalTester $I): void
    {
        $this->platform = $I->startWithFakePlatform();
    }

    /** К5: the platform redelivers the same event; the next billing run charges once. */
    public function duplicateRegisteredDoesNotChargeTwice(FunctionalTester $I): void
    {
        $payload = $this->payload('REGISTERED', '2026-12-08T10:00:00.000+00:00');

        for ($delivery = 1; $delivery <= 2; $delivery++) {
            $I->sendPost('/platform/notification', $payload);
            $I->seeResponseCodeIs(200);
            $I->seeResponseContainsJson(['statusCode' => 'S1000']);
        }

        $I->assertSame(1, $I->countRows('notification_event'));
        $subscriber = $I->grabSubscriber(self::REF);
        $I->assertSame('ACTIVE', $subscriber['status']);
        $I->assertSame('2026-12-08 10:00:00.000', $subscriber['last_event_at']);
        $I->assertSame([], $this->platform->debitCalls, 'a notification never charges');
        $I->assertSame([], $this->platform->subscriptionCalls);
        $I->assertSame([], $this->platform->sms, 'notifications send no SMS');

        // Created now, so today is the subscriber's first billing day (В20).
        $I->sendPost('/admin/billing/run');

        $I->seeResponseCodeIs(200);
        $I->assertSame(
            ['DP-' . $subscriber['id'] . '-' . str_replace('-', '', BillingService::today())],
            array_column($this->platform->debitCalls, 'externalTrxId'),
        );
        $I->assertSame(1, $this->platform->successfulCharges());
    }

    /**
     * К5, where only the dedup key stops the redelivery: the platform's clock runs ahead, so the
     * replayed UNREGISTERED still looks newer than our later opt-in and would unsubscribe again.
     */
    public function redeliveredUnregisteredDoesNotUndoOptIn(FunctionalTester $I): void
    {
        $ahead = (new \DateTimeImmutable('+1 hour', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.vP');
        $payload = $this->payload('UNREGISTERED', $ahead);
        $I->sendPost('/platform/notification', $payload);
        $I->sendPost('/subscriptions', ['msisdn' => self::REF]);
        $I->seeResponseCodeIs(201);
        $optedIn = $I->grabSubscriber(self::REF);

        $I->sendPost('/platform/notification', $payload);

        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['statusCode' => 'S1000']);
        $subscriber = $I->grabSubscriber(self::REF);
        $I->assertSame('ACTIVE', $subscriber['status']);
        $I->assertSame($optedIn['last_event_at'], $subscriber['last_event_at'], 'a duplicate changes nothing');
        $I->assertSame(1, $I->countRows('notification_event'));
    }

    /** К14: the alias is stored and matched byte for byte; nothing is parsed out of it. */
    public function maskedAliasIsTreatedAsOpaque(FunctionalTester $I): void
    {
        $alias = 'tel:B%3CmaskedXYZ';
        $I->sendPost('/platform/notification', $this->payload('REGISTERED', '2026-12-08T10:00:00Z', $alias));

        $I->seeResponseCodeIs(200);
        $I->assertSame('ACTIVE', $I->grabSubscriber($alias)['status']);
        $I->assertFalse($I->grabSubscriber('tel:b%3cmaskedxyz'), 'no case folding');

        $I->sendGet('/subscriptions/' . rawurlencode($alias));
        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['subscriberRef' => $alias, 'status' => 'ACTIVE']);

        $I->sendPost('/admin/billing/run');

        $I->seeResponseCodeIs(200);
        $I->assertSame([$alias], array_column($this->platform->debitCalls, 'subscriberRef'), 'charged with the alias as is');
    }

    public function unregisteredDeactivates(FunctionalTester $I): void
    {
        $I->haveRow('subscriber', ['subscriber_ref' => self::REF, 'status' => 'GRACE', 'grace_days' => 1]);

        $I->sendPost('/platform/notification', $this->payload('UNREGISTERED', '2026-12-08T10:00:00Z'));

        $I->seeResponseCodeIs(200);
        $I->assertSame('INACTIVE', $I->grabSubscriber(self::REF)['status']);
    }

    /** An UNREGISTERED older than the last status change arrives late and must not end the subscription. */
    public function staleEventIsIgnored(FunctionalTester $I): void
    {
        $I->sendPost('/platform/notification', $this->payload('REGISTERED', '2026-12-08T10:00:00Z'));
        // 09:59:59.999 UTC — one millisecond before the REGISTERED, written with another offset.
        $I->sendPost('/platform/notification', $this->payload('UNREGISTERED', '2026-12-08T11:59:59.999+02:00'));

        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['statusCode' => 'S1000']);
        $subscriber = $I->grabSubscriber(self::REF);
        $I->assertSame('ACTIVE', $subscriber['status']);
        $I->assertSame('2026-12-08 10:00:00.000', $subscriber['last_event_at']);
        $I->assertSame(2, $I->countRows('notification_event'), 'stale events are still recorded');
    }

    /** Boundary: an event at exactly the last status change is not newer, so it is stale too. */
    public function eventAtLastChangeIsIgnored(FunctionalTester $I): void
    {
        $I->sendPost('/platform/notification', $this->payload('REGISTERED', '2026-12-08T10:00:00Z'));
        $I->sendPost('/platform/notification', $this->payload('UNREGISTERED', '2026-12-08T12:00:00.000+02:00'));

        $I->seeResponseCodeIs(200);
        $I->assertSame('ACTIVE', $I->grabSubscriber(self::REF)['status']);
    }

    /**
     * В18: after an opt-out only our own opt-in brings the subscriber back. A REGISTERED that looks
     * newer (the platform's clock may run ahead of ours, the applicationId is not a secret) does not.
     */
    public function newerRegisteredDoesNotReviveInactive(FunctionalTester $I): void
    {
        $I->haveRow('subscriber', [
            'subscriber_ref' => self::REF,
            'status' => 'INACTIVE',
            'last_event_at' => '2026-12-08 10:00:00.000',
        ]);

        $I->sendPost('/platform/notification', $this->payload('REGISTERED', '2026-12-08T11:00:00Z'));

        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['statusCode' => 'S1000']);
        $subscriber = $I->grabSubscriber(self::REF);
        $I->assertSame('INACTIVE', $subscriber['status']);
        $I->assertSame('2026-12-08 11:00:00.000', $subscriber['last_event_at'], 'the event is applied, the status stays');
    }

    /** Our own opt-in counts as the latest change: a REGISTERED/UNREGISTERED sent before it is stale. */
    public function eventOlderThanOptInIsIgnored(FunctionalTester $I): void
    {
        $I->sendPost('/subscriptions', ['msisdn' => self::REF]);
        $I->sendPost('/platform/notification', $this->payload('UNREGISTERED', '2020-01-01T00:00:00Z'));

        $I->assertSame('ACTIVE', $I->grabSubscriber(self::REF)['status']);
    }

    /** REGISTERED changes no known subscriber: INACTIVE and SUSPENDED return only through our opt-in (В7, В18). */
    #[DataProvider('knownStatuses')]
    public function registeredKeepsStatus(FunctionalTester $I, Example $example): void
    {
        $I->haveRow('subscriber', ['subscriber_ref' => self::REF, 'status' => $example[0], 'grace_days' => $example[1]]);

        $I->sendPost('/platform/notification', $this->payload('REGISTERED', '2026-12-08T10:00:00Z'));

        $I->seeResponseCodeIs(200);
        $subscriber = $I->grabSubscriber(self::REF);
        $I->assertSame($example[0], $subscriber['status']);
        $I->assertSame($example[1], (int) $subscriber['grace_days']);
    }

    protected function knownStatuses(): array
    {
        return [['ACTIVE', 0], ['GRACE', 2], ['SUSPENDED', 3], ['INACTIVE', 0]];
    }

    /** PENDING and CHARGE are recorded only: no subscriber is created, nothing is charged. */
    #[DataProvider('logOnlyStatuses')]
    public function logOnlyStatusChangesNothing(FunctionalTester $I, Example $example): void
    {
        $I->sendPost('/platform/notification', $this->payload($example[0], '2026-12-08T10:00:00Z'));

        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['statusCode' => 'S1000']);
        $I->assertSame(1, $I->countRows('notification_event'));
        $I->assertSame(0, $I->countRows('subscriber'));
        $I->assertSame([], $this->platform->debitCalls);
    }

    protected function logOnlyStatuses(): array
    {
        return [['PENDING'], ['CHARGE']];
    }

    #[DataProvider('invalidPayloads')]
    public function invalidPayloadRejected(FunctionalTester $I, Example $example): void
    {
        [$field, $value, $httpStatus, $code] = $example;
        $payload = $this->payload('REGISTERED', '2026-12-08T10:00:00Z');
        if ($value === null) {
            unset($payload[$field]);
        } else {
            $payload[$field] = $value;
        }

        $I->sendPost('/platform/notification', $payload);

        $I->seeResponseCodeIs($httpStatus);
        $I->seeResponseContainsJson(['statusCode' => $code]);
        $I->assertSame(0, $I->countRows('notification_event'));
        $I->assertSame(0, $I->countRows('subscriber'));
    }

    protected function invalidPayloads(): array
    {
        return [
            ['applicationId', 'APP_OTHER', 401, 'E1312'],
            ['applicationId', null, 401, 'E1312'],
            ['subscriberId', '', 400, 'E1300'],
            ['subscriberId', 'tel:1 2', 400, 'E1300'],
            ['subscriberId', str_repeat('a', 256), 400, 'E1300'],
            ['subscriberId', 1000000001, 400, 'E1300'],
            ['status', 'ACTIVE', 400, 'E1300'],
            ['status', null, 400, 'E1300'],
            ['timeStamp', '2026-12-08 10:00:00', 400, 'E1300'],
            ['timeStamp', '2026-02-30T10:00:00Z', 400, 'E1300'],
            ['timeStamp', null, 400, 'E1300'],
        ];
    }

    private function payload(string $status, string $timeStamp, string $subscriberId = self::REF): array
    {
        return [
            'applicationId' => Yii::$app->params['platformApplicationId'],
            'subscriberId' => $subscriberId,
            'frequency' => 'daily',
            'status' => $status,
            'version' => '1.0',
            'timeStamp' => $timeStamp,
        ];
    }
}
