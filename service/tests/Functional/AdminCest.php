<?php

declare(strict_types=1);

namespace Tests\Functional;

use app\components\BillingService;
use Codeception\Attribute\DataProvider;
use Codeception\Example;
use DateTimeImmutable;
use Tests\Support\FakePlatformClient;
use Tests\Support\FunctionalTester;

/** POST /admin/billing/run: the manual trigger of the daily job. */
class AdminCest
{
    private FakePlatformClient $platform;

    public function _before(FunctionalTester $I): void
    {
        $this->platform = $I->startWithFakePlatform();
    }

    public function billingRunDefaultsToToday(FunctionalTester $I): void
    {
        $I->haveRow('subscriber', ['subscriber_ref' => 'tel:1000000001', 'status' => 'ACTIVE']);

        $I->sendPost('/admin/billing/run');

        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['billingDate' => BillingService::today()]);
        $I->assertCount(1, $this->platform->debitCalls);
    }

    #[DataProvider('invalidDates')]
    public function invalidDateRejected(FunctionalTester $I, Example $example): void
    {
        $I->haveRow('subscriber', ['subscriber_ref' => 'tel:1000000001', 'status' => 'ACTIVE']);

        $I->sendPost('/admin/billing/run', ['date' => $example[0]]);

        $I->seeResponseCodeIs(422);
        $I->assertSame([], $this->platform->debitCalls);
        $I->assertSame(0, $I->countRows('billing_day'));
    }

    /** В20: over HTTP only today or an earlier day; a future day would charge ahead of time. */
    public function futureDateRejected(FunctionalTester $I): void
    {
        $I->haveRow('subscriber', ['subscriber_ref' => 'tel:1000000001', 'status' => 'ACTIVE']);
        $tomorrow = (new DateTimeImmutable(BillingService::today()))->modify('+1 day')->format('Y-m-d');

        $I->sendPost('/admin/billing/run', ['date' => $tomorrow]);

        $I->seeResponseCodeIs(422);
        $I->assertSame([], $this->platform->debitCalls);
    }

    protected function invalidDates(): array
    {
        return [['2026-02-30'], ['08.12.2026'], [''], [20261208]];
    }
}
