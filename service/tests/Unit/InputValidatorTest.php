<?php

declare(strict_types=1);

namespace Tests\Unit;

use app\components\InputValidator;
use Codeception\Attribute\DataProvider;
use Codeception\Test\Unit;

/** К15 (unit part) and the other boundary checks. */
final class InputValidatorTest extends Unit
{
    #[DataProvider('msisdns')]
    public function testMsisdn(string $value, bool $valid): void
    {
        $this->assertSame($valid, InputValidator::isMsisdn($value));
    }

    public static function msisdns(): array
    {
        return [
            'valid' => ['tel:1000000001', true],
            '8 digits' => ['tel:12345678', true],
            '15 digits' => ['tel:123456789012345', true],
            'no prefix' => ['1000000001', false],
            'letters' => ['tel:12ab', false],
            'empty' => ['', false],
            '7 digits' => ['tel:1234567', false],
            '16 digits' => ['tel:1234567890123456', false],
            'plus sign' => ['tel:+1000000001', false],
            'trailing newline' => ["tel:1000000001\n", false],
            'masked alias' => ['tel:B%3CmaskedXYZ', false],
        ];
    }

    #[DataProvider('subscriberRefs')]
    public function testSubscriberRef(string $value, bool $valid): void
    {
        $this->assertSame($valid, InputValidator::isSubscriberRef($value));
    }

    public static function subscriberRefs(): array
    {
        return [
            'msisdn' => ['tel:1000000001', true],
            'masked alias' => ['tel:B%3CmaskedXYZ', true],
            '255 chars' => [str_repeat('a', 255), true],
            'empty' => ['', false],
            '256 chars' => [str_repeat('a', 256), false],
            'space' => ['tel:1 2', false],
            'trailing newline' => ["tel:1000000001\n", false],
            'non-ASCII' => ['tel:абв', false],
        ];
    }

    #[DataProvider('amounts')]
    public function testAmount(string $value, bool $valid): void
    {
        $this->assertSame($valid, InputValidator::isAmount($value));
    }

    public static function amounts(): array
    {
        return [
            'fee' => ['5.00', true],
            'cents' => ['0.01', true],
            'max' => ['99999999.99', true],
            'zero' => ['0.00', false],
            'one decimal' => ['5.0', false],
            'three decimals' => ['5.000', false],
            'no decimals' => ['5', false],
            'negative' => ['-5.00', false],
            'comma' => ['5,00', false],
            'too large' => ['100000000.00', false],
            'empty' => ['', false],
        ];
    }
}
