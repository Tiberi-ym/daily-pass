<?php

declare(strict_types=1);

namespace app\components;

use Closure;
use LogicException;

/**
 * Daily charging (F3). Stage 3 fixes only the contract the money-path tests are written
 * against; the implementation is stage 5 of PLAN.md.
 */
final class BillingService
{
    /**
     * @param Closure(int $microseconds): void|null $sleep backoff between retries; tests pass a no-op
     * @param Closure(): void|null $beforeLock test seam: runs once after the candidates are
     *        selected and before the first subscriber row is locked (opt-out race, PLAN.md К13)
     */
    public function __construct(
        private readonly PlatformClient $platform,
        private readonly ?Closure $sleep = null,
        private readonly ?Closure $beforeLock = null,
    ) {
    }

    /** Charges every ACTIVE/GRACE subscriber at most once for $billingDate (Y-m-d in BILLING_TZ). */
    public function runForDate(string $billingDate): void
    {
        throw new LogicException('Billing is not implemented yet (PLAN.md stage 5)');
    }
}
