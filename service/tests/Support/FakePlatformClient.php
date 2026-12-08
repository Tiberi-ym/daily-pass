<?php

declare(strict_types=1);

namespace Tests\Support;

use app\components\PlatformClient;
use app\components\PlatformResponse;
use Closure;

/**
 * Programmable platform for tests. Direct Debit follows the mock's rule: an externalTrxId
 * that was already charged gets E1337; otherwise the next queued outcome is used, then the default.
 */
final class FakePlatformClient implements PlatformClient
{
    /** No answer and nothing charged. */
    public const TIMEOUT = 'TIMEOUT';
    /** Charged on the platform, but the answer was lost on the way back. */
    public const CHARGED_THEN_TIMEOUT = 'CHARGED_THEN_TIMEOUT';

    public string $defaultDebitCode = 'S1000';
    /** referenceId of a successful charge = prefix + externalTrxId. */
    public string $referencePrefix = 'REF-';
    /** Answer to every /subscription/send call: a status code or TIMEOUT. */
    public string $subscriptionCode = 'S1000';
    /** @var (Closure(): void)|null runs at the start of every /subscription/send call */
    public ?Closure $onSubscription = null;
    /** @var (Closure(string $externalTrxId): void)|null runs at the start of every Direct Debit call */
    public ?Closure $onDebit = null;
    /** @var list<array{externalTrxId: string, subscriberRef: string, amount: string, currency: string}> */
    public array $debitCalls = [];
    /** @var list<array{subscriberRef: string, message: string}> */
    public array $sms = [];
    /** @var list<array{subscriberRef: string, optIn: bool}> */
    public array $subscriptionCalls = [];

    /** @var array<string, string> externalTrxId => referenceId of every successful charge */
    private array $charged = [];
    /** @var list<string> */
    private array $debitQueue = [];

    public function queueDebit(string ...$outcomes): void
    {
        array_push($this->debitQueue, ...$outcomes);
    }

    /** Simulates a charge the platform made before the test starts (e.g. before a crash). */
    public function markCharged(string $externalTrxId): void
    {
        $this->charged[$externalTrxId] = $this->referenceFor($externalTrxId);
    }

    public function successfulCharges(): int
    {
        return count($this->charged);
    }

    public function referenceFor(string $externalTrxId): string
    {
        return $this->referencePrefix . $externalTrxId;
    }

    public function subscription(string $subscriberRef, bool $optIn): PlatformResponse
    {
        $this->subscriptionCalls[] = ['subscriberRef' => $subscriberRef, 'optIn' => $optIn];
        if ($this->onSubscription !== null) {
            ($this->onSubscription)();
        }
        if ($this->subscriptionCode === self::TIMEOUT) {
            return PlatformResponse::transportError('Operation timed out');
        }
        if ($this->subscriptionCode !== 'S1000') {
            return new PlatformResponse(200, ['statusCode' => $this->subscriptionCode, 'statusDetail' => 'fake']);
        }

        return new PlatformResponse(200, [
            'statusCode' => 'S1000',
            'statusDetail' => 'SUCCESS',
            'subscriptionStatus' => $optIn ? 'REGISTERED' : 'UNREGISTERED',
        ]);
    }

    public function sendSms(string $subscriberRef, string $message): PlatformResponse
    {
        $this->sms[] = ['subscriberRef' => $subscriberRef, 'message' => $message];

        return new PlatformResponse(200, ['statusCode' => 'S1000', 'statusDetail' => 'Success']);
    }

    public function directDebit(
        string $externalTrxId,
        string $subscriberRef,
        string $amount,
        string $currency,
    ): PlatformResponse {
        $this->debitCalls[] = compact('externalTrxId', 'subscriberRef', 'amount', 'currency');
        if ($this->onDebit !== null) {
            ($this->onDebit)($externalTrxId);
        }

        if (isset($this->charged[$externalTrxId])) {
            return $this->debitResponse($externalTrxId, 'E1337');
        }

        $outcome = array_shift($this->debitQueue) ?? $this->defaultDebitCode;
        switch ($outcome) {
            case self::TIMEOUT:
                return PlatformResponse::transportError('Operation timed out');
            case self::CHARGED_THEN_TIMEOUT:
                $this->markCharged($externalTrxId);

                return PlatformResponse::transportError('Operation timed out');
            case 'S1000':
                $this->markCharged($externalTrxId);
                break;
        }

        return $this->debitResponse($externalTrxId, $outcome);
    }

    private function debitResponse(string $externalTrxId, string $code): PlatformResponse
    {
        $data = ['statusCode' => $code, 'statusDetail' => 'fake', 'externalTrxId' => $externalTrxId];
        if ($code === 'S1000') {
            $data['internalTrxId'] = 'INT-' . $externalTrxId;
            $data['referenceId'] = $this->referenceFor($externalTrxId);
        }

        return new PlatformResponse(200, $data);
    }
}
