<?php

namespace common\components;

use common\helpers\ApiClient;
use Yii;
use yii\validators\EmailValidator;

class MailAdmin
{
    /**
     * Get the email addresses of the active mail admins for the given account.
     *
     * Returns an empty array when the feature is not configured or when the call
     * to Mail Admin fails, so that a Mail Admin outage never blocks the email that
     * triggered the lookup. Invalid addresses are logged and left out, for the
     * same reason.
     *
     * @param string $accountEmail The email address of the account whose mail admins to fetch.
     * @return string[] The mail admins' email addresses.
     */
    public static function getEmailsFor(string $accountEmail): array
    {
        $apiUrl = Yii::$app->params['accountMailAdminsApiUrl'] ?? '';
        $apiKey = Yii::$app->params['accountMailAdminsApiKey'] ?? '';

        if (empty($apiUrl) || empty($accountEmail)) {
            return [];
        }

        try {
            $mailAdmins = (new ApiClient($apiKey))->call($apiUrl, ['email' => $accountEmail]);
        } catch (\Throwable $e) {
            Yii::error([
                'action' => 'fetch mail admins',
                'status' => 'error',
                'error' => $e->getMessage(),
            ]);
            return [];
        }

        if (!is_array($mailAdmins)) {
            return [];
        }

        $validator = new EmailValidator();
        $emails = [];
        foreach (array_column($mailAdmins, 'email') as $email) {
            if (is_string($email) && $validator->validate($email)) {
                $emails[] = $email;
            } else {
                Yii::error([
                    'action' => 'fetch mail admins',
                    'status' => 'error',
                    'error' => 'skipping invalid mail admin email address',
                    'account' => $accountEmail,
                    'mail_admin_email' => $email,
                ]);
            }
        }
        return $emails;
    }
}
