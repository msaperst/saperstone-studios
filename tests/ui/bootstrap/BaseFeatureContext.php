<?php

namespace ui\bootstrap;

use Behat\Behat\Context\Context;
use Behat\Behat\Hook\Scope\AfterScenarioScope;
use Behat\Behat\Hook\Scope\BeforeStepScope;
use Behat\Testwork\Tester\Result\TestResult;
use Exception;
use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Cookie;
use Facebook\WebDriver\Firefox\FirefoxOptions;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\Remote\WebDriverCapabilityType;
use Facebook\WebDriver\WebDriverDimension;
use Facebook\WebDriver\WebDriverBy;
use Sql;
use User;

require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'autoloader.php';

/**
 * Defines application behat from the specific context.
 */
class BaseFeatureContext implements Context {

    const string reportDir = __DIR__ . '/../../../reports/behat/';
    const string downloadDir = __DIR__ . '/../../../tmp/behat-downloads/';
    /**
     * @var RemoteWebDriver
     */
    private RemoteWebDriver $driver;
    private string $baseUrl;
    /**
     * @var User
     */
    private User $user;
    private bool $deleteUser = true;

    public function getDriver(): RemoteWebDriver {
        return $this->driver;
    }

    public function getUser(): User {
        return $this->user;
    }

    public function getBaseUrl(): string {
        return $this->baseUrl;
    }

    public function getDownloadDirectory(): string {
        return realpath(self::downloadDir) ?: self::downloadDir;
    }

    public function setUser(User $user): void {
        $this->user = $user;
    }

    public function dontDeleteUser(): void {
        $this->deleteUser = false;
    }

