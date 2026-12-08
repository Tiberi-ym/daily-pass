<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\InputValidator;
use app\components\OptInResult;
use app\components\SubscriptionService;
use Yii;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\UnprocessableEntityHttpException;

/** Our own API: opt-in (F1) and the subscriber's state (F5). */
class SubscriptionController extends Controller
{
    /**
     * 201 subscribed, 409 already subscribed or today's payment failed (with a reason), 502 the
     * platform did not confirm; the body is the state.
     */
    public function actionCreate(): array
    {
        $msisdn = Yii::$app->request->bodyParams['msisdn'] ?? null;
        // Checked before anything else: junk never reaches the platform.
        if (!is_string($msisdn) || !InputValidator::isMsisdn($msisdn)) {
            throw new UnprocessableEntityHttpException('msisdn must be "tel:" followed by 8 to 15 digits');
        }

        $service = new SubscriptionService(Yii::$app->get('platform'));
        [$code, $reason] = match ($service->optIn($msisdn)) {
            OptInResult::Activated => [201, null],
            OptInResult::AlreadyActive => [409, 'Already subscribed'],
            OptInResult::PaymentFailedToday => [409, "Today's billing day cannot be reopened, please try again tomorrow"],
            OptInResult::PlatformRejected => [502, null],
        };
        Yii::$app->response->statusCode = $code;
        $state = $service->status($msisdn);

        return $reason === null ? $state : ['reason' => $reason] + $state;
    }

    public function actionView(string $subscriberRef): array
    {
        if (!InputValidator::isSubscriberRef($subscriberRef)) {
            throw new UnprocessableEntityHttpException('Invalid subscriber reference');
        }

        return (new SubscriptionService(Yii::$app->get('platform')))->status($subscriberRef)
            ?? throw new NotFoundHttpException('Unknown subscriber');
    }
}
