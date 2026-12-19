<?php

namespace ui\bootstrap;

use Behat\Behat\Context\Context;
use Behat\Behat\Hook\Scope\BeforeScenarioScope;
use Behat\Testwork\Environment\Environment;
use CustomAsserts;
use Exception;
use Facebook\WebDriver\Cookie;
use Facebook\WebDriver\Exception\NoSuchCookieException;
use Facebook\WebDriver\Exception\NoSuchElementException;
use Facebook\WebDriver\Exception\TimeoutException;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverExpectedCondition;
use Facebook\WebDriver\WebDriverWait;
use Google\Exception as ExceptionAlias;
use PHPUnit\Framework\Assert;
use ui\models\Login;
use User;

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'CustomAsserts.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'models' . DIRECTORY_SEPARATOR . 'Login.php';

class LoginFeatureContext implements Context {

    /**
     * @var Environment
     */
    private $environment;
    /**
     * @var RemoteWebDriver
     */
    private $driver;
    /**
     * @var WebDriverWait
     */
    private $wait;
    /**
     * @var User
     */
    private $user;

    /** @BeforeScenario
     * @param BeforeScenarioScope $scope
     */
    public function gatherContexts(BeforeScenarioScope $scope) {
        $this->environment = $scope->getEnvironment();
        $this->driver = $this->environment->getContext('ui\bootstrap\BaseFeatureContext')->getDriver();
        $this->wait = new WebDriverWait($this->driver, 20);
        $this->user = $this->environment->getContext('ui\bootstrap\BaseFeatureContext')->getUser();
    }

    /**
     * @Given /^I have rejected preference cookies$/
     */
    public function iHaveRejectedPreferenceCookies() {
        $this->driver->manage()->deleteAllCookies();
        $cookie = new Cookie('CookiePreferences', '[]');
        $this->driver->manage()->addCookie($cookie);
        $this->driver->navigate()->refresh();
    }

    /**
     * @Given /^I have accepted preference cookies$/
     */
    public function iHaveAcceptedPreferenceCookies() {
        $this->driver->manage()->deleteAllCookies();
        $this->driver->manage()->addCookie(new Cookie('CookiePreferences', '["preferences"]'));
        $this->driver->navigate()->refresh();
    }

    /**
     * @When /^I reject preference cookies without reloading$/
     */
    public function iRejectPreferenceCookiesWithoutReloading() {
        $this->driver->executeScript("jQuery('body').bsgdprcookies('reinit');");
        $preferences = WebDriverBy::id('bs-gdpr-cookies-modal-option-preferences');
        $this->wait->until(WebDriverExpectedCondition::visibilityOfElementLocated($preferences));
        $checkbox = $this->driver->findElement($preferences);
        if ($checkbox->isSelected()) {
            $checkbox->click();
        }
        $this->driver->findElement(WebDriverBy::id('bs-gdpr-cookies-modal-accept-btn'))->click();
        // The next action may open login; don't click through the fading
        // cookie modal while it is still intercepting pointer events.
        $this->wait->until(WebDriverExpectedCondition::invisibilityOfElementLocated(
            WebDriverBy::id('bs-gdpr-cookies-modal')
        ));
        // Bootstrap removes its backdrop separately from the dialog.
        // Firefox can otherwise intercept the next click during fade-out.
        $this->wait->until(WebDriverExpectedCondition::invisibilityOfElementLocated(
            WebDriverBy::cssSelector('.modal-backdrop')
        ));
    }

    /**
     * @Given an enabled user account exists
     * @throws Exception
     */
    public function anEnabledUserAccountExists() {
        $this->user = $this->environment
            ->getContext('ui\bootstrap\BaseFeatureContext')
            ->getUser();
        $this->user->create();
    }

