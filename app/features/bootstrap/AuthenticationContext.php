<?php

namespace Sil\SilIdBroker\Behat\Context;

use Aws\DynamoDb\DynamoDbClient;
use Behat\Behat\Hook\Scope\AfterScenarioScope;
use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use common\models\Mfa;
use common\models\User;
use FeatureContext;
use Sil\PhpEnv\Env;
use stdClass;
use Webmozart\Assert\Assert;

class AuthenticationContext extends FeatureContext
{
    #[AfterScenario]
    public function resetWebauthnSecret(AfterScenarioScope $scope): void
    {
        if (str_contains($scope->getScenario()->getTitle(), 'wrong password')) {
            // Ensure the (local) WebAuthn MFA API is left with the correct API Secret.
            $this->setWebAuthnApiSecretTo(Env::get('MFA_API_SECRET'));
        }
    }

    #[Given(':username has a valid WebAuthn MFA method')]
    public function userHasAValidWebauthnMfaMethod($username)
    {
        $user = User::findByUsername($username);
        Assert::notEmpty($user, 'Unable to find user ' . $username);

        $creationResult = Mfa::create($user->id, Mfa::TYPE_WEBAUTHN);

        $publicKey = $creationResult['data']['publicKey'];
        $rpId = $publicKey['rp']['id'];
        $mfa = Mfa::findOne(['id' => $creationResult['id']]);
        Assert::notEmpty($mfa, sprintf(
            "Unable to find MFA after creation, response was: \n%s",
            json_encode($creationResult, JSON_PRETTY_PRINT)
        ));

        $u2fSimResponse = $this->simulateU2fDevice($publicKey['challenge'], $rpId, $user, $mfa);

        $mfaVerifyResult = $mfa->verify(
            $u2fSimResponse,
            $rpId,
            'registration'
        );
        Assert::true($mfaVerifyResult, 'Failed to verify the WebAuthn MFA');
    }

    /**
     * Simulate the browser interactions for registering a U2F/WebAuthn device.
     *
     * @param $challenge
     * @param $rpId
     * @param User|null $user
     * @param Mfa|null $mfa
     * @return array|mixed
     */
    public function simulateU2fDevice($challenge, $rpId, User $user, Mfa $mfa)
    {
        $this->cleanRequestBody();
        $this->setRequestBody('challenge', $challenge);
        $this->setRequestBody('relying_party_id', $rpId);
        $this->callU2fSimulator('/u2f/registration', self::CREATED, $user, $mfa->external_uuid);
        $u2fSimResponse = $this->getResponseBody();
        if (isset($u2fSimResponse['clientExtensionResults']) && empty($u2fSimResponse['clientExtensionResults'])) {
            // Force JSON-encoding to treat this as an empty object, not an empty array.
            $u2fSimResponse['clientExtensionResults'] = new stdClass();
        }
        return $u2fSimResponse;
    }

    #[Given('we have the wrong password for the WebAuthn MFA API')]
    public function weHaveTheWrongPasswordForTheWebauthnMfaApi()
    {
        /* This is setting the API secret to something else, so that the one
         * ID Broker has is NOT correct anymore. */
        $this->setWebAuthnApiSecretTo('something different');
    }

    protected function setWebAuthnApiSecretTo(string $newPlainTextApiSecret)
    {
        $newHashedApiSecret = password_hash($newPlainTextApiSecret, PASSWORD_BCRYPT);
        $dynamoDbClient = new DynamoDbClient([
            'region'   => getenv('AWS_DEFAULT_REGION'),
            'endpoint' => getenv('AWS_ENDPOINT'),
            'disableSSL' => true,
            'version' => '2012-08-10',
        ]);
        $dynamoDbClient->updateItem([
            'Key' => [
                'value' => [
                    'S' => Env::get('MFA_API_KEY'),
                ],
            ],
            'UpdateExpression' => 'set hashedApiSecret = :newHashedApiSecret',
            'ExpressionAttributeValues' => [
                ':newHashedApiSecret' => [
                    'S' => $newHashedApiSecret,
                ],
            ],
            'TableName' => Env::get('API_KEY_TABLE'),
        ]);
    }

    #[Given('we have the right password for the WebAuthn MFA API')]
    public function weHaveTheRightPasswordForTheWebauthnMfaApi()
    {
        $this->setWebAuthnApiSecretTo(Env::get('MFA_API_SECRET'));
    }

    #[Then('the WebAuthn MFA option in the response should list its credentials under :key')]
    public function theWebauthnMfaOptionShouldListItsCredentialsUnder(string $key)
    {
        $webauthnOptions = array_values(array_filter(
            $this->getResponseProperty('mfa')['options'],
            fn($option) => $option['type'] === Mfa::TYPE_WEBAUTHN
        ));
        Assert::count($webauthnOptions, 1, 'Expected exactly one WebAuthn MFA option in the response');
        $data = $webauthnOptions[0]['data'];

        Assert::keyExists($data, $key, 'WebAuthn MFA data is missing the "' . $key . '" property');
        Assert::isList($data[$key]);
        Assert::count($data[$key], 1);
        $credential = $data[$key][0];
        Assert::integer($credential['id']);
        Assert::eq($credential['label'], 'Security Key-1');
        Assert::keyExists($credential, 'created_utc');
        Assert::keyExists($credential, 'last_used_utc');

        // The numbered entries that v8 also included were removed in v9
        Assert::isEmpty(
            array_filter(array_keys($data), 'is_int'),
            'WebAuthn MFA data should not contain numbered entries'
        );
    }
}
