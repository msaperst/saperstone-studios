<?php

namespace ui\models;

use Exception;
use Facebook\WebDriver\Exception\NoSuchElementException;
use Facebook\WebDriver\Exception\TimeoutException;
use Facebook\WebDriver\Interactions\WebDriverActions;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\Remote\RemoteWebElement;
use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverElement;
use Facebook\WebDriver\WebDriverExpectedCondition;
use Facebook\WebDriver\WebDriverKeys;
use Facebook\WebDriver\WebDriverWait;


class Album {
    /**
     * @var RemoteWebDriver
     */
    private $driver;
    /**
     * @var WebDriverWait
     */
    private $wait;
    public function __construct($driver, $wait) {
        $this->driver = $driver;
        $this->wait = $wait;
    }

    /**
     * @param $code
     * @param $save
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function search($code, $save) {
        $this->openFinder();
        if ($save) {
            $this->driver->findElement(WebDriverBy::id('find-album-add'))->click();
        }

        $input = $this->finderInput();
        $input->clear();
        $input->sendKeys($code);
        $this->waitForFinderCode((string) $code);

        $submit = WebDriverBy::cssSelector('.bootstrap-dialog.modal.in button.btn-success');
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($submit));
        $this->driver->findElement($submit)->click();
        $this->waitForFinderSubmission();
    }

    /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function openFinder() {
        $information = WebDriverBy::linkText('Information');
        $findAlbum = WebDriverBy::linkText('Find Album');
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($information));
        $this->driver->findElement($information)->click();
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($findAlbum));
        $this->driver->findElement($findAlbum)->click();
        $this->waitForFinder();
    }

    /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function waitForFinder() {
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::id('find-album-code')));
        $this->wait->until(WebDriverExpectedCondition::visibilityOf($this->driver->findElement(WebDriverBy::id('find-album-code'))));

    }

    /**
     * @param $code
     * @param $save
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function searchKeyboard($code, $save) {
        $this->openFinder();
        if ($save) {
            $this->driver->findElement(WebDriverBy::id('find-album-add'))->click();
        }

        $input = $this->finderInput();
        $input->clear();
        $input->sendKeys($code);
        $this->waitForFinderCode((string) $code);
        $input->sendKeys(WebDriverKeys::ENTER);
        $this->waitForFinderSubmission();
    }

    private function finderInput(): WebDriverElement {
        $selector = WebDriverBy::cssSelector('.bootstrap-dialog.modal.in #find-album-code');
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($selector));
        return $this->driver->findElement($selector);
    }

    private function waitForFinderCode(string $code): void {
        $this->wait->until(function () use ($code) {
            return (string) $this->finderInput()->getAttribute('value') === $code;
        });
    }

    /**
     * @param $code
     */
    private function waitForFinderSubmission(): void {
        $this->wait->until(function () {
            return strpos($this->driver->getCurrentUrl(), '/user/album.php?album=') !== false
                || strpos($this->driver->getCurrentUrl(), '/user/collection.php?collection=') !== false
                || count($this->driver->findElements(WebDriverBy::cssSelector('.bootstrap-dialog .alert-danger'))) > 0;
        });
    }

    public function add($code) {
        $this->driver->findElement(WebDriverBy::id('album-code'))->sendKeys($code);
        $this->driver->findElement(WebDriverBy::id('album-code-add'))->click();
    }

    /**
     * @param $code
     */
    public function addKeyboard($code) {
        $this->driver->findElement(WebDriverBy::id('album-code'))->sendKeys($code)->sendKeys(WebDriverKeys::ENTER);
    }

