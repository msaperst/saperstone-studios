<?php

namespace api;

use CollectionDownloadArchive;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;
use Sql;

require_once dirname(__DIR__, 2) . '/src/autoloader.php';

class AlbumCollectionApiTest extends TestCase {
    private ApiTestClient $http;
    private Sql $sql;
    private array $created = [];

    protected function setUp(): void {
        $this->http = new ApiTestClient([
            'base_uri' => 'http://' . getenv('DB_HOST') . ':' . getenv('HTTP_PORT') . '/'
        ]);
        $this->sql = new Sql();
        foreach ([98860, 98861, 98862, 98863] as $id) {
            $this->sql->executeStatement('DELETE FROM albums_for_users WHERE album = ?', [$id]);
            $this->sql->executeStatement('DELETE FROM album_images WHERE album = ?', [$id]);
            $this->sql->executeStatement('DELETE FROM albums WHERE id = ?', [$id]);
        }
        $this->sql->executeStatement(
            "INSERT INTO albums (id, name, description, location, owner, isCollection, code)
             VALUES (98860, 'Mitzvah collection', '', '', 4, 1, 'EVENT98860'),
                    (98863, 'Other collection', '', '', 5, 1, NULL)"
        );
        $this->sql->executeStatement(
            "INSERT INTO albums (id, name, description, location, owner, code)
             VALUES (98861, 'Bimah', '', 'api-bimah', 4, 'BIMAH98861'),
                    (98862, 'Party', '', 'api-party', 4, NULL)"
        );
        $this->sql->executeStatement(
            'INSERT INTO album_collection_memberships (collection_id, album_id, sortOrder) VALUES (98860, 98861, 0), (98860, 98862, 1)'
        );
    }

    protected function tearDown(): void {
        foreach (array_merge($this->created, [98860, 98861, 98862, 98863]) as $id) {
            $this->sql->executeStatement('DELETE FROM albums_for_users WHERE album = ?', [$id]);
            $this->sql->executeStatement('DELETE FROM album_images WHERE album = ?', [$id]);
            $this->sql->executeStatement('DELETE FROM albums WHERE id = ?', [$id]);
        }
        $this->sql->disconnect();
    }

    private function role(string $role): CookieJar {
        $hashes = [
            'admin' => '1d7505e7f434a7713e84ba399e937191',
            'uploader' => 'c90788c0e409eac6a95f6c6360d8dbf7',
            'client' => '5510b5e6fffd897c234cafe499f76146',
        ];
        return CookieJar::fromArray(['hash' => $hashes[$role]], getenv('DB_HOST'));
    }

    public function testOnlyAdminAndUploaderCanCreateCollections(): void {
        foreach (['admin', 'uploader'] as $role) {
            $response = $this->http->request('POST', 'api/create-collection.php', [
                'cookies' => $this->role($role),
                'form_params' => ['name' => 'New grouping']
            ]);
            self::assertSame(200, $response->getStatusCode());
            $id = (int)(string)$response->getBody();
            self::assertGreaterThan(0, $id);
            $this->created[] = $id;
            $album = $this->sql->getRow('SELECT isCollection, location, images, owner FROM albums WHERE id = ?', [$id]);
            self::assertSame(1, (int)$album['isCollection']);
            self::assertSame('', $album['location']);
            self::assertSame(0, (int)$album['images']);
            self::assertSame($role === 'admin' ? 1 : 4, (int)$album['owner']);
        }
        $denied = $this->http->request('POST', 'api/create-collection.php', [
            'cookies' => $this->role('client'), 'form_params' => ['name' => 'Denied'],
            'http_errors' => false
        ]);
        self::assertSame(403, $denied->getStatusCode());
    }

    public function testCreateCollectionRequiresNameAndPost(): void {
        self::assertSame(405, $this->http->request('GET', 'api/create-collection.php')->getStatusCode());
        $response = $this->http->request('POST', 'api/create-collection.php', [
            'cookies' => $this->role('admin')
        ]);
        self::assertSame(400, $response->getStatusCode());
    }

    public function testCollectionReadRequiresViewingAuthorization(): void {
        $denied = $this->http->request('GET', 'api/get-collection.php?id=98860', ['http_errors' => false]);
        self::assertSame(403, $denied->getStatusCode());

        $response = $this->http->request('GET', 'api/get-collection.php?id=98860', [
            'cookies' => $this->role('admin')
        ]);
        self::assertSame(200, $response->getStatusCode());
        $data = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Mitzvah collection', $data['name']);
        self::assertSame([98861, 98862], array_map(
            static fn(array $row): int => (int)$row['id'], $data['children']
        ));
    }

