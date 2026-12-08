<?php

declare(strict_types=1);

require_once __DIR__ . '/env.php';

use app\components\HttpPlatformClient;
use app\components\StderrLogTarget;
use yii\base\Event;
use yii\db\Connection;

// Read here, not inside the component closure, so a missing variable fails at startup.
$platformClient = [
    env('PLATFORM_BASE_URL'),
    env('PLATFORM_APP_ID'),
    env('PLATFORM_PASSWORD'),
    env('SMS_SOURCE_ADDRESS'),
];

return [
    'id' => 'daily-pass',
    'basePath' => dirname(__DIR__),
    'bootstrap' => ['log'],
    'components' => [
        'db' => [
            'class' => Connection::class,
            'dsn' => sprintf('mysql:host=%s;dbname=%s', env('DB_HOST'), env('DB_NAME')),
            'username' => env('DB_USER'),
            'password' => env('DB_PASSWORD'),
            'charset' => 'utf8mb4',
            // CURRENT_TIMESTAMP defaults (created_at) are in UTC whatever the server's zone:
            // billing compares them with the end of a billing day converted to UTC.
            'on afterOpen' => static function (Event $event): void {
                $event->sender->createCommand("SET time_zone = '+00:00'")->execute();
            },
        ],
        'log' => [
            'targets' => [
                // Framework info logs are off: SQL logs would contain subscriber ids.
                ['class' => StderrLogTarget::class, 'levels' => ['error', 'warning']],
                ['class' => StderrLogTarget::class, 'levels' => ['info'], 'categories' => ['app\*']],
            ],
        ],
        // A PlatformClient; tests replace it with Tests\Support\FakePlatformClient.
        'platform' => fn () => new HttpPlatformClient(...$platformClient),
    ],
    'params' => [
        // Notifications from the platform must carry our applicationId.
        'platformApplicationId' => env('PLATFORM_APP_ID'),
        'billing' => [
            'dailyFee' => env('DAILY_FEE'),
            'currency' => env('CURRENCY'),
            'timezone' => env('BILLING_TZ'),
            'graceDaysLimit' => envPositiveInt('GRACE_DAYS_LIMIT'),
            'insufficientBalanceMaxAttempts' => envPositiveInt('E1326_MAX_ATTEMPTS'),
            'throttledMaxAttempts' => envPositiveInt('E1318_MAX_ATTEMPTS'),
        ],
    ],
];
