<?php

namespace Sil\SilIdBroker\Behat\Context;

use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use common\components\Emailer;
use common\helpers\MySqlDateTime;
use common\models\Method;
use common\models\Reset;
use Webmozart\Assert\Assert;
use Yii;
use yii\helpers\Json;
use yii\web\Request;

class ResetContext extends UnitTestsContext
{
    /** @var string|null */
    protected ?string $previousResetUuid = null;

    /** @var Reset|null */
    protected ?Reset $reset = null;

    protected int $emailCount = 0;

    private array $logPrefix = [];

    #[Given('the user has a password recovery email :arg1')]
    public function theUserHasAPasswordRecoveryEmail($arg1): void
    {
        $this->createMethod($arg1, 1, $this->tempUser);
    }

    #[Given('there is a user in the database with a valid password reset')]
    public function thereIsAUserInTheDatabaseWithAValidPasswordReset(): void
    {
        $this->thereIsAUserInTheDatabase();
        $this->reset = new Reset();
        $this->reset->user_id = $this->tempUser->id;
        Assert::true($this->reset->save(), 'failed to save a new Reset');
    }

    #[Given('there is a user in the database with an expired password reset')]
    public function thereIsAUserInTheDatabaseWithAnExpiredPasswordReset(): void
    {
        $this->thereIsAUserInTheDatabase();
        $this->reset = new Reset();
        $this->reset->user_id = $this->tempUser->id;
        $this->reset->expires = MySqlDateTime::now();
        Assert::true($this->reset->save(), 'failed to save a new Reset');
    }

    #[Given('the user has requested a password reset')]
    public function theUserHasRequestedAPasswordReset(): void
    {
        $this->reset = new Reset();
        $this->reset->user_id = $this->tempUser->id;
        Assert::true($this->reset->save(), 'failed to save a new Reset');
    }

    #[Given('the user has no manager email')]
    public function theUserHasNoManagerEmail(): void
    {
        Assert::isEmpty($this->tempUser->manager_email);
    }

    #[Given('the user has no password recovery methods')]
    public function theUserHasNoPasswordRecoveryMethods(): void
    {
        Assert::isEmpty($this->tempUser->methods);
    }

    #[When('the user requests a password reset')]
    public function theUserRequestsAPasswordReset(): void
    {
        $this->emailCount = 0;
        $this->fakeEmailer->forgetFakeEmailsSent();
        Reset::create($this->tempUser, false);
    }

    #[When('the user requests a password reset with "include manager" enabled')]
    public function theUserRequestsAPasswordResetWithIncludeManager(): void
    {
        $this->emailCount = 0;
        $this->fakeEmailer->forgetFakeEmailsSent();
        Reset::create($this->tempUser, true);
    }

    #[When('the user submits the reset for verification')]
    public function theUserSubmitsTheResetForVerification(): void
    {
        $this->reset->verify();
    }

    #[Then('a reset record exists for the user')]
    public function aResetRecordExistsForTheUser(): void
    {
        $this->reset = Reset::findOne(['user_id' => $this->tempUser->id]);
        Assert::notNull($this->reset, 'No reset record found');
    }

    #[Then('no reset record exists for the user')]
    public function noResetRecordExistsForTheUser(): void
    {
        Assert::null(Reset::findOne(['user_id' => $this->tempUser->id]), 'Found an unexpected reset record');
    }

    #[Then('the reset record has a non-empty UUID')]
    public function theResetRecordHasANonEmptyUuid(): void
    {
        Assert::notEmpty($this->reset->uuid);

        $this->previousResetUuid = $this->reset->uuid;
    }

    #[Then('the reset creation should have been logged without the UUID')]
    public function theResetCreationShouldHaveBeenLoggedWithoutTheUuid(): void
    {
        Yii::getLogger()->flush();
        $creationLogs = array_filter(
            array_column($this->fakeLogTarget->messages, 0),
            fn($text) => is_array($text)
                && ($text['action'] ?? null) === 'create reset'
                && ($text['status'] ?? null) === 'success'
                && ($text['reset_id'] ?? null) === $this->reset->id
        );
        $loggedMessagesJson = $this->fakeLogTarget->getLoggedMessagesJson();
        Assert::count($creationLogs, 1, 'Did not find the reset creation log entry: ' . $loggedMessagesJson);
        Assert::false(
            str_contains($loggedMessagesJson, $this->reset->uuid),
            'The reset UUID was logged: ' . $loggedMessagesJson
        );
    }

