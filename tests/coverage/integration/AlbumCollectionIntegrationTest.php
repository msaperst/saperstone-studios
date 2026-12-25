<?php

namespace coverage\integration;

use Album;
use AlbumException;
use CollectionDownloads;
use User;
use BadAlbumException;
use PHPUnit\Framework\TestCase;
use Sql;

require_once dirname(__DIR__, 3) . '/src/autoloader.php';

class AlbumCollectionIntegrationTest extends TestCase {
    private Sql $sql;
    private array $savedSession;
    private array $savedCookies;

    protected function setUp(): void {
        $this->savedSession = $_SESSION ?? [];
        $this->savedCookies = $_COOKIE;
        $_SESSION = [];
        $_COOKIE = [];
        $this->sql = new Sql();

        foreach ([98880, 98881, 98882, 98883, 98884] as $id) {
            $this->sql->executeStatement('DELETE FROM albums_for_users WHERE album = ?', [$id]);
            $this->sql->executeStatement('DELETE FROM album_images WHERE album = ?', [$id]);
            $this->sql->executeStatement('DELETE FROM albums WHERE id = ?', [$id]);
        }
        $this->sql->executeStatement(
            "INSERT INTO albums (id, name, description, location, owner, code, isCollection)
             VALUES (98880, 'Mitzvah collection', '', '', 4, 'EVENT98880', 1),
                    (98884, 'Other collection', '', '', 5, NULL, 1)"
        );
        $this->sql->executeStatement(
            "INSERT INTO albums (id, name, description, location, owner, code)
             VALUES (98881, 'Bimah', '', 'test-bimah', 4, 'BIMAH98881'),
                    (98882, 'Party', '', 'test-party', 4, NULL),
                    (98883, 'Standalone', '', 'test-standalone', 5, NULL)"
        );
        $this->sql->executeStatement(
            'INSERT INTO album_collection_memberships (collection_id, album_id, sortOrder) VALUES (98880, 98881, 0), (98880, 98882, 1)'
        );
        $this->sql->executeStatement(
            "INSERT INTO album_images (album, title, sequence, caption, location, width, height, active)
             VALUES (98881, '', 1, '', '/albums/test-bimah/sample.jpeg', 400, 300, 1)"
        );
    }

    protected function tearDown(): void {
        foreach ([98880, 98881, 98882, 98883, 98884] as $id) {
            $this->sql->executeStatement('DELETE FROM albums_for_users WHERE album = ?', [$id]);
            $this->sql->executeStatement('DELETE FROM album_images WHERE album = ?', [$id]);
            $this->sql->executeStatement('DELETE FROM albums WHERE id = ?', [$id]);
        }
        $this->sql->disconnect();
        $_SESSION = $this->savedSession;
        $_COOKIE = $this->savedCookies;
    }

    public function testAlbumDownloadPreviewCountsSelectedAndPermittedPhotosWithoutLoadingPaths(): void {
        $_COOKIE['searched'] = json_encode([98881 => hash('sha256', 'albumBIMAH98881')]);
        $album = Album::withId(98881);
        $guest = User::fromSystem();
        $viewOnly = \AlbumDownloadPreview::forViewer($album, $guest, 'all');
        self::assertSame(['total' => 1, 'eligible' => 0], $viewOnly);

        $this->sql->executeStatement(
            "INSERT INTO download_rights (user, album, image) VALUES ('0', '98881', '*')"
        );
        try {
            self::assertSame(
                ['total' => 1, 'eligible' => 1],
                \AlbumDownloadPreview::forViewer($album, $guest, 'all')
            );
            self::assertSame(
                ['total' => 0, 'eligible' => 0],
                \AlbumDownloadPreview::forViewer($album, $guest, 'favorites')
            );
            self::assertSame(
                ['total' => 1, 'eligible' => 1],
                \AlbumDownloadPreview::forViewer($album, $guest, '1')
            );
            self::assertSame(
                ['total' => 0, 'eligible' => 0],
                \AlbumDownloadPreview::forViewer($album, $guest, '9999')
            );
        } finally {
            $this->sql->executeStatement(
                "DELETE FROM download_rights WHERE user = '0' AND album = '98881'"
            );
        }
    }

