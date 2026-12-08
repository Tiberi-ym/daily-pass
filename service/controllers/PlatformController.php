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
        if (!$this->isOurApplication($body)) {
            return $this->unauthorized();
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

    /**
     * §C inbound SMS. "STOP", in any case and with any surrounding spaces, opts the sender out; any
     * other text is acknowledged and changes nothing. The sender is an opaque alias, like subscriberId.
     */
    public function actionMo(): array
    {
        $body = Yii::$app->request->bodyParams;
        if (!$this->isOurApplication($body)) {
            return $this->unauthorized();
        }

        $subscriberRef = $body['sourceAddress'] ?? null;
        if (!is_string($subscriberRef) || !InputValidator::isSubscriberRef($subscriberRef)) {
            return $this->invalid('sourceAddress');
        }
        $message = $body['message'] ?? null;
        if (!is_string($message)) {
            return $this->invalid('message');
        }

        // Any Unicode space (a no-break space from a phone keyboard too) is collapsed and trimmed;
        // strtoupper folds ASCII only, so "STOP." or full-width letters are not a STOP.
        $text = strtoupper(trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $message)));
        if ($text === 'STOP') {
            (new SubscriptionService(Yii::$app->get('platform')))->optOut($subscriberRef);
        } else {
            // The text itself is the subscriber's: not logged.
            Yii::info('unrecognized MO ignored', __METHOD__);
        }

        return $this->reply(200, 'S1000', 'Success');
    }

    /** @param mixed $body the decoded JSON, not necessarily an object */
    private function isOurApplication(mixed $body): bool
    {
        $applicationId = $body['applicationId'] ?? null;

        return is_string($applicationId) && hash_equals(Yii::$app->params['platformApplicationId'], $applicationId);
    }

    private function unauthorized(): array
    {
        Yii::warning("{$this->action->id} rejected: unknown applicationId", __METHOD__);

        return $this->reply(401, 'E1312', 'Invalid applicationId');
    }

    private function invalid(string $field): array
    {
        Yii::warning("{$this->action->id} rejected: invalid $field", __METHOD__);

        return $this->reply(400, 'E1300', "Invalid or missing field: $field");
    }

    private function reply(int $httpStatus, string $code, string $detail): array
    {
        Yii::$app->response->statusCode = $httpStatus;

        return ['statusCode' => $code, 'statusDetail' => $detail];
    }
}
