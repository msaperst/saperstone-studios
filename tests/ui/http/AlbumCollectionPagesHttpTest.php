<?php

namespace ui\http;

require_once __DIR__ . '/HttpTestBase.php';
require_once dirname(__DIR__, 3) . '/src/autoloader.php';

use GuzzleHttp\Cookie\SetCookie;
use Sql;

class AlbumCollectionPagesHttpTest extends HttpTestBase {
    private Sql $sql;

    protected function setUp(): void {
        parent::setUp();
        $this->sql = new Sql();
        foreach ([98870, 98871, 98872] as $id) {
            $this->sql->executeStatement('DELETE FROM albums_for_users WHERE album = ?', [$id]);
            $this->sql->executeStatement('DELETE FROM album_images WHERE album = ?', [$id]);
            $this->sql->executeStatement('DELETE FROM albums WHERE id = ?', [$id]);
        }
        $this->sql->executeStatement(
            "INSERT INTO albums (id, name, description, location, owner, code, isCollection)
             VALUES (98870, 'Family Event', 'A special day', '', 1, 'EVENT98870', 1)"
        );
        $this->sql->executeStatement(
            "INSERT INTO albums (id, name, description, location, owner, code)
             VALUES (98871, 'Celebration', 'Reception', 'collection-test', 1, 'CHILD98871')"
        );
        $this->seedMembership();
    }

    private function seedMembership(): void {
        $this->sql->executeStatement(
            'INSERT INTO album_collection_memberships (collection_id, album_id, sortOrder) VALUES (98870, 98871, 0)'
        );
    }

    protected function tearDown(): void {
        foreach ([98870, 98871, 98872] as $id) {
            $this->sql->executeStatement('DELETE FROM user_logs WHERE album = ?', [$id]);
            $this->sql->executeStatement('DELETE FROM albums_for_users WHERE album = ?', [$id]);
            $this->sql->executeStatement('DELETE FROM album_images WHERE album = ?', [$id]);
            $this->sql->executeStatement('DELETE FROM albums WHERE id = ?', [$id]);
        }
        $this->sql->disconnect();
    }

    private function grantCode(int $id, string $code): void {
        $this->cookies->setCookie(new SetCookie([
            'Name' => 'searched',
            'Value' => json_encode([$id => hash('sha256', 'album' . $code)]),
            'Domain' => getenv('APP_URL'),
            'Path' => '/',
        ]));
    }

    public function testUnauthorizedCollectionAndChildShowCodeRecoveryWithoutGrantingAccess(): void {
        foreach (['user/collection.php?collection=98870', 'user/album.php?album=98871'] as $path) {
            $response = $this->get($path);
            self::assertSame(401, $response->getStatusCode());
            self::assertStringContainsString('enter your album or collection code', (string)$response->getBody());
            self::assertStringContainsString('href=\'/#album\'', (string)$response->getBody());
        }
    }