    public function testAlbumDownloadPreviewMatchesExistingPerImageRightsAndFavorites(): void {
        $_COOKIE['searched'] = json_encode([98881 => hash('sha256', 'albumBIMAH98881')]);
        $this->sql->executeStatement(
            "INSERT INTO album_images (album, title, sequence, caption, location, width, height, active)
             VALUES (98881, 'Second photo', 2, '', '/albums/test-bimah/second.jpg', 400, 300, 1)"
        );
        $viewer = User::fromSystem();
        $id = (string)$viewer->getIdentifier();
        $images = $this->sql->getRows(
            'SELECT id FROM album_images WHERE album = 98881 ORDER BY sequence'
        );
        $this->sql->executeStatement(
            'INSERT INTO favorites (user, album, image) VALUES (?, 98881, ?)',
            [$id, $images[0]['id']]
        );
        $this->sql->executeStatement(
            'INSERT INTO download_rights (user, album, image) VALUES (?, ?, ?)',
            ['0', '98881', (string)$images[0]['id']]
        );
        try {
            self::assertSame(['total' => 2, 'eligible' => 1],
                \AlbumDownloadPreview::forViewer(Album::withId(98881), $viewer, 'all'));
            self::assertSame(['total' => 1, 'eligible' => 1],
                \AlbumDownloadPreview::forViewer(Album::withId(98881), $viewer, 'favorites'));
            self::assertSame(['total' => 1, 'eligible' => 0],
                \AlbumDownloadPreview::forViewer(Album::withId(98881), $viewer, '2'));
        } finally {
            $this->sql->executeStatement(
                'DELETE FROM favorites WHERE user = ? AND album = 98881', [$id]
            );
            $this->sql->executeStatement(
                "DELETE FROM download_rights WHERE user = '0' AND album = '98881'"
            );
        }
    }

    public function testAlbumPreviewMatchesLegacyDownloadRightsMatrix(): void {
        // Mirrors the grant selection in download-selected-images.php:
        // signed-in per-user wildcard and image grants, album-specific public
        // grants, admin bypass, and no implicit uploader entitlement.
        $_COOKIE['searched'] = json_encode([98881 => hash('sha256', 'albumBIMAH98881')]);
        $this->sql->executeStatement(
            "INSERT INTO album_images (album, title, sequence, caption, location, width, height, active)
             VALUES (98881, 'Second', 2, '', '/albums/test-bimah/second.jpeg', 400, 300, 1)"
        );
        $images = $this->sql->getRows(
            'SELECT id FROM album_images WHERE album = 98881 ORDER BY sequence'
        );
        $album = Album::withId(98881);
        $guest = User::fromSystem();

        $this->sql->executeStatement(
            "INSERT INTO download_rights (user, album, image) VALUES ('0', '*', '*')"
        );
        try {
            // Public global wildcard is intentionally ignored by the legacy
            // endpoint. It does not authorize anonymous downloads.
            self::assertSame(['total' => 2, 'eligible' => 0],
                \AlbumDownloadPreview::forViewer($album, $guest, 'all'));
        } finally {
            $this->sql->executeStatement(
                "DELETE FROM download_rights WHERE user = '0' AND album = '*'"
            );
        }

        $this->sql->executeStatement(
            'INSERT INTO download_rights (user, album, image) VALUES (?, ?, ?)',
            ['0', '98881', (string)$images[0]['id']]
        );
        try {
            self::assertSame(['total' => 2, 'eligible' => 1],
                \AlbumDownloadPreview::forViewer($album, $guest, 'all'));
            self::assertSame(['total' => 1, 'eligible' => 1],
                \AlbumDownloadPreview::forViewer($album, $guest, '1'));
            self::assertSame(['total' => 1, 'eligible' => 0],
                \AlbumDownloadPreview::forViewer($album, $guest, '2'));
        } finally {
            $this->sql->executeStatement(
                "DELETE FROM download_rights WHERE user = '0' AND album = '98881'"
            );
        }

        $_SESSION['hash'] = '5510b5e6fffd897c234cafe499f76146';
        $client = User::fromSystem();
        $this->sql->executeStatement(
            "INSERT INTO albums_for_users (user, album) VALUES (3, 98880)"
        );
        $this->sql->executeStatement(
            "INSERT INTO download_rights (user, album, image) VALUES ('3', '*', '*')"
        );
        try {
            self::assertSame(['total' => 2, 'eligible' => 2],
                \AlbumDownloadPreview::forViewer($album, $client, 'all'));
        } finally {
            $this->sql->executeStatement(
                "DELETE FROM download_rights WHERE user = '3' AND album = '*'"
            );
            $this->sql->executeStatement(
                "DELETE FROM albums_for_users WHERE user = 3 AND album = 98880"
            );
        }

        $_SESSION['hash'] = 'c90788c0e409eac6a95f6c6360d8dbf7';
        $uploader = User::fromSystem();
        self::assertSame(['total' => 2, 'eligible' => 0],
            \AlbumDownloadPreview::forViewer($album, $uploader, 'all'));

        $_SESSION['hash'] = '1d7505e7f434a7713e84ba399e937191';
        $admin = User::fromSystem();
        self::assertSame(['total' => 2, 'eligible' => 2],
            \AlbumDownloadPreview::forViewer($album, $admin, 'all'));
    }

