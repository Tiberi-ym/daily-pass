<?php

declare(strict_types=1);

namespace app\components;

use Yii;
use yii\db\IntegrityException;
use yii\db\Query;

/**
 * Direct Debit (§D). Every request is stored. Duplicate detection: E1337 only when this
 * externalTrxId was already charged successfully; an id whose earlier attempts failed
 * (e.g. E1326) may be retried — that is how the service retries within a billing day.
 */
final class DirectDebit
{
    private const DETAILS = [
        'S1000' => 'Request was successfully processed',
        'E1326' => 'Insufficient balance',
        'E1308' => 'Permanent charging error',
        'E1337' => 'Duplicate request',
        'E1318' => 'Per-second transaction limit exceeded',
    ];

    /** @param array{externalTrxId: string, subscriberId: string, amount: string, currency: string} $request */
    public function process(array $request): array
    {
        try {
            return Yii::$app->db->transaction(function () use ($request): array {
                $alreadyCharged = (new Query())
                    ->from('charge')
                    ->where(['charged_trx_id' => $request['externalTrxId']])
                    ->exists();
                $code = $alreadyCharged ? 'E1337' : (new ChargeConfig())->take($request['subscriberId']);

                return $this->record($request, $code);
            });
        } catch (IntegrityException) {
            // A concurrent request with the same externalTrxId was charged first.
            return $this->record($request, 'E1337');
        }
    }

    private function record(array $request, string $code): array
    {
        $db = Yii::$app->db;
        $charged = $code === 'S1000';
        $db->createCommand()->insert('charge', [
            'external_trx_id' => $request['externalTrxId'],
            'subscriber_id' => $request['subscriberId'],
            'amount' => $request['amount'],
            'currency' => $request['currency'],
            'status_code' => $code,
            'charged_trx_id' => $charged ? $request['externalTrxId'] : null,
        ])->execute();

        $response = [
            'statusCode' => $code,
            'statusDetail' => self::DETAILS[$code] ?? 'Status configured in the mock',
            'externalTrxId' => $request['externalTrxId'],
            'timeStamp' => Platform::now(),
        ];
        if ($charged) {
            // Derived from the row id: unique and easy to find in GET /admin/charges.
            $id = (int) $db->getLastInsertID();
            $response['internalTrxId'] = sprintf('9%014d', $id);
            $response['referenceId'] = sprintf('8%07d', $id);
            $db->createCommand()->update('charge', [
                'internal_trx_id' => $response['internalTrxId'],
                'reference_id' => $response['referenceId'],
            ], ['id' => $id])->execute();
        }

        return $response;
    }
}