    /**
     * @BeforeSuite
     */
    public static function setupTestReport(): void {
        $directories = [
            BaseFeatureContext::reportDir . 'screenshots',
            BaseFeatureContext::downloadDir,
        ];
        foreach ($directories as $directory) {
            if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
                throw new \RuntimeException("Unable to create Behat directory: $directory");
            }
        }
    }

    /**
     * @BeforeScenario
     * @throws Exception
     */
    public function setupUser(): void {
        // Each scenario must start with an empty mailbox so email assertions
        // cannot match messages left behind by earlier scenarios.
        \CustomAsserts::clearAllEmails();

        // setup our webdriver instance
        $host = 'http://127.0.0.1:4444';
        $headless = filter_var(getenv('HEADLESS'), FILTER_VALIDATE_BOOLEAN);
        if (getenv('BROWSER') == 'firefox') {
            $desiredCapabilities = DesiredCapabilities::firefox();
            $firefoxOptions = new FirefoxOptions();
            if ($headless) {
                $firefoxOptions->addArguments(['-headless']);
            }
            $firefoxOptions->setPreference('browser.download.folderList', 2);
            $firefoxOptions->setPreference('browser.download.dir', $this->getDownloadDirectory());
            $firefoxOptions->setPreference('browser.download.useDownloadDir', true);
            $firefoxOptions->setPreference(
                'browser.helperApps.neverAsk.saveToDisk',
                'application/zip,application/x-zip-compressed,application/octet-stream'
            );
            $desiredCapabilities->setCapability(FirefoxOptions::CAPABILITY, $firefoxOptions);
        } else {
            $desiredCapabilities = DesiredCapabilities::chrome();
            $chromeOptions = new ChromeOptions();
            if ($headless) {
                $chromeOptions->addArguments(['-headless']);
            }
            $chromeOptions->setExperimentalOption('prefs', [
                'download.default_directory' => $this->getDownloadDirectory(),
                'download.prompt_for_download' => false,
                'download.directory_upgrade' => true,
            ]);
            $desiredCapabilities->setCapability(ChromeOptions::CAPABILITY, $chromeOptions);
            $desiredCapabilities->setCapability('goog:loggingPrefs', ['browser' => 'ALL']);
        }
        if (getenv('PROXY') != NULL) {
            $desiredCapabilities->setCapability(WebDriverCapabilityType::PROXY, ['proxyType' => 'MANUAL', 'httpProxy' => getenv('PROXY'), 'ftpProxy' => NULL, 'sslProxy' => NULL, 'noProxy' => NULL]);
        }

        $this->driver = RemoteWebDriver::create($host, $desiredCapabilities);
        // Keep desktop user workflows on a stable viewport across Chrome versions.
        // The browser default is only 780x437, which changes album grid columns
        // and causes sticky navigation to overlap thumbnail interactions.
        $this->driver->manage()->window()->setSize(new WebDriverDimension(1440, 900));
        $this->baseUrl = 'http://' . getenv('APP_URL') . ':' . getenv('HTTP_PORT') . '/';
        $this->user = new User();

        // setup some basic cookies in the browser
        $this->driver->get($this->baseUrl);
        $cookie = new Cookie('CookiePreferences', '["preferences","analytics","social"]');
        $this->driver->manage()->addCookie($cookie);
        $this->driver->navigate()->refresh();

        // setup a basic user
        $params = [
            'username' => 'testUser',
            'firstName' => 'test',
            'lastName' => 'user',
            'email' => 'msaperst+sstest@gmail.com',
            'password' => '12345'
        ];
        $this->user = User::withParams($params);
    }

    /**
     * @BeforeStep
     */
    public function observeBrowserInput(BeforeStepScope $scope): void {
        // Diagnostic A/B only: compare browser workflows with and without
        // the test-only event observer. Failure probes remain enabled.
        if (!isset($this->driver) || getenv('BEHAT_INPUT_TRACE') === '0') {
            return;
        }
        try {
            $this->driver->executeScript(
                file_get_contents(dirname(__DIR__) . '/diagnostics/input-trace.js'),
                [$scope->getStep()->getLine()]
            );
        } catch (\Throwable $exception) {
            error_log('Browser input observer unavailable: ' . $exception->getMessage());
        }
    }

    /**
     * Test native input delivery on the *failed page* before navigating away.
     * The existing isolated-data-document probe cannot detect page-specific
     * interception or input dispatch failures that navigation clears.
     */
    private function probeCurrentPageInput(): array {
        $result = [];
        try {
            $this->driver->executeScript(<<<'JS'
                const wrapper = document.createElement('div');
                wrapper.id = '__behat-input-probe';
                wrapper.style.cssText = 'position:fixed;top:100px;left:20px;z-index:2147483647;' +
                    'background:white;padding:4px;';
                const button = document.createElement('button');
                button.type = 'button';
                button.id = '__behat-input-probe-click';
                button.textContent = 'Probe';
                const input = document.createElement('input');
                input.id = '__behat-input-probe-keys';
                input.type = 'text';
                input.setAttribute('aria-label', 'Test-only input probe');
                wrapper.append(button, input);
                document.body.append(wrapper);
                window.__behatProbeClicks = 0;
                button.addEventListener('click', () => window.__behatProbeClicks++);
                JS);
            $this->driver->findElement(WebDriverBy::id('__behat-input-probe-click'))->click();
            $result['clickDelivered'] = $this->driver->executeScript(
                'return window.__behatProbeClicks === 1;'
            );
            $input = $this->driver->findElement(WebDriverBy::id('__behat-input-probe-keys'));
            $input->sendKeys('webdriver-probe');
            $result['keysDelivered'] = $input->getAttribute('value') === 'webdriver-probe';
            $result['traceEvents'] = $this->driver->executeScript(
                'return window.__behatInputTrace ? window.__behatInputTrace.events.slice(-8)' .
                '.map(event => ({type:event.type,trusted:event.trusted,target:event.target})) : null;'
            );
        } catch (\Throwable $exception) {
            $result['error'] = get_class($exception);
        } finally {
            try {
                $this->driver->executeScript(
                    "document.getElementById('__behat-input-probe')?.remove();" .
                    "delete window.__behatProbeClicks;"
                );
            } catch (\Throwable $exception) {
                $result['cleanupError'] = get_class($exception);
            }
        }
        return $result;
    }

    /**
     * On failure, exercise real WebDriver input on an isolated document after
     * capturing application state. No retries or changes to the test result.
     */
    private function probeBrowserInput(): array {
        $result = [];
        try {
            $html = '<!doctype html><title>WebDriver input probe</title>'
                . '<button id="probe-button">Probe</button><input id="probe-input">'
                . '<script>window.probeClicks = 0; document.getElementById("probe-button")'
                . '.addEventListener("click", () => window.probeClicks++);</script>';
            $this->driver->get('data:text/html;charset=utf-8,' . rawurlencode($html));
            $this->driver->findElement(WebDriverBy::id('probe-button'))->click();
            $result['clickDelivered'] = $this->driver->executeScript('return window.probeClicks === 1;');
            $input = $this->driver->findElement(WebDriverBy::id('probe-input'));
            $input->sendKeys('webdriver-probe');
            $result['keysDelivered'] = $input->getAttribute('value') === 'webdriver-probe';
        } catch (\Throwable $exception) {
            $result['error'] = get_class($exception);
        }
        return $result;
    }

    /**
     * @AfterScenario
     * @param AfterScenarioScope $scope
     * @throws Exception
     */
    public function cleanup(AfterScenarioScope $scope): void {
        if (isset($this->driver) && $scope->getTestResult()->getResultCode() !== TestResult::PASSED) {
            $scenarioName = $scope->getFeature()->getTitle() . ' : ' . $scope->getScenario()->getTitle() . ' : ' . $scope->getScenario()->getLine();
            $safeScenarioName = preg_replace('/[^A-Za-z0-9._-]+/', '-', $scenarioName);
            try {
                $this->driver->takeScreenshot(BaseFeatureContext::reportDir . 'screenshots' . DIRECTORY_SEPARATOR . $safeScenarioName . '.png');
            } catch (\Throwable $exception) {
                error_log('Browser screenshot unavailable: ' . $exception->getMessage());
            }
            try {
                $logs = $this->driver->manage()->getLog('browser');
                file_put_contents(
                    BaseFeatureContext::reportDir . 'screenshots' . DIRECTORY_SEPARATOR . $safeScenarioName . '.json',
                    json_encode($logs, JSON_PRETTY_PRINT)
                );
            } catch (\Throwable $exception) {
                error_log('Browser console unavailable: ' . $exception->getMessage());
            }

            // Capture enough browser state to distinguish a missing event binding,
            // an unfinished metadata request, and a server/AJAX failure. Screenshots
            // alone show only the final page, not why a click had no effect.
            try {
                $diagnostic = $this->driver->executeScript(<<<'JS'
                    return (function () {
                        var jq = window.jQuery;
                        function inspect(selector) {
                            var element = document.querySelector(selector);
                            if (!element) {
                                return {exists: false};
                            }
                            var style = window.getComputedStyle(element);
                            var events = jq && typeof jq._data === 'function'
                                ? jq._data(element, 'events') || {} : {};
                            var rect = element.getBoundingClientRect();
                            var center = document.elementFromPoint(
                                rect.left + rect.width / 2, rect.top + rect.height / 2
                            );
                            return {
                                exists: true,
                                visible: style.display !== 'none' && style.visibility !== 'hidden'
                                    && element.getClientRects().length > 0,
                                disabled: !!element.disabled,
                                classes: String(element.className || ''),
                                opacity: style.opacity,
                                pointerEvents: style.pointerEvents,
                                hovered: element.matches(':hover'),
                                dataLoaded: element.getAttribute('data-loaded'),
                                centerHit: center ? center.tagName.toLowerCase() + '.' +
                                    String(center.className || '').replace(/\s+/g, '.') : null,
                                listeners: Object.keys(events),
                                clickListenerCount: events.click ? events.click.length : 0
                            };
                        }
                        // Named DOM elements can also appear as window.album.
                        var album = window.album && Array.isArray(window.album.images) ? window.album : null;
                        return {
                            url: window.location.pathname + window.location.search + window.location.hash,
                            readyState: document.readyState,
                            visibilityState: document.visibilityState,
                            userAgent: navigator.userAgent,
                            hasFocus: document.hasFocus(),
                            viewport: {width: window.innerWidth, height: window.innerHeight},
                            activeElement: document.activeElement ? {
                                tag: document.activeElement.tagName,
                                id: document.activeElement.id || null
                            } : null,
                            inputTrace: window.__behatInputTrace || null,
                            jqueryActiveRequests: jq ? jq.active : null,
                            favoriteClickEvents: window.__behatFavoriteClickEvents || [],
                            album: album ? {
                                initialized: album.initialized,
                                loading: album.loading,
                                loadFailed: album.loadFailed,
                                imagesLoaded: album.images.length,
                                totalImages: album.totalImages,
                                currentImageId: album.currentImageId,
                                pendingImageId: album.pendingImageId,
                                showFavoritesOnly: album.showFavoritesOnly,
                                pendingAdvance: album.pendingAdvance,
                                pendingWrapPrevious: album.pendingWrapPrevious,
                                nearLoadTrigger: typeof album.isNearLoadTrigger === 'function'
                                    ? album.isNearLoadTrigger() : null
                            } : null,
                            cardCount: document.querySelectorAll('#album-grid .album-card').length,
                            viewerImageId: document.querySelector('#album-viewer-overlay')
                                ? document.querySelector('#album-viewer-overlay').getAttribute('image-id') : null,
                            ui: {
                                viewer: inspect('#album-viewer-overlay'),
                                viewerClose: inspect('#album-viewer-close'),
                                viewerNext: inspect('#album-next-btn'),
                                viewerPrevious: inspect('#album-prev-btn'),
                                viewerFavoriteSet: inspect('#set-favorite-image-btn'),
                                viewerFavoriteUnset: inspect('#unset-favorite-image-btn'),
                                firstCard: inspect('#album-grid .album-card'),
                                firstCardMedia: inspect('#album-grid .album-card .album-card-media'),
                                firstCardOverlay: inspect('#album-grid .album-card .album-card-overlay'),
                                firstCardActions: inspect('#album-grid .album-card .album-card-actions'),
                                imageSubmit: inspect('#submit-image-btn'),
                                imageDownload: inspect('#downloadable-image-btn'),
                                notifySubmit: inspect('#notify-submit'),
                                favoriteButton: inspect('#favorite-btn'),
                                downloadAllButton: inspect('#downloadable-all-btn'),
                                downloadFavoritesButton: inspect('#downloadable-favorites-btn'),
                                submitFavoritesButton: inspect('#submit-favorites-btn'),
                                albumGrid: inspect('#album-grid'),
                                newAlbumButton: inspect('.add-album-btn'),
                                editAlbumButton: inspect('.edit-album-btn'),
                                submitModal: inspect('#submit'),
                                bootstrapDialog: inspect('.bootstrap-dialog')
                            },
                            ajaxResources: window.performance.getEntriesByType('resource')
                                .filter(function (entry) {
                                    return entry.name.indexOf('/api/') !== -1;
                                })
                                .slice(-20)
                                .map(function (entry) {
                                    return {
                                        path: new URL(entry.name).pathname,
                                        status: entry.responseStatus || null,
                                        duration: Math.round(entry.duration)
                                    };
                                })
                        };
                    })();
                    JS);
                file_put_contents(
                    BaseFeatureContext::reportDir . 'screenshots' . DIRECTORY_SEPARATOR . $safeScenarioName . '.state.json',
                    json_encode($diagnostic, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
                );
            } catch (\Throwable $exception) {
                error_log('Browser state unavailable: ' . $exception->getMessage());
            }
            $inputProbes = [
                'failedPage' => $this->probeCurrentPageInput(),
                'freshDocument' => $this->probeBrowserInput()
            ];
            file_put_contents(
                BaseFeatureContext::reportDir . 'screenshots' . DIRECTORY_SEPARATOR . $safeScenarioName . '.input-probe.json',
                json_encode($inputProbes, JSON_PRETTY_PRINT)
            );
        }
        if (isset($this->driver)) {
            $this->driver->quit();
        }
        // if we created a new user
        if (isset($this->user) && $this->user->getId() != '' && $this->deleteUser) {
            $_SESSION ['hash'] = "1d7505e7f434a7713e84ba399e937191";
            $this->user->delete();
            unset($_SESSION ['hash']);
            $sql = new Sql();
            //$sql->executeStatement("DELETE FROM users WHERE usr = 'testUser';");
            $count = $sql->getRow("SELECT MAX(`id`) AS `count` FROM `users`;")['count'];
            $count++;
            $sql->executeStatement("ALTER TABLE `users` AUTO_INCREMENT = $count;");
            $sql->disconnect();
        }
    }

}
