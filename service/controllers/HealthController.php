<?php

declare(strict_types=1);

namespace app\controllers;

use Yii;
use yii\web\Controller;

class HealthController extends Controller
{
    /** Liveness plus a database round trip: proves the container is wired to MySQL. */
    public function actionIndex(): array
    {
        Yii::$app->db->createCommand('SELECT 1')->queryScalar();

        return ['status' => 'ok'];
    }
}