    public function testParentUsesSiteHeaderBreadcrumbsAndProtectedChildCards(): void {
        $this->adminLogin();
        $response = $this->get('user/collection.php?collection=98870');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $this->elementCount($response, '//nav'));
        // The shared header renders the actual page title; PHP includes are
        // not followed by the HTML-only Sonar title rule.
        self::assertSame(1, $this->elementCount($response, '//head/title'));
        self::assertSame(1, $this->elementCount($response, '//h1[contains(., "Family Event")]'));
        self::assertSame(1, $this->elementCount($response, "//ol[contains(@class,'breadcrumb')]"));
        self::assertSame(1, $this->elementCount(
            $response, "//*[@data-child-album-id='98871']"
        ));
        self::assertSame(2, $this->elementCount(
            $response, "//a[@href='/user/album.php?album=98871&collection=98870']"
        ));
        self::assertStringContainsString(
            '/api/get-album-cover.php?album=98871',
            (string)$response->getBody()
        );
        self::assertStringNotContainsString('<img src="/albums/', (string)$response->getBody());
        // ARIA image semantics and protected background URLs are intentional.
        self::assertSame(1, $this->elementCount($response,
            "//*[@data-child-album-id='98871']//*[@role='img' and @aria-label]"
        ));
    }

    public function testAdminCollectionPageHasMatchingBreadcrumbEditButtonAndSharedEditorScripts(): void {
        $this->adminLogin();
        $response = $this->get('user/collection.php?collection=98870');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $this->elementCount($response, "//ol[contains(@class,'breadcrumb')]//button[@id='edit-collection-btn' and @type='button']"));
        self::assertStringContainsString('Edit collection details', (string)$response->getBody());
        self::assertStringContainsString('/js/album-collections-admin', (string)$response->getBody());
        self::assertStringContainsString('/js/albums-common', (string)$response->getBody());
        self::assertStringContainsString('/css/album-collections-admin', (string)$response->getBody());
    }

    public function testCollectionCodeViewerHasNoAdminEditButtonOrEditorAssets(): void {
        $this->grantCode(98870, 'EVENT98870');
        $response = $this->get('user/collection.php?collection=98870');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, $this->elementCount($response, "//*[@id='edit-collection-btn']"));
        self::assertStringNotContainsString('/js/album-collections-admin', (string)$response->getBody());
        self::assertStringNotContainsString('/js/albums-common', (string)$response->getBody());
    }

    public function testAdminCardsHaveDistinctEditButtonsOutsideViewGalleryLinks(): void {
        $this->adminLogin();
        $response = $this->get('user/collection.php?collection=98870');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $this->elementCount(
            $response, "//*[@data-child-album-id='98871']//button[@data-album-id='98871' and contains(@class,'collection-edit-album-btn')]"
        ));
        self::assertSame(0, $this->elementCount(
            $response, "//*[@data-child-album-id='98871']//a//button[contains(@class,'collection-edit-album-btn')]"
        ));
        self::assertStringContainsString('/js/albums-admin', (string)$response->getBody());
        self::assertSame(1, $this->elementCount(
            $response,
            "//*[@data-child-album-id='98871']//button[contains(@class,'collection-detach-album-btn') and @data-album-id='98871' and @data-collection-id='98870']"
        ));
        self::assertSame(0, $this->elementCount(
            $response,
            "//*[@data-child-album-id='98871']//a//button[contains(@class,'collection-detach-album-btn')]"
        ));
    }

    public function testChildOnlyUserDoesNotSeeAlbumEditActions(): void {
        $this->grantCode(98870, 'EVENT98870');
        $response = $this->get('user/collection.php?collection=98870');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, $this->elementCount($response, "//*[contains(@class,'collection-edit-album-btn')]"));
        self::assertSame(0, $this->elementCount($response, "//*[contains(@class,'collection-detach-album-btn')]"));
        self::assertStringNotContainsString('/js/albums-admin', (string)$response->getBody());
    }

    public function testAlbumBreadcrumbUsesOnlyExplicitAuthorizedCollectionContext(): void {
        $this->grantCode(98870, 'EVENT98870');
        $direct = $this->get('user/album.php?album=98871');
        self::assertSame(200, $direct->getStatusCode());
        self::assertSame(0, $this->elementCount(
            $direct, "//ol[contains(@class,'breadcrumb')]//a[contains(@href,'collection.php')]"
        ));

        $fromCollection = $this->get('user/album.php?album=98871&collection=98870');
        self::assertSame(200, $fromCollection->getStatusCode());
        self::assertSame(1, $this->elementCount(
            $fromCollection, "//ol[contains(@class,'breadcrumb')]//a[@href='collection.php?collection=98870']"
        ));
        self::assertSame(1, $this->elementCount($fromCollection, "//*[@id='album-grid']"));

        foreach (['-1', 'bogus', '98871', '99999'] as $badContext) {
            $response = $this->get('user/album.php?album=98871&collection=' . $badContext);
            self::assertSame(200, $response->getStatusCode());
            self::assertSame(0, $this->elementCount(
                $response, "//ol[contains(@class,'breadcrumb')]//a[contains(@href,'collection.php')]"
            ));
        }

        $arrayParameter = $this->get('user/album.php?album=98871&collection%5B%5D=98870');
        self::assertSame(200, $arrayParameter->getStatusCode());
        self::assertSame(0, $this->elementCount(
            $arrayParameter,
            "//ol[contains(@class,'breadcrumb')]//a[contains(@href,'collection.php')]"
        ));

    }

    public function testCollectionBreadcrumbOffersFavoritesDownloadsAndSharedStickyBehavior(): void {
        $this->grantCode(98870, 'EVENT98870');
        $response = $this->get('user/collection.php?collection=98870');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $this->elementCount(
            $response, "//ol[contains(@class,'breadcrumb')]//button[@id='collection-download-btn' " .
                "and contains(concat(' ',normalize-space(@class),' '),' btn-success ') " .
                "and contains(concat(' ',normalize-space(@class),' '),' btn-action ') " .
                "and @title='Download permitted images from this collection' " .
                "and @aria-label='Download permitted images from this collection']" .
                "[em[contains(concat(' ',normalize-space(@class),' '),' fa-download ')]]"
        ));
        $html = (string)$response->getBody();
        $sticky = strpos($html, '/js/sticky-breadcrumb');
        $collection = strpos($html, '/js/album-collections.');
        self::assertNotFalse($sticky);
        self::assertNotFalse($collection);
        self::assertLessThan($collection, $sticky);
        self::assertStringNotContainsString('<img src="/albums/', $html);
    }

    public function testAlbumPageAlsoLoadsSharedStickyBreadcrumbBeforeInitialization(): void {
        $this->grantCode(98870, 'EVENT98870');
        $response = $this->get('user/album.php?album=98871');
        self::assertSame(200, $response->getStatusCode());
        $html = (string)$response->getBody();
        $sticky = strpos($html, '/js/sticky-breadcrumb');
        $init = strpos($html, '/js/album-init.');
        self::assertNotFalse($sticky);
        self::assertNotFalse($init);
        self::assertLessThan($init, $sticky);
    }

    public function testChildOnlyCodeCannotRevealParentOrItsUrl(): void {
        $this->grantCode(98871, 'CHILD98871');
        $response = $this->get('user/album.php?album=98871');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, $this->elementCount(
            $response, "//ol[contains(@class,'breadcrumb')]//a[contains(@href,'collection.php')]"
        ));
        self::assertStringNotContainsString('Family Event', (string)$response->getBody());

        $parentResponse = $this->get('user/collection.php?collection=98870');
        self::assertSame(401, $parentResponse->getStatusCode());
    }

    public function testMultiCollectionBreadcrumbShowsOnlyChosenAuthorizedParent(): void {
        $this->sql->executeStatement(
            "INSERT INTO albums (id, name, description, location, owner, code, isCollection)
             VALUES (98872, 'Private Gallery Group', '', '', 1, 'EVENT98872', 1)"
        );
        $this->sql->executeStatement(
            'INSERT INTO album_collection_memberships (collection_id, album_id, sortOrder) VALUES (98872, 98871, 0)'
        );
        $this->grantCode(98870, 'EVENT98870');
        $unauthorized = $this->get('user/album.php?album=98871&collection=98872');
        self::assertSame(200, $unauthorized->getStatusCode());
        self::assertSame(0, $this->elementCount(
            $unauthorized, "//ol[contains(@class,'breadcrumb')]//a[contains(@href,'collection.php')]"
        ));
        self::assertStringNotContainsString('Private Gallery Group', (string)$unauthorized->getBody());

        $this->cookies->setCookie(new SetCookie([
            'Name' => 'searched',
            'Value' => json_encode([
                98870 => hash('sha256', 'albumEVENT98870'),
                98872 => hash('sha256', 'albumEVENT98872'),
            ]),
            'Domain' => getenv('APP_URL'),
            'Path' => '/',
        ]));
        $second = $this->get('user/album.php?album=98871&collection=98872');
        self::assertSame(200, $second->getStatusCode());
        self::assertSame(0, $this->elementCount(
            $second, "//ol[contains(@class,'breadcrumb')]//a[@href='collection.php?collection=98870']"
        ));
        self::assertSame(1, $this->elementCount(
            $second, "//ol[contains(@class,'breadcrumb')]//a[@href='collection.php?collection=98872']"
        ));
        $first = $this->get('user/album.php?album=98871&collection=98870');
        self::assertSame(1, $this->elementCount(
            $first, "//ol[contains(@class,'breadcrumb')]//a[@href='collection.php?collection=98870']"
        ));
        self::assertSame(0, $this->elementCount(
            $first, "//ol[contains(@class,'breadcrumb')]//a[@href='collection.php?collection=98872']"
        ));
    }

    public function testAlbumPageRedirectsCollectionIdsToTheirDistinctUrl(): void {
        $this->adminLogin();
        $response = $this->get('user/album.php?album=98870');
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/user/collection.php?collection=98870', $response->getHeaderLine('Location'));
    }

    public function testMissingOrNonCollectionParentIsRejected(): void {
        $this->adminLogin();
        foreach (['user/collection.php?collection=98871', 'user/collection.php?collection=99900'] as $path) {
            self::assertSame(404, $this->get($path)->getStatusCode());
        }
    }

    public function testEmptyCollectionExplainsThatNoGalleriesExist(): void {
        $this->sql->executeStatement('DELETE FROM album_collection_memberships WHERE album_id = 98871');
        $this->adminLogin();
        $response = $this->get('user/collection.php?collection=98870');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $this->elementCount($response, "//*[@id='collection-empty-state']"));
    }
}
