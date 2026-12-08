<?php

declare(strict_types=1);

namespace app\controllers;

use app\components\ChargeConfig;
use app\components\Platform;
use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\Controller;

/**
 * Demo and test controls of the mock: inspect what the platform received, configure
 * Direct Debit outcomes, and push notifications (§B) and MO messages (§C) to the service.
 * Not part of the platform contract, so errors use the plain Yii format.
 */
class AdminController extends Controller
{
    private const NOTIFICATION_STATUSES = ['REGISTERED', 'UNREGISTERED', 'PENDING', 'CHARGE'];
    private const MAX_TIMES = 10;

    /**
     * GET shows the configuration. POST changes it; every key is optional and they apply in this order:
     * reset (true: clear everything), default (global code, null: back to env),
     * subscriberId + code (per-subscriber code, null: remove), next (list of codes to queue).
     */
    public function actionChargeConfig(): array
    {
        $config = new ChargeConfig();
        $request = Yii::$app->request;
        if ($request->isPost) {
            $body = $request->bodyParams;
            Yii::$app->db->transaction(function () use ($config, $body): void {
                if (($body['reset'] ?? false) === true) {
                    $config->reset();
                }
                if (array_key_exists('default', $body)) {
                    $config->setRule(ChargeConfig::GLOBAL, $this->code($body['default']));
                }
                if (array_key_exists('subscriberId', $body)) {
                    $subscriberId = Platform::str($body, 'subscriberId');
                    if ($subscriberId === '' || $subscriberId === ChargeConfig::GLOBAL) {
                        throw new BadRequestHttpException('subscriberId must be a non-empty string other than "*"');
                    }
                    $config->setRule($subscriberId, $this->code($body['code'] ?? null));
                }
                if (array_key_exists('next', $body)) {
                    if (!is_array($body['next']) || !array_is_list($body['next'])) {
                        throw new BadRequestHttpException('next must be a list of status codes');
                    }
                    $config->enqueue(array_map(fn ($code) => $this->code($code, nullable: false), $body['next']));
                }
            });
        }

        return $config->state();
    }

    public function actionCharges(): array
    {
        return (new Query())
            ->from('charge')
            ->filterWhere([
                'subscriber_id' => Yii::$app->request->get('subscriberId'),
                'external_trx_id' => Yii::$app->request->get('externalTrxId'),
            ])
            ->orderBy('id')
            ->all();
    }

    public function actionSms(): array
    {
        return (new Query())
            ->from('sms_message')
            ->filterWhere(['destination_address' => Yii::$app->request->get('destination')])
            ->orderBy('id')
            ->all();
    }

    public function actionSubscriptions(): array
    {
        return (new Query())
            ->from('subscription_request')
            ->filterWhere(['subscriber_id' => Yii::$app->request->get('subscriberId')])
            ->orderBy('id')
            ->all();
    }

    /** Pushes one §B event to the service `times` times — the same payload each time, as a platform redelivery would. */
    public function actionNotify(): array
    {
        $body = Yii::$app->request->bodyParams;
        $subscriberId = Platform::str($body, 'subscriberId');
        $status = Platform::str($body, 'status');
        $times = $body['times'] ?? 1;
        if ($subscriberId === '') {
            throw new BadRequestHttpException('subscriberId is required');
        }
        if (!in_array($status, self::NOTIFICATION_STATUSES, true)) {
            throw new BadRequestHttpException('status must be one of ' . implode(', ', self::NOTIFICATION_STATUSES));
        }
        if (!is_int($times) || $times < 1 || $times > self::MAX_TIMES) {
            throw new BadRequestHttpException('times must be an integer from 1 to ' . self::MAX_TIMES);
        }

        $payload = [
            'applicationId' => Yii::$app->params['applicationId'],
            'subscriberId' => $subscriberId,
            'frequency' => 'daily',
            'status' => $status,
            'version' => '1.0',
            'timeStamp' => Platform::now(),
        ];
        Yii::info("notify status=$status subscriber=" . Platform::mask($subscriberId) . " times=$times", __METHOD__);
        $deliveries = [];
        for ($i = 0; $i < $times; $i++) {
            $deliveries[] = $this->deliver('/platform/notification', $payload);
        }

        return ['payload' => $payload, 'deliveries' => $deliveries];
    }

    /** Pushes an MO SMS (§C) from a subscriber to the service, e.g. "STOP". */
    public function actionMo(): array
    {
        $body = Yii::$app->request->bodyParams;
        $sourceAddress = Platform::str($body, 'sourceAddress');
        if ($sourceAddress === '') {
            throw new BadRequestHttpException('sourceAddress is required');
        }
        if (!is_string($body['message'] ?? null)) {
            throw new BadRequestHttpException('message is required');
        }

        $payload = [
            'applicationId' => Yii::$app->params['applicationId'],
            'sourceAddress' => $sourceAddress,
            'message' => $body['message'],
            'encoding' => '0',
            'version' => '1.0',
        ];
        Yii::info('mo from ' . Platform::mask($sourceAddress), __METHOD__);

        return ['payload' => $payload, 'delivery' => $this->deliver('/platform/mo', $payload)];
    }

    private function code(mixed $code, bool $nullable = true): ?string
    {
        if ($code === null && $nullable) {
            return null;
        }
        if (!is_string($code) || !preg_match('/^[SE]\d{4}$/', $code)) {
            throw new BadRequestHttpException('A status code looks like S1000 or E1326');
        }

        return $code;
    }

    /** Whatever the service answers (or the transport error) is returned to the caller, never thrown. */
    private function deliver(string $path, array $payload): array
    {
        $curl = curl_init(rtrim(Yii::$app->params['serviceBaseUrl'], '/') . $path);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10,
        ]);
        $body = curl_exec($curl);
        if ($body === false) {
            return ['httpStatus' => null, 'error' => curl_error($curl)];
        }

        return [
            'httpStatus' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
            'body' => json_decode($body, true) ?? $body,
        ];
    }
}
