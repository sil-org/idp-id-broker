<?php

use yii\db\Migration;

/**
 * Deletes recovery methods that are the same address as their user's primary email
 * (ignoring case). Those add nothing to recovery, and `Method` validation now rejects
 * new ones. Raw SQL on purpose: going through ActiveRecord would email every affected
 * user a "recovery method removed" notice.
 */
class m261204_000000_delete_recovery_methods_matching_primary_email extends Migration
{
    /**
     * {@inheritdoc}
     */
    public function safeUp()
    {
        $count = $this->db->createCommand(
            'DELETE m FROM {{method}} m'
            . ' INNER JOIN {{user}} u ON u.id = m.user_id'
            . ' WHERE u.email IS NOT NULL AND LOWER(m.value) = LOWER(u.email)'
        )->execute();

        echo "    > deleted $count recovery method(s) matching the user's primary email\n";
    }

    /**
     * {@inheritdoc}
     *
     * The deleted rows can't be restored, and nothing needs undoing for older code to run.
     */
    public function safeDown()
    {
        return true;
    }
}
