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

    public function safeDown()
    {
        echo "cannot reverse the removal of 'expires_on' from 'user' due to data loss";
        return false;
    }
}
