<?php

declare(strict_types=1);

use yii\helpers\ArrayHelper;
use yii\web\JsonParser;
use yii\web\Response;

// JSON API of the mocked platform. CSRF does not apply: callers are the service and scripts.
return ArrayHelper::merge(require __DIR__ . '/common.php', [
    'components' => [
        'request' => [
            'enableCookieValidation' => false,
            'enableCsrfValidation' => false,
            'parsers' => ['application/json' => JsonParser::class],
        ],
        'response' => [
            'format' => Response::FORMAT_JSON,
        ],
        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'enableStrictParsing' => true,
            // Few rules and no cache component: compiling them per request is negligible.
            'cache' => false,
            'rules' => [
                'GET health' => 'health/index',

                // Platform API (the contract the service integrates with)
                'POST subscription/send' => 'platform/subscription-send',
                'POST sms/send' => 'platform/sms-send',
                'POST caas/direct/debit' => 'platform/direct-debit',

                // Admin API of the mock (demo and inspection)
                'GET,POST admin/charge-config' => 'admin/charge-config',
                'GET admin/charges' => 'admin/charges',
                'GET admin/sms' => 'admin/sms',
                'GET admin/subscriptions' => 'admin/subscriptions',
                'POST admin/notify' => 'admin/notify',
                'POST admin/mo' => 'admin/mo',
            ],
        ],
    ],
]);
