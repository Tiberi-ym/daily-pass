<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Subscribers, the per-day charge lock, the charge journal, webhook dedup and outgoing SMS.
 * Subscriber refs and transaction ids are compared byte by byte (ascii_bin): an opaque alias
 * must not collide with another one that differs only in letter case.
 */
class m261208_000001_create_billing_tables extends Migration
{
    public function safeUp(): void
    {
        $createdAt = fn () => $this->dateTime(3)->notNull()->defaultExpression('CURRENT_TIMESTAMP(3)');
        $updatedAt = fn () => $this->dateTime(3)->notNull()
            ->defaultExpression('CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3)');
        // The charset must follow the type directly, so these columns are written out in full.
        $asciiBin = fn (int $length) => "VARCHAR($length) CHARACTER SET ascii COLLATE ascii_bin NOT NULL";

        $this->createTable('subscriber', [
            'id' => $this->primaryKey(),
            'subscriber_ref' => $asciiBin(255),
            'status' => $this->string(16)->notNull(),
            'grace_days' => $this->smallInteger()->unsigned()->notNull()->defaultValue(0),
            'last_event_at' => $this->dateTime(3),
            'created_at' => $createdAt(),
            'updated_at' => $updatedAt(),
        ]);
        $this->createIndex('uq_subscriber_ref', 'subscriber', 'subscriber_ref', true);

        // One row per subscriber per billing day, inserted before Direct Debit is called:
        // the unique keys are what makes "at most one charge per day" hold.
        $this->createTable('billing_day', [
            'id' => $this->primaryKey(),
            'subscriber_id' => $this->integer()->notNull(),
            'billing_date' => $this->date()->notNull(),
            'external_trx_id' => $asciiBin(64),
            'outcome' => $this->string(16)->notNull(),
            'created_at' => $createdAt(),
            'updated_at' => $updatedAt(),
        ]);
        $this->createIndex('uq_billing_day_subscriber_date', 'billing_day', ['subscriber_id', 'billing_date'], true);
        $this->createIndex('uq_billing_day_trx', 'billing_day', 'external_trx_id', true);
        $this->addForeignKey('fk_billing_day_subscriber', 'billing_day', 'subscriber_id', 'subscriber', 'id');

        // Every Direct Debit call and its outcome (audit journal).
        $this->createTable('charge_attempt', [
            'id' => $this->primaryKey(),
            'subscriber_id' => $this->integer()->notNull(),
            'billing_date' => $this->date()->notNull(),
            'external_trx_id' => $asciiBin(64),
            'attempt_no' => $this->smallInteger()->unsigned()->notNull(),
            'amount' => $this->decimal(10, 2)->notNull(),
            'currency' => $this->string(8)->notNull(),
            'status' => $this->string(20)->notNull(),
            // Platform-supplied values are stored as received and sized generously: a value too
            // long for its column would fail the INSERT after the money has already moved.
            'status_code' => $this->string(64),
            'status_detail' => $this->text(),
            'internal_trx_id' => $this->string(64),
            'reference_id' => $this->string(64),
            'created_at' => $createdAt(),
            'updated_at' => $updatedAt(),
        ]);
        // Two writers must never record the same attempt of one transaction.
        $this->createIndex('uq_charge_attempt_trx_no', 'charge_attempt', ['external_trx_id', 'attempt_no'], true);
        $this->createIndex('idx_charge_attempt_subscriber_date', 'charge_attempt', ['subscriber_id', 'billing_date']);
        $this->addForeignKey('fk_charge_attempt_subscriber', 'charge_attempt', 'subscriber_id', 'subscriber', 'id');

        // Webhook dedup: the same (subscriber, status, timeStamp) is one event however often it arrives.
        $this->createTable('notification_event', [
            'id' => $this->primaryKey(),
            'subscriber_ref' => $asciiBin(255),
            'status' => $this->string(16)->notNull(),
            'event_timestamp' => $asciiBin(64),
            'payload' => $this->json()->notNull(),
            'created_at' => $createdAt(),
        ]);
        $this->createIndex(
            'uq_notification_event_key',
            'notification_event',
            ['subscriber_ref', 'status', 'event_timestamp'],
            true,
        );

        $this->createTable('sms_log', [
            'id' => $this->primaryKey(),
            'subscriber_id' => $this->integer()->notNull(),
            'type' => $this->string(16)->notNull(),
            'message' => $this->text()->notNull(),
            'status_code' => $this->string(64),
            'created_at' => $createdAt(),
        ]);
        $this->addForeignKey('fk_sms_log_subscriber', 'sms_log', 'subscriber_id', 'subscriber', 'id');
    }

    public function safeDown(): void
    {
        foreach (['sms_log', 'notification_event', 'charge_attempt', 'billing_day', 'subscriber'] as $table) {
            $this->dropTable($table);
        }
    }
}