    public function testCollectionDownloadPreviewIncludesOnlyPerImageAuthorizedChildren(): void {
        // An album code grants viewing. A separate per-image grant is needed
        // for downloadable originals; do not depend on simulated login state.
        $_COOKIE['searched'] = json_encode([98880 => hash('sha256', 'albumEVENT98880')]);
        $this->sql->executeStatement(
            "INSERT INTO album_images (album, title, sequence, caption, location, width, height, active)
             VALUES (98882, 'Party photo', 1, '', '/albums/test-party/party.jpeg', 400, 300, 1)"
        );
        $image = $this->sql->getRow(
            'SELECT id FROM album_images WHERE album = 98881 LIMIT 1'
        );
        $this->sql->executeStatement(
            'INSERT INTO download_rights (user, album, image) VALUES (?, ?, ?)',
            ['0', '98881', (string)$image['id']]
        );
        try {
            $preview = CollectionDownloads::preview(Album::withId(98880), User::fromSystem());
            self::assertSame(2, $preview['total']);
            self::assertSame(1, $preview['eligibleCount']);
            self::assertCount(1, $preview['eligible']);
            self::assertSame(98881, (int)$preview['eligible'][0]['album']);
        } finally {
            $this->sql->executeStatement(
                "DELETE FROM download_rights WHERE user = '0' AND album = '98881'"
            );
        }
    }

    public function testLargeCollectionPreviewCountsAllImagesWithoutRejectingView(): void {
        // A large collection can have far more images than a single ZIP permits.
        // A view-only guest must still get a useful, cheap eligibility summary.
        $_COOKIE['searched'] = json_encode([98880 => hash('sha256', 'albumEVENT98880')]);
        $this->sql->executeStatement('UPDATE albums SET images = 11000 WHERE id = 98881');
        $preview = CollectionDownloads::preview(Album::withId(98880), User::fromSystem());
        self::assertSame(1, $preview['total']); // Count the actual active images, not cached album totals.
        self::assertSame(0, $preview['eligibleCount']);
        self::assertSame([], $preview['eligible']);
        self::assertFalse($preview['overLimit']);
    }

    public function testOverThousandImagesStillShowSummaryButDisableOversizedArchive(): void {
        $_COOKIE['searched'] = json_encode([98880 => hash('sha256', 'albumEVENT98880')]);
        $values = [];
        for ($i = 0; $i < 1001; ++$i) {
            $values[] = "(98882, 'Large gallery', " . $i .
                ", '', '/albums/test-party/photo" . $i . ".jpg', 400, 300, 1)";
        }
        $this->sql->executeStatement(
            'INSERT INTO album_images (album, title, sequence, caption, location, width, height, active) VALUES ' .
            implode(', ', $values)
        );
        $collection = Album::withId(98880);
        $viewOnly = CollectionDownloads::preview($collection, User::fromSystem());
        self::assertSame(1002, $viewOnly['total']);
        self::assertSame(0, $viewOnly['eligibleCount']);
        self::assertFalse($viewOnly['overLimit']);

        $this->sql->executeStatement(
            "INSERT INTO download_rights (user, album, image) VALUES ('0', '98882', '*')"
        );
        try {
            $permitted = CollectionDownloads::preview($collection, User::fromSystem());
            self::assertSame(1002, $permitted['total']);
            self::assertSame(1001, $permitted['eligibleCount']);
            self::assertTrue($permitted['overLimit']);
            self::assertSame([], $permitted['eligible']);
        } finally {
            $this->sql->executeStatement("DELETE FROM download_rights WHERE user = '0' AND album = '98882'");
        }
    }

