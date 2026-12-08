<?php

declare(strict_types=1);

namespace app\components;

/** How billing must react to a Direct Debit result (CLAUDE.md, "Классификация кодов"). */
enum ChargeClass
{
    /** S1000. */
    case Charged;
    /** E1326: retried within the day, then the grace policy applies. */
    case InsufficientBalance;
    /** E1318: retried with backoff; does not count towards grace. */
    case Throttled;
    /** E1308: suspend, never retry. */
    case Permanent;
    /** E1337 on our retry: the id was already charged and the first answer was lost. */
    case Duplicate;
    /** Timeout, network error, 5xx or a code we do not know: not the same as "not charged". */
    case Unknown;

    public function isRetryable(): bool
    {
        return $this === self::InsufficientBalance || $this === self::Throttled;
    }
}
