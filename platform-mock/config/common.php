<?php

declare(strict_types=1);

require_once __DIR__ . '/env.php';

use app\components\StderrLogTarget;
use yii\db\Connection;

return [
    'id' => 'platform-mock',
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
                ['class' => StderrLogTarget::class, 'levels' => ['error', 'warning']],
                ['class' => StderrLogTarget::class, 'levels' => ['info'], 'categories' => ['app\*']],
            ],
        ],
    ],
    'params' => [
        // Credentials every incoming platform request must carry.
        'applicationId' => env('PLATFORM_APP_ID'),
        'password' => env('PLATFORM_PASSWORD'),
        // Where the mock pushes subscription notifications and MO messages.
        'serviceBaseUrl' => env('SERVICE_BASE_URL'),
        // Direct Debit status code when no admin override applies.
        'debitDefaultCode' => env('MOCK_DEBIT_DEFAULT_CODE'),
    ],
];
