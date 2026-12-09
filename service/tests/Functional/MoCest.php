<?php

declare(strict_types=1);

namespace Tests\Functional;

use Codeception\Attribute\DataProvider;
use Codeception\Example;
use Tests\Support\FakePlatformClient;
use Tests\Support\FunctionalTester;
use Yii;

/** F4 opt-out by an inbound MO SMS (PLAN.md К12, В22–В24). */
class MoCest
{
    private const REF = 'tel:1000000001';

    private FakePlatformClient $platform;

    public function _before(FunctionalTester $I): void
    {
        $this->platform = $I->startWithFakePlatform();
    }

    /** К12: STOP unsubscribes on the platform, deactivates, says goodbye; the next run charges nothing. */
    public function stopOptsOutAndBillingSkips(FunctionalTester $I): void
    {
        $id = $I->haveRow('subscriber', ['subscriber_ref' => self::REF, 'status' => 'ACTIVE']);

        $I->sendPost('/platform/mo', $this->payload(' stop '));

        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['statusCode' => 'S1000']);
        $I->assertSame([['subscriberRef' => self::REF, 'optIn' => false]], $this->platform->subscriptionCalls);
        $subscriber = $I->grabSubscriber(self::REF);
        $I->assertSame('INACTIVE', $subscriber['status']);
        $I->assertNotNull($subscriber['last_event_at']);
        $I->assertSame([self::REF], array_column($this->platform->sms, 'subscriberRef'));
        $I->assertSame(['GOODBYE'], array_column($I->grabRows('sms_log', ['subscriber_id' => $id]), 'type'));

        $I->sendPost('/admin/billing/run');

