<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Everything the mock remembers: calls it received (to inspect them) and the
 * Direct Debit configuration set through the admin API.
 */
class m261208_000001_create_mock_tables extends Migration
{
    public function safeUp(): void
    {
        $createdAt = fn () => $this->dateTime(3)->notNull()->defaultExpression('CURRENT_TIMESTAMP(3)');

        $this->createTable('subscription_request', [
            'id' => $this->primaryKey(),
            'subscriber_id' => $this->string(255)->notNull(),
            'action' => $this->char(1)->notNull(),
            'created_at' => $createdAt(),
        ]);

        // One row per destination address, so the admin API can filter by recipient.
        $this->createTable('sms_message', [
            'id' => $this->primaryKey(),
            'source_address' => $this->string(255),
            'destination_address' => $this->string(255)->notNull(),
            'message' => $this->text()->notNull(),
            'created_at' => $createdAt(),
        ]);
        $this->createIndex('idx_sms_message_destination', 'sms_message', 'destination_address');

        // Every Direct Debit request that passed validation, whatever the outcome.
        $this->createTable('charge', [
            'id' => $this->primaryKey(),
            'external_trx_id' => $this->string(64)->notNull(),
            'subscriber_id' => $this->string(255)->notNull(),
            'amount' => $this->decimal(10, 2)->notNull(),
            'currency' => $this->string(8)->notNull(),
            'status_code' => $this->string(8)->notNull(),
            'internal_trx_id' => $this->string(32),
            'reference_id' => $this->string(32),
            // Set only on S1000 rows: the unique key makes "charged at most once per
            // externalTrxId" hold even for concurrent requests with the same id.
            'charged_trx_id' => $this->string(64)->unique(),
            'created_at' => $createdAt(),
        ]);
        $this->createIndex('idx_charge_external_trx_id', 'charge', 'external_trx_id');

        // Per-subscriber response code; the row with subscriber_id '*' is the global override.
        $this->createTable('debit_rule', [
            'subscriber_id' => $this->string(255)->notNull()->append('PRIMARY KEY'),
            'status_code' => $this->string(8)->notNull(),
        ]);

        // "The next N requests return X": consumed in id order, one row per request.
        $this->createTable('debit_queue', [
            'id' => $this->primaryKey(),
            'status_code' => $this->string(8)->notNull(),
        ]);
    }

    public function safeDown(): void
    {
        foreach (['debit_queue', 'debit_rule', 'charge', 'sms_message', 'subscription_request'] as $table) {
            $this->dropTable($table);
        }
    }
}