    public function testManagerSeesThumbnailStatusForEveryChildWithoutChangingTheImageCounts(): void {
        $this->sql->executeStatement('UPDATE albums SET images = 7, thumbsCreated = 1 WHERE id = 98861');
        $this->sql->executeStatement('UPDATE albums SET images = 131, thumbsCreated = 0 WHERE id = 98862');
        $response = $this->http->request('GET', 'api/get-collection.php?id=98860', [
            'cookies' => $this->role('admin')
        ]);
        self::assertSame(200, $response->getStatusCode());
        $children = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR)['children'];
        self::assertSame(7, $children[0]['imageCount']);
        self::assertTrue($children[0]['thumbsCreated']);
        self::assertSame(131, $children[1]['imageCount']);
        self::assertFalse($children[1]['thumbsCreated']);
    }

    public function testClientCannotRetrieveInternalThumbnailStatusFromCollectionApi(): void {
        $this->sql->executeStatement('INSERT INTO albums_for_users (user, album) VALUES (3, 98860)');
        $response = $this->http->request('GET', 'api/get-collection.php?id=98860', [
            'cookies' => $this->role('client')
        ]);
        self::assertSame(200, $response->getStatusCode());
        $children = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR)['children'];
        self::assertArrayNotHasKey('thumbsCreated', $children[0]);
        self::assertArrayNotHasKey('thumbsCreated', $children[1]);
    }

    public function testUploaderCanReadCollectionStructureButNotItsAccessCode(): void {
        $response = $this->http->request('GET', 'api/get-collection.php?id=98860', [
            'cookies' => $this->role('uploader')
        ]);
        self::assertSame(200, $response->getStatusCode());
        $data = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($data['shared']);
        self::assertArrayNotHasKey('code', $data);

        $admin = $this->http->request('GET', 'api/get-collection.php?id=98860', [
            'cookies' => $this->role('admin')
        ]);
        $adminData = json_decode((string)$admin->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('EVENT98860', $adminData['code']);
    }

    public function testAdminGetsChildManagementMetadataAndCodesInDisplayOrder(): void {
        $this->sql->executeStatement(
            "UPDATE albums SET description = 'Reception photos', date = '2026-10-12',
             lastAccessed = '2026-10-15 12:34:56' WHERE id = 98861"
        );
        $response = $this->http->request('GET', 'api/get-collection.php?id=98860', [
            'cookies' => $this->role('admin')
        ]);
        self::assertSame(200, $response->getStatusCode());
        $children = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR)['children'];
        self::assertSame([98861, 98862], array_map('intval', array_column($children, 'id')));
        self::assertSame('Reception photos', $children[0]['description']);
        self::assertSame('2026-10-12', substr($children[0]['date'], 0, 10));
        self::assertSame('2026-10-15 12:34:56', $children[0]['lastAccessed']);
        self::assertSame('BIMAH98861', $children[0]['code']);
        self::assertSame('', $children[1]['code']);
    }

    public function testUploaderCanSeeOwnedChildMetadataWithoutCodesOrLastAccess(): void {
        $response = $this->http->request('GET', 'api/get-collection.php?id=98860', [
            'cookies' => $this->role('uploader')
        ]);
        self::assertSame(200, $response->getStatusCode());
        $child = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR)['children'][0];
        self::assertArrayHasKey('description', $child);
        self::assertArrayHasKey('date', $child);
        self::assertArrayHasKey('thumbsCreated', $child);
        self::assertArrayNotHasKey('code', $child);
        self::assertArrayNotHasKey('lastAccessed', $child);
    }

    public function testClientCannotSeeChildManagementMetadata(): void {
        $this->sql->executeStatement('INSERT INTO albums_for_users (user, album) VALUES (3, 98860)');
        $response = $this->http->request('GET', 'api/get-collection.php?id=98860', [
            'cookies' => $this->role('client')
        ]);
        self::assertSame(200, $response->getStatusCode());
        $child = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR)['children'][0];
        foreach (['thumbsCreated', 'code', 'lastAccessed', 'description', 'date'] as $field) {
            self::assertArrayNotHasKey($field, $child);
        }
    }

    public function testDetachingChildPreservesCodeAndItsPhotos(): void {
        $this->sql->executeStatement(
            "INSERT INTO album_images (album, title, sequence, caption, location, width, height, active)
             VALUES (98861, 'Retained', 1, '', '/albums/api-bimah/stays.jpg', 400, 300, 1)"
        );
        $response = $this->http->request('POST', 'api/set-album-parent.php', [
            'cookies' => $this->role('admin'),
            'form_params' => ['album' => 98861, 'parent' => '', 'collection' => 98860],
            'http_errors' => false
        ]);
        self::assertSame(200, $response->getStatusCode());
        $album = $this->sql->getRow('SELECT code FROM albums WHERE id = 98861');
        self::assertSame(0, $this->sql->getRowCount('SELECT 1 FROM album_collection_memberships WHERE album_id = 98861'));
        self::assertSame('BIMAH98861', $album['code']);
        self::assertSame(1, $this->sql->getRowCount(
            'SELECT 1 FROM album_images WHERE album = 98861'
        ));
    }

    public function testUploaderCannotDetachChildFromSharedCollection(): void {
        $response = $this->http->request('POST', 'api/set-album-parent.php', [
            'cookies' => $this->role('uploader'),
            'form_params' => ['album' => 98861, 'parent' => '', 'collection' => 98860],
            'http_errors' => false
        ]);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame(1, $this->sql->getRowCount(
            'SELECT 1 FROM album_collection_memberships WHERE collection_id = 98860 AND album_id = 98861'
        ));
    }

    public function testUploaderCannotModifySharedCollectionMembership(): void {
        $response = $this->http->request('POST', 'api/set-album-parent.php', [
            'cookies' => $this->role('uploader'),
            'form_params' => ['album' => 98861, 'parent' => '', 'collection' => 98860],
            'http_errors' => false
        ]);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame(1, $this->sql->getRowCount('SELECT 1 FROM album_collection_memberships WHERE collection_id = 98860 AND album_id = 98861'));
    }

    public function testUploaderCanOrganizeOwnedUnsharedCollection(): void {
        $this->sql->executeStatement('UPDATE albums SET code = NULL WHERE id = 98860');
        $response = $this->http->request('POST', 'api/set-album-parent.php', [
            'cookies' => $this->role('uploader'),
            'form_params' => ['album' => 98861, 'parent' => '', 'collection' => 98860]
        ]);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, $this->sql->getRowCount('SELECT 1 FROM album_collection_memberships WHERE album_id = 98861'));
    }

    public function testAdminCanMoveChildBetweenCollections(): void {
        $response = $this->http->request('POST', 'api/set-album-parent.php', [
            'cookies' => $this->role('admin'),
            'form_params' => ['album' => 98861, 'parent' => 98863]
        ]);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, $this->sql->getRowCount('SELECT 1 FROM album_collection_memberships WHERE album_id = 98861'));
        self::assertSame('BIMAH98861', $this->sql->getRow('SELECT code FROM albums WHERE id = 98861')['code']);
    }

    public function testAddingAlbumToSecondCollectionPreservesFirstMembership(): void {
        $response = $this->http->request('POST', 'api/set-album-parent.php', [
            'cookies' => $this->role('admin'),
            'form_params' => ['album' => 98861, 'parent' => 98863]
        ]);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, $this->sql->getRowCount(
            'SELECT 1 FROM album_collection_memberships WHERE album_id = 98861'
        ));
        $detach = $this->http->request('POST', 'api/set-album-parent.php', [
            'cookies' => $this->role('admin'),
            'form_params' => ['album' => 98861, 'collection' => 98863, 'parent' => '']
        ]);
        self::assertSame(200, $detach->getStatusCode());
        self::assertSame(1, $this->sql->getRowCount(
            'SELECT 1 FROM album_collection_memberships WHERE collection_id = 98860 AND album_id = 98861'
        ));
        self::assertSame(0, $this->sql->getRowCount(
            'SELECT 1 FROM album_collection_memberships WHERE collection_id = 98863 AND album_id = 98861'
        ));
    }

    public function testDetachWithoutCollectionIsRejectedWithoutRemovingAnything(): void {
        $response = $this->http->request('POST', 'api/set-album-parent.php', [
            'cookies' => $this->role('admin'),
            'form_params' => ['album' => 98861, 'parent' => ''],
            'http_errors' => false
        ]);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(1, $this->sql->getRowCount(
            'SELECT 1 FROM album_collection_memberships WHERE album_id = 98861'
        ));
    }

    public function testAttachableAlbumPickerIncludesOtherCollectionsButExcludesCurrent(): void {
        $response = $this->http->request('GET', 'api/get-attachable-albums.php?collection=98863', [
            'cookies' => $this->role('admin')
        ]);
        self::assertSame(200, $response->getStatusCode());
        $rows = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR)['data'];
        self::assertContains(98861, array_map('intval', array_column($rows, 'id')));
        self::assertContains(98862, array_map('intval', array_column($rows, 'id')));
        self::assertArrayNotHasKey('code', $rows[0]);
        self::assertArrayNotHasKey('location', $rows[0]);

        $current = $this->http->request('GET', 'api/get-attachable-albums.php?collection=98860', [
            'cookies' => $this->role('admin')
        ]);
        $currentIds = array_map('intval', array_column(json_decode(
            (string)$current->getBody(), true, 512, JSON_THROW_ON_ERROR
        )['data'], 'id'));
        self::assertNotContains(98861, $currentIds);

        $uploaderDenied = $this->http->request('GET', 'api/get-attachable-albums.php?collection=98860', [
            'cookies' => $this->role('uploader'), 'http_errors' => false
        ]);
        self::assertSame(403, $uploaderDenied->getStatusCode());
        $guestDenied = $this->http->request('GET', 'api/get-attachable-albums.php?collection=98863', [
            'http_errors' => false
        ]);
        self::assertSame(401, $guestDenied->getStatusCode());
    }

    public function testAttachablePickerRejectsIncorrectMethodsAndTargets(): void {
        $wrongMethod = $this->http->request('POST', 'api/get-attachable-albums.php', [
            'cookies' => $this->role('admin'), 'http_errors' => false
        ]);
        self::assertSame(405, $wrongMethod->getStatusCode());
        self::assertSame('GET', $wrongMethod->getHeaderLine('Allow'));

        foreach (['', '?collection=98861', '?collection=999999', '?collection='] as $suffix) {
            $response = $this->http->request('GET', 'api/get-attachable-albums.php' . $suffix, [
                'cookies' => $this->role('admin'), 'http_errors' => false
            ]);
            self::assertSame(400, $response->getStatusCode(), $suffix);
        }
        $client = $this->http->request('GET', 'api/get-attachable-albums.php?collection=98863', [
            'cookies' => $this->role('client'), 'http_errors' => false
        ]);
        self::assertSame(403, $client->getStatusCode());
    }

    public function testUploaderPickerIncludesOnlyOwnedAlbumsWhenCollectionIsUnshared(): void {
        $this->sql->executeStatement('UPDATE albums SET code = NULL WHERE id = 98860');
        $response = $this->http->request('GET', 'api/get-attachable-albums.php?collection=98860', [
            'cookies' => $this->role('uploader')
        ]);
        self::assertSame(200, $response->getStatusCode());
        $rows = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR)['data'];
        self::assertNotContains(98861, array_map('intval', array_column($rows, 'id')));
        foreach ($rows as $row) {
            self::assertSame(4, (int)$row['owner']);
            self::assertArrayNotHasKey('code', $row);
        }
    }

    public function testReorderMustContainAllAndOnlyTheChildren(): void {
        $invalid = $this->http->request('POST', 'api/reorder-collection.php', [
            'cookies' => $this->role('admin'),
            'form_params' => ['collection' => 98860, 'order' => json_encode([98861, 98861])]
        ]);
        self::assertSame(400, $invalid->getStatusCode());

        $valid = $this->http->request('POST', 'api/reorder-collection.php', [
            'cookies' => $this->role('admin'),
            'form_params' => ['collection' => 98860, 'order' => json_encode([98862, 98861])]
        ]);
        self::assertSame(200, $valid->getStatusCode());
        self::assertSame([98862, 98861], array_map(
            'intval', array_column($this->sql->getRows(
                'SELECT album_id AS id FROM album_collection_memberships WHERE collection_id = 98860 ORDER BY sortOrder'
            ), 'id')
        ));
    }

    public function testUnauthorizedReorderOfEmptyCollectionIsForbidden(): void {
        $this->sql->executeStatement('DELETE FROM album_collection_memberships WHERE collection_id = 98863');
        $response = $this->http->request('POST', 'api/reorder-collection.php', [
            'cookies' => $this->role('client'),
            'form_params' => ['collection' => 98863, 'order' => '[]'],
            'http_errors' => false
        ]);
        self::assertSame(403, $response->getStatusCode());
    }

    public function testUnauthorizedNoopMoveIsForbidden(): void {
        $response = $this->http->request('POST', 'api/set-album-parent.php', [
            'cookies' => $this->role('client'),
            'form_params' => ['album' => 98861, 'parent' => 98860],
            'http_errors' => false
        ]);
        self::assertSame(403, $response->getStatusCode());
    }

    public function testAdminCanUpdateCollectionDetailsUsingExistingEndpoint(): void {
        $response = $this->http->request('POST', 'api/update-collection.php', [
            'cookies' => $this->role('admin'),
            'form_params' => [
                'id' => 98860,
                'name' => 'Updated collection',
                'description' => 'Edited from collection page',
                'date' => '2026-10-28',
                'code' => 'EVENT98860'
            ],
            'http_errors' => false
        ]);
        self::assertSame(200, $response->getStatusCode());
        $updated = $this->sql->getRow(
            'SELECT name, description, code FROM albums WHERE id = ?', [98860]
        );
        self::assertSame('Updated collection', $updated['name']);
        self::assertSame('Edited from collection page', $updated['description']);
        self::assertSame('EVENT98860', $updated['code']);
    }

    public function testCodeCollisionDoesNotReplaceExistingCollectionCode(): void {
        $response = $this->http->request('POST', 'api/update-collection.php', [
            'cookies' => $this->role('admin'),
            'form_params' => ['id' => 98860, 'name' => 'Mitzvah collection', 'code' => 'BIMAH98861']
        ]);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('EVENT98860', $this->sql->getRow('SELECT code FROM albums WHERE id = 98860')['code']);
    }

    public function testUploaderCannotSetCollectionCode(): void {
        $this->sql->executeStatement('UPDATE albums SET code = NULL WHERE id = 98860');
        $response = $this->http->request('POST', 'api/update-collection.php', [
            'cookies' => $this->role('uploader'),
            'form_params' => ['id' => 98860, 'name' => 'New Name', 'code' => 'SECRET'],
            'http_errors' => false
        ]);
        self::assertSame(403, $response->getStatusCode());
        self::assertNull($this->sql->getRow('SELECT code FROM albums WHERE id = 98860')['code']);
    }

    public function testCollectionCannotBeUsedAsPhotoUploadOrThumbnailTarget(): void {
        foreach (['upload-album-images.php', 'make-thumbs.php'] as $path) {
            $response = $this->http->request('POST', 'api/' . $path, [
                'cookies' => $this->role('admin'),
                'form_params' => ['album' => 98860, 'id' => 98860, 'markup' => 'none'],
                'http_errors' => false,
            ]);
            self::assertSame(400, $response->getStatusCode(), $path);
        }
        self::assertSame(0, $this->sql->getRowCount(
            'SELECT id FROM album_images WHERE album = 98860'
        ));
    }

    public function testProtectedCoverCannotBeReadThroughCollectionCodeWithoutChildViewingAccess(): void {
        $response = $this->http->request('GET', 'api/get-album-cover.php?album=98861', [
            'http_errors' => false
        ]);
        self::assertSame(403, $response->getStatusCode());
    }

    public function testMutationEndpointsRejectMissingCsrfProtection(): void {
        $response = $this->http->request('POST', 'api/delete-collection.php', [
            'cookies' => $this->role('admin'),
            'headers' => ['Origin' => 'https://attacker.example', 'X-CSRF-Token' => 'invalid'],
            'form_params' => ['id' => 98860],
            'http_errors' => false
        ]);
        self::assertSame(403, $response->getStatusCode());
        self::assertNotNull($this->sql->getRow('SELECT id FROM albums WHERE id = 98860'));
    }

    public function testOnlyAnIndividualAlbumCanChooseItsExistingCoverImage(): void {
        $this->sql->executeStatement(
            "INSERT INTO album_images (album, title, sequence, caption, location, width, height, active)
             VALUES (98861, '', 1, '', '/albums/api-bimah/test.jpg', 400, 300, 1)"
        );
        $imageId = (int)$this->sql->getRow(
            'SELECT id FROM album_images WHERE album = 98861 ORDER BY id DESC LIMIT 1'
        )['id'];
        $response = $this->http->request('POST', 'api/set-album-cover.php', [
            'cookies' => $this->role('admin'),
            'form_params' => ['album' => 98861, 'image' => $imageId]
        ]);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame($imageId, (int)$this->sql->getRow(
            'SELECT coverImage FROM albums WHERE id = 98861'
        )['coverImage']);
        foreach ([98860, 98862] as $otherAlbum) {
            $invalid = $this->http->request('POST', 'api/set-album-cover.php', [
                'cookies' => $this->role('admin'),
                'form_params' => ['album' => $otherAlbum, 'image' => $imageId]
            ]);
            self::assertSame(400, $invalid->getStatusCode());
        }
        $denied = $this->http->request('POST', 'api/set-album-cover.php', [
            'cookies' => $this->role('client'),
            'form_params' => ['album' => 98861, 'image' => $imageId],
            'http_errors' => false
        ]);
        self::assertSame(403, $denied->getStatusCode());
        $this->sql->executeStatement('DELETE FROM album_images WHERE id = ?', [$imageId]);
    }

    public function testCoverCandidatesAreAlbumOnlyManagerOnlyAndPaginated(): void {
        $this->sql->executeStatement(
            "INSERT INTO album_images (album, title, sequence, caption, location, width, height, active)
             VALUES (98861, 'First', 1, '', '/albums/api-bimah/first.jpg', 400, 300, 1),
                    (98861, 'Second', 2, '', '/albums/api-bimah/second.jpg', 400, 300, 1)"
        );
        $response = $this->http->request('GET', 'api/get-cover-candidates.php?album=98861&start=0&count=1', [
            'cookies' => $this->role('admin')
        ]);
        self::assertSame(200, $response->getStatusCode());
        $data = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $data['candidates']);
        self::assertArrayHasKey('previewAvailable', $data['candidates'][0]);
        self::assertSame(1, $data['nextStart']);
        self::assertStringContainsString('/api/get-album-cover.php?album=98861&candidate=', $data['candidates'][0]['preview']);
        self::assertStringNotContainsString('/albums/api-bimah/', (string)$response->getBody());
        $parent = $this->http->request('GET', 'api/get-cover-candidates.php?album=98860', [
            'cookies' => $this->role('admin')
        ]);
        self::assertSame(400, $parent->getStatusCode());
        $denied = $this->http->request('GET', 'api/get-cover-candidates.php?album=98861', [
            'cookies' => $this->role('client'),
            'http_errors' => false
        ]);
        self::assertSame(403, $denied->getStatusCode());
        $this->sql->executeStatement('DELETE FROM album_images WHERE album = 98861');
    }

    public function testUnauthorizedCandidateCannotAccessProtectedThumbnail(): void {
        $denied = $this->http->request('GET', 'api/get-album-cover.php?album=98861&candidate=12345', [
            'http_errors' => false
        ]);
        self::assertSame(403, $denied->getStatusCode());
    }

    public function testDeleteCollectionNeverDeletesChildAlbums(): void {
        $response = $this->http->request('POST', 'api/delete-collection.php', [
            'cookies' => $this->role('admin'),
            'form_params' => ['id' => 98860]
        ]);
        self::assertSame(200, $response->getStatusCode());
        self::assertNull($this->sql->getRow('SELECT id FROM albums WHERE id = 98860'));
        self::assertSame(2, $this->sql->getRowCount('SELECT id FROM albums WHERE id IN (98861, 98862)'));
        self::assertSame(0, $this->sql->getRowCount('SELECT 1 FROM album_collection_memberships WHERE album_id = 98861'));
    }

    public function testEveryCollectionMutationRejectsUnsupportedMethods(): void {
        foreach ([
            'create-collection.php', 'update-collection.php',
            'delete-collection.php', 'reorder-collection.php',
            'set-album-parent.php', 'set-album-cover.php'
        ] as $endpoint) {
            $response = $this->http->request('GET', 'api/' . $endpoint, [
                'cookies' => $this->role('admin'), 'http_errors' => false
            ]);
            self::assertSame(405, $response->getStatusCode(), $endpoint);
            self::assertSame('POST', $response->getHeaderLine('Allow'), $endpoint);
        }
    }

    public function testEveryCollectionMutationRejectsCrossOriginRequestsWithoutChanges(): void {
        $before = $this->sql->getRow('SELECT name, code FROM albums WHERE id = 98861');
        $requests = [
            'create-collection.php' => ['name' => 'CSRF collection'],
            'update-collection.php' => ['id' => 98860, 'name' => 'CSRF update'],
            'delete-collection.php' => ['id' => 98860],
            'reorder-collection.php' => ['collection' => 98860, 'order' => '[98862,98861]'],
            'set-album-parent.php' => ['album' => 98861, 'parent' => '', 'collection' => 98860],
            'set-album-cover.php' => ['album' => 98861, 'image' => '']
        ];
        foreach ($requests as $endpoint => $form) {
            $response = $this->http->request('POST', 'api/' . $endpoint, [
                'cookies' => $this->role('admin'),
                'headers' => ['Origin' => 'https://attacker.example', 'X-CSRF-Token' => 'invalid'],
                'form_params' => $form,
                'http_errors' => false
            ]);
            self::assertSame(403, $response->getStatusCode(), $endpoint);
        }
        self::assertSame($before, $this->sql->getRow(
            'SELECT name, code FROM albums WHERE id = 98861'
        ));
        self::assertNotNull($this->sql->getRow('SELECT id FROM albums WHERE id = 98860'));
    }

    public function testReorderRejectsMalformedPayloadsWithoutChangingPersistedOrder(): void {
        foreach (['not-json', '{}', '{"0":98861}', '"98861"', '[98861,"98862"]', '[98861,98861]', '[]'] as $value) {
            $response = $this->http->request('POST', 'api/reorder-collection.php', [
                'cookies' => $this->role('admin'),
                'form_params' => ['collection' => 98860, 'order' => $value],
                'http_errors' => false
            ]);
            self::assertSame(400, $response->getStatusCode(), $value);
        }
        self::assertSame([98861, 98862], array_map('intval', array_column(
            $this->sql->getRows('SELECT album_id AS id FROM album_collection_memberships WHERE collection_id = 98860 ORDER BY sortOrder'), 'id'
        )));
    }

    public function testCollectionReadsAndMutationsRejectIncorrectTargets(): void {
        foreach (['get-collection.php?id=98861', 'get-collection.php?id=999999'] as $url) {
            $response = $this->http->request('GET', 'api/' . $url, [
                'cookies' => $this->role('admin'), 'http_errors' => false
            ]);
            self::assertSame(400, $response->getStatusCode(), $url);
        }
        foreach ([
            ['delete-collection.php', ['id' => 98861]],
            ['update-collection.php', ['id' => 98861, 'name' => 'Denied']]
        ] as [$url, $params]) {
            $response = $this->http->request('POST', 'api/' . $url, [
                'cookies' => $this->role('admin'), 'form_params' => $params,
                'http_errors' => false
            ]);
            self::assertSame(400, $response->getStatusCode(), $url);
        }
        self::assertNotNull($this->sql->getRow('SELECT id FROM albums WHERE id = 98861'));
    }

    public function testCoverCandidatePaginationValidationDoesNotLeakImages(): void {
        foreach (['-1', 'abc'] as $start) {
            $response = $this->http->request('GET',
                'api/get-cover-candidates.php?album=98861&start=' . $start, [
                    'cookies' => $this->role('admin'), 'http_errors' => false
                ]);
            self::assertSame(400, $response->getStatusCode(), $start);
        }
        foreach (['0', '61', 'abc'] as $count) {
            $response = $this->http->request('GET',
                'api/get-cover-candidates.php?album=98861&count=' . $count, [
                    'cookies' => $this->role('admin'), 'http_errors' => false
                ]);
            self::assertSame(400, $response->getStatusCode(), $count);
        }
        $denied = $this->http->request('GET', 'api/get-cover-candidates.php?album=98861', [
            'http_errors' => false
        ]);
        self::assertSame(403, $denied->getStatusCode());
    }

    public function testGuestCannotMutateCollectionsOrAlbumCovers(): void {
        foreach ([
            ['delete-collection.php', ['id' => 98860]],
            ['update-collection.php', ['id' => 98860, 'name' => 'Changed']],
            ['reorder-collection.php', ['collection' => 98860, 'order' => '[98862,98861]']],
            ['set-album-parent.php', ['album' => 98861, 'parent' => '', 'collection' => 98860]],
            ['set-album-cover.php', ['album' => 98861, 'image' => '']]
        ] as [$endpoint, $params]) {
            $response = $this->http->request('POST', 'api/' . $endpoint, [
                'form_params' => $params, 'http_errors' => false
            ]);
            self::assertSame(401, $response->getStatusCode(), $endpoint);
        }
        self::assertSame(1, $this->sql->getRowCount(
            'SELECT 1 FROM album_collection_memberships WHERE collection_id = 98860 AND album_id = 98861'
        ));
    }

    public function testCreateCollectionRejectsInvalidMetadata(): void {
        foreach ([
            ['name' => ''],
            ['name' => 'Invalid date', 'date' => 'not-a-date']
        ] as $params) {
            $response = $this->http->request('POST', 'api/create-collection.php', [
                'cookies' => $this->role('admin'),
                'form_params' => $params,
                'http_errors' => false
            ]);
            self::assertSame(400, $response->getStatusCode());
        }
    }

    public function testUploaderCanEditUnsharedCollectionMetadataButCannotSetAccessCode(): void {
        $this->sql->executeStatement('UPDATE albums SET code = NULL WHERE id = 98860');
        $response = $this->http->request('POST', 'api/update-collection.php', [
            'cookies' => $this->role('uploader'),
            'form_params' => ['id' => 98860, 'name' => 'Owned collection', 'description' => 'Updated'],
            'http_errors' => false
        ]);
        self::assertSame(200, $response->getStatusCode());
        $row = $this->sql->getRow('SELECT name, description, code FROM albums WHERE id = 98860');
        self::assertSame('Owned collection', $row['name']);
        self::assertSame('Updated', $row['description']);
        self::assertNull($row['code']);
    }

    public function testUploaderCannotEditSharedCollectionMetadata(): void {
        $response = $this->http->request('POST', 'api/update-collection.php', [
            'cookies' => $this->role('uploader'),
            'form_params' => ['id' => 98860, 'name' => 'Unauthorized update'],
            'http_errors' => false
        ]);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('Mitzvah collection', $this->sql->getRow(
            'SELECT name FROM albums WHERE id = 98860'
        )['name']);
    }

    public function testCollectionOrOrdinaryAlbumCannotBecomeAChildOfAnOrdinaryAlbum(): void {
        foreach ([
            ['album' => 98860, 'parent' => 98863],
            ['album' => 98861, 'parent' => 98862]
        ] as $params) {
            $response = $this->http->request('POST', 'api/set-album-parent.php', [
                'cookies' => $this->role('admin'),
                'form_params' => $params,
                'http_errors' => false
            ]);
            self::assertSame(400, $response->getStatusCode());
        }
        self::assertSame(1, $this->sql->getRowCount(
            'SELECT 1 FROM album_collection_memberships WHERE collection_id = 98860 AND album_id = 98861'
        ));
    }

    public function testCollectionDownloadPreviewValidatesAccessAndMethods(): void {
        foreach (['get-collection-download-preview.php'] as $endpoint) {
            $invalid = $this->http->request('GET', 'api/' . $endpoint . '?collection=98861', [
                'cookies' => $this->role('admin'), 'http_errors' => false
            ]);
            self::assertSame(400, $invalid->getStatusCode(), $endpoint);
            $guest = $this->http->request('GET', 'api/' . $endpoint . '?collection=98860', [
                'http_errors' => false
            ]);
            self::assertSame(403, $guest->getStatusCode(), $endpoint);
            $wrongMethod = $this->http->request('POST', 'api/' . $endpoint, [
                'http_errors' => false
            ]);
            self::assertSame(405, $wrongMethod->getStatusCode(), $endpoint);
        }
    }

    public function testCollectionDownloadPreviewHonorsMixedRightsWithoutExposingOriginalPaths(): void {
        $this->sql->executeStatement(
            "INSERT INTO album_images (album, title, sequence, caption, location, width, height, active)
             VALUES (98861, 'Eligible', 1, '', '/albums/api-bimah/allowed.jpg', 400, 300, 1),
                    (98862, 'Denied', 1, '', '/albums/api-party/denied.jpg', 400, 300, 1)"
        );
        $this->sql->executeStatement('INSERT INTO albums_for_users (user, album) VALUES (3, 98860)');
        $this->sql->executeStatement(
            "INSERT INTO download_rights (user, album, image) VALUES ('3', '98861', '*')"
        );
        try {
            $response = $this->http->request('GET', 'api/get-collection-download-preview.php?collection=98860', [
                'cookies' => $this->role('client')
            ]);
            self::assertSame(200, $response->getStatusCode());
            $data = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(2, $data['total']);
            self::assertSame(1, $data['eligible']);
            self::assertSame([1, 0], array_map('intval', array_column($data['groups'], 'eligible')));
            self::assertStringNotContainsString('/albums/', (string)$response->getBody());
            self::assertStringNotContainsString('download_rights', (string)$response->getBody());
        } finally {
            $this->sql->executeStatement(
                "DELETE FROM download_rights WHERE user = '3' AND album = '98861'"
            );
            $this->sql->executeStatement('DELETE FROM albums_for_users WHERE user = 3 AND album = 98860');
        }
    }

    public function testAlbumDownloadPreviewReportsActualRightsForAllAndFavorites(): void {
        $this->sql->executeStatement(
            "INSERT INTO album_images (album, title, sequence, caption, location, width, height, active)
             VALUES (98861, 'First', 1, '', '/albums/api-bimah/first.jpg', 400, 300, 1),
                    (98861, 'Second', 2, '', '/albums/api-bimah/second.jpg', 400, 300, 1)"
        );
        $photos = $this->sql->getRows(
            'SELECT id FROM album_images WHERE album = 98861 ORDER BY sequence'
        );
        $this->sql->executeStatement('INSERT INTO albums_for_users (user, album) VALUES (3, 98860)');
        $this->sql->executeStatement(
            'INSERT INTO download_rights (user, album, image) VALUES (?, ?, ?)',
            ['3', '98861', (string)$photos[0]['id']]
        );
        try {
            $all = $this->http->request('GET',
                'api/get-album-download-preview.php?album=98861&what=all', [
                    'cookies' => $this->role('client')
                ]
            );
            self::assertSame(200, $all->getStatusCode());
            $json = json_decode((string)$all->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['total' => 2, 'eligible' => 1], $json);
            self::assertStringNotContainsString('/albums/', (string)$all->getBody());

            $second = $this->http->request('GET',
                'api/get-album-download-preview.php?album=98861&what=2', [
                    'cookies' => $this->role('client')
                ]
            );
            self::assertSame(['total' => 1, 'eligible' => 0],
                json_decode((string)$second->getBody(), true, 512, JSON_THROW_ON_ERROR));

            $admin = $this->http->request('GET',
                'api/get-album-download-preview.php?album=98861&what=all', [
                    'cookies' => $this->role('admin')
                ]
            );
            self::assertSame(['total' => 2, 'eligible' => 2],
                json_decode((string)$admin->getBody(), true, 512, JSON_THROW_ON_ERROR));
        } finally {
            $this->sql->executeStatement(
                "DELETE FROM download_rights WHERE user = '3' AND album = '98861'"
            );
            $this->sql->executeStatement(
                'DELETE FROM albums_for_users WHERE user = 3 AND album = 98860'
            );
        }
    }

    public function testAlbumPreviewZeroEligibleAgreesWithLegacyDownloadRejection(): void {
        $this->sql->executeStatement(
            "INSERT INTO album_images (album, title, sequence, caption, location, width, height, active)
             VALUES (98861, 'Unlicensed', 1, '', '/albums/api-bimah/unlicensed.jpg', 400, 300, 1)"
        );
        $this->sql->executeStatement(
            'INSERT INTO albums_for_users (user, album) VALUES (3, 98860)'
        );
        try {
            $cookies = $this->role('client');
            $preview = $this->http->request('GET',
                'api/get-album-download-preview.php?album=98861&what=all',
                ['cookies' => $cookies]
            );
            self::assertSame(200, $preview->getStatusCode());
            self::assertSame(['total' => 1, 'eligible' => 0],
                json_decode((string)$preview->getBody(), true, 512, JSON_THROW_ON_ERROR));

            $actualDownload = $this->http->request('POST',
                'api/download-selected-images.php', [
                    'cookies' => $cookies,
                    'form_params' => ['album' => 98861, 'what' => 'all'],
                    'http_errors' => false
                ]
            );
            self::assertSame(400, $actualDownload->getStatusCode());
            self::assertStringContainsString('no files available',
                strtolower((string)$actualDownload->getBody()));
        } finally {
            $this->sql->executeStatement(
                'DELETE FROM albums_for_users WHERE user = 3 AND album = 98860'
            );
        }
    }

    public function testAlbumDownloadPreviewRejectsUnauthorizedOrMalformedSelections(): void {
        $denied = $this->http->request('GET',
            'api/get-album-download-preview.php?album=98861&what=all', ['http_errors' => false]);
        self::assertSame(403, $denied->getStatusCode());

        $method = $this->http->request('POST', 'api/get-album-download-preview.php',
            ['form_params' => ['album' => 98861, 'what' => 'all'], 'http_errors' => false]);
        self::assertSame(405, $method->getStatusCode());

        $missingSelection = $this->http->request('GET',
            'api/get-album-download-preview.php?album=98861',
            ['cookies' => $this->role('admin'), 'http_errors' => false]);
        self::assertSame(400, $missingSelection->getStatusCode());

        $collectionTarget = $this->http->request('GET',
            'api/get-album-download-preview.php?album=98860&what=all',
            ['cookies' => $this->role('admin'), 'http_errors' => false]);
        self::assertSame(400, $collectionTarget->getStatusCode());

        foreach (['bogus', '-1', '2 OR 1=1'] as $what) {
            $invalid = $this->http->request('GET',
                'api/get-album-download-preview.php?album=98861&what=' . rawurlencode($what),
                ['cookies' => $this->role('admin'), 'http_errors' => false]);
            self::assertSame(400, $invalid->getStatusCode());
        }
    }

    public function testCollectionPreviewRemainsLightweightAndPreparationRejectsOversizedZip(): void {
        $folder = dirname(__DIR__, 2) . '/content/albums/api-bimah';
        if (!is_dir($folder)) {
            mkdir($folder, 0775, true);
        }
        $path = $folder . '/too-large-98861.jpg';
        $handle = fopen($path, 'wb');
        self::assertNotFalse($handle);
        try {
            self::assertTrue(ftruncate($handle, CollectionDownloadArchive::MAX_BYTES + 1));
        } finally {
            fclose($handle);
        }
        $this->sql->executeStatement(
            "INSERT INTO album_images (album, title, sequence, caption, location, width, height, active)
             VALUES (98861, 'Large original', 1, '', '/albums/api-bimah/too-large-98861.jpg', 400, 300, 1)"
        );
        $this->sql->executeStatement('INSERT INTO albums_for_users (user, album) VALUES (3, 98860)');
        $this->sql->executeStatement(
            "INSERT INTO download_rights (user, album, image) VALUES ('3', '98861', '*')"
        );
        try {
            $cookies = $this->role('client');
            $preview = $this->http->request('GET',
                'api/get-collection-download-preview.php?collection=98860', ['cookies' => $cookies]
            );
            self::assertSame(200, $preview->getStatusCode());
            $payload = json_decode((string)$preview->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(1, $payload['eligible']);
            self::assertFalse($payload['overLimit']);
            self::assertArrayNotHasKey('overBytes', $payload);
            self::assertArrayNotHasKey('maxBytesMiB', $payload);
            self::assertArrayNotHasKey('unavailable', $payload);
            self::assertStringNotContainsString('/albums/', (string)$preview->getBody());

            $prepare = $this->http->request('POST', 'api/prepare-collection-download.php', [
                'cookies' => $cookies, 'form_params' => ['collection' => 98860],
                'http_errors' => false
            ]);
            self::assertSame(413, $prepare->getStatusCode(), (string)$prepare->getBody());
            self::assertStringContainsString('2 GiB',
                (string)$prepare->getBody());
        } finally {
            $this->sql->executeStatement(
                "DELETE FROM download_rights WHERE user = '3' AND album = '98861'"
            );
            $this->sql->executeStatement('DELETE FROM albums_for_users WHERE user = 3 AND album = 98860');
            if (is_file($path)) unlink($path);
        }
    }

    public function testCollectionDownloadPreparationDeniesRequestsWithoutRightsAndInvalidTokens(): void {
        $this->sql->executeStatement('INSERT INTO albums_for_users (user, album) VALUES (3, 98860)');
        try {
            $denied = $this->http->request('POST', 'api/prepare-collection-download.php', [
                'cookies' => $this->role('client'),
                'form_params' => ['collection' => 98860], 'http_errors' => false
            ]);
            self::assertSame(400, $denied->getStatusCode());
            $wrongMethod = $this->http->request('GET', 'api/prepare-collection-download.php', [
                'http_errors' => false
            ]);
            self::assertSame(405, $wrongMethod->getStatusCode());
            $unknown = $this->http->request('GET',
                'api/download-collection-file.php?token=' . str_repeat('a', 64),
                ['http_errors' => false]
            );
            self::assertSame(404, $unknown->getStatusCode());
        } finally {
            $this->sql->executeStatement('DELETE FROM albums_for_users WHERE user = 3 AND album = 98860');
        }
    }

    public function testCollectionArchiveRequiresCurrentRightsAndUsesSessionBoundPrivateZip(): void {
        $folder = dirname(__DIR__, 2) . '/content/albums/api-bimah';
        if (!is_dir($folder)) {
            mkdir($folder, 0775, true);
        }
        $file = $folder . '/collection-api-test-98861.jpg';
        file_put_contents($file, 'original-photo-bytes');
        $this->sql->executeStatement(
            "INSERT INTO album_images (album, title, sequence, caption, location, width, height, active)
             VALUES (98861, 'Download test', 1, '', '/albums/api-bimah/collection-api-test-98861.jpg', 400, 300, 1)"
        );
        $this->sql->executeStatement('INSERT INTO albums_for_users (user, album) VALUES (3, 98860)');
        $this->sql->executeStatement(
            "INSERT INTO download_rights (user, album, image) VALUES ('3', '98861', '*')"
        );
        try {
            $cookies = $this->role('client');
            $prepared = $this->http->request('POST', 'api/prepare-collection-download.php', [
                'cookies' => $cookies, 'form_params' => ['collection' => 98860],
                'http_errors' => false
            ]);
            self::assertSame(200, $prepared->getStatusCode(), (string)$prepared->getBody());
            $payload = json_decode((string)$prepared->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(1, $payload['count']);
            self::assertMatchesRegularExpression(
                '#^/api/download-collection-file.php\\?token=[a-f0-9]{64}$#',
                $payload['url']
            );
            $download = $this->http->request('GET', ltrim($payload['url'], '/'), [
                'cookies' => $cookies, 'http_errors' => false
            ]);
            self::assertSame(200, $download->getStatusCode());
            self::assertSame('application/zip', $download->getHeaderLine('Content-Type'));
            self::assertSame('PK', substr((string)$download->getBody(), 0, 2));
            $replay = $this->http->request('GET', ltrim($payload['url'], '/'), [
                'cookies' => $cookies, 'http_errors' => false
            ]);
            self::assertSame(404, $replay->getStatusCode());

            $preparedAgain = $this->http->request('POST', 'api/prepare-collection-download.php', [
                'cookies' => $cookies, 'form_params' => ['collection' => 98860],
                'http_errors' => false
            ]);
            self::assertSame(200, $preparedAgain->getStatusCode());
            $secondUrl = json_decode((string)$preparedAgain->getBody(), true, 512, JSON_THROW_ON_ERROR)['url'];
            $this->sql->executeStatement("DELETE FROM download_rights WHERE user = '3' AND album = '98861'");
            $revoked = $this->http->request('GET', ltrim($secondUrl, '/'), [
                'cookies' => $cookies, 'http_errors' => false
            ]);
            self::assertSame(403, $revoked->getStatusCode());
        } finally {
            $this->sql->executeStatement("DELETE FROM download_rights WHERE user = '3' AND album = '98861'");
            $this->sql->executeStatement('DELETE FROM albums_for_users WHERE user = 3 AND album = 98860');
            unlink($file);
        }
    }

    public function testSelectedCoverCanBeClearedWithoutDeletingAnyPhoto(): void {
        $this->sql->executeStatement(
            "INSERT INTO album_images (album, title, sequence, caption, location, width, height, active)
             VALUES (98861, 'Photo', 1, '', '/albums/api-bimah/test.jpg', 400, 300, 1)"
        );
        $imageId = (int)$this->sql->getRow(
            'SELECT id FROM album_images WHERE album = 98861 ORDER BY id DESC LIMIT 1'
        )['id'];
        $set = $this->http->request('POST', 'api/set-album-cover.php', [
            'cookies' => $this->role('admin'),
            'form_params' => ['album' => 98861, 'image' => $imageId],
            'http_errors' => false
        ]);
        self::assertSame(200, $set->getStatusCode());
        $clear = $this->http->request('POST', 'api/set-album-cover.php', [
            'cookies' => $this->role('admin'),
            'form_params' => ['album' => 98861, 'image' => ''],
            'http_errors' => false
        ]);
        self::assertSame(200, $clear->getStatusCode());
        self::assertNull($this->sql->getRow('SELECT coverImage FROM albums WHERE id = 98861')['coverImage']);
        self::assertSame(1, $this->sql->getRowCount('SELECT id FROM album_images WHERE id = ?', [$imageId]));
    }
}
