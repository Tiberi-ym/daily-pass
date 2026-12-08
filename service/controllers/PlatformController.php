<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\InputValidator;
use app\components\SubscriptionService;
use Yii;
use yii\web\Controller;

/**
 * Callbacks the platform makes to us. Answers use the platform format ({statusCode, statusDetail});
 * the contract defines only S1000, so errors reuse the mock's codes: E1312 credentials, E1300 invalid field.
 */
class PlatformController extends Controller
{
    private const NOTIFICATION_STATUSES = ['REGISTERED', 'UNREGISTERED', 'PENDING', 'CHARGE'];

    /** §B subscription notification. */
    public function actionNotification(): array
    {
        $body = Yii::$app->request->bodyParams;
        $applicationId = $body['applicationId'] ?? null;
        if (!is_string($applicationId) || !hash_equals(Yii::$app->params['platformApplicationId'], $applicationId)) {
            Yii::warning('notification rejected: unknown applicationId', __METHOD__);

            return $this->reply(401, 'E1312', 'Invalid applicationId');
        }

        $subscriberRef = $body['subscriberId'] ?? null;
        if (!is_string($subscriberRef) || !InputValidator::isSubscriberRef($subscriberRef)) {
            return $this->invalid('subscriberId');
        }
        $status = $body['status'] ?? null;
        if (!in_array($status, self::NOTIFICATION_STATUSES, true)) {
            return $this->invalid('status');
        }
        $timestamp = $body['timeStamp'] ?? null;
        $eventAt = is_string($timestamp) ? InputValidator::parseTimestamp($timestamp) : null;
        if ($eventAt === null) {
            return $this->invalid('timeStamp');
        }

        (new SubscriptionService(Yii::$app->get('platform')))
            ->handleNotification($subscriberRef, $status, $eventAt, $timestamp, $body);

        return $this->reply(200, 'S1000', 'Success');
    }

    private function invalid(string $field): array
    {
        Yii::warning("notification rejected: invalid $field", __METHOD__);

        return $this->reply(400, 'E1300', "Invalid or missing field: $field");
    }

    private function reply(int $httpStatus, string $code, string $detail): array
    {
        Yii::$app->response->statusCode = $httpStatus;

        return ['statusCode' => $code, 'statusDetail' => $detail];
    }
}
