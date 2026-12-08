<?php

declare(strict_types=1);

namespace app\components;

enum OptInResult
{
    case Activated;
    /** ACTIVE or GRACE already: nothing was sent to the platform or to the subscriber. */
    case AlreadyActive;
    /** The platform did not confirm the opt-in (error code or no answer); the status is unchanged. */
    case PlatformRejected;
}