    /**
     * Uploads a file through the real album upload control.
     *
     * WebDriver sends the absolute path directly to the file input, avoiding
     * the native operating-system file chooser while still exercising the
     * browser upload workflow.
     *
     * @param string $filePath
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function uploadImage(string $filePath): void {
        $this->wait->until(
            WebDriverExpectedCondition::presenceOfElementLocated(
                WebDriverBy::cssSelector('#add-images-button input[type="file"]')
            )
        );
        $this->driver
            ->findElement(WebDriverBy::cssSelector('#add-images-button input[type="file"]'))
            ->sendKeys($filePath);

        // File selection starts an asynchronous upload. The production upload
        // workflow disables the dialog while the queue is active and only
        // re-enables it from afterUploadAll, so synchronize on that lifecycle
        // instead of racing the next browser step against the request.
        $closeButton = WebDriverBy::xpath(
            "//div[contains(@class, 'bootstrap-dialog')]//button[normalize-space(.)='Close']"
        );
        $this->wait->until(function () use ($closeButton) {
            $buttons = $this->driver->findElements($closeButton);
            return !empty($buttons) && !$buttons[count($buttons) - 1]->isEnabled();
        });
        $this->wait->until(function () use ($closeButton) {
            $buttons = $this->driver->findElements($closeButton);
            return !empty($buttons) && $buttons[count($buttons) - 1]->isEnabled();
        });
    }

    /**
     * @param $imgNum
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function openSlideShow($imgNum) {
        // The card's overlay is the click target, including before hover.
        // Click the loaded card through WebDriver: its overlay is a descendant,
        // so the real pointer click reaches the overlay handler without trying
        // to click the media button underneath it.
        $this->getImageCard($imgNum)->click();
        $this->wait->until(
            WebDriverExpectedCondition::visibilityOf(
                $this->driver->findElement(WebDriverBy::id('album-viewer-overlay'))
            )
        );
        $this->waitForActiveImage($imgNum);
    }

    /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function openFavorites() {
        $this->driver->findElement(WebDriverBy::id('favorite-btn'))->click();
        $this->wait->until(WebDriverExpectedCondition::visibilityOf($this->driver->findElement(WebDriverBy::id('favorites'))));
    }

    /**
     * @param $rows
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function waitForImagesToLoad($rows) {
        $imageCount = (int) $rows * 4;
        $this->wait->until(function () use ($imageCount) {
            if (count($this->driver->findElements(WebDriverBy::cssSelector('#album-grid .album-card'))) >= $imageCount) {
                return true;
            }

            $this->driver->executeScript("window.scrollTo(0, document.body.scrollHeight); window.dispatchEvent(new Event('scroll'));");
            return false;
        });
    }

    /**
     * @param $imgNum
     * @return WebDriverElement
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function hoverOverImage($imgNum): WebDriverElement {
        $this->getImageCard($imgNum);
        $selector = WebDriverBy::cssSelector($this->getImageCardSelector($imgNum));
        // Loading later metadata pages can shift the grid after the first
        // pointer move. Reposition the pointer as part of the wait instead of
        // assuming hover remains active through the layout change.
        return $this->wait->until(function () use ($selector) {
            $card = $this->driver->findElement($selector);
            (new WebDriverActions($this->driver))->moveToElement($card)->perform();
            $visible = (bool)$this->driver->executeScript(<<<'JS'
                var card = arguments[0];
                var overlay = card.querySelector('.album-card-overlay');
                return overlay && card.matches(':hover')
                    && Number.parseFloat(getComputedStyle(overlay).opacity) > 0.95;
                JS, [$card]);
            return $visible ? $card : null;
        });
    }

    /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function advanceToNextImage() {
        $current = $this->getActiveImageId();
        $this->driver->findElement(WebDriverBy::id('album-next-btn'))->click();
        $this->waitForActiveImageId($this->getAdjacentImageId($current, 1));
    }

    /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function advanceToPreviousImage() {
        $current = $this->getActiveImageId();
        $this->driver->findElement(WebDriverBy::id('album-prev-btn'))->click();
        $this->waitForActiveImageId($this->getAdjacentImageId($current, -1));
    }

    /**
     * @param $img
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function advanceToImage($img) {
        $this->openSlideShow($img);
    }

    /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function favoriteImage() {
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::id('set-favorite-image-btn')));
        $this->driver->findElement(WebDriverBy::id('set-favorite-image-btn'))->click();
    }

    /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function unFavoriteImage() {
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::id('unset-favorite-image-btn')));
        $this->driver->findElement(WebDriverBy::id('unset-favorite-image-btn'))->click();
    }

    public function viewFavorites() {
        // The toolbar can appear before the asynchronous album instance is
        // initialized. Clicking then is ignored by toggleFavorites().
        $this->waitForAlbumInitialization();
        $favoriteButton = WebDriverBy::id('favorite-btn');
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($favoriteButton));

        // Observe native click delivery without triggering or changing the
        // application event handler. The failure artifact can then distinguish
        // a missed browser click from an album-filtering failure.
        $this->driver->executeScript(<<<'JS'
            window.__behatFavoriteClickEvents = [];
            document.getElementById('favorite-btn').addEventListener('click', function (event) {
                window.__behatFavoriteClickEvents.push({
                    target: event.target.tagName,
                    initialized: !!window.album && window.album.initialized,
                    filterBeforeClick: !!window.album && window.album.showFavoritesOnly
                });
            }, {capture: true});
            JS);
        $this->driver->findElement($favoriteButton)->click();

        // The filter must activate from the browser click before we wait for
        // its asynchronous metadata pages. Keep both assertions independent.
        $this->wait->until(function () {
            return (bool)$this->driver->executeScript(
                'return !!window.album && window.album.showFavoritesOnly;'
            );
        });
        $this->wait->until(function () {
            return (bool)$this->driver->executeScript(
                'return !!window.album && !window.album.loading ' .
                '&& window.album.images.length >= window.album.totalImages;'
            );
        });
    }

    /**
     * @param $image
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function removeFavorite($image) {
        $selector = "#album-grid .album-card[data-image-id='" . ($image - 1) . "']";
        // Favorited cards move as the grid is filtered. Wait for their
        // lazy-loaded media and hover overlay before clicking the action.
        $this->hoverOverImage($image);
        $buttonSelector = WebDriverBy::cssSelector(
            $selector . " .album-card-action[data-action='favorite']"
        );
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($buttonSelector));
        $this->driver->findElement($buttonSelector)->click();
        $this->wait->until(function () use ($selector) {
            $cards = $this->driver->findElements(WebDriverBy::cssSelector($selector));
            return empty($cards) || !$cards[0]->isDisplayed() || $cards[0]->getAttribute('data-favorite') === '0';
        });
    }

    /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function downloadFavorites() {
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::id('downloadable-favorites-btn')));
        $this->driver->findElement(WebDriverBy::id('downloadable-favorites-btn'))->click();
    }

    /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function shareFavorites() {
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::id('shareable-favorites-btn')));
        $this->driver->findElement(WebDriverBy::id('shareable-favorites-btn'))->click();
    }

    /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function submitFavorites() {
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::id('submit-favorites-btn')));
        $this->driver->findElement(WebDriverBy::id('submit-favorites-btn'))->click();
    }

    /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function confirmDownload() {
        $terms = WebDriverBy::id('album-download-terms');
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($terms));
        $checkbox = $this->driver->findElement($terms);
        if (!$checkbox->isSelected()) {
            $checkbox->click();
        }
        $button = WebDriverBy::cssSelector('.bootstrap-dialog.modal.in .btn-success');
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($button));
        $this->driver->findElement($button)->click();
    }

    /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function confirmSubmission() {
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::id('submit-send')));
        $this->driver->findElement(WebDriverBy::id('submit-send'))->click();
    }

    /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function shareAll() {
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::id('shareable-all-btn')));
        $this->driver->findElement(WebDriverBy::id('shareable-all-btn'))->click();
    }

    /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function downloadAll() {
        $this->waitForAlbumInitialization();
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::id('downloadable-all-btn')));
        $this->driver->findElement(WebDriverBy::id('downloadable-all-btn'))->click();
    }

        /**
     * @return WebDriverElement
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function getSlideShowImage(): WebDriverElement {
        $this->wait->until(
            WebDriverExpectedCondition::visibilityOfElementLocated(WebDriverBy::id('album-viewer-overlay'))
        );
        $imageId = $this->getActiveImageId();
        return $this->driver->findElement(
            WebDriverBy::cssSelector("#album-grid .album-card[data-image-id='$imageId']")
        );
    }

                                        /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function downloadImage() {
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::id('downloadable-image-btn')));
        $img = $this->getSlideShowImage();
        $this->wait->until(WebDriverExpectedCondition::visibilityOf($img));
        $this->driver->findElement(WebDriverBy::id('downloadable-image-btn'))->click();
    }

    /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function shareImage() {
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::id('shareable-image-btn')));
        $this->driver->findElement(WebDriverBy::id('shareable-image-btn'))->click();
    }

    /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function submitImage() {
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::id('submit-image-btn')));
        $img = $this->getSlideShowImage();
        $this->wait->until(WebDriverExpectedCondition::visibilityOf($img));
        $this->driver->findElement(WebDriverBy::id('submit-image-btn'))->click();
    }

    /**
     * @param $albumId
     * @return RemoteWebElement
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function getAlbumRow($albumId): RemoteWebElement {
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::cssSelector("tr[album-id='$albumId']")));
        return $this->driver->findElement(WebDriverBy::cssSelector("tr[album-id='$albumId']"));
    }

    /**
     * @param $user
     * @throws NoSuchElementException
     * @throws TimeoutException
     * @throws Exception
     */
    public function giveUserAlbumAccess(string $userId, string $username): void {
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::cssSelector('#albumDiv #user-search')));
        $this->driver->findElement(WebDriverBy::cssSelector('#albumDiv #user-search'))->clear()->sendKeys($username);
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::cssSelector('.search-results')));
        $resultSelector = WebDriverBy::cssSelector(
            "#albumDiv .search-results a[user-id='$userId']"
        );
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($resultSelector));
        $this->driver->findElement($resultSelector)->click();
        $this->wait->until(function () use ($userId) {
            $matches = $this->driver->findElements(
                WebDriverBy::cssSelector("#album-users span[user-id='$userId']")
            );
            return count($matches) === 1;
        });
    }

    /**
     * @param $user
     * @throws NoSuchElementException
     * @throws TimeoutException
     * @throws Exception
     */
    public function giveUserDownloadAccess(string $userId, string $username): void {
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::cssSelector('#downloadDiv #user-search')));
        $this->driver->findElement(WebDriverBy::cssSelector('#downloadDiv #user-search'))->clear()->sendKeys($username);
        $resultSelector = WebDriverBy::cssSelector(
            "#downloadDiv .search-results a[user-id='$userId']"
        );
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($resultSelector));
        $this->driver->findElement($resultSelector)->click();
        $this->wait->until(function () use ($userId) {
            return count($this->driver->findElements(
                WebDriverBy::cssSelector("#download-users span[user-id='$userId']")
            )) === 1;
        });
    }

    /**
     * Attempts to find a user in the download-access search without assuming
     * that the user is eligible to be granted access.
     *
     * @param $user
     * @throws NoSuchElementException
     * @throws TimeoutException
     * @throws Exception
     */
    public function tryToGiveUserDownloadAccess(string $username): void {
        $search = WebDriverBy::cssSelector('#downloadDiv #user-search');
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($search));
        $this->driver->findElement($search)->clear()->sendKeys($username);
        $this->wait->until(
            WebDriverExpectedCondition::presenceOfElementLocated(
                WebDriverBy::cssSelector('#downloadDiv .search-results')
            )
        );
    }

    /**
     * @param $user
     * @throws NoSuchElementException
     * @throws TimeoutException
     * @throws Exception
     */
    public function giveUserShareAccess(string $userId, string $username): void {
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::cssSelector('#shareDiv #user-search')));
        $this->driver->findElement(WebDriverBy::cssSelector('#shareDiv #user-search'))->clear()->sendKeys($username);
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::cssSelector('.search-results')));
        $results = $this->driver->findElements(WebDriverBy::cssSelector('.search-results a'));
        foreach ($results as $result) {
            if ($result->getAttribute('user-id') === $userId) {
                $result->click();
            }
        }
    }

    /**
     * @param $user
     * @throws NoSuchElementException
     * @throws TimeoutException
     * @throws Exception
     */
    public function removeUserAlbumAccess(string $userId): void {
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::id('user-search')));
        $accessors = $this->getAlbumAccessors();
        foreach ($accessors as $accessor) {
            if ($accessor->getAttribute('user-id') === $userId) {
                $action = new WebDriverActions($this->driver);
                $action->moveToElement($accessor, intval($accessor->getSize()->getWidth() * 0.5 - 5))->click()->perform();
            }
        }
    }

    /**
     * @return RemoteWebElement[]
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function getAlbumAccessors(): array {
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::id('album-users')));
        $albumUsers = $this->driver->findElement(WebDriverBy::id('album-users'));
        return $albumUsers->findElements(WebDriverBy::tagName('span'));
    }

    /**
     * @param $user
     * @throws NoSuchElementException
     * @throws TimeoutException
     * @throws Exception
     */
    public function removeUserDownloadAccess(string $userId): void {
        $selector = WebDriverBy::cssSelector("#download-users span[user-id='$userId']");
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($selector));
        $downloader = $this->driver->findElement($selector);
        $action = new WebDriverActions($this->driver);
        $action->moveToElement($downloader, intval($downloader->getSize()->getWidth() * 0.5 - 5))->click()->perform();
        $this->wait->until(function () use ($selector) {
            return count($this->driver->findElements($selector)) === 0;
        });
    }

    /**
     * @return RemoteWebElement[]
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function getAlbumDownloaders(): array {
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::id('album-users')));
        $albumUsers = $this->driver->findElement(WebDriverBy::id('download-users'));
        return $albumUsers->findElements(WebDriverBy::tagName('span'));
    }

    /**
     * @param $user
     * @throws NoSuchElementException
     * @throws TimeoutException
     * @throws Exception
     */
    public function removeUserShareAccess(string $userId): void {
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable(WebDriverBy::id('user-search')));
        $sharers = $this->getAlbumSharers();
        foreach ($sharers as $sharer) {
            if ($sharer->getAttribute('user-id') === $userId) {
                $action = new WebDriverActions($this->driver);
                $action->moveToElement($sharer, intval($sharer->getSize()->getWidth() * 0.5 - 5))->click()->perform();
            }
        }
    }

    /**
     * @return RemoteWebElement[]
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function getAlbumSharers(): array {
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated(WebDriverBy::id('album-users')));
        $albumUsers = $this->driver->findElement(WebDriverBy::id('share-users'));
        return $albumUsers->findElements(WebDriverBy::tagName('span'));
    }

    /**
     * @throws NoSuchElementException
     * @throws TimeoutException
     */
    public function closeSlideShow() {
        $overlay = $this->driver->findElement(WebDriverBy::id('album-viewer-overlay'));
        $this->driver->findElement(WebDriverBy::id('album-viewer-close'))->click();
        $this->wait->until(WebDriverExpectedCondition::not(WebDriverExpectedCondition::visibilityOf($overlay)));
    }

    private function waitForAlbumInitialization(): void {
        $this->wait->until(function () {
            return (bool)$this->driver->executeScript(
                'return !!window.album && window.album.initialized;'
            );
        });
    }

    private function getImageCardSelector($imgNum): string {
        return "#album-grid .album-card[data-image-id='" . ((int) $imgNum - 1) . "']";
    }

    private function getImageCard($imgNum): WebDriverElement {
        $this->waitForImagesToLoad((int) ceil(((int) $imgNum) / 4));
        $selector = WebDriverBy::cssSelector($this->getImageCardSelector($imgNum));
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated($selector));
        $card = $this->driver->findElement($selector);
        $this->driver->executeScript("arguments[0].scrollIntoView({block: 'center'});", [$card]);
        // Metadata is appended before the lazy-loaded card becomes interactive.
        // Wait for the actual image-ready state, not merely DOM presence.
        $this->wait->until(function () use ($selector) {
            $cards = $this->driver->findElements($selector);
            return count($cards) === 1 && $cards[0]->getAttribute('data-loaded') === '1';
        });
        return $this->driver->findElement($selector);
    }

    private function getActiveImageId(): int {
        // An album deep link opens asynchronously. Missing image-id must not
        // be mistaken for image zero while the initial metadata request runs.
        $this->wait->until(function () {
            $overlays = $this->driver->findElements(WebDriverBy::id('album-viewer-overlay'));
            return count($overlays) === 1 && $overlays[0]->isDisplayed()
                && $overlays[0]->getAttribute('image-id') !== null
                && (bool)$this->driver->executeScript(
                    'return !!window.album && window.album.currentImageId !== null;'
                );
        });
        return (int)$this->driver->findElement(WebDriverBy::id('album-viewer-overlay'))
            ->getAttribute('image-id');
    }

    private function getAdjacentImageId(int $current, int $offset): int {
        $cards = $this->driver->findElements(WebDriverBy::cssSelector('#album-grid .album-card'));
        $config = $this->driver->findElements(WebDriverBy::id('album-page-config'));
        // A paginated gallery can render only four cards while the album contains many more.
        $count = $config === [] ? count($cards) : (int)$config[0]->getAttribute('data-total');
        if ($count === 0) {
            return $current;
        }
        return ($current + $offset + $count) % $count;
    }

    private function waitForActiveImage($imgNum): void {
        $this->waitForActiveImageId((int) $imgNum - 1);
    }

    private function waitForActiveImageId(int $expectedImageId): void {
        $this->wait->until(function () use ($expectedImageId) {
            $overlay = $this->driver->findElements(WebDriverBy::id('album-viewer-overlay'));
            return count($overlay) === 1
                && $overlay[0]->isDisplayed()
                && (int) $overlay[0]->getAttribute('image-id') === $expectedImageId;
        });
    }
}