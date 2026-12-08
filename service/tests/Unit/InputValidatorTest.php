<?php

declare(strict_types=1);

namespace Tests\Unit;

use app\components\InputValidator;
use Codeception\Attribute\DataProvider;
use Codeception\Test\Unit;
use DateTimeZone;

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

    #[DataProvider('timestamps')]
    public function testTimestamp(string $value, ?string $utc): void
    {
        $parsed = InputValidator::parseTimestamp($value);
        $this->assertSame($utc, $parsed?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v'));
    }

    public static function timestamps(): array
    {
        return [
            'contract example' => ['2013-08-01T08:43:34.344+05:30', '2013-08-01 03:13:34.344'],
            'Z, no fraction' => ['2026-12-08T10:00:00Z', '2026-12-08 10:00:00.000'],
            'negative offset' => ['2026-12-08T23:30:00.5-02:00', '2026-12-09 01:30:00.500'],
            'leap day' => ['2028-02-29T00:00:00Z', '2028-02-29 00:00:00.000'],
            'no offset' => ['2026-12-08T10:00:00', null],
            'space separator' => ['2026-12-08 10:00:00Z', null],
            'impossible date' => ['2026-02-30T10:00:00Z', null],
            'hour 24' => ['2026-12-08T24:00:00Z', null],
            'offset too large' => ['2026-12-08T10:00:00+15:00', null],
            'unix time' => ['1765188000', null],
            'trailing newline' => ["2026-12-08T10:00:00Z\n", null],
            'empty' => ['', null],
        ];
    }

    #[DataProvider('dates')]
    public function testDate(string $value, bool $valid): void
    {
        $this->assertSame($valid, InputValidator::isDate($value));
    }

    public static function dates(): array
    {
        return [
            'billing day' => ['2026-12-08', true],
            'leap day' => ['2028-02-29', true],
            'impossible date' => ['2026-02-30', false],
            'no leading zeros' => ['2026-12-8', false],
            'compact' => ['20261208', false],
            'with time' => ['2026-12-08T00:00:00', false],
            'trailing newline' => ["2026-12-08\n", false],
            'empty' => ['', false],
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
