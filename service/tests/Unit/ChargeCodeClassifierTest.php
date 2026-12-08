<?php

declare(strict_types=1);

namespace Tests\Unit;

use app\components\ChargeClass;
use app\components\ChargeCodeClassifier;
use app\components\PlatformResponse;
use Codeception\Attribute\DataProvider;
use Codeception\Test\Unit;

/** К18: every §E code, plus everything that is not a trustworthy answer. */
final class ChargeCodeClassifierTest extends Unit
{
    #[DataProvider('responses')]
    public function testClassify(PlatformResponse $response, ChargeClass $expected, bool $retryable): void
    {
        $class = ChargeCodeClassifier::classify($response);

        $this->assertSame($expected, $class);
        $this->assertSame($retryable, $class->isRetryable());
    }

    public static function responses(): array
    {
        $code = static fn (string $code, int $http = 200) => new PlatformResponse($http, ['statusCode' => $code]);

        return [
            'S1000 success' => [$code('S1000'), ChargeClass::Charged, false],
            'E1326 insufficient balance' => [$code('E1326'), ChargeClass::InsufficientBalance, true],
            'E1318 throttled' => [$code('E1318'), ChargeClass::Throttled, true],
            'E1308 permanent' => [$code('E1308'), ChargeClass::Permanent, false],
            'E1337 duplicate' => [$code('E1337'), ChargeClass::Duplicate, false],
            'unknown code' => [$code('E9999'), ChargeClass::Unknown, false],
            'mock credentials error E1312, HTTP 401' => [$code('E1312', 401), ChargeClass::Unknown, false],
            'timeout' => [PlatformResponse::transportError('Operation timed out'), ChargeClass::Unknown, false],
            '5xx without body' => [new PlatformResponse(503, []), ChargeClass::Unknown, false],
            '5xx even with a success code' => [$code('S1000', 500), ChargeClass::Unknown, false],
            '4xx with a success code' => [$code('S1000', 400), ChargeClass::Unknown, false],
            '3xx with a success code' => [$code('S1000', 302), ChargeClass::Unknown, false],
            'S1000 on 201' => [$code('S1000', 201), ChargeClass::Charged, false],
            'E1326 on 4xx is still trusted' => [$code('E1326', 402), ChargeClass::InsufficientBalance, true],
            '200 with a body that is not JSON' => [new PlatformResponse(200, []), ChargeClass::Unknown, false],
            'statusCode that is not a string' => [new PlatformResponse(200, ['statusCode' => 1000]), ChargeClass::Unknown, false],
            'code in lower case' => [$code('s1000'), ChargeClass::Unknown, false],
        ];
    }
}