    public function testCollectionCodeAloneNeverGrantsDownloadRights(): void {
        $_COOKIE['searched'] = json_encode([98880 => hash('sha256', 'albumEVENT98880')]);
        $preview = CollectionDownloads::preview(Album::withId(98880), User::fromSystem());
        self::assertSame(1, $preview['total']);
        self::assertSame([], $preview['eligible']);
    }

    public function testCollectionIsOrganizationalAndChildrenAreOrdered(): void {
        $collection = Album::withId(98880);
        self::assertTrue($collection->isCollection());
        self::assertSame('', $collection->getLocation());
        self::assertSame([98881, 98882], array_map(
            static fn(Album $album): int => (int)$album->getId(),
            $collection->getChildren()
        ));
        self::assertFalse(Album::withId(98881)->isCollection());
        self::assertSame(98880, Album::withId(98881)->getParentId());
    }

    public function testParentCodeUnlocksChildrenButChildCodeDoesNotUnlockParent(): void {
        // Browser access codes can be restored from the protected searched
        // cookie. Session-only code matching is already covered by the
        // standalone album integration tests.
        $_COOKIE['searched'] = json_encode([98880 => hash('sha256', 'albumEVENT98880')]);
        self::assertSame('EVENT98880', Album::withId(98880)->getCode());
        self::assertTrue(Album::withId(98880)->isSearchedFor());
        self::assertTrue(Album::withId(98880)->canUserAccess());
        self::assertTrue(Album::withId(98881)->canUserAccess());
        self::assertTrue(Album::withId(98882)->canUserAccess());

        $_COOKIE['searched'] = json_encode([98881 => hash('sha256', 'albumBIMAH98881')]);
        self::assertTrue(Album::withId(98881)->canUserAccess());
        self::assertFalse(Album::withId(98880)->canUserAccess());
        self::assertFalse(Album::withId(98882)->canUserAccess());
    }

    public function testAssignedParentAccessAlsoUnlocksChildButNotDownloadRights(): void {
        $this->sql->executeStatement('INSERT INTO albums_for_users (user, album) VALUES (3, 98880)');
        $_SESSION['hash'] = '5510b5e6fffd897c234cafe499f76146';
        self::assertTrue(Album::withId(98882)->canUserAccess());
        self::assertSame(0, $this->sql->getRowCount('SELECT 1 FROM download_rights WHERE album = 98882'));
    }

    public function testCollectionDeletionPreservesImagesCodesAndDetachesChildren(): void {
        $_SESSION['hash'] = '1d7505e7f434a7713e84ba399e937191';
        Album::withId(98880)->delete();
        self::assertNull($this->sql->getRow('SELECT id FROM albums WHERE id = 98880'));
        self::assertSame(2, $this->sql->getRowCount('SELECT id FROM albums WHERE id IN (98881, 98882)'));
        self::assertSame(0, $this->sql->getRowCount('SELECT 1 FROM album_collection_memberships WHERE album_id = 98881'));
        self::assertSame('BIMAH98881', $this->sql->getRow('SELECT code FROM albums WHERE id = 98881')['code']);
        self::assertSame(1, $this->sql->getRowCount('SELECT id FROM album_images WHERE album = 98881'));
    }

    public function testUploaderCannotMoveChildOutOfSharedCollection(): void {
        $_SESSION['hash'] = 'c90788c0e409eac6a95f6c6360d8dbf7';
        $this->expectException(AlbumException::class);
        Album::withId(98881)->removeFromCollection(98880);
    }

    public function testUploaderCannotAttachSomebodyElsesAlbum(): void {
        $this->sql->executeStatement('UPDATE albums SET code = NULL WHERE id = 98880');
        $_SESSION['hash'] = 'c90788c0e409eac6a95f6c6360d8dbf7';
        $this->expectException(AlbumException::class);
        Album::withId(98883)->setParent(98880);
    }

    public function testUploaderCanOrganizeUnsharedOwnedAlbums(): void {
        $this->sql->executeStatement('UPDATE albums SET code = NULL WHERE id = 98880');
        $_SESSION['hash'] = 'c90788c0e409eac6a95f6c6360d8dbf7';
        Album::withId(98881)->removeFromCollection(98880);
        self::assertNull(Album::withId(98881)->getParentId());
        Album::withId(98881)->setParent(98880);
        self::assertSame(98880, Album::withId(98881)->getParentId());
    }