    #[When('the log prefix is generated for a request to :url')]
    public function theLogPrefixIsGeneratedForARequestTo($url): void
    {
        $originalRequest = Yii::$app->request;
        $request = new Request(['cookieValidationKey' => 'test', 'url' => $url]);
        $request->headers->set('Authorization', 'Bearer test-consumer-abc123');
        Yii::$app->set('request', $request);
        try {
            $this->logPrefix = Json::decode((Yii::$app->log->targets[0]->prefix)());
        } finally {
            Yii::$app->set('request', $originalRequest);
        }
    }

    #[Then('the logged URL should be :url')]
    public function theLoggedUrlShouldBe($url): void
    {
        Assert::same($this->logPrefix['url'], $url);
    }

    #[Then('the reset record has an expiry in the future')]
    public function theResetRecordHasAnExpiryInTheFuture(): void
    {
        Assert::greaterThan(
            $this->reset->expires,
            date('Y-m-d H:i:s'),
            'Expires should be in the future: ' . $this->reset->expires
        );
    }

    #[Then('a :template email should be sent to their primary email')]
    public function aTemplateEmailShouldBeSentToTheirPrimaryEmail($template): void
    {
        $address = $this->tempUser->email;
        $emails = $this->fakeEmailer->getFakeEmailsOfTypeSentToUser($template, $address, $this->tempUser);

        Assert::greaterThan(count($emails), 0, sprintf('Did not find any %s emails sent to %s.', $template, $address));
        $this->emailCount++;
    }

    #[Then('a :template email should be sent to :email')]
    public function aTemplateEmailShouldBeSentToEmail($template, $email): void
    {
        $emails = $this->fakeEmailer->getFakeEmailsOfTypeSentToUser($template, $email, $this->tempUser);

        Assert::greaterThan(count($emails), 0, sprintf('Did not find any %s emails sent to %s.', $template, $email));
        $this->emailCount++;
    }

    #[Then('no other emails should be sent')]
    public function noOtherEmailsShouldBeSent(): void
    {
        $receiveCount = count($this->fakeEmailer->getFakeEmailsSent());
        Assert::eq(
            $receiveCount,
            $this->emailCount,
            "Received more emails than expected. Got $receiveCount, expected $this->emailCount.",
        );
    }

    #[Then('the reset will become expired')]
    public function theResetWillBecomeExpired(): void
    {
        Assert::true($this->reset->isExpired());
    }

    #[Then('the :template email sent to :email should be addressed to their name')]
    public function theEmailSentToShouldBeAddressedToTheirName($template, $email): void
    {
        $emails = $this->fakeEmailer->getFakeEmailsOfTypeSentToUser($template, $email, $this->tempUser);

        Assert::greaterThan(count($emails), 0, sprintf('Did not find any %s emails sent to %s.', $template, $email));
        $toName = current($emails)[Emailer::PROP_TO_NAME] ?? null;
        Assert::eq($toName, $this->tempUser->getDisplayName(), 'user name not on to line');
    }

    #[Then('the :template email sent to :email should NOT be addressed to their name')]
    public function theEmailSentToShouldNotBeAddressedToTheirName($template, $email): void
    {
        $emails = $this->fakeEmailer->getFakeEmailsOfTypeSentToUser($template, $email, $this->tempUser);

        Assert::greaterThan(count($emails), 0, sprintf('Did not find any %s emails sent to %s.', $template, $email));
        $toName = current($emails)[Emailer::PROP_TO_NAME] ?? null;
        Assert::notEq($toName, $this->tempUser->getDisplayName(), 'user name on to line');
    }

    #[Given('there is a user in the database whose primary email :email is also a lowercase password recovery email')]
    public function thereIsAUserWhosePrimaryEmailIsAlsoALowercaseRecoveryEmail($email): void
    {
        $this->tempUser = $this->createNewUserInDatabase('unit_test', ['email' => $email]);
        $this->createMethodBypassingValidation(mb_strtolower($email));
    }

    #[Given('the user\'s primary email is also a password recovery email')]
    public function theUsersPrimaryEmailIsAlsoAPasswordRecoveryEmail(): void
    {
        $this->createMethodBypassingValidation($this->tempUser->email);
    }

    /**
     * Give the temp user a verified recovery method matching their primary email. Validation
     * rejects this now, but older rows exist, and a later change to `email` can make one.
     */
    private function createMethodBypassingValidation(string $value): void
    {
        $this->createMethod('placeholder@example.com', 1, $this->tempUser);
        $method = Method::findOne(['user_id' => $this->tempUser->id, 'value' => 'placeholder@example.com']);
        $method->updateAttributes(['value' => $value]);
        $this->tempUser->refresh();
    }
}
