<?php

declare(strict_types=1);

namespace app\commands;

use app\components\BillingService;
use app\components\InputValidator;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/** The daily charging job (F3): run by the scheduler container, or by hand for the demo. */
class BillingController extends Controller
{
    /**
     * Billing day (Y-m-d in BILLING_TZ); today when omitted. Any day is accepted here, unlike over
     * HTTP: the demo bills several days in a row (PLAN.md К7, В20).
     */
    public ?string $date = null;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['date']);
    }

    public function actionRun(): int
    {
        $date = $this->date ?? BillingService::today();
        if (!InputValidator::isDate($date)) {
            $this->stderr("--date must be a date as YYYY-MM-DD\n");

            return ExitCode::USAGE;
        }

        if (!(new BillingService(Yii::$app->get('platform')))->runForDate($date)) {
            $this->stdout("billing run for $date skipped: another run is in progress\n");

            return ExitCode::OK;
        }
        $this->stdout("billing run for $date finished\n");

        return ExitCode::OK;
    }
}
