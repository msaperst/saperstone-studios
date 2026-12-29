<?php

namespace ui\bootstrap;

use Behat\Behat\Context\Context;
use Behat\Behat\Hook\Scope\BeforeScenarioScope;
use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverExpectedCondition;
use Facebook\WebDriver\WebDriverWait;
use Facebook\WebDriver\Interactions\WebDriverActions;
use PHPUnit\Framework\Assert;
use Sql;

require_once dirname(__DIR__, 3) . '/src/autoloader.php';

/** Focused real-browser contract for parent/child album navigation and admin. */
class AlbumCollectionsFeatureContext implements Context {
    private const COLLECTION_ID = 98875;
    private const SECOND_COLLECTION_ID = 98876;

    private $driver;
    private WebDriverWait $wait;
    private ?string $collectionName = null;
    private ?int $newCollectionId = null;
    private bool $secondCollectionCreated = false;

    /** @BeforeScenario */
    public function setup(BeforeScenarioScope $scope): void {
        $driver = $scope->getEnvironment()->getContext(BaseFeatureContext::class)->getDriver();
        $this->driver = $driver;
        $this->wait = new WebDriverWait($driver, 12);
        $this->collectionName = null;
        $this->newCollectionId = null;
        $this->secondCollectionCreated = false;
    }

    /** @AfterScenario */
    public function cleanup(): void {
        if ($this->collectionName === null && $this->newCollectionId === null && !$this->secondCollectionCreated) {
            return;
        }
        $sql = new Sql();
        try {
            if ($this->collectionName !== null) {
                $sql->executeStatement('DELETE FROM albums_for_users WHERE album = ?', [self::COLLECTION_ID]);
                $sql->executeStatement('DELETE FROM albums WHERE id = ?', [self::COLLECTION_ID]);
            }
            if ($this->secondCollectionCreated) {
                $sql->executeStatement('DELETE FROM albums WHERE id = ?', [self::SECOND_COLLECTION_ID]);
            }
            if ($this->newCollectionId !== null) {
                $sql->executeStatement('DELETE FROM albums_for_users WHERE album = ?', [$this->newCollectionId]);
                $sql->executeStatement('DELETE FROM albums WHERE id = ?', [$this->newCollectionId]);
            }
        } finally {
            $sql->disconnect();
        }
    }

    /**
     * Large-collection browser fixture: metadata only, no thousands of
     * actual image conversions. AlbumFeatureContext cleans these records.
     * @Given /^album (\d+) contains (\d+) metadata-only photos$/
     */
    public function albumContainsManyMetadataPhotos(int $albumId, int $count): void {
        Assert::assertGreaterThan(0, $count);
        Assert::assertLessThanOrEqual(1200, $count);
        $sql = new Sql();
        try {
            for ($start = 0; $start < $count; $start += 100) {
                $values = [];
                $params = [];
                for ($i = $start; $i < min($start + 100, $count); ++$i) {
                    $values[] = '(?, ?, ?, ?, ?, ?, ?, ?)';
                    array_push($params, $albumId, 'Image ' . $i, $i, '',
                        '/albums/sample-album/metadata-only-' . $albumId . '-' . $i . '.jpg',
                        400, 300, 1);
                }
                $sql->executeStatement(
                    'INSERT INTO album_images (album, title, sequence, caption, location, width, height, active) VALUES ' .
                    implode(',', $values), $params
                );
            }
        } finally {
            $sql->disconnect();
        }
    }

    /** @Then /^the collection download button matches the album download control$/ */
    public function collectionDownloadActionMatchesAlbum(): void {
        $button = $this->driver->findElement(WebDriverBy::id('collection-download-btn'));
        $classes = preg_split('/\\s+/', trim($button->getAttribute('class')));
        Assert::assertContains('btn-success', $classes);
        Assert::assertContains('btn-action', $classes);
        Assert::assertNotEmpty($button->findElements(
            WebDriverBy::cssSelector('em.fa-download')
        ));
        Assert::assertSame($button->getAttribute('title'), $button->getAttribute('aria-label'));
        Assert::assertSame('', trim($button->getText()));
    }

