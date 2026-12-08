<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\DirectDebit;
use app\components\Platform;
use Yii;
use yii\web\Controller;

/**
 * The Carrier Platform API as the service sees it (§A, §C, §D).
 * Errors use the platform format ({statusCode, statusDetail}); E1312 and E1300 are
 * the mock's own codes, not part of §E.
 */
class PlatformController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $body = Yii::$app->request->bodyParams;
        $params = Yii::$app->params;
        if (
            hash_equals($params['applicationId'], Platform::str($body, 'applicationId'))
            && hash_equals($params['password'], Platform::str($body, 'password'))
        ) {
            return true;
        }

        Yii::warning("Rejected {$action->uniqueId}: invalid credentials", __METHOD__);
        $this->error(401, 'E1312', 'Invalid applicationId or password');

        return false;
    }

    /** §A: action "1" = opt-in, "0" = opt-out. */
    public function actionSubscriptionSend(): array
    {
        $body = Yii::$app->request->bodyParams;
        $action = Platform::str($body, 'action');
        $subscriberId = Platform::str($body, 'subscriberId');
        if (!in_array($action, ['1', '0'], true)) {
            return $this->invalid('action');
        }
        if ($subscriberId === '' || strlen($subscriberId) > 255) {
            return $this->invalid('subscriberId');
        }

        $db = Yii::$app->db;
        $db->createCommand()->insert('subscription_request', [
            'subscriber_id' => $subscriberId,
            'action' => $action,
        ])->execute();
        Yii::info("subscription action=$action subscriber=" . Platform::mask($subscriberId), __METHOD__);

        return [
            'version' => '1.0',
            'requestId' => $db->getLastInsertID(),
            'statusCode' => 'S1000',
            'statusDetail' => 'SUCCESS',
            'subscriptionStatus' => $action === '1' ? 'REGISTERED' : 'UNREGISTERED',
        ];
    }

    /** §C, MT: stored per recipient so the admin API can show what each subscriber received. */
    public function actionSmsSend(): array
    {
        $body = Yii::$app->request->bodyParams;
        $message = Platform::str($body, 'message');
        $destinations = $body['destinationAddresses'] ?? null;
        if ($message === '') {
            return $this->invalid('message');
        }
        if (!is_array($destinations) || $destinations === [] || !array_is_list($destinations)) {
            return $this->invalid('destinationAddresses');
        }
        foreach ($destinations as $destination) {
            if (!is_string($destination) || $destination === '' || strlen($destination) > 255) {
                return $this->invalid('destinationAddresses');
            }
        }

        $db = Yii::$app->db;
        // The id is read inside the transaction: after COMMIT the driver reports 0.
        $requestId = $db->transaction(function () use ($db, $body, $message, $destinations): string {
            foreach ($destinations as $destination) {
                $db->createCommand()->insert('sms_message', [
                    'source_address' => Platform::str($body, 'sourceAddress') ?: null,
                    'destination_address' => $destination,
                    'message' => $message,
                ])->execute();
            }

            return $db->getLastInsertID();
        });
        Yii::info('sms to ' . implode(',', array_map([Platform::class, 'mask'], $destinations)), __METHOD__);

        return [
            'version' => '1.0',
            'requestId' => $requestId,
            'statusCode' => 'S1000',
            'statusDetail' => 'Request was successfully processed',
        ];
    }

    /** §D. */
    public function actionDirectDebit(): array
    {
        $body = Yii::$app->request->bodyParams;
        $request = [
            'externalTrxId' => Platform::str($body, 'externalTrxId'),
            'subscriberId' => Platform::str($body, 'subscriberId'),
            'amount' => Platform::str($body, 'amount'),
            'currency' => Platform::str($body, 'currency'),
        ];
        if ($request['externalTrxId'] === '' || strlen($request['externalTrxId']) > 64) {
            return $this->invalid('externalTrxId');
        }
        if ($request['subscriberId'] === '' || strlen($request['subscriberId']) > 255) {
            return $this->invalid('subscriberId');
        }
        // A positive string with exactly two decimals (a JSON number would already have
        // lost its format); checked as text, never as float.
        if (!preg_match('/^(?!0+\.00$)\d{1,8}\.\d{2}$/', $request['amount'])) {
            return $this->invalid('amount');
        }
        if ($request['currency'] === '' || strlen($request['currency']) > 8) {
            return $this->invalid('currency');
        }

        $response = (new DirectDebit())->process($request);
        Yii::info(sprintf(
            'debit %s subscriber=%s amount=%s %s -> %s',
            $request['externalTrxId'],
            Platform::mask($request['subscriberId']),
            $request['amount'],
            $request['currency'],
            $response['statusCode'],
        ), __METHOD__);

        return $response;
    }

    private function invalid(string $field): array
    {
        return $this->error(400, 'E1300', "Invalid or missing field: $field");
    }

    private function error(int $httpStatus, string $code, string $detail): array
    {
        $response = Yii::$app->response;
        $response->statusCode = $httpStatus;
        $response->data = ['statusCode' => $code, 'statusDetail' => $detail];

        return $response->data;
    }
}
