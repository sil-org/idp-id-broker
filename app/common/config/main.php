<?php

use common\components\Emailer;
use common\components\EmailLogTarget;
use common\components\MfaBackendBackupcode;
use common\components\MfaBackendManager;
use common\components\MfaBackendRecovery;
use common\components\MfaBackendTotp;
use common\components\MfaBackendWebAuthn;
use common\components\Monitor;
use common\components\SesMailer;
use common\components\SessionRevoker;
use common\helpers\SentryHelper;
use common\helpers\Utils;
use Sentry\Event;
use Sil\JsonLog\target\JsonStreamTarget;
use Sil\PhpEnv\Env;
use Sil\Sentry\SentryTarget;
use yii\db\Connection;
use yii\helpers\ArrayHelper;
use yii\helpers\Json;
use yii\symfonymailer\Mailer as SymfonyMailer;

$idpName        = Env::requireEnv('IDP_NAME');
$idpDisplayName = Env::get('IDP_DISPLAY_NAME', $idpName);
$mysqlHost      = Env::requireEnv('MYSQL_HOST');
$mysqlDatabase  = Env::requireEnv('MYSQL_DATABASE');
$mysqlUser      = Env::requireEnv('MYSQL_USER');
$mysqlPassword  = Env::requireEnv('MYSQL_PASSWORD');

$notificationEmail = Env::get('NOTIFICATION_EMAIL');

$mfaNumBackupCodes = Env::get('MFA_NUM_BACKUPCODES', 10);

$passwordProfileUrl = Env::get('PASSWORD_PROFILE_URL');

$mfaTotpConfig = Env::getArrayFromPrefix('MFA_TOTP_');
$mfaTotpConfig['issuer'] = $idpDisplayName;

$mfaWebAuthnConfig = Env::getArrayFromPrefix('MFA_WEBAUTHN_');
$mfaWebAuthnConfig['rpDisplayName'] = $idpDisplayName;
$mfaWebAuthnConfig['appId'] = $passwordProfileUrl . '/app-id.json';

$mfaTotpConfig['apiKey'] = Env::get('MFA_API_KEY');
$mfaWebAuthnConfig['apiKey'] = Env::get('MFA_API_KEY');
$mfaTotpConfig['apiSecret'] = Env::get('MFA_API_SECRET');
$mfaWebAuthnConfig['apiSecret'] = Env::get('MFA_API_SECRET');

$emailerClass = Env::get('EMAILER_CLASS', Emailer::class);

$mailerConfig = [
    'useFileTransport' => Env::get('MAILER_USEFILES', false),
    'htmlLayout' => '@common/mail/layouts/html',
    'textLayout' => '@common/mail/layouts/text',
];
$mailerHost = Env::get('MAILER_HOST', '');
if (!empty($mailerHost) || $mailerConfig['useFileTransport'] === true) {
    $mailerConfig['class'] = SymfonyMailer::class;
    $mailerConfig['transport'] = [
        'scheme' => 'smtps',
        'host' => $mailerHost,
        'username' => Env::get('MAILER_USERNAME'),
        'password' => Env::get('MAILER_PASSWORD'),
        'port' => 465,
    ];
} else {
    $mailerConfig['class'] = SesMailer::class;
    $mailerConfig['awsRegion'] = Env::get('AWS_REGION', 'us-east-1');
}

$fromEmail           = Env::get('FROM_EMAIL', '');
$fromName            = Env::get('FROM_NAME', '');
$replyToEmail        = Env::get('REPLY_TO_EMAIL', '');
$emailQueueBatchSize = Env::get('EMAIL_QUEUE_BATCH_SIZE', 10);

$version = Env::get('GITHUB_REF_NAME', 'unknown');

