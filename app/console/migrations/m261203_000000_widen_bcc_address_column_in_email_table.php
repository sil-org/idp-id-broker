<?php

use yii\db\Migration;

/**
 * Widens `email.bcc_address`, which can hold a comma-separated list (e.g. an
 * invite BCCs all of the account's mail admins) that can exceed 255 characters.
 */
class m261203_000000_widen_bcc_address_column_in_email_table extends Migration
{
    /**
     * {@inheritdoc}
     */
    public function safeUp()
    {
        $this->alterColumn('{{email}}', 'bcc_address', 'text null');
    }

    /**
     * {@inheritdoc}
     *
     * Note: in strict SQL mode this fails ("Data too long") if any queued email
     * still has a `bcc_address` over 255 characters. Rows are removed once sent,
     * so let the queue drain (or deal with those rows) before rolling back.
     */
    public function safeDown()
    {
        $this->alterColumn('{{email}}', 'bcc_address', 'varchar(255) null');
    }
}
