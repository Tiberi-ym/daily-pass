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
            ],
        ],
    ],
]);