    public function testUploaderEditingAlbumDetailsPreservesAdminConfiguredCode(): void {
        $_SESSION['hash'] = 'c90788c0e409eac6a95f6c6360d8dbf7';
        Album::withId(98881)->update([
            'name' => 'Updated Bimah',
            'description' => '',
            'date' => ''
        ]);
        self::assertSame(
            'BIMAH98881',
            $this->sql->getRow('SELECT code FROM albums WHERE id = 98881')['code']
        );
    }

    public function testUploaderCannotDeleteChildOfSharedCollection(): void {
        $_SESSION['hash'] = 'c90788c0e409eac6a95f6c6360d8dbf7';
        $this->expectException(AlbumException::class);
        Album::withId(98881)->delete();
    }

    public function testOnlyAnOrdinaryAlbumCanChooseAnExistingImageFromItself(): void {
        $_SESSION['hash'] = '1d7505e7f434a7713e84ba399e937191';
        $imageId = (int)$this->sql->getRow('SELECT id FROM album_images WHERE album = 98881')['id'];
        Album::withId(98881)->setCoverImage($imageId);
        self::assertSame($imageId, (int)$this->sql->getRow(
            'SELECT coverImage FROM albums WHERE id = 98881'
        )['coverImage']);
        $this->expectException(BadAlbumException::class);
        Album::withId(98882)->setCoverImage($imageId);
    }

    public function testCollectionCoverIsAlwaysAutomaticEvenForAnAdministrator(): void {
        $_SESSION['hash'] = '1d7505e7f434a7713e84ba399e937191';
        $imageId = (int)$this->sql->getRow('SELECT id FROM album_images WHERE album = 98881')['id'];
        $this->expectException(BadAlbumException::class);
        Album::withId(98880)->setCoverImage($imageId);
    }

    public function testDeletingASelectedImageResolvesToTheNextAlbumPhotoWithoutDestroyingChildren(): void {
        $_SESSION['hash'] = '1d7505e7f434a7713e84ba399e937191';
        $imageId = (int)$this->sql->getRow('SELECT id FROM album_images WHERE album = 98881')['id'];
        Album::withId(98881)->setCoverImage($imageId);
        $this->sql->executeStatement('DELETE FROM album_images WHERE id = ?', [$imageId]);
        self::assertNull(Album::withId(98881)->resolveCoverImage());
        self::assertSame(2, $this->sql->getRowCount('SELECT album_id FROM album_collection_memberships WHERE collection_id = 98880'));
    }

    public function testARegularAlbumCannotBecomeAParent(): void {
        $_SESSION['hash'] = '1d7505e7f434a7713e84ba399e937191';
        $this->expectException(BadAlbumException::class);
        Album::withId(98882)->setParent(98881);
    }

    public function testRegularAlbumCannotListChildrenOrReportCollectionSharing(): void {
        $album = Album::withId(98881);
        try {
            $album->getChildren();
            self::fail('Standalone albums cannot contain children');
        } catch (BadAlbumException $exception) {
            self::assertSame('Only collections have child albums', $exception->getMessage());
        }
        $this->expectException(BadAlbumException::class);
        $album->isShared();
    }

    public function testCollectionCodeMakesItSharedAndExplicitClientGrantDoesToo(): void {
        self::assertTrue(Album::withId(98880)->isShared());
        self::assertFalse(Album::withId(98884)->isShared());
        $this->sql->executeStatement('INSERT INTO albums_for_users (user, album) VALUES (3, 98884)');
        self::assertTrue(Album::withId(98884)->isShared());
    }

    public function testAdminCanUpdateCollectionCodeAndDetails(): void {
        $_SESSION['hash'] = '1d7505e7f434a7713e84ba399e937191';
        $collection = Album::withId(98880);
        $collection->updateCollection([
            'name' => 'Renamed collection', 'description' => 'New description',
            'date' => '2026-10-12', 'code' => '  REVISED98880  '
        ]);
        $saved = Album::withId(98880);
        self::assertSame('Renamed collection', $saved->getName());
        self::assertSame('New description', $saved->getDescription());
        self::assertSame('REVISED98880', $saved->getCode());
        self::assertSame('2026-10-12', substr($saved->getDataArray()['date'], 0, 10));
    }

