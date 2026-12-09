<?php

declare(strict_types=1);

namespace Tests\Unit;

use Tests\Support\BillingTestCase;

/** E1326 grace policy (CLAUDE.md, "Политика E1326"). */
final class GracePolicyTest extends BillingTestCase
{
    /** К7: each unpaid day adds one grace day; the third suspends, and the day after is not charged. */
    public function testThreeUnpaidDaysSuspend(): void
    {
        $id = $this->createSubscriber();
        $this->platform->defaultDebitCode = 'E1326';

        $expected = [
            '2026-12-08' => ['GRACE', 1],
            '2026-12-09' => ['GRACE', 2],
            '2026-12-10' => ['SUSPENDED', 3],
        ];
        foreach ($expected as $day => [$status, $graceDays]) {
            $this->billing()->runForDate($day);

            $subscriber = $this->subscriber($id);
            $this->assertSame($status, $subscriber['status'], $day);
            $this->assertSame($graceDays, (int) $subscriber['grace_days'], $day);
            $this->assertSame('NOT_CHARGED', $this->billingDay($id, $day)['outcome'], $day);
        }
        $this->assertSame(
            ['DP-1-20261208', 'DP-1-20261209', 'DP-1-20261210'],
            array_values(array_unique($this->debitTrxIds())),
        );
        $this->assertCount(9, $this->platform->debitCalls, '3 attempts per day');

        $this->billing()->runForDate('2026-12-11');

        $this->assertCount(9, $this->platform->debitCalls, 'a suspended subscriber is not charged');
        $this->assertSame(0, $this->platform->successfulCharges());
    }

    /** К8: a successful charge during grace makes the subscriber ACTIVE and resets grace_days. */
    public function testSuccessResetsGrace(): void
    {
        $id = $this->createSubscriber();
        $this->platform->defaultDebitCode = 'E1326';
        $this->billing()->runForDate('2026-12-08');
        $this->billing()->runForDate('2026-12-09');
        $this->assertSame(2, (int) $this->subscriber($id)['grace_days']);

        $this->platform->defaultDebitCode = 'S1000';
        $this->billing()->runForDate('2026-12-10');

        $subscriber = $this->subscriber($id);
        $this->assertSame('ACTIVE', $subscriber['status']);
        $this->assertSame(0, (int) $subscriber['grace_days']);
        $this->assertSame('CHARGED', $this->billingDay($id, '2026-12-10')['outcome']);
        $this->assertSame(1, $this->platform->successfulCharges());
    }
}
