<?php

use yii\db\Migration;
use yii\db\Query;

/**
 * Removes the "contingent user" concept: every user must have a primary email, and
 * users no longer expire.
 *
 * Pre-upgrade requirement: every user must already have a non-blank `email`, or this
 * fails and lists the employee_ids of the users that don't.
 */
class m261124_000000_make_user_email_not_null extends Migration
{
    public function safeUp()
    {
        $employeeIds = (new Query())
            ->select('employee_id')
            ->from('{{user}}')
            ->where(['or', ['email' => null], ['=', 'TRIM(email)', '']])
            ->orderBy('employee_id')
            ->column($this->db);

        if (!empty($employeeIds)) {
            throw new \RuntimeException(sprintf(
                "Every user must have a primary email before this migration can run. "
                . "%d user(s) have a missing or blank email. employee_id(s): %s",
                count($employeeIds),
                implode(', ', $employeeIds)
            ));
        }

        $this->alterColumn('{{user}}', 'email', 'varchar(255) not null');
        $this->dropColumn('{{user}}', 'expires_on');
    }

    /**
     * Restores the schema v8 needs, so v8 can run again after a failed v9 rollout. The old
     * `expires_on` values are not restored, but every user has an email by then, and v8 treats
     * an empty `expires_on` as "never expires".
     */
    public function safeDown()
    {
        $this->addColumn('{{user}}', 'expires_on', 'date null');
        $this->alterColumn('{{user}}', 'email', 'varchar(255)');
    }
}
