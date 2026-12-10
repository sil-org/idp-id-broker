<?php

namespace common\components;

use GuzzleHttp\Client;
use Yii;
use yii\base\Component;

/**
 * Asks ssp-base (the IdP) to revoke a user's sessions, so that a user who is
 * locked or deactivated loses access right away instead of when their
 * existing session expires.
 *
 * The call is synchronous on purpose: only idp-id-sync, a background process,
 * locks or deactivates users, so no person waits on it. A failure is logged
 * (and so reported to Sentry) but not retried; that is acceptable for now.
 */
class SessionRevoker extends Component
{
    public const REVOKE_PATH = '/module.php/silauth/api/sessions/revoke';

    /** The IdP's hostname, e.g. "login.example.org", without a scheme. */
    public ?string $host = null;

    /** The bearer token for the IdP's admin API. */
    public ?string $apiKey = null;

    /** Seconds to wait for the whole request. */
    public float $timeout = 10;

    /**
     * Optional Guzzle handler, so tests can intercept the HTTP request.
     * @var callable|null
     */
    public $httpHandler = null;

    /**
     * Revoke all of the user's IdP sessions.
     *
     * Does nothing when the feature is not configured. Never throws: a failure
     * is logged as an error, so that an IdP outage never blocks the change that
     * triggered the call. Config is not validated at startup; a bad host or key
     * shows up as one of these errors.
     */
    public function revokeSessionsFor(string $employeeId): void
    {
        $logContext = [
            'action' => 'revoke IdP sessions',
            'employeeId' => $employeeId,
        ];

        if (empty($this->host) && empty($this->apiKey)) {
            return;
        }

        if (empty($this->host) || empty($this->apiKey)) {
            Yii::error($logContext + [
                'status' => 'error',
                'error' => 'IDP_API_HOST and IDP_API_KEY must both be set to revoke sessions',
            ]);
            return;
        }

        $clientOptions = [];
        if ($this->httpHandler !== null) {
            $clientOptions['handler'] = $this->httpHandler;
        }

        try {
            $response = (new Client($clientOptions))->post('https://' . $this->host . self::REVOKE_PATH, [
                'connect_timeout' => 5,
                'timeout' => $this->timeout,
                'headers' => [
                    'Accept' => 'application/json',
                    'Authorization' => 'Bearer ' . $this->apiKey,
                    'User-Agent' => Yii::$app->params['userAgent'],
                ],
                'json' => ['employee_id' => $employeeId],
                'http_errors' => false,
                'allow_redirects' => false,
            ]);
        } catch (\Throwable $e) {
            Yii::error($logContext + [
                'status' => 'error',
                'error' => $e->getMessage(),
            ]);
            return;
        }

        $statusCode = $response->getStatusCode();
        if ($statusCode < 200 || $statusCode >= 300) {
            Yii::error($logContext + [
                'status' => 'error',
                'error' => 'unexpected response from IdP',
                'statusCode' => $statusCode,
                'body' => mb_substr((string) $response->getBody(), 0, 500),
            ]);
            return;
        }

        Yii::info($logContext + ['status' => 'success']);
    }
}
