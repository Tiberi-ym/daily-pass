<?php

declare(strict_types=1);

use yii\helpers\ArrayHelper;
use yii\web\JsonParser;
use yii\web\Response;

// JSON-only API: no cookies or sessions. CSRF does not apply — callers are the platform and scripts.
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
                'POST subscriptions' => 'subscription/create',
                // A subscriber ref is opaque and may contain any visible character, "/" included; the
                // client percent-encodes it (Yii decodes the path, a raw "+" would become a space).
                'GET subscriptions/<subscriberRef:.+>' => 'subscription/view',
                'POST platform/notification' => 'platform/notification',
                'POST platform/mo' => 'platform/mo',
                'POST admin/billing/run' => 'admin/billing-run',
            ],
        ],
    ],
]);