    public function testCollectionCodeCollisionPreservesStoredRecord(): void {
        $_SESSION['hash'] = '1d7505e7f434a7713e84ba399e937191';
        $before = $this->sql->getRow('SELECT name, code FROM albums WHERE id = 98880');
        try {
            Album::withId(98880)->updateCollection([
                'name' => 'Should not save', 'code' => 'BIMAH98881'
            ]);
            self::fail('Duplicate codes must be rejected');
        } catch (BadAlbumException $exception) {
            self::assertSame('Album code already exists', $exception->getMessage());
        }
        self::assertSame($before, $this->sql->getRow('SELECT name, code FROM albums WHERE id = 98880'));
    }

    public function testUploaderCanEditUnsharedCollectionButCannotChangeItsCode(): void {
        $this->sql->executeStatement('UPDATE albums SET code = NULL WHERE id = 98880');
        $_SESSION['hash'] = 'c90788c0e409eac6a95f6c6360d8dbf7';
        Album::withId(98880)->updateCollection(['name' => 'Owned and edited']);
        self::assertSame('Owned and edited', Album::withId(98880)->getName());
        try {
            Album::withId(98880)->updateCollection(['name' => 'Denied', 'code' => 'SECRET98880']);
            self::fail('Uploaders must not change collection codes');
        } catch (AlbumException $exception) {
            self::assertSame('User not authorized to set collection codes', $exception->getMessage());
        }
        self::assertSame('Owned and edited', Album::withId(98880)->getName());
        self::assertNull(Album::withId(98880)->getCode());
    }

    public function testUploaderCannotEditSharedCollection(): void {
        $_SESSION['hash'] = 'c90788c0e409eac6a95f6c6360d8dbf7';
        $this->expectException(AlbumException::class);
        Album::withId(98880)->updateCollection(['name' => 'Denied']);
    }

    public function testStandaloneAlbumCannotBeUpdatedAsCollection(): void {
        $_SESSION['hash'] = '1d7505e6fffd897c234cafe499f76146';
        $this->expectException(BadAlbumException::class);
        Album::withId(98881)->updateCollection(['name' => 'Not a collection']);
    }

    public function testAdminCanReorderChildrenAndEmptyCollectionsRemainEmpty(): void {
        $_SESSION['hash'] = '1d7505e7f434a7713e84ba399e937191';
        Album::withId(98880)->reorderChildren([98882, 98881]);
        self::assertSame([98882, 98881], array_map(
            static fn(Album $child): int => (int)$child->getId(),
            Album::withId(98880)->getChildren()
        ));
        Album::withId(98884)->reorderChildren([]);
        self::assertSame([], Album::withId(98884)->getChildren());
    }

    public function testReorderCannotOmitOrDuplicateChildren(): void {
        $_SESSION['hash'] = '1d7505e7f434a7713e84ba399e937191';
        foreach ([[98881], [98881, 98881], [98881, 98883]] as $order) {
            try {
                Album::withId(98880)->reorderChildren($order);
                self::fail('Invalid child permutations must fail');
            } catch (BadAlbumException $exception) {
                self::assertSame(
                    'Order must contain every child album exactly once',
                    $exception->getMessage()
                );
            }
        }
        self::assertSame([98881, 98882], array_map(
            static fn(Album $child): int => (int)$child->getId(),
            Album::withId(98880)->getChildren()
        ));
    }

    public function testUploaderMayReorderOnlyUnsharedOwnedCollection(): void {
        $_SESSION['hash'] = 'c90788c0e409eac6a95f6c6360d8dbf7';
        try {
            Album::withId(98880)->reorderChildren([98882, 98881]);
            self::fail('A shared collection must not be reorderable by an uploader');
        } catch (AlbumException $exception) {
            self::assertSame('User not authorized to reorder collection', $exception->getMessage());
        }
        $this->sql->executeStatement('UPDATE albums SET code = NULL WHERE id = 98880');
        Album::withId(98880)->reorderChildren([98882, 98881]);
        self::assertSame([98882, 98881], array_map(
            static fn(Album $child): int => (int)$child->getId(),
            Album::withId(98880)->getChildren()
        ));
    }

    public function testUnauthorizedNoOpParentChangeCannotBypassPermissions(): void {
        $_SESSION['hash'] = '5510b5e6fffd897c234cafe499f76146';
        $this->expectException(AlbumException::class);
        Album::withId(98881)->setParent(98880);
    }

