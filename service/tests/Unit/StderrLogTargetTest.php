<?php

declare(strict_types=1);

namespace Tests\Unit;

use app\components\StderrLogTarget;
use Codeception\Test\Unit;
use RuntimeException;
use Throwable;
use Yii;
use yii\db\IntegrityException;
use yii\log\Logger;

/** Exceptions reach the log without the subscriber ids in their SQL or call arguments. */
final class StderrLogTargetTest extends Unit
{
    private const REF = 'tel:94771234567';

    public function testDatabaseErrorKeepsCodesWithoutValues(): void
    {
        $text = $this->format($this->duplicateSubscriber());

        $this->assertStringNotContainsString('94771234567', $text);
        $this->assertStringContainsString(IntegrityException::class . ': SQLSTATE 23000, driver code 1062', $text);
    }

    public function testWrappedDatabaseErrorIsStrippedToo(): void
    {
        $text = $this->format(new RuntimeException('billing failed', 0, $this->duplicateSubscriber()));

        $this->assertStringNotContainsString('94771234567', $text);
        $this->assertStringContainsString("RuntimeException: billing failed", $text);
        $this->assertStringContainsString('Caused by ' . IntegrityException::class, $text);
    }

    /** zend.exception_ignore_args (Dockerfile): a trace shows the call, not its arguments. */
    public function testTraceHasNoCallArguments(): void
    {
        $fail = static function (string $subscriberRef): void {
            throw new RuntimeException('failed');
        };
        try {
            $fail(self::REF);
            $this->fail('no exception');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('94771234567', $this->format($e));
        }
    }

    /** A real duplicate-key error from MySQL, rolled back so no row is left. */
    private function duplicateSubscriber(): IntegrityException
    {
        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();
        try {
            $db->createCommand()->insert('subscriber', ['subscriber_ref' => self::REF, 'status' => 'INACTIVE'])->execute();
            $db->createCommand()->insert('subscriber', ['subscriber_ref' => self::REF, 'status' => 'INACTIVE'])->execute();
        } catch (IntegrityException $e) {
            $this->assertStringContainsString('94771234567', $e->getMessage(), 'the raw text carries the value');

            return $e;
        } finally {
            $transaction->rollBack();
        }
        $this->fail('no duplicate-key error');
    }

    private function format(Throwable $e): string
    {
        $target = new StderrLogTarget(['prefix' => static fn (): string => '']);

        return $target->formatMessage([$e, Logger::LEVEL_ERROR, 'app', microtime(true)]);
    }
}
