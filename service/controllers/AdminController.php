<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\BillingService;
use app\components\InputValidator;
use Yii;
use yii\web\ConflictHttpException;
use yii\web\Controller;
use yii\web\UnprocessableEntityHttpException;

/** Demo controls. No authentication: out of scope (DECISIONS.md). */
class AdminController extends Controller
{
    /**
     * Runs the daily job now, like `php yii billing/run`. Body `{"date": "Y-m-d"}` is optional: today
     * or an earlier day only, a future day would charge ahead of time (В20). 409: a run is in progress.
     */
    public function actionBillingRun(): array
    {
        $today = BillingService::today();
        $date = Yii::$app->request->bodyParams['date'] ?? $today;
        // Y-m-d strings compare in date order.
        if (!is_string($date) || !InputValidator::isDate($date) || $date > $today) {
            throw new UnprocessableEntityHttpException("date must be a date as YYYY-MM-DD, not after $today");
        }

        if (!(new BillingService(Yii::$app->get('platform')))->runForDate($date)) {
            throw new ConflictHttpException('Another billing run is in progress');
        }

        return ['billingDate' => $date];
    }
}