        $I->seeResponseCodeIs(200);
        $I->assertSame([], $this->platform->debitCalls, 'never charged after STOP');
    }

    #[DataProvider('stopSpellings')]
    public function stopIsCaseAndSpaceInsensitive(FunctionalTester $I, Example $example): void
    {
        $I->haveRow('subscriber', ['subscriber_ref' => self::REF, 'status' => 'ACTIVE']);

        $I->sendPost('/platform/mo', $this->payload($example[0]));

        $I->seeResponseCodeIs(200);
        $I->assertSame('INACTIVE', $I->grabSubscriber(self::REF)['status']);
    }

    protected function stopSpellings(): array
    {
        // Any Unicode space around the word, e.g. a no-break space a phone keyboard inserts.
        return [['STOP'], ['stop'], ["\tStop\n"], ["\u{00A0}STOP\u{00A0}"], ["\u{3000}stop\u{2003}"]];
    }

    /** T6.2: any other text is acknowledged and changes nothing. */
    #[DataProvider('otherMessages')]
    public function unrecognizedMessageChangesNothing(FunctionalTester $I, Example $example): void
    {
        $I->haveRow('subscriber', ['subscriber_ref' => self::REF, 'status' => 'ACTIVE']);

        $I->sendPost('/platform/mo', $this->payload($example[0]));

        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['statusCode' => 'S1000']);
        $I->assertSame('ACTIVE', $I->grabSubscriber(self::REF)['status']);
        $I->assertSame([], $this->platform->subscriptionCalls);
        $I->assertSame([], $this->platform->sms);
    }

    protected function otherMessages(): array
    {
        // Only the word itself: no punctuation, no full-width letters.
        return [['HELLO'], ['STOP NOW'], ['ST OP'], [''], ['STOP.'], ["\u{FF33}\u{FF34}\u{FF2F}\u{FF30}"]];
    }

    /**
     * В22: GRACE and SUSPENDED subscribers are still registered on the platform (В8), so STOP
     * unsubscribes there too; grace_days is kept.
     */
    #[DataProvider('subscribedOrSuspended')]
    public function stopFromGraceOrSuspendedOptsOut(FunctionalTester $I, Example $example): void
    {
        $I->haveRow('subscriber', ['subscriber_ref' => self::REF, 'status' => $example[0], 'grace_days' => $example[1]]);

        $I->sendPost('/platform/mo', $this->payload('STOP'));

        $I->seeResponseCodeIs(200);
        $subscriber = $I->grabSubscriber(self::REF);
        $I->assertSame('INACTIVE', $subscriber['status']);
        $I->assertSame($example[1], (int) $subscriber['grace_days']);
        $I->assertSame([['subscriberRef' => self::REF, 'optIn' => false]], $this->platform->subscriptionCalls);
        $I->assertCount(1, $this->platform->sms);
    }

    protected function subscribedOrSuspended(): array
    {
        return [['GRACE', 2], ['SUSPENDED', 3]];
    }

    /**
     * В22 (refined by the stage 6 review): a STOP may arrive before the platform's REGISTERED. It is
     * remembered as an INACTIVE subscriber, so the late REGISTERED cannot activate it (В18) and
     * nothing is ever charged. No goodbye SMS: we never welcomed this subscriber.
     */
    public function stopBeforeRegisteredPreventsCharges(FunctionalTester $I): void
    {
        $I->sendPost('/platform/mo', $this->payload('STOP'));

        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['statusCode' => 'S1000']);
        $subscriber = $I->grabSubscriber(self::REF);
        $I->assertSame('INACTIVE', $subscriber['status']);
        $I->assertNotNull($subscriber['last_event_at']);
        $I->assertSame([['subscriberRef' => self::REF, 'optIn' => false]], $this->platform->subscriptionCalls);
        $I->assertSame([], $this->platform->sms);

        // Even with a timeStamp after the STOP: REGISTERED never revives a known subscriber.
        $I->sendPost('/platform/notification', [
            'applicationId' => Yii::$app->params['platformApplicationId'],
            'subscriberId' => self::REF,
            'frequency' => 'daily',
            'status' => 'REGISTERED',
            'version' => '1.0',
            'timeStamp' => '2099-01-01T00:00:00Z',
        ]);
        $I->seeResponseCodeIs(200);
        $I->assertSame('INACTIVE', $I->grabSubscriber(self::REF)['status']);

        $I->sendPost('/admin/billing/run');

        $I->seeResponseCodeIs(200);
        $I->assertSame([], $this->platform->debitCalls, 'never charged after STOP');
    }

    public function stopFromInactiveIsNoop(FunctionalTester $I): void
    {
        $I->haveRow('subscriber', [
            'subscriber_ref' => self::REF,
            'status' => 'INACTIVE',
            'last_event_at' => '2026-12-08 10:00:00.000',
        ]);

        $I->sendPost('/platform/mo', $this->payload('STOP'));

        $I->seeResponseCodeIs(200);
        $subscriber = $I->grabSubscriber(self::REF);
        $I->assertSame('INACTIVE', $subscriber['status']);
        $I->assertSame('2026-12-08 10:00:00.000', $subscriber['last_event_at']);
        $I->assertSame([], $this->platform->subscriptionCalls);
        $I->assertSame([], $this->platform->sms);
    }

    /** §C has no message id: a redelivered STOP is recognised by the state it already produced. */
    public function redeliveredStopUnsubscribesOnce(FunctionalTester $I): void
    {
        $I->haveRow('subscriber', ['subscriber_ref' => self::REF, 'status' => 'ACTIVE']);

        for ($delivery = 1; $delivery <= 2; $delivery++) {
            $I->sendPost('/platform/mo', $this->payload('STOP'));
            $I->seeResponseCodeIs(200);
            $I->seeResponseContainsJson(['statusCode' => 'S1000']);
        }

        $I->assertCount(1, $this->platform->subscriptionCalls);
        $I->assertCount(1, $this->platform->sms, 'one goodbye SMS');
    }

    /** В23: the subscriber's STOP wins over a platform that refused or did not answer. */
    #[DataProvider('platformFailures')]
    public function platformFailureStillOptsOut(FunctionalTester $I, Example $example): void
    {
        $I->haveRow('subscriber', ['subscriber_ref' => self::REF, 'status' => 'ACTIVE']);
        $this->platform->subscriptionCode = $example[0];

        $I->sendPost('/platform/mo', $this->payload('STOP'));

        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['statusCode' => 'S1000']);
        $I->assertSame('INACTIVE', $I->grabSubscriber(self::REF)['status']);
        $I->assertCount(1, $this->platform->sms, 'goodbye SMS all the same');
    }

    protected function platformFailures(): array
    {
        return [['E1300'], [FakePlatformClient::TIMEOUT]];
    }

    /** В24: a wrong applicationId or a malformed field is rejected as for notifications (В19); nothing is changed. */
    #[DataProvider('invalidPayloads')]
    public function invalidPayloadRejected(FunctionalTester $I, Example $example): void
    {
        [$field, $value, $httpStatus, $code] = $example;
        $I->haveRow('subscriber', ['subscriber_ref' => self::REF, 'status' => 'ACTIVE']);
        $payload = $this->payload('STOP');
        if ($value === null) {
            unset($payload[$field]);
        } else {
            $payload[$field] = $value;
        }

        $I->sendPost('/platform/mo', $payload);

        $I->seeResponseCodeIs($httpStatus);
        $I->seeResponseContainsJson(['statusCode' => $code]);
        $I->assertSame('ACTIVE', $I->grabSubscriber(self::REF)['status']);
        $I->assertSame([], $this->platform->subscriptionCalls);
    }

    protected function invalidPayloads(): array
    {
        return [
            ['applicationId', 'APP_OTHER', 401, 'E1312'],
            ['applicationId', null, 401, 'E1312'],
            ['sourceAddress', '', 400, 'E1300'],
            ['sourceAddress', 'tel:1 2', 400, 'E1300'],
            ['sourceAddress', 1000000001, 400, 'E1300'],
            ['sourceAddress', null, 400, 'E1300'],
            ['message', ['STOP'], 400, 'E1300'],
            ['message', null, 400, 'E1300'],
        ];
    }

    private function payload(string $message): array
    {
        return [
            'applicationId' => Yii::$app->params['platformApplicationId'],
            'sourceAddress' => self::REF,
            'message' => $message,
            'encoding' => '0',
            'version' => '1.0',
        ];
    }
}
