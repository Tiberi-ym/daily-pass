<?php

declare(strict_types=1);

namespace app\components;

use PDOException;
use Throwable;
use yii\db\Exception as DbException;
use yii\log\Target;

/**
 * Writes log messages to stderr so they show up in `docker compose logs`.
 * Request globals are never dumped: platform requests carry the password in the body.
 */
class StderrLogTarget extends Target
{
    public $logVars = [];

    public function export(): void
    {
        $text = implode("\n", array_map([$this, 'formatMessage'], $this->messages)) . "\n";
        file_put_contents('php://stderr', $text);
    }

    public function formatMessage($message): string
    {
        if ($message[0] instanceof Throwable) {
            $message[0] = self::describe($message[0]);
        }

        return parent::formatMessage($message);
    }

    /**
     * The text of a database error carries the SQL with its bound values and the driver's message
     * (such as "Duplicate entry 'tel:...'"), so only its codes are kept, for every exception in
     * the chain. Traces carry no call arguments: zend.exception_ignore_args is set in the Dockerfile.
     */
    private static function describe(Throwable $exception): string
    {
        $lines = [];
        for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
            $text = match (true) {
                $e instanceof DbException => sprintf('SQLSTATE %s, driver code %s', $e->errorInfo[0] ?? '?', $e->errorInfo[1] ?? '?'),
                $e instanceof PDOException => 'SQLSTATE ' . $e->getCode(),
                default => $e->getMessage(),
            };
            $lines[] = sprintf('%s: %s in %s:%d', $e::class, $text, $e->getFile(), $e->getLine());
        }

        return implode("\nCaused by ", $lines) . "\n" . $exception->getTraceAsString();
    }
}