    /** @When /^I open the album Download All dialog$/ */
    public function openAlbumDownloadDialog(): void {
        $button = WebDriverBy::id('downloadable-all-btn');
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($button));
        $this->driver->findElement($button)->click();
        $this->wait->until(WebDriverExpectedCondition::visibilityOfElementLocated(
            WebDriverBy::cssSelector('.album-download-dialog')
        ));
    }

    /** @Then /^the album download dialog reports (\d+) of (\d+) photos permitted$/ */
    public function albumDownloadPermissionSummary(int $eligible, int $total): void {
        $dialog = $this->driver->findElement(WebDriverBy::cssSelector('.album-download-dialog'));
        Assert::assertStringContainsString(
            'You may download ' . $eligible . ' of ' . $total . ' photos',
            $dialog->getText()
        );
    }

    /** @Then /^album download requires acceptance of the license terms$/ */
    public function albumDownloadRequiresTerms(): void {
        $terms = $this->driver->findElement(WebDriverBy::id('album-download-terms'));
        Assert::assertFalse($terms->isSelected());
        $dialog = $this->lastDialog();
        $this->lastDialogButton('Download')->click();
        $this->wait->until(function () {
            return str_contains(
                $this->driver->findElement(WebDriverBy::id('album-download-status'))->getText(),
                'Please accept the download terms.'
            );
        });
        Assert::assertFalse($terms->isSelected());
    }

    /** @Then /^I can scroll a collection to the footer without a sticky breadcrumb jump$/ */
    public function collectionScrollRemainsStable(): void {
        // Force a *short* scrollable page independent of the CI browser size.
        // The old fixed-position implementation removed ~60px of content,
        // clamped scrollY, and oscillated around the sticky threshold.
        $this->driver->executeScript(<<<'JS'
            const content = document.querySelector('.page-content');
            content.style.minHeight = (window.innerHeight + 180) + 'px';
            window.scrollTo(0, document.documentElement.scrollHeight);
            JS);

        $this->wait->until(function () {
            return (bool)$this->driver->executeScript(<<<'JS'
                const crumb = document.querySelector('.collection-breadcrumb');
                const placeholder = document.querySelector('.breadcrumb-sticky-placeholder');
                const max = document.documentElement.scrollHeight - window.innerHeight;
                return crumb.classList.contains('breadcrumb-fixed') &&
                    placeholder && placeholder.getBoundingClientRect().height > 0 &&
                    max > 0 && Math.abs(window.scrollY - max) <= 2;
                JS);
        });

        for ($i = 0; $i < 3; ++$i) {
            $state = $this->driver->executeScript(<<<'JS'
                const crumb = document.querySelector('.collection-breadcrumb');
                const placeholder = document.querySelector('.breadcrumb-sticky-placeholder');
                window.scrollTo(0, document.documentElement.scrollHeight);
                return {
                    reachedBottom: Math.abs(window.scrollY -
                        (document.documentElement.scrollHeight - window.innerHeight)) <= 2,
                    stable: crumb.classList.contains('breadcrumb-fixed') &&
                        placeholder.getBoundingClientRect().height > 0,
                    logoHidden: getComputedStyle(document.getElementById('nav-logo-link-1')).display === 'none'
                };
                JS);
            Assert::assertTrue($state['reachedBottom'], 'The footer must remain scrollable.');
            Assert::assertTrue($state['stable'], 'Breadcrumb must not toggle at the page end.');
            Assert::assertTrue($state['logoHidden'], 'Large navbar logo must retract.');
        }
    }

    /** @When /^I open the collection Download All dialog$/ */
    public function openCollectionDownloadDialog(): void {
        $button = WebDriverBy::id('collection-download-btn');
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($button));
        $this->driver->findElement($button)->click();
        $this->wait->until(WebDriverExpectedCondition::visibilityOfElementLocated(
            WebDriverBy::cssSelector('.collection-download-dialog')
        ));
    }

    /** @Then /^the collection download dialog blocks known oversized ZIPs$/ */
    public function collectionDownloadRejectsKnownOversize(): void {
        $dialog = $this->driver->findElement(
            WebDriverBy::cssSelector('.collection-download-dialog')
        );
        $warning = $dialog->findElement(WebDriverBy::cssSelector('.alert-danger[role="alert"]'));
        Assert::assertStringContainsString('download limit', $warning->getText());
        $this->wait->until(function () {
            return !$this->lastDialogButton('Download permitted photos')->isEnabled();
        });
        Assert::assertFalse($this->lastDialogButton('Download permitted photos')->isEnabled());
    }

    /** @Then /^the collection download dialog reports (\d+) of (\d+) photos permitted$/ */
    public function collectionDownloadPermissionSummary(int $eligible, int $total): void {
        $dialog = $this->driver->findElement(WebDriverBy::cssSelector('.collection-download-dialog'));
        Assert::assertStringContainsString(
            'You may download ' . $eligible . ' of ' . $total . ' photos',
            $dialog->getText()
        );
    }

    /** @Given /^a collection named "([^"]+)" exists$/ */
    public function collectionExists(string $name): void {
        $this->createCollection($name, null);
    }

    /** @Given /^a collection named "([^"]+)" exists with code "([^"]+)"$/ */
    public function codedCollectionExists(string $name, string $code): void {
        $this->createCollection($name, $code);
    }

    private function createCollection(string $name, ?string $code): void {
        $sql = new Sql();
        try {
            $sql->executeStatement('DELETE FROM albums_for_users WHERE album = ?', [self::COLLECTION_ID]);
            $sql->executeStatement('DELETE FROM albums WHERE id = ?', [self::COLLECTION_ID]);
            $sql->executeStatement(
                'INSERT INTO albums (id, name, description, location, owner, code, isCollection) ' .
                'VALUES (?, ?, ?, ?, ?, ?, 1)',
                [self::COLLECTION_ID, $name, 'Sample collection', '', 1, $code]
            );
            $this->collectionName = $name;
        } finally {
            $sql->disconnect();
        }
    }

    /** @Given /^a second collection named "([^"]+)" exists$/ */
    public function secondCollectionExists(string $name): void {
        $sql = new Sql();
        try {
            $sql->executeStatement('DELETE FROM albums WHERE id = ?', [self::SECOND_COLLECTION_ID]);
            $sql->executeStatement(
                'INSERT INTO albums (id, name, description, location, owner, isCollection) VALUES (?, ?, ?, ?, ?, 1)',
                [self::SECOND_COLLECTION_ID, $name, '', '', 1]
            );
            $this->secondCollectionCreated = true;
        } finally {
            $sql->disconnect();
        }
    }

    /** @When /^I attach album (\d+) to the second collection from the filtered picker$/ */
    public function attachAlbumToSecondCollection(int $albumId): void {
        $option = WebDriverBy::cssSelector('#collection-attach-album option[value="' . $albumId . '"]');
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated($option));
        $this->driver->findElement($option)->click();
        $this->lastDialogButton('Attach Album')->click();
        $this->wait->until(function () use ($albumId) {
            $sql = new Sql();
            try {
                return $sql->getRowCount(
                    'SELECT 1 FROM album_collection_memberships WHERE collection_id = ? AND album_id = ?',
                    [self::SECOND_COLLECTION_ID, $albumId]
                ) === 1;
            } finally {
                $sql->disconnect();
            }
        });
        $this->lastDialogButton('Done')->click();
    }

    /** @Then /^album (\d+) remains a child of both collections$/ */
    public function albumInBothCollections(int $albumId): void {
        $sql = new Sql();
        try {
            $rows = $sql->getRows(
                'SELECT collection_id FROM album_collection_memberships WHERE album_id = ? ORDER BY collection_id',
                [$albumId]
            );
            Assert::assertSame([self::COLLECTION_ID, self::SECOND_COLLECTION_ID],
                array_map('intval', array_column($rows, 'collection_id')));
        } finally {
            $sql->disconnect();
        }
    }

    /** @Given /^album (\d+) belongs to that collection$/ */
    public function albumBelongsToCollection(int $id): void {
        Assert::assertNotNull($this->collectionName);
        $sql = new Sql();
        try {
            $next = $sql->getRow(
                'SELECT COALESCE(MAX(sortOrder), -1) + 1 AS n FROM album_collection_memberships WHERE collection_id = ?',
                [self::COLLECTION_ID]
            );
            $sql->executeStatement(
                'INSERT INTO album_collection_memberships (collection_id, album_id, sortOrder) VALUES (?, ?, ?)',
                [self::COLLECTION_ID, $id, (int)$next['n']]
            );
        } finally {
            $sql->disconnect();
        }
    }

    /** @Then /^I see the "([^"]+)" collection landing page$/ */
    public function collectionPage(string $name): void {
        $this->wait->until(WebDriverExpectedCondition::urlContains(
            'collection.php?collection=' . self::COLLECTION_ID
        ));
        Assert::assertStringContainsString(
            $name, $this->driver->findElement(WebDriverBy::cssSelector('h1.page-header'))->getText()
        );
        Assert::assertNotEmpty($this->driver->findElements(WebDriverBy::cssSelector('ol.breadcrumb')));
    }

    /** @Then /^I see "([^"]+)" as a child gallery$/ */
    public function seeChild(string $name): void {
        $label = $this->driver->findElement(
            WebDriverBy::cssSelector('[data-child-album-id="99999"] h3')
        );
        Assert::assertSame($name, $label->getText());
    }

    /** @When /^I open the "([^"]+)" child gallery$/ */
    public function openChild(string $name): void {
        $this->driver->findElement(
            WebDriverBy::cssSelector('[data-child-album-id="99999"] a.album-collection-link')
        )->click();
        $this->wait->until(WebDriverExpectedCondition::urlContains('album.php?album=99999'));
    }

    /** @Then /^the "([^"]+)" breadcrumb links back to the collection$/ */
    public function parentBreadcrumb(string $name): void {
        $link = $this->driver->findElement(
            WebDriverBy::cssSelector('ol.breadcrumb a[href="collection.php?collection=' . self::COLLECTION_ID . '"]')
        );
        Assert::assertSame($name, $link->getText());
    }

    /** @When /^I follow the "([^"]+)" breadcrumb$/ */
    public function followBreadcrumb(string $name): void {
        $this->parentBreadcrumb($name);
        $this->driver->findElement(
            WebDriverBy::cssSelector('ol.breadcrumb a[href="collection.php?collection=' . self::COLLECTION_ID . '"]')
        )->click();
    }

    /** @Then /^I can open album (\d+)$/ */
    public function albumIsOpen(int $id): void {
        $this->wait->until(WebDriverExpectedCondition::urlContains('album.php?album=' . $id));
        Assert::assertNotEmpty($this->driver->findElements(WebDriverBy::id('album-grid')));
    }

    /** @Then /^I do not see a parent collection breadcrumb$/ */
    public function noParentBreadcrumb(): void {
        Assert::assertCount(0, $this->driver->findElements(
            WebDriverBy::cssSelector('ol.breadcrumb a[href*="collection.php"]')
        ));
    }

    /** @When /^I expand the "([^"]+)" collection$/ */
    public function expandCollection(string $name): void {
        Assert::assertSame($this->collectionName, $name);
        $button = WebDriverBy::cssSelector('tr[album-id="' . self::COLLECTION_ID . '"] .collection-expand-btn');
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($button));
        $this->driver->findElement($button)->click();
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated(
            WebDriverBy::cssSelector('.collection-child-item')
        ));
    }

    /** @When /^I drag gallery (\d+) above gallery (\d+)$/ */
    public function dragAbove(int $moving, int $target): void {
        $drag = $this->driver->findElement(
            WebDriverBy::cssSelector('.collection-child-item[data-child-id="' . $moving . '"] .collection-drag-handle')
        );
        $drop = $this->driver->findElement(
            WebDriverBy::cssSelector('.collection-child-item[data-child-id="' . $target . '"]')
        );
        (new WebDriverActions($this->driver))
            ->clickAndHold($drag)->moveToElement($drop)->moveByOffset(0, -25)->release()->perform();
        $this->wait->until(function () use ($moving) {
            $sql = new Sql();
            try {
                $row = $sql->getRow('SELECT sortOrder FROM album_collection_memberships WHERE collection_id = ? AND album_id = ?', [self::COLLECTION_ID, $moving]);
                return $row !== null && (int)$row['sortOrder'] === 0;
            } finally {
                $sql->disconnect();
            }
        });
    }

    /** @Then /^gallery (\d+) is listed before gallery (\d+)$/ */
    public function listedBefore(int $first, int $second): void {
        $this->expandCollection((string)$this->collectionName);
        $order = $this->driver->executeScript(<<<'JS'
            return Array.from(document.querySelectorAll('.collection-child-item'))
                .map(item => Number(item.getAttribute('data-child-id')));
            JS);
        Assert::assertLessThan(
            array_search($second, $order, true),
            array_search($first, $order, true)
        );
    }

    /** @When /^I delete the "([^"]+)" collection$/ */
    public function startDelete(string $name): void {
        Assert::assertSame($this->collectionName, $name);
        $edit = WebDriverBy::cssSelector('tr[album-id="' . self::COLLECTION_ID . '"] .edit-album-btn');
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($edit));
        $this->driver->findElement($edit)->click();
        $this->wait->until(WebDriverExpectedCondition::visibilityOfElementLocated(
            WebDriverBy::cssSelector('.bootstrap-dialog.modal.in')
        ));
        $this->lastDialogButton('Delete Collection')->click();
    }

    /** @Then /^the confirmation says child albums will be preserved$/ */
    public function deletionExplained(): void {
        $this->wait->until(function () {
            return count($this->driver->findElements(
                WebDriverBy::cssSelector('.bootstrap-dialog.modal.in')
            )) >= 2;
        });
        Assert::assertStringContainsString(
            'any other collection memberships will be preserved',
            $this->lastDialog()->getText()
        );
        Assert::assertStringContainsString('inherited access', $this->lastDialog()->getText());
    }

    /** @When /^I confirm deleting the "([^"]+)" collection$/ */
    public function confirmDelete(string $name): void {
        Assert::assertSame($this->collectionName, $name);
        $this->lastDialogButton('Delete Collection')->click();
        $this->wait->until(function () {
            $sql = new Sql();
            try {
                return $sql->getRow('SELECT id FROM albums WHERE id = ?', [self::COLLECTION_ID]) === null;
            } finally {
                $sql->disconnect();
            }
        });
    }

    /** @Then /^album (\d+) is still listed as a standalone album$/ */
    public function albumPreserved(int $id): void {
        $sql = new Sql();
        try {
            $album = $sql->getRow('SELECT collection_id FROM album_collection_memberships WHERE album_id = ? AND collection_id = ' . self::COLLECTION_ID, [$id]);
            Assert::assertNull($album, 'Deleted collection must not retain this membership');
            Assert::assertNotNull($sql->getRow('SELECT id FROM albums WHERE id = ?', [$id]));
        } finally {
            $sql->disconnect();
        }
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated(
            WebDriverBy::cssSelector('tr[album-id="' . $id . '"]')
        ));
    }

    /** @Then /^child album (\d+) shows "([^"]+)" thumbnail status$/ */
    public function childThumbnailStatus(int $id, string $expected): void {
        $locator = WebDriverBy::cssSelector(
            '.collection-child-item[data-child-id="' . $id . '"] .collection-thumbnail-status'
        );
        $this->wait->until(WebDriverExpectedCondition::visibilityOfElementLocated($locator));
        Assert::assertSame($expected, trim($this->driver->findElement($locator)->getText()));
    }

    /** @Then /^the album editor action buttons fit on one row$/ */
    public function albumEditorButtonsStayOnOneRow(): void {
        $dialog = $this->lastDialog();
        $buttons = $dialog->findElements(WebDriverBy::cssSelector('.bootstrap-dialog-footer-buttons button'));
        Assert::assertGreaterThanOrEqual(5, count($buttons));
        $previousY = null;
        foreach ($buttons as $button) {
            Assert::assertTrue($button->isDisplayed());
            $location = $button->getLocation();
            if ($previousY !== null) {
                Assert::assertEqualsWithDelta(
                    $previousY,
                    $location->getY(),
                    8,
                    'Album editor action buttons wrap to a second row'
                );
            }
            $previousY = $location->getY();
        }
    }

    /** @Given /^album (\d+) has a protected thumbnail for image (\d+)$/ */
    public function protectedAlbumThumbnail(int $albumId, int $imageNumber): void {
        $sql = new Sql();
        try {
            $album = $sql->getRow('SELECT location FROM albums WHERE id = ?', [$albumId]);
            Assert::assertNotNull($album);
            $image = $sql->getRow(
                'SELECT location FROM album_images WHERE album = ? ORDER BY sequence, id LIMIT ?, 1',
                [$albumId, $imageNumber - 1]
            );
            Assert::assertNotNull($image);
            $folder = dirname(__DIR__, 3) . '/content/albums/' . $album['location'];
            $source = $folder . '/' . basename($image['location']);
            $directory = $folder . '/thumbs/400';
            Assert::assertFileExists($source);
            if (!is_dir($directory)) {
                Assert::assertTrue(mkdir($directory, 0775, true));
            }
            // A deterministic valid 1px derivative exercises the HTTP
            // image-loading path without running ImageMagick during Behat.
            Assert::assertNotFalse(file_put_contents(
                $directory . '/' . basename($image['location']),
                base64_decode('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==')
            ));
            $sql->executeStatement('UPDATE albums SET thumbsCreated = 1 WHERE id = ?', [$albumId]);
        } finally {
            $sql->disconnect();
        }
    }

    /** @When /^I open the album cover picker$/ */
    public function openAlbumCoverPicker(): void {
        $this->lastDialogButton('Choose Cover')->click();
        $this->wait->until(WebDriverExpectedCondition::visibilityOfElementLocated(
            WebDriverBy::cssSelector('.album-cover-option')
        ));
    }

    /** @Then /^I can see a loaded protected cover preview$/ */
    public function coverPreviewLoads(): void {
        $loaded = $this->driver->executeAsyncScript(<<<'JS'
            const done = arguments[arguments.length - 1];
            const cover = document.querySelector('.album-cover-option');
            if (!cover) {
                done(false);
                return;
            }
            const background = getComputedStyle(cover).backgroundImage;
            const match = background.match(/^url\(["']?(.*?)["']?\)$/);
            if (!match || !match[1].includes('/api/get-album-cover.php?')) {
                done(false);
                return;
            }
            const image = new Image();
            image.onload = () => done(image.naturalWidth > 0 && image.naturalHeight > 0);
            image.onerror = () => done(false);
            image.src = match[1];
            JS);
        Assert::assertTrue($loaded, 'Protected cover preview failed to load valid image bytes');
    }

    /** @When /^I select the first cover preview$/ */
    public function selectFirstCoverPreview(): void {
        $this->driver->findElement(WebDriverBy::cssSelector('.album-cover-option'))->click();
    }

    /** @Then /^album (\d+) uses the selected cover image$/ */
    public function selectedCoverPersists(int $albumId): void {
        $this->wait->until(function () use ($albumId) {
            $sql = new Sql();
            try {
                $album = $sql->getRow('SELECT coverImage FROM albums WHERE id = ?', [$albumId]);
                $first = $sql->getRow(
                    'SELECT id FROM album_images WHERE album = ? ORDER BY sequence, id LIMIT 1',
                    [$albumId]
                );
                return $album !== null && $first !== null &&
                    (int)$album['coverImage'] === (int)$first['id'];
            } finally {
                $sql->disconnect();
            }
        });
    }

    /** @When /^I open the collection editor from its page$/ */
    public function editFromCollectionPage(): void {
        $edit = WebDriverBy::id('edit-collection-btn');
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($edit));
        $this->driver->findElement($edit)->click();
        $this->wait->until(WebDriverExpectedCondition::visibilityOfElementLocated(
            WebDriverBy::id('edit-collection-description')
        ));
    }

    /** @Then /^I see the existing "([^"]+)" management dialog$/ */
    public function sharedCollectionEditorTitle(string $title): void {
        Assert::assertStringContainsString($title, $this->lastDialog()->getText());
        $field = $title === 'Edit Collection' ? 'collection-code' : 'new-album-name';
        Assert::assertNotEmpty($this->lastDialog()->findElements(WebDriverBy::id($field)));
    }

    /** @When /^I set the collection description to "([^"]+)"$/ */
    public function editCollectionDescription(string $description): void {
        $field = $this->driver->findElement(WebDriverBy::id('edit-collection-description'));
        $field->clear();
        $field->sendKeys($description);
    }

    /** @When /^I save the collection details from its page$/ */
    public function saveCollectionFromPage(): void {
        $this->driver->executeScript('window.__behatCollectionPageMarker = "no-navigation";');
        $this->lastDialogButton('Save Details')->click();
    }

    /** @Then /^the collection page shows "([^"]+)"$/ */
    public function collectionPageShowsDescription(string $description): void {
        $this->wait->until(WebDriverExpectedCondition::visibilityOfElementLocated(
            WebDriverBy::cssSelector('h1.page-header small')
        ));
        $this->wait->until(function () use ($description) {
            return str_contains(
                $this->driver->findElement(WebDriverBy::cssSelector('h1.page-header small'))->getText(),
                $description
            );
        });
        Assert::assertStringContainsString(
            'collection.php?collection=' . self::COLLECTION_ID,
            $this->driver->getCurrentURL()
        );
        Assert::assertSame(
            'no-navigation',
            $this->driver->executeScript('return window.__behatCollectionPageMarker || null;'),
            'Saving collection metadata navigated or reloaded the page'
        );
    }

    /** @Then /^the collection database description is "([^"]+)"$/ */
    public function savedCollectionDescription(string $description): void {
        $sql = new Sql();
        try {
            $row = $sql->getRow('SELECT description FROM albums WHERE id = ?', [self::COLLECTION_ID]);
            Assert::assertSame($description, $row['description']);
        } finally {
            $sql->disconnect();
        }
    }

    /** @Then /^the collection edit control is not shown$/ */
    public function noCollectionEditButton(): void {
        Assert::assertCount(0, $this->driver->findElements(WebDriverBy::id('edit-collection-btn')));
    }

    /** @When /^I attach album (\d+) from the collection editor$/ */
    public function attachFromCollectionPage(int $albumId): void {
        $this->lastDialogButton('Attach Existing Album')->click();
        // The picker intentionally renders only the first 100 matches.
        // Narrow the choices rather than assuming any album is in that batch.
        $filter = WebDriverBy::id('collection-attach-filter');
        $this->wait->until(WebDriverExpectedCondition::visibilityOfElementLocated($filter));
        $this->driver->findElement($filter)->sendKeys('Album ' . $albumId);
        $option = WebDriverBy::cssSelector('#collection-attach-album option[value="' . $albumId . '"]');
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated($option));
        $this->driver->findElement($option)->click();
        $this->lastDialogButton('Attach Album')->click();
        $this->waitForAlbumParent($albumId);
        $this->lastDialogButton('Done')->click();
    }

    private function waitForAlbumParent(int $albumId): void {
        $this->wait->until(function () use ($albumId) {
            $sql = new Sql();
            try {
                $row = $sql->getRow('SELECT collection_id FROM album_collection_memberships WHERE album_id = ? AND collection_id = ' . self::COLLECTION_ID, [$albumId]);
                return $row !== null && (int)$row['collection_id'] === self::COLLECTION_ID;
            } finally {
                $sql->disconnect();
            }
        });
    }

    /** @Then /^gallery (\d+) appears on the collection landing page$/ */
    public function galleryAppearsOnCollectionPage(int $albumId): void {
        $this->wait->until(WebDriverExpectedCondition::urlContains(
            'collection.php?collection=' . self::COLLECTION_ID
        ));
        $this->wait->until(WebDriverExpectedCondition::visibilityOfElementLocated(
            WebDriverBy::cssSelector('[data-child-album-id="' . $albumId . '"]')
        ));
        $sql = new Sql();
        try {
            $row = $sql->getRow('SELECT collection_id FROM album_collection_memberships WHERE album_id = ? AND collection_id = ' . self::COLLECTION_ID, [$albumId]);
            Assert::assertSame(self::COLLECTION_ID, (int)$row['collection_id']);
        } finally {
            $sql->disconnect();
        }
    }

    /** @Then /^I see album (\d+) in the collection editor$/ */
    public function collectionEditorHasAlbum(int $albumId): void {
        $locator = WebDriverBy::cssSelector(
            '#collection-members .collection-member-row[data-child-id="' . $albumId . '"]'
        );
        $this->wait->until(WebDriverExpectedCondition::visibilityOfElementLocated($locator));
        Assert::assertNotEmpty($this->lastDialog()->findElements($locator));
    }

    /** @When /^I choose to remove album (\d+) from the collection editor$/ */
    public function chooseRemoveCollectionMember(int $albumId): void {
        $this->collectionEditorHasAlbum($albumId);
        $button = WebDriverBy::cssSelector(
            '#collection-members .collection-member-remove[data-child-id="' . $albumId . '"]'
        );
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($button));
        $this->driver->findElement($button)->click();
        $this->wait->until(function () {
            return str_contains($this->lastDialog()->getText(), 'Remove Album from Collection?');
        });
    }

    /** @Then /^the detach confirmation explains that inherited access will end$/ */
    public function detachConfirmationExplainsAccess(): void {
        $text = $this->lastDialog()->getText();
        Assert::assertStringContainsString('remain available', $text);
        Assert::assertStringContainsString('inherited access', $text);
        Assert::assertStringNotContainsString('Delete Album', $text);
    }

    /** @When /^I confirm removing the album from the collection$/ */
    public function confirmRemoveCollectionMember(): void {
        $this->lastDialogButton('Remove from Collection')->click();
    }

    /** @Then /^album (\d+) remains standalone with (\d+) photos$/ */
    public function albumRetainsPhotosAfterDetach(int $albumId, int $expectedCount): void {
        $this->wait->until(function () use ($albumId) {
            $sql = new Sql();
            try {
                $row = $sql->getRow('SELECT collection_id FROM album_collection_memberships WHERE album_id = ? AND collection_id = ' . self::COLLECTION_ID, [$albumId]);
                return $row === null;
            } finally {
                $sql->disconnect();
            }
        });
        $sql = new Sql();
        try {
            Assert::assertSame(
                $expectedCount,
                $sql->getRowCount('SELECT 1 FROM album_images WHERE album = ?', [$albumId])
            );
        } finally {
            $sql->disconnect();
        }
    }

    /** @Then /^the collection editor no longer lists album (\d+)$/ */
    public function memberNoLongerListed(int $albumId): void {
        $this->driver->navigate()->refresh();
        $this->editFromCollectionPage();
        Assert::assertCount(0, $this->lastDialog()->findElements(
            WebDriverBy::cssSelector(
                '#collection-members .collection-member-row[data-child-id="' . $albumId . '"]'
            )
        ));
    }

    /** @When /^I choose to remove album (\d+) from its collection card$/ */
    public function chooseRemoveFromCollectionCard(int $albumId): void {
        $button = WebDriverBy::cssSelector(
            '.album-collection-card[data-child-album-id="' . $albumId .
            '"] .collection-detach-album-btn'
        );
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($button));
        $this->driver->findElement($button)->click();
        $this->wait->until(WebDriverExpectedCondition::visibilityOfElementLocated(
            WebDriverBy::cssSelector('.bootstrap-dialog.modal.in')
        ));
        $this->wait->until(function () {
            $dialogs = $this->driver->findElements(
                WebDriverBy::cssSelector('.bootstrap-dialog.modal.in')
            );
            return $dialogs !== [] &&
                str_contains(end($dialogs)->getText(), 'Remove Album from Collection?');
        });
    }

    /** @When /^I cancel removing the album from the collection$/ */
    public function cancelRemoveFromCollection(): void {
        $this->lastDialogButton('Cancel')->click();
        $this->wait->until(function () {
            return count($this->driver->findElements(
                WebDriverBy::cssSelector('.bootstrap-dialog.modal.in')
            )) === 0;
        });
    }

    /** @Then /^gallery (\d+) remains attached to its collection$/ */
    public function galleryRemainsAttached(int $albumId): void {
        $sql = new Sql();
        try {
            $row = $sql->getRow('SELECT collection_id FROM album_collection_memberships WHERE album_id = ? AND collection_id = ' . self::COLLECTION_ID, [$albumId]);
            Assert::assertNotNull($row);
            Assert::assertSame(self::COLLECTION_ID, (int)$row['collection_id']);
        } finally {
            $sql->disconnect();
        }
        Assert::assertNotEmpty($this->driver->findElements(
            WebDriverBy::cssSelector('.album-collection-card[data-child-album-id="' . $albumId . '"]')
        ));
    }

    /** @Then /^gallery (\d+) is absent from the collection page$/ */
    public function galleryAbsentAfterDetach(int $albumId): void {
        $this->wait->until(function () use ($albumId) {
            return count($this->driver->findElements(
                WebDriverBy::cssSelector('.album-collection-card[data-child-album-id="' . $albumId . '"]')
            )) === 0;
        });
    }

    /** @When /^I open the child album (\d+) editor from the collection page$/ */
    public function editChildFromCollectionPage(int $albumId): void {
        $button = WebDriverBy::cssSelector(
            '.album-collection-card[data-child-album-id="' . $albumId .
            '"] .collection-edit-album-btn'
        );
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($button));
        $this->driver->findElement($button)->click();
        $this->wait->until(WebDriverExpectedCondition::visibilityOfElementLocated(
            WebDriverBy::id('new-album-name')
        ));
    }

    /** @When /^I open the child album (\d+) editor from the album list$/ */
    public function editChildFromAlbumList(int $albumId): void {
        $button = WebDriverBy::cssSelector(
            '.collection-child-item[data-child-id="' . $albumId .
            '"] .collection-child-edit-album'
        );
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($button));
        $this->driver->findElement($button)->click();
        $this->wait->until(WebDriverExpectedCondition::visibilityOfElementLocated(
            WebDriverBy::id('new-album-name')
        ));
    }

    /** @When /^I move album (\d+) above album (\d+) inside the collection editor$/ */
    public function moveMemberUpInCollectionEditor(int $movingId, int $precedingId): void {
        $button = WebDriverBy::cssSelector(
            '#collection-members .collection-member-row[data-child-id="' . $movingId .
            '"] .collection-member-move-up'
        );
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($button));
        $this->driver->findElement($button)->click();
        $this->wait->until(function () use ($movingId, $precedingId) {
            $sql = new Sql();
            try {
                $moving = $sql->getRow('SELECT sortOrder FROM album_collection_memberships WHERE collection_id = ? AND album_id = ?', [self::COLLECTION_ID, $movingId]);
                $preceding = $sql->getRow('SELECT sortOrder FROM album_collection_memberships WHERE collection_id = ? AND album_id = ?', [self::COLLECTION_ID, $precedingId]);
                return $moving !== null && $preceding !== null &&
                    (int)$moving['sortOrder'] < (int)$preceding['sortOrder'];
            } finally {
                $sql->disconnect();
            }
        });
    }

    /** @Then /^the collection editor lists album (\d+) before album (\d+)$/ */
    public function collectionEditorMemberOrder(int $first, int $second): void {
        $order = $this->driver->executeScript(<<<'JS'
            return Array.from(document.querySelectorAll('#collection-members .collection-member-row'))
                .map(el => Number(el.dataset.childId));
            JS);
        Assert::assertContains($first, $order);
        Assert::assertContains($second, $order);
        Assert::assertLessThan(
            array_search($second, $order, true), array_search($first, $order, true)
        );
    }

    /** @Then /^the collection card for album (\d+) precedes album (\d+)$/ */
    public function collectionCardOrder(int $first, int $second): void {
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated(
            WebDriverBy::cssSelector('#collection-galleries .album-collection-card')
        ));
        $order = $this->driver->executeScript(<<<'JS'
            return Array.from(document.querySelectorAll('#collection-galleries .album-collection-card'))
                .map(el => Number(el.dataset.childAlbumId));
            JS);
        Assert::assertContains($first, $order);
        Assert::assertContains($second, $order);
        Assert::assertLessThan(
            array_search($second, $order, true), array_search($first, $order, true)
        );
    }

    private function lastDialog() {
        $dialogs = $this->driver->findElements(WebDriverBy::cssSelector('.bootstrap-dialog.modal.in'));
        Assert::assertNotEmpty($dialogs);
        return end($dialogs);
    }

    private function lastDialogButton(string $label) {
        $dialog = $this->lastDialog();
        $buttons = $dialog->findElements(WebDriverBy::cssSelector('.bootstrap-dialog-footer-buttons button'));
        foreach ($buttons as $button) {
            if (trim($button->getText()) === $label) {
                return $button;
            }
        }
        Assert::fail("No '$label' button in the current dialog");
    }

    /** @When /^I create a collection named "([^"]+)" from the albums page$/ */
    public function createCollectionFromPage(string $name): void {
        $button = WebDriverBy::id('add-collection-btn');
        $this->wait->until(WebDriverExpectedCondition::elementToBeClickable($button));
        $this->driver->findElement($button)->click();
        $inputLocator = WebDriverBy::id('new-collection-name');
        $this->wait->until(WebDriverExpectedCondition::visibilityOfElementLocated($inputLocator));
        $input = $this->driver->findElement($inputLocator);
        $input->clear();
        $input->sendKeys($name);
        $this->lastDialogButton('Create Collection')->click();
        $this->wait->until(WebDriverExpectedCondition::visibilityOfElementLocated(
            WebDriverBy::id('collection-code')
        ));
        $sql = new Sql();
        try {
            $row = $sql->getRow(
                'SELECT id FROM albums WHERE isCollection = 1 AND name = ? ORDER BY id DESC LIMIT 1',
                [$name]
            );
            Assert::assertNotNull($row);
            $this->newCollectionId = (int)$row['id'];
        } finally {
            $sql->disconnect();
        }
    }

    /** @When /^I set the new collection code to "([^"]+)"$/ */
    public function setNewCollectionCode(string $code): void {
        Assert::assertNotNull($this->newCollectionId);
        // Earlier BootstrapDialog instances can remain in the DOM while
        // transitioning; restrict the edit to the currently active dialog.
        $dialog = $this->lastDialog();
        $field = $dialog->findElement(WebDriverBy::id('collection-code'));
        $this->wait->until(WebDriverExpectedCondition::visibilityOf($field));
        $field->clear();
        $field->sendKeys($code);
        Assert::assertSame($code, $field->getAttribute('value'));
        $this->lastDialogButton('Save Details')->click();

        // Fail with the actual UI/API error rather than a bare Selenium
        // timeout, so an escaped regression is diagnosable in CI.
        $this->wait->until(function () use ($code) {
            $sql = new Sql();
            try {
                $row = $sql->getRow('SELECT code FROM albums WHERE id = ?', [$this->newCollectionId]);
                if ($row !== null && $row['code'] === $code) {
                    return true;
                }
            } finally {
                $sql->disconnect();
            }
            $errors = $this->driver->findElements(
                WebDriverBy::cssSelector('.bootstrap-dialog.modal.in .alert-danger')
            );
            if ($errors !== []) {
                Assert::fail('Collection code save failed: ' . $errors[0]->getText());
            }
            return false;
        });
    }

    /** @When /^I open the filtered album attachment picker$/ */
    public function openFilteredAttachPicker(): void {
        $this->lastDialogButton('Attach Existing Album')->click();
        $this->wait->until(WebDriverExpectedCondition::visibilityOfElementLocated(
            WebDriverBy::id('collection-attach-filter')
        ));
    }

    /** @When /^I filter the available albums by "([^"]+)"$/ */
    public function filterAlbums(string $filter): void {
        $input = $this->driver->findElement(WebDriverBy::id('collection-attach-filter'));
        $input->clear();
        $input->sendKeys($filter);
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated(
            WebDriverBy::id('collection-attach-count')
        ));
    }

    /** @When /^I attach album (\d+) from the filtered picker$/ */
    public function attachFromFilteredPicker(int $albumId): void {
        $option = WebDriverBy::cssSelector('#collection-attach-album option[value="' . $albumId . '"]');
        $this->wait->until(WebDriverExpectedCondition::presenceOfElementLocated($option));
        $this->driver->findElement($option)->click();
        $this->lastDialogButton('Attach Album')->click();
        $this->waitForAlbumParent($albumId);
    }

    /** @Then /^the album filter still reads "([^"]+)"$/ */
    public function filteredPickerKeepsSearch(string $filter): void {
        Assert::assertSame($filter, $this->driver->findElement(
            WebDriverBy::id('collection-attach-filter')
        )->getAttribute('value'));
    }

    /** @When /^I finish attaching albums$/ */
    public function finishFilteredAttachments(): void {
        $this->lastDialogButton('Done')->click();
    }
}
