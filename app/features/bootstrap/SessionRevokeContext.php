<?php

namespace Sil\SilIdBroker\Behat\Context;

use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use common\components\SessionRevoker;
use common\models\User;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Webmozart\Assert\Assert;
use Yii;
use yii\log\Logger;

class SessionRevokeContext extends UnitTestsContext
{
    private const API_HOST = 'idp.example.org';
    private const API_KEY = 'idp-api-test-NOTASECRET';

    /** @var array The Guzzle history of requests sent to the IdP */
    private array $requestHistory = [];

    private ?MockHandler $mockHandler = null;

    private ?SessionRevoker $originalSessionRevoker = null;

    #[Given('the IdP API is configured')]
    public function theIdpApiIsConfigured(): void
    {
        $this->originalSessionRevoker = Yii::$app->get('sessionRevoker');

        $this->mockHandler = new MockHandler();
        $stack = HandlerStack::create($this->mockHandler);
        $stack->push(Middleware::history($this->requestHistory));

        Yii::$app->set(
            'sessionRevoker',
            new SessionRevoker([
                'host' => self::API_HOST,
                'apiKey' => self::API_KEY,
                'httpHandler' => $stack,
            ])
        );
        $this->theIdpApiWillRespondWithStatus(200);
    }

    #[AfterScenario]
    public function restoreSessionRevoker(): void
    {
        if ($this->originalSessionRevoker !== null) {
            Yii::$app->set('sessionRevoker', $this->originalSessionRevoker);
            $this->originalSessionRevoker = null;
        }
    }

    #[Given('the IdP API is not configured')]
    public function theIdpApiIsNotConfigured(): void
    {
        $this->getSessionRevoker()->host = null;
        $this->getSessionRevoker()->apiKey = null;
    }

    #[Given('the IdP API host is set but its key is not')]
    public function theIdpApiHostIsSetButItsKeyIsNot(): void
    {
        $this->getSessionRevoker()->apiKey = '';
    }

    #[Given('the IdP API will respond with status :statusCode')]
    public function theIdpApiWillRespondWithStatus(int $statusCode): void
    {
        $this->mockHandler->reset();
        // Queue more responses than any scenario needs.
        for ($i = 0; $i < 5; $i++) {
            $this->mockHandler->append(new Response($statusCode, [], '{}'));
        }
    }

    #[Given('the IdP API cannot be reached')]
    public function theIdpApiCannotBeReached(): void
    {
        $this->mockHandler->reset();
        $this->mockHandler->append(function (RequestInterface $request) {
            return new ConnectException('Could not resolve host', $request);
        });
    }

    #[Given('no session revocation requests have been sent')]
    public function noSessionRevocationRequestsHaveBeenSent(): void
    {
        $this->requestHistory = [];
    }

    #[When('I lock and deactivate that user in one save')]
    public function iLockAndDeactivateThatUserInOneSave(): void
    {
        $this->tempUser->scenario = User::SCENARIO_UPDATE_USER;
        $this->tempUser->locked = 'yes';
        $this->tempUser->active = 'no';
        Assert::true($this->tempUser->save(), var_export($this->tempUser->getErrors(), true));
    }

    #[When('I create a new locked, inactive user')]
    public function iCreateANewLockedInactiveUser(): void
    {
        $this->createNewUserInDatabase('new_blocked_user', ['locked' => 'yes', 'active' => 'no']);
    }

    #[Then('/^exactly (\d+) session revocation requests? should have been sent$/')]
    public function exactlyNSessionRevocationRequestsShouldHaveBeenSent(int $count): void
    {
        Assert::count($this->requestHistory, $count);
    }

    #[Then('each request should be a POST to the session revocation endpoint')]
    public function eachRequestShouldBeAPostToTheSessionRevocationEndpoint(): void
    {
        foreach ($this->getAllRequests() as $request) {
            Assert::same($request->getMethod(), 'POST');
            Assert::same(
                (string) $request->getUri(),
                'https://' . self::API_HOST . '/module.php/silauth/api/sessions/revoke'
            );
        }
    }

    #[Then('each request should carry the IdP API key as a bearer token')]
    public function eachRequestShouldCarryTheIdpApiKeyAsABearerToken(): void
    {
        foreach ($this->getAllRequests() as $request) {
            Assert::same($request->getHeaderLine('Authorization'), 'Bearer ' . self::API_KEY);
        }
    }

    #[Then("each request body should contain only that user's employee_id")]
    public function eachRequestBodyShouldContainOnlyThatUsersEmployeeId(): void
    {
        foreach ($this->getAllRequests() as $request) {
            Assert::same($request->getHeaderLine('Content-Type'), 'application/json');
            Assert::same(
                json_decode((string) $request->getBody(), true),
                ['employee_id' => $this->tempUser->employee_id]
            );
        }
    }

    #[Then('an error about revoking IdP sessions should have been logged')]
    public function anErrorAboutRevokingIdpSessionsShouldHaveBeenLogged(): void
    {
        Yii::getLogger()->flush();
        $errors = array_filter(
            $this->fakeLogTarget->messages,
            fn($message) => $message[1] === Logger::LEVEL_ERROR
                && is_array($message[0])
                && ($message[0]['action'] ?? null) === 'revoke IdP sessions'
        );
        Assert::notEmpty($errors, $this->fakeLogTarget->getLoggedMessagesJson());
    }

    /** @return Request[] */
    private function getAllRequests(): array
    {
        return array_column($this->requestHistory, 'request');
    }

    private function getSessionRevoker(): SessionRevoker
    {
        return Yii::$app->get('sessionRevoker');
    }
}
