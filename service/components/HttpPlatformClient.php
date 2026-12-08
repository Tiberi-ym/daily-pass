<?php

declare(strict_types=1);

namespace app\components;

use Yii;

/**
 * HTTP + JSON client of the platform. Hard timeouts: billing holds a row lock on the
 * subscriber during Direct Debit, so a hanging call must not hold it for long.
 * Request bodies are never logged: they carry the password.
 */
final class HttpPlatformClient implements PlatformClient
{
    private const CONNECT_TIMEOUT_SECONDS = 3;
    private const TIMEOUT_SECONDS = 10;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $applicationId,
        private readonly string $password,
        private readonly string $smsSourceAddress,
    ) {
    }

    public function subscription(string $subscriberRef, bool $optIn): PlatformResponse
    {
        return $this->post('/subscription/send', [
            'version' => '1.0',
            'action' => $optIn ? '1' : '0',
            'subscriberId' => $subscriberRef,
        ], $subscriberRef);
    }

    public function sendSms(string $subscriberRef, string $message): PlatformResponse
    {
        return $this->post('/sms/send', [
            'version' => '1.0',
            'message' => $message,
            'destinationAddresses' => [$subscriberRef],
            'sourceAddress' => $this->smsSourceAddress,
            'encoding' => '0',
        ], $subscriberRef);
    }

    public function directDebit(
        string $externalTrxId,
        string $subscriberRef,
        string $amount,
        string $currency,
    ): PlatformResponse {
        return $this->post('/caas/direct/debit', [
            'externalTrxId' => $externalTrxId,
            'subscriberId' => $subscriberRef,
            'paymentInstrumentName' => 'Mobile Account',
            'amount' => $amount,
            'currency' => $currency,
        ], $subscriberRef, $externalTrxId);
    }

    private function post(string $path, array $body, string $subscriberRef, string $trxId = ''): PlatformResponse
    {
        $body = ['applicationId' => $this->applicationId, 'password' => $this->password] + $body;
        $curl = curl_init(rtrim($this->baseUrl, '/') . $path);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
        ]);
        $raw = curl_exec($curl);
        $httpStatus = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);

        $context = trim("$path $trxId") . ' subscriber=' . self::mask($subscriberRef);
        if ($raw === false || $httpStatus === 0) {
            Yii::warning("platform $context -> no response: $error", __METHOD__);

            return PlatformResponse::transportError($error);
        }

        $data = json_decode($raw, true);
        $response = new PlatformResponse($httpStatus, is_array($data) ? $data : []);
        Yii::info("platform $context -> HTTP $httpStatus " . ($response->statusCode() ?? '-'), __METHOD__);

        return $response;
    }

    /** Subscriber refs are personal data (an MSISDN or its alias). */
    private static function mask(string $subscriberRef): string
    {
        if (strlen($subscriberRef) <= 8) {
            return '***';
        }

        return substr($subscriberRef, 0, 6) . '***' . substr($subscriberRef, -2);
    }
}