    public function testAdminMovingChildToOtherCollectionAppendsInOrderWithoutChangingCode(): void {
        $_SESSION['hash'] = '1d7505e7f434a7713e84ba399e937191';
        $album = Album::withId(98881);
        $album->setParent(98884);
        self::assertSame([98880, 98884], $album->getParentIds());
        self::assertSame('BIMAH98881', Album::withId(98881)->getCode());
        self::assertSame([98881], array_map(
            static fn(Album $child): int => (int)$child->getId(),
            Album::withId(98884)->getChildren()
        ));
        $album->setParent(98884);
        self::assertSame(2, $this->sql->getRowCount(
            'SELECT 1 FROM album_collection_memberships WHERE album_id = 98881'
        ));
    }

    public function testMultipleMembershipsHaveIndependentOrderAndAccess(): void {
        $_SESSION['hash'] = '1d7505e7f434a7713e84ba399e937191';
        $album = Album::withId(98881);
        $album->setParent(98884);
        self::assertSame([98880, 98884], $album->getParentIds());
        self::assertSame([98881, 98882], array_map(
            static fn(Album $child): int => (int)$child->getId(),
            Album::withId(98880)->getChildren()
        ));
        Album::withId(98880)->reorderChildren([98882, 98881]);
        self::assertSame([98881], array_map(
            static fn(Album $child): int => (int)$child->getId(),
            Album::withId(98884)->getChildren()
        ));

        unset($_SESSION['hash']);
        $_COOKIE['searched'] = json_encode([98884 => hash('sha256', 'albumMISSING')]);
        self::assertFalse(Album::withId(98884)->canUserAccess());
        $this->sql->executeStatement("UPDATE albums SET code = 'SECOND98884' WHERE id = 98884");
        $_COOKIE['searched'] = json_encode([98884 => hash('sha256', 'albumSECOND98884')]);
        self::assertTrue(Album::withId(98881)->canUserAccess());
        self::assertFalse(Album::withId(98882)->canUserAccess());
        $_COOKIE = [];
        self::assertFalse(Album::withId(98881)->canUserAccess());
    }

    public function testRemovingOneMembershipPreservesOthersAndCover(): void {
        $_SESSION['hash'] = '1d7505e7f434a7713e84ba399e937191';
        $album = Album::withId(98881);
        $album->setParent(98884);
        $album->removeFromCollection(98880);
        self::assertSame([98884], $album->getParentIds());
        self::assertSame([98882], array_map(
            static fn(Album $child): int => (int)$child->getId(),
            Album::withId(98880)->getChildren()
        ));
        self::assertCount(1, Album::withId(98884)->getChildren());
        self::assertNotNull(Album::withId(98884)->resolveCoverImage());
        self::assertSame('BIMAH98881', Album::withId(98881)->getCode());
    }

    public function testCollectionAndChildDefaultCoversUseProtectedCurrentMembership(): void {
        $_SESSION['hash'] = '1d7505e7f434a7713e84ba399e937191';
        $photo = (int)$this->sql->getRow('SELECT id FROM album_images WHERE album = 98881')['id'];
        $child = Album::withId(98881);
        self::assertSame($photo, (int)$child->resolveCoverImage()['id']);
        $collection = Album::withId(98880);
        self::assertSame($photo, (int)$collection->resolveCoverImage()['id']);
        self::assertSame($photo, (int)$child->resolveCoverImage($photo)['id']);
        self::assertSame($photo, (int)$collection->resolveCoverImage($photo)['id']);
        self::assertNull(Album::withId(98882)->resolveCoverImage($photo));
        $child->removeFromCollection(98880);
        self::assertNull(Album::withId(98880)->resolveCoverImage($photo));
        self::assertNull(Album::withId(98880)->resolveCoverImage());
    }

    public function testUploaderCannotSelectCoverForAlbumTheyDoNotOwn(): void {
        $_SESSION['hash'] = 'c90788c0e409eac6a95f6c6360d8dbf7';
        $this->expectException(AlbumException::class);
        Album::withId(98883)->setCoverImage(null);
    }

    public function testOwnedUnsharedCollectionDeletionPreservesChildren(): void {
        $this->sql->executeStatement('UPDATE albums SET code = NULL WHERE id = 98880');
        $_SESSION['hash'] = 'c90788c0e409eac6a95f6c6360d8dbf7';
        Album::withId(98880)->delete();
        self::assertNull($this->sql->getRow('SELECT id FROM albums WHERE id = 98880'));
        self::assertNull(Album::withId(98881)->getParentId());
        self::assertSame('BIMAH98881', Album::withId(98881)->getCode());
    }
}
