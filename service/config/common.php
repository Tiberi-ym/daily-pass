<?php

declare(strict_types=1);

require_once __DIR__ . '/env.php';

use app\components\StderrLogTarget;
use yii\db\Connection;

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
        ],
        'log' => [
            'targets' => [
                // Framework info logs are off: SQL logs would contain subscriber ids.
                ['class' => StderrLogTarget::class, 'levels' => ['error', 'warning']],
                ['class' => StderrLogTarget::class, 'levels' => ['info'], 'categories' => ['app\*']],
            ],
        ],
    ],
    'params' => [
        'platform' => [
            'baseUrl' => env('PLATFORM_BASE_URL'),
            'applicationId' => env('PLATFORM_APP_ID'),
            'password' => env('PLATFORM_PASSWORD'),
        ],
        'billing' => [
            'dailyFee' => env('DAILY_FEE'),
            'currency' => env('CURRENCY'),
            'timezone' => env('BILLING_TZ'),
            'graceDaysLimit' => (int) env('GRACE_DAYS_LIMIT'),
            'insufficientBalanceMaxAttempts' => (int) env('E1326_MAX_ATTEMPTS'),
        ],
        'smsSourceAddress' => env('SMS_SOURCE_ADDRESS'),
    ],
];