    /**
     * @Given an enabled admin user account exists
     * @throws Exception
     */
    public function anEnabledAdminUserAccountExists() {
        $params = [
            'username' => 'testUser',
            'email' => 'msaperst+sstest@gmail.com',
            'password' => '12345',
            'role' => 'admin'
        ];
        $_SESSION ['hash'] = "1d7505e7f434a7713e84ba399e937191";
        $this->user = User::withParams($params);
        unset($_SESSION['hash']);
        $this->user->create();
        $this->environment->getContext('ui\bootstrap\BaseFeatureContext')->setUser($this->user);
    }

    /**
     * @Given an enabled uploader user account exists
     * @throws Exception
     */
    public function anEnabledUploaderUserAccountExists() {
        $params = [
            'username' => 'testUser',
            'email' => 'msaperst+sstest@gmail.com',
            'password' => '12345',
            'role' => 'uploader'
        ];
        $_SESSION ['hash'] = "1d7505e7f434a7713e84ba399e937191";
        $this->user = User::withParams($params);
        unset($_SESSION['hash']);
        $this->user->create();
        $this->environment->getContext('ui\bootstrap\BaseFeatureContext')->setUser($this->user);
    }

    /**
     * @Given /^a disabled user account exists$/
     * @throws Exception
     */
    public function aDisabledUserAccountExists() {
        $params = [
            'username' => 'testUser',
            'email' => 'msaperst+sstest@gmail.com',
            'password' => '12345',
            'active' => '0'
        ];
        $_SESSION ['hash'] = "1d7505e7f434a7713e84ba399e937191";
        $this->user = User::withParams($params);
        unset($_SESSION['hash']);
        $this->user->create();
        $this->environment->getContext('ui\bootstrap\BaseFeatureContext')->setUser($this->user);
    }

