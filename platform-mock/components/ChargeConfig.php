<?php

declare(strict_types=1);

namespace app\components;

use Yii;
use yii\db\Query;

/**
 * Which status code the next Direct Debit returns. Precedence:
 * queued code ("next N requests") > per-subscriber rule > global rule > env default.
 */
final class ChargeConfig
{
    /** debit_rule key of the global rule. */
    public const GLOBAL = '*';

    /** Must run inside the debit transaction: a queued code is consumed exactly once. */
    public function take(string $subscriberId): string
    {
        $db = Yii::$app->db;
        $queued = $db->createCommand('SELECT id, status_code FROM debit_queue ORDER BY id LIMIT 1 FOR UPDATE')
            ->queryOne();
        if ($queued !== false) {
            $db->createCommand()->delete('debit_queue', ['id' => $queued['id']])->execute();

            return $queued['status_code'];
        }

        $rules = $this->rules([$subscriberId, self::GLOBAL]);

        return $rules[$subscriberId] ?? $rules[self::GLOBAL] ?? Yii::$app->params['debitDefaultCode'];
    }

    /** A null code removes the rule. */
    public function setRule(string $subscriberId, ?string $code): void
    {
        $command = Yii::$app->db->createCommand();
        if ($code === null) {
            $command->delete('debit_rule', ['subscriber_id' => $subscriberId])->execute();

            return;
        }
        $command->upsert('debit_rule', ['subscriber_id' => $subscriberId, 'status_code' => $code], ['status_code' => $code])
            ->execute();
    }

    /** @param list<string> $codes */
    public function enqueue(array $codes): void
    {
        foreach ($codes as $code) {
            Yii::$app->db->createCommand()->insert('debit_queue', ['status_code' => $code])->execute();
        }
    }

    public function reset(): void
    {
        Yii::$app->db->createCommand()->delete('debit_queue')->execute();
        Yii::$app->db->createCommand()->delete('debit_rule')->execute();
    }

    public function state(): array
    {
        $rules = $this->rules(null);
        $global = $rules[self::GLOBAL] ?? null;
        unset($rules[self::GLOBAL]);

        return [
            'envDefault' => Yii::$app->params['debitDefaultCode'],
            'default' => $global,
            'subscribers' => (object) $rules,
            'next' => (new Query())->select('status_code')->from('debit_queue')->orderBy('id')->column(),
        ];
    }

    /** @return array<string, string> subscriber_id => status_code */
    private function rules(?array $subscriberIds): array
    {
        return (new Query())
            ->select(['status_code', 'subscriber_id'])
            ->from('debit_rule')
            ->filterWhere(['subscriber_id' => $subscriberIds])
            ->indexBy('subscriber_id')
            ->column();
    }
}
