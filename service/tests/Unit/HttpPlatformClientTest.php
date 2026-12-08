<?php

declare(strict_types=1);

namespace Tests\Unit;

use app\components\ChargeClass;
use app\components\ChargeCodeClassifier;
use app\components\HttpPlatformClient;
use Codeception\Test\Unit;

final class HttpPlatformClientTest extends Unit
{
    /** No answer from the platform becomes a response without HTTP status, i.e. an unknown outcome. */
    public function testUnreachablePlatformIsTransportError(): void
    {
        // Port 9 (discard) on localhost: nothing listens in the container, the connection is refused.
        $client = new HttpPlatformClient('http://127.0.0.1:9', 'test-app', 'test-secret', 'tel:77000');

        $response = $client->directDebit('DP-1-20261208', 'tel:1000000001', '5.00', 'XTS');

        $this->assertNull($response->httpStatus);
        $this->assertNotEmpty($response->error);
        $this->assertSame(ChargeClass::Unknown, ChargeCodeClassifier::classify($response));
    }
}