    /**
     * @Given /^I am logged in with saved credentials$/
     */
    public function iAmLoggedInWithSavedCredentials() {
        $login = new Login($this->driver, $this->wait);
        $login->login($this->user->getUsername(), $this->user->getPassword(), true);
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::linkText($this->user->getUsername())));
        $this->driver->manage()->deleteCookieNamed('session');
        $this->driver->navigate()->refresh();
    }

    /**
     * @Given /^I am logged in with admin credentials$/
     */
    public function iAmLoggedInWithAdminCredentials() {
        $this->driver->manage()->deleteCookieNamed('hash');
        $cookie = new Cookie('hash', '1d7505e7f434a7713e84ba399e937191');
        $this->driver->manage()->addCookie($cookie);
        $this->driver->navigate()->refresh();
    }

    /**
     * @When /^I try to login to the site$/
     */
    public function iTryToLoginToTheSite() {
        $login = new Login($this->driver, $this->wait);
        $login->openLogin();
    }

    /**
     * @When I log in to the site
     */
    public function iLogInToTheSite() {
        $login = new Login($this->driver, $this->wait);
        $login->login($this->user->getUsername(), $this->user->getPassword(), false);
    }

    /**
     * @When /^I log in to the site by typing$/
     */
    public function iLogInToTheSiteByTyping() {
        $login = new Login($this->driver, $this->wait);
        $login->loginKeyboard($this->user->getUsername(), $this->user->getPassword(), false);
    }

    /**
     * @When /^I stay logged in to the site$/
     */
    public function iStayLoggedInToTheSite() {
        $login = new Login($this->driver, $this->wait);
        $login->login($this->user->getUsername(), $this->user->getPassword(), true);
    }

    /**
     * @When /^I log in to the site using credentials "([^"]*)" "([^"]*)"$/
     * @param $username
     * @param $password
     */
    public function iLogInToTheSiteUsingCredentials($username, $password) {
        $login = new Login($this->driver, $this->wait);
        $login->login($username, $password, false);
    }

    /**
     * @When /^I resubmit invalid login credentials$/
     */
    public function iResubmitInvalidLoginCredentials() {
        $this->driver->findElement(WebDriverBy::id('login-user'))->clear()->sendKeys('invalid-user');
        $this->driver->findElement(WebDriverBy::id('login-pass'))->clear()->sendKeys('invalid-password');
        $this->driver->findElement(WebDriverBy::id('login-submit'))->click();
    }

    /**
     * @When /^I logout$/
     */
    public function iLogout() {
        $login = new Login($this->driver, $this->wait);
        $login->logout();
    }

    /**
     * @When /^I request a reset key$/
     */
    public function iRequestAResetKey() {
        $login = new Login($this->driver, $this->wait);
        $login->requestResetKey($this->user->getEmail());
    }

    /**
     * @When /^I have a reset key$/
     */
    public function iHaveAResetKey() {
        $login = new Login($this->driver, $this->wait);
        $login->openResetPassword();
        $this->driver->findElement(WebDriverBy::id('forgot-password-prev-code'))->click();
    }

    /**
     * @When /^I submit email "([^"]*)" for reset$/
     */
    public function iSubmitEmailForReset($email) {
        $login = new Login($this->driver, $this->wait);
        $login->requestResetKey($email, false);
    }

    /**
     * @When /^I submit reset credentials$/
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function iSubmitInNewCredentials() {
        $this->submitResetPassword($this->user->getPassword());
    }

    /**
     * @When /^I reset my password to "([^"]*)" using the emailed key$/
     */
    public function iResetMyPasswordToUsingTheEmailedKey($password): void {
        $this->submitResetPassword((string) $password);
    }

    private function submitResetPassword(string $password): void {
        $login = new Login($this->driver, $this->wait);
        $emailText = CustomAsserts::getEmailText(
            $this->user->getEmail(),
            'noreply@saperstonestudios.com',
            'Reset Key For Saperstone Studios Account'
        );

        Assert::assertMatchesRegularExpression('/\\t([A-Za-z0-9]{8})\\s*$/', $emailText);
        preg_match('/\\t([A-Za-z0-9]{8})\\s*$/', $emailText, $matches);

        $login->requestResetPassword(
            $this->user->getEmail(),
            $matches[1],
            $password,
            $password
        );
    }

    /**
     * @When /^I submit "([^"]*)" "([^"]*)" "([^"]*)" "([^"]*)" reset credentials$/
     */
    public function iSubmitCredentials($email, $code, $password, $confirm) {
        $login = new Login($this->driver, $this->wait);
        $login->requestResetPassword($email, $code, $password, $confirm);
    }

    /**
     * @Then I see my user name displayed
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function iSeeMyUserNameDisplayed() {
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::linkText($this->user->getUsername())));
        Assert::assertTrue($this->driver->findElement(WebDriverBy::linkText($this->user->getUsername()))->isDisplayed());
    }

    /**
     * @Then /^I don't see my user name displayed$/
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function iDonTSeeMyUserNameDisplayed() {
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::id('login-menu-item')));
        Assert::assertEquals(0, sizeof($this->driver->findElements(WebDriverBy::linkText($this->user->getUsername()))));
    }

    /**
     * @Then /^I see an error message indicating my account has been disabled$/
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function iSeeAnErrorMessageIndicatingMyAccountHasBeenDisabled() {
        CustomAsserts::errorMessage($this->driver, 'Sorry, your account has been deactivated. Please contact our webmaster to get this resolved.');
    }

    /**
     * @Then /^I see an error message indicating my credentials aren't valid$/
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function iSeeAnErrorMessageIndicatingMyCredentialsArenTValid() {
        CustomAsserts::errorMessage($this->driver, 'Credentials do not match our records');
    }

    /**
     * @Then /^I see one login error message$/
     */
    public function iSeeOneLoginErrorMessage() {
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::className('alert-danger')));
        Assert::assertCount(1, $this->driver->findElements(WebDriverBy::cssSelector('#login-modal .alert-danger')));
    }

    /**
     * @Then /^I see an error message indicating all fields need to be filled in$/
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function iSeeAnErrorMessageIndicatingAllFieldsNeedToBeFilledIn() {
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::className('alert-danger')));
        Assert::assertStringEndsWith('can not be blank', $this->driver->findElement(WebDriverBy::className('alert-danger'))->getText());
    }

    /**
     * @Then /^I see an error message indicating invalid field values$/
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function iSeeAnErrorMessageIndicatingInvalidFieldValues() {
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::className('alert-danger')));
        Assert::assertStringEndsWith('is not valid', $this->driver->findElement(WebDriverBy::className('alert-danger'))->getText());
    }

    /**
     * @Then /^I see an error message indicating passwords do not match$/
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function iSeeAnErrorMessageIndicatingPasswordsDoNotMatch() {
        CustomAsserts::errorMessage($this->driver, 'Password and confirmation do not match');
    }

    /**
     * @Then /^I see the logon option to remember me$/
     */
    public function iSeeTheOptionToRememberMe() {
        Assert::assertTrue($this->driver->findElement(WebDriverBy::id('login-remember-span'))->isDisplayed());
    }

    /**
     * @Then /^I don't see the logon option to remember me$/
     */
    public function iDonTSeeTheOptionToRememberMe() {
        Assert::assertFalse($this->driver->findElement(WebDriverBy::id('login-remember-span'))->isDisplayed());
    }

    /**
     * @Then /^I see a cookie with my credentials$/
     * @throws NoSuchCookieException
     */
    public function iSeeACookieWithMyCredentials() {
        $remember = $this->driver->manage()->getCookieNamed('remember_me');
        Assert::assertNotNull($remember);
        Assert::assertMatchesRegularExpression('/^[a-f0-9]{32}:[a-f0-9]{64}$/', rawurldecode($remember->getValue()));
        foreach ($this->driver->manage()->getCookies() as $cookie) {
            Assert::assertNotEquals('hash', $cookie->getName());
            Assert::assertNotEquals('usr', $cookie->getName());
        }
    }

    /**
     * @Then /^I don't see a cookie with my credentials$/
     */
    public function iDonTSeeACookieWithMyCredentials() {
        $cookies = $this->driver->manage()->getCookies();
        foreach ($cookies as $cookie) {
            Assert::assertNotEquals('hash', $cookie->getName());
            Assert::assertNotEquals('usr', $cookie->getName());
            Assert::assertNotEquals('remember_me', $cookie->getName());
        }
    }

    /**
     * @Then /^I can enter in new credentials$/
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function iCanEnterInNewCredentials() {
        $this->wait->until(WebDriverExpectedCondition::visibilityOf($this->driver->findElement(WebDriverBy::id('forgot-password-reset-password'))));
        Assert::assertTrue($this->driver->findElement(WebDriverBy::id('forgot-password-code'))->isDisplayed());
        Assert::assertTrue($this->driver->findElement(WebDriverBy::id('forgot-password-new-password'))->isDisplayed());
        Assert::assertTrue($this->driver->findElement(WebDriverBy::id('forgot-password-new-password-confirm'))->isDisplayed());
        Assert::assertTrue($this->driver->findElement(WebDriverBy::id('forgot-password-remember-span'))->isDisplayed());
    }

    /**
     * @Then /^I see that there is no reset option to remember me$/
     */
    public function iSeeThatThereIsNoResetOptionToRememberMe() {
        Assert::assertFalse($this->driver->findElement(WebDriverBy::id('forgot-password-remember-span'))->isDisplayed());
    }

    /**
     * @Then /^I receive an email with my reset key$/
     * @throws ExceptionAlias
     */
    public function iReceiveAnEmailWithMyResetKey() {
        CustomAsserts::assertEmailMatches($this->user->getEmail(), 'noreply@saperstonestudios.com', 'Reset Key For Saperstone Studios Account',
            "You requested a reset key for your saperstone studios account. Enter the key below to reset your password. If you did not request this key, disregard this message.

\t%s",
            '<html><body>You requested a reset key for your saperstone studios account. Enter the key below to reset your password. If you did not request this key, disregard this message.<br/><br/>&nbsp;&nbsp;&nbsp;&nbsp;%s</body></html>');
    }
}
