<?php

declare(strict_types=1);

namespace app\components;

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
}
