<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * A new opt-in may reopen today's unpaid day once, keeping its row and externalTrxId (PLAN.md В26–В29).
 * reopened_from: the outcome before the reopening (NULL: never reopened); a day closed NOT_CHARGED
 * was already counted towards grace. reopened_after_attempt_no: the last attempt of the first
 * opening, so the E1326 limit counts per opening.
 */
class m261208_000002_add_billing_day_reopen extends Migration
{
    public function safeUp(): void
    {
        $this->addColumn('billing_day', 'reopened_from', $this->string(16)->after('outcome'));
        $this->addColumn('billing_day', 'reopened_after_attempt_no', $this->smallInteger()->unsigned()->after('reopened_from'));
    }

    public function safeDown(): void
    {
        $this->dropColumn('billing_day', 'reopened_after_attempt_no');
        $this->dropColumn('billing_day', 'reopened_from');
    }
}