$logPrefix = function () use ($version) {
    $request = Yii::$app->request;
    $prefixData = [
        'env' => YII_ENV,
        'version' => $version,
    ];
    if ($request instanceof \yii\web\Request) {
        // Assumes format: Bearer consumer-module-name-32randomcharacters
        $prefixData['id'] = substr($request->headers['Authorization'], 7, 16) ?: 'unknown';
        $prefixData['ip'] = $request->getUserIP();
        $prefixData['method'] = $request->getMethod();
        $prefixData['url'] = Utils::redactUrl($request->getUrl());
    } elseif ($request instanceof \yii\console\Request) {
        $prefixData['id'] = '(console)';
    }

    return Json::encode($prefixData);
};

$dbAttributes = [];
$appHome = Env::get('APP_HOME', '/app');
$caFile = $appHome . '/console/runtime/ca.pem';
if (file_exists($caFile)) {
    $dbAttributes = [
        PDO::MYSQL_ATTR_SSL_CA => $caFile,
        PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => 1,
    ];
}

return [
    'id' => 'app-common',
    'bootstrap' => ['log'],
    'components' => [
        'backupcode' => [
            'class' => MfaBackendBackupcode::class,
            'numBackupCodes' => $mfaNumBackupCodes,
        ],
        'db' => [
            'class' => Connection::class,
            'dsn' => "mysql:host=$mysqlHost;dbname=$mysqlDatabase",
            'username' => $mysqlUser,
            'password' => $mysqlPassword,
            'charset' => 'utf8',
            'attributes' => $dbAttributes,
        ],
        'emailer' => [
            'class' => $emailerClass,

            'otherDataForEmails' => [
                'emailSignature' => Env::get('EMAIL_SIGNATURE', ''),
                'helpCenterUrl' => Env::get('HELP_CENTER_URL'),
                'idpName' => $idpName,
                'idpDisplayName' => $idpDisplayName,
                'passwordChangeHelpUrl' => Env::get('PASSWORD_CHANGE_HELP_URL', ''),
                'passwordProfileUrl' => $passwordProfileUrl . '/#',
                'passwordSyncedWith' => Env::get('PASSWORD_SYNCED_WITH', ''),
                'supportEmail' => Env::get('SUPPORT_EMAIL'),
                'supportName' => Env::get('SUPPORT_NAME', 'support'),
            ],

            'sendInviteEmails' => Env::get('SEND_INVITE_EMAILS', true),
            'sendMfaRateLimitEmails' => Env::get('SEND_MFA_RATE_LIMIT_EMAILS', true),
            'sendPasswordChangedEmails' => Env::get('SEND_PASSWORD_CHANGED_EMAILS', true),
            'sendWelcomeEmails' => Env::get('SEND_WELCOME_EMAILS', true),
            // When they have no backup codes yet
            'sendGetBackupCodesEmails' => Env::get('SEND_GET_BACKUP_CODES_EMAILS', true),
            // When they are getting low on backup codes
            'sendRefreshBackupCodesEmails' => Env::get('SEND_REFRESH_BACKUP_CODES_EMAILS', true),
            'sendLostSecurityKeyEmails' => Env::get('SEND_LOST_SECURITY_KEY_EMAILS', true),
            'sendMfaOptionAddedEmails' => Env::get('SEND_MFA_OPTION_ADDED_EMAILS', true),
            'sendMfaOptionRemovedEmails' => Env::get('SEND_MFA_OPTION_REMOVED_EMAILS', true),
            'sendMfaEnabledEmails' => Env::get('SEND_MFA_ENABLED_EMAILS', true),
            'sendMfaDisabledEmails' => Env::get('SEND_MFA_DISABLED_EMAILS', true),
            'sendMethodReminderEmails' => Env::get('SEND_METHOD_REMINDER_EMAILS', true),
            'sendMethodPurgedEmails' => Env::get('SEND_METHOD_PURGED_EMAILS', true),
            'sendPasswordExpiringEmails' => Env::get('SEND_PASSWORD_EXPIRING_EMAILS', true),
            'sendPasswordExpiredEmails' => Env::get('SEND_PASSWORD_EXPIRED_EMAILS', true),

            'subjectForInvite' => Env::get('SUBJECT_FOR_INVITE'),
            'subjectForMfaRateLimit' => Env::get('SUBJECT_FOR_MFA_RATE_LIMIT'),
            'subjectForPasswordChanged' => Env::get('SUBJECT_FOR_PASSWORD_CHANGED'),
            'subjectForWelcome' => Env::get('SUBJECT_FOR_WELCOME'),
            'subjectForGetBackupCodes' => Env::get('SUBJECT_FOR_GET_BACKUP_CODES'),
            'subjectForRefreshBackupCodes' => Env::get('SUBJECT_FOR_REFRESH_BACKUP_CODES'),
            'subjectForLostSecurityKey' => Env::get('SUBJECT_FOR_LOST_SECURITY_KEY'),
            'subjectForMfaOptionAdded' => Env::get('SUBJECT_FOR_MFA_OPTION_ADDED'),
            'subjectForMfaOptionRemoved' => Env::get('SUBJECT_FOR_MFA_OPTION_REMOVED'),
            'subjectForMfaEnabled' => Env::get('SUBJECT_FOR_MFA_ENABLED'),
            'subjectForMfaDisabled' => Env::get('SUBJECT_FOR_MFA_DISABLED'),
            'subjectForMfaRecovery' => Env::get(
                'SUBJECT_FOR_MFA_RECOVERY',
                Env::get('SUBJECT_FOR_MFA_MANAGER')
            ),
            'subjectForMfaRecoveryHelp' => Env::get(
                'SUBJECT_FOR_MFA_RECOVERY_HELP',
                Env::get('SUBJECT_FOR_MFA_MANAGER_HELP')
            ),
            'subjectForMethodVerify' => Env::get('SUBJECT_FOR_METHOD_VERIFY'),
            'subjectForMethodReminder' => Env::get('SUBJECT_FOR_METHOD_REMINDER'),
            'subjectForMethodPurged' => Env::get('SUBJECT_FOR_METHOD_PURGED'),
            'subjectForPasswordExpiring' => Env::get('SUBJECT_FOR_PASSWORD_EXPIRING'),
            'subjectForPasswordExpired' => Env::get('SUBJECT_FOR_PASSWORD_EXPIRED'),
            'subjectForAbandonedUsers' => Env::get('SUBJECT_FOR_ABANDONED_USERS'),
            'subjectForExtGroupSyncErrors' => Env::get('SUBJECT_FOR_EXT_GROUP_SYNC_ERRORS'),

            'lostSecurityKeyEmailDays' => Env::get('LOST_SECURITY_KEY_EMAIL_DAYS', 62),
            'minimumBackupCodesBeforeNag' => Env::get('MINIMUM_BACKUP_CODES_BEFORE_NAG', 4),

            'emailRepeatDelayDays' => Env::get('EMAIL_REPEAT_DELAY_DAYS', 31),

            'hrNotificationsEmail' => Env::get('HR_NOTIFICATIONS_EMAIL'),
        ],
        // http://www.yiiframework.com/doc-2.0/guide-runtime-logging.html
        'log' => [
            'targets' => [
                [
                    'class' => JsonStreamTarget::class,
                    'url' => 'php://stdout',
                    'levels' => ['info'],
                    'logVars' => [],
                    'categories' => ['application'],
                    'prefix' => $logPrefix,
                    'exportInterval' => 1,
                ],
                [
                    'class' => JsonStreamTarget::class,
                    'url' => 'php://stderr',
                    'levels' => ['error', 'warning'],
                    'logVars' => [],
                    'prefix' => $logPrefix,
                    'exportInterval' => 1,
                ],
                [
                    'class' => EmailLogTarget::class,
                    'categories' => ['application'], // only messages from this app, not all of Yii's built-in messaging
                    'enabled' => !empty($notificationEmail),
                    'except' => [
                        'yii\web\HttpException:400',
                        'yii\web\HttpException:401',
                        'yii\web\HttpException:404',
                        'yii\web\HttpException:409',
                    ],
                    'levels' => ['error'],
                    'logVars' => [], // Disable logging of _SERVER, _POST, etc.
                    'message' => [
                        'to' => $notificationEmail ?? '(disabled)',
                        'subject' => 'ERROR - ' . $idpName . ' ID Broker [' . YII_ENV . ']',
                    ],
                    'prefix' => $logPrefix,
                    'exportInterval' => 1,
                ],
                [
                    'class' => SentryTarget::class,
                    'enabled' => !empty(Env::get('SENTRY_DSN')),
                    'dsn' => Env::get('SENTRY_DSN'),
                    'levels' => ['error'],
                    'except' => [
                        'yii\web\HttpException:400', // BadRequest
                        'yii\web\HttpException:401', // Unauthorized
                        'yii\web\HttpException:404', // NotFound
                        'yii\web\HttpException:406', // NotAcceptable (client's Accept header excludes JSON)
                        'yii\web\HttpException:409', // Conflict
                        'yii\web\HttpException:410', // Gone
                        'yii\web\HttpException:422', // UnprocessableEntityHttpException
                        'yii\web\HttpException:429', // TooManyRequests
                    ],
                    'context' => true,
                    'tagCallback' => function ($tags) use ($idpName): array {
                        $tags['idp'] = $idpName;
                        return $tags;
                    },
                    // Additional options for `Sentry\init`
                    // https://docs.sentry.io/platforms/php/configuration/options
                    'clientOptions' => [
                        'attach_stacktrace' => false, // stack trace identifies the logger call stack, not helpful
                        'environment' => YII_ENV,
                        'release' => 'idp-id-broker@' . $version,
                        'max_request_body_size' => 'never', // never send request bodies
                        'before_send' => function (Event $event) use ($idpName): ?Event {
                            $event->setExtra(['idp' => $idpName]);
                            SentryHelper::groupDbConnectionErrors($event);
                            SentryHelper::redactRequestUrl($event);
                            return $event;
                        },
                    ],
                ],
            ],
        ],
        'mailer' => $mailerConfig,
        'manager' => ['class' => MfaBackendManager::class],
        'monitor' => [
            'class' => Monitor::class,
            'heartbeatUrl' => Env::get('HEARTBEAT_URL'),
            'heartbeatMethod' => Env::get('HEARTBEAT_METHOD'),
        ],
        'recovery' => ['class' => MfaBackendRecovery::class],
        'sessionRevoker' => [
            'class' => SessionRevoker::class,
            'host' => Env::get('IDP_API_HOST'),
            'apiKey' => Env::get('IDP_API_KEY'),
        ],
        'totp' => ArrayHelper::merge(
            ['class' => MfaBackendTotp::class],
            $mfaTotpConfig
        ),
        'webauthn' => ArrayHelper::merge(
            ['class' => MfaBackendWebAuthn::class],
            $mfaWebAuthnConfig
        ),
    ],
    'params' => [
        'abandonedUser'                 => ArrayHelper::merge(
            [
                'abandonedPeriod'           => '+6 months',
                'bestPracticeUrl'           => '',
                'deactivateInstructionsUrl' => '',
            ],
            Env::getArrayFromPrefix('ABANDONED_USER_')
        ),
        'accountMailAdminsApiKey'       => Env::get('ACCOUNT_MAIL_ADMINS_API_KEY'),
        'accountMailAdminsApiUrl'       => Env::get('ACCOUNT_MAIL_ADMINS_API_URL'),
        // The ACCOUNT_MAIL_ADMINS_CC_* names are deprecated; they're used only when the BCC ones aren't set.
        'accountMailAdminsBccFallback'  => Env::get(
            'ACCOUNT_MAIL_ADMINS_BCC_FALLBACK',
            Env::get('ACCOUNT_MAIL_ADMINS_CC_FALLBACK', '')
        ),
        'accountMailAdminsBccOnInvite'  => Env::get(
            'ACCOUNT_MAIL_ADMINS_BCC_ON_INVITE',
            Env::get('ACCOUNT_MAIL_ADMINS_CC_ON_INVITE', false)
        ),
        'authorizedRPOrigins'           => Env::getArray('RP_ORIGINS'),
        'authorizedTokens'              => Env::getArray('API_ACCESS_KEYS'),
        'contingentUserDuration'        => Env::get('CONTINGENT_USER_DURATION', '+4 weeks'),
        'emailQueueBatchSize'           => $emailQueueBatchSize,
        'externalGroupsSyncSets'        => Env::getArrayFromPrefix('EXTERNAL_GROUPS_SYNC_'),
        'fromEmail'                     => $fromEmail,
        'fromName'                      => $fromName,
        'replyToEmail'                  => $replyToEmail,
        'google' => ArrayHelper::merge(
            [
                'enableSheetsExport'  => false,
                'applicationName'     => 'id-broker',
                'jsonAuthFilePath'    => '',
                'jsonAuthString'      => '',
                'delegatedAdmin'      => '',
                'spreadsheetId'       => '',
            ],
            Env::getArrayFromPrefix('GOOGLE_')
        ),
        'hibpCheckInterval'             => Env::get('HIBP_CHECK_INTERVAL', '+1 week'),
        'hibpCheckOnLogin'              => Env::get('HIBP_CHECK_ON_LOGIN', true),
        'hibpGracePeriod'               => Env::get('HIBP_GRACE_PERIOD', '+1 week'),
        'hibpNotificationBcc'           => Env::get('HIBP_NOTIFICATION_BCC', ''),
        'hibpTrackingOnly'              => Env::get('HIBP_TRACKING_ONLY', false),
        'idpDisplayName'                => $idpDisplayName,
        'idpName'                       => $idpName,
        'inactiveUserDeletionEnable'    => Env::get('INACTIVE_USER_DELETION_ENABLE', false),
        'inactiveUserPeriod'            => Env::get('INACTIVE_USER_PERIOD', '+18 months'),
        'inviteEmailDelaySeconds'       => Env::get('INVITE_EMAIL_DELAY_SECONDS', 0),
        'inviteGracePeriod'             => Env::get('INVITE_GRACE_PERIOD', '+3 months'),
        'inviteLifespan'                => Env::get('INVITE_LIFESPAN', '+1 month'),
        'method'                        => ArrayHelper::merge(
            [
                'lifetime' => '+5 days',
                'gracePeriod' => '+15 days',
                'codeLength' => 6,
                'maxAttempts' => 10,
            ],
            Env::getArrayFromPrefix('METHOD_')
        ),
        'methodAddInterval'             => Env::get('METHOD_ADD_INTERVAL', '+6 months'),
        'mfaAddInterval'                => Env::get('MFA_ADD_INTERVAL', '+30 days'),
        'mfaAllowDisable'               => Env::get('MFA_ALLOW_DISABLE', true),
        'mfaLifetime'                   => Env::get('MFA_LIFETIME', '+2 hours'),
        'mfaManagerBcc'                 => Env::get('MFA_MANAGER_BCC', ''),
        'mfaManagerHelpBcc'             => Env::get('MFA_MANAGER_HELP_BCC', ''),
        'mfaRequiredForNewUsers'        => Env::get('MFA_REQUIRED_FOR_NEW_USERS', false),
        'passwordExpirationGracePeriod' => Env::get('PASSWORD_EXPIRATION_GRACE_PERIOD', '+30 days'),
        'passwordGracePeriodExtension'  => '+7 days',
        'passwordLifespan'              => Env::get('PASSWORD_LIFESPAN', '+1 year'),
        'passwordMfaLifespanExtension'  => Env::get('PASSWORD_MFA_LIFESPAN_EXTENSION', '+4 years'),
        'passwordProfileUrl'            => $passwordProfileUrl . "/#",
        'passwordReuseLimit'            => Env::get('PASSWORD_REUSE_LIMIT', 10),
        'profileReviewInterval'         => Env::get('PROFILE_REVIEW_INTERVAL', '+6 months'),
        'userAgent'                     => "idp-id-broker/" . $version,
    ],
];
