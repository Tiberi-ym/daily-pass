<?php

declare(strict_types=1);

define('YII_ENV', 'test');
define('YII_DEBUG', true);

require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

// Data providers run before the Yii2 module creates the application; app\ classes need the alias.
Yii::setAlias('@app', dirname(__DIR__));
