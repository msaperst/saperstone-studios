<?php

namespace coverage\unit;

use CollectionDownloadEligibility;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/src/autoloader.php';

class CollectionDownloadEligibilityUnitTest extends TestCase {
    private const IMAGES = [
        ['id' => 101, 'album' => 11, 'owner' => 4, 'location' => '/albums/a/IMG_001.jpg'],
        ['id' => 102, 'album' => 11, 'owner' => 4, 'location' => '/albums/a/IMG_002.jpg'],
        ['id' => 201, 'album' => 12, 'owner' => 5, 'location' => '/albums/b/IMG_001.jpg'],
    ];

    public function testCollectionViewingWithoutDownloadRightsSelectsNothing(): void {
        self::assertSame([], CollectionDownloadEligibility::filter(
            self::IMAGES, [], 3, false, false
        ));
    }

    public function testRightsAreEvaluatedForEachAlbumAndEachImage(): void {
        $grants = [
            ['user' => '3', 'album' => '11', 'image' => '*'],
            ['user' => '3', 'album' => '12', 'image' => '201'],
        ];
        self::assertSame([101, 102, 201], array_map('intval', array_column(
            CollectionDownloadEligibility::filter(self::IMAGES, $grants, 3, false, false), 'id'
        )));
        $onlyOne = [['user' => '3', 'album' => '11', 'image' => '101']];
        self::assertSame([101], array_map('intval', array_column(
            CollectionDownloadEligibility::filter(self::IMAGES, $onlyOne, 3, false, false), 'id'
        )));
    }

    public function testWildcardAndPublicRightsCannotLeakIntoUnrelatedAlbums(): void {
        $grants = [['user' => '0', 'album' => '11', 'image' => '*']];
        self::assertSame([101, 102], array_map('intval', array_column(
            CollectionDownloadEligibility::filter(self::IMAGES, $grants, 7, false, false), 'id'
        )));
        $globalGrant = [['user' => '7', 'album' => '*', 'image' => '*']];
        self::assertCount(3, CollectionDownloadEligibility::filter(
            self::IMAGES, $globalGrant, 7, false, false
        ));
    }

    public function testGlobalAnonymousWildcardDoesNotExpandExistingDownloadEndpointRights(): void {
        // The legacy ZIP endpoint accepts public grants for named albums,
        // but not a blanket public download grant across every album.
        $grants = [['user' => '0', 'album' => '*', 'image' => '*']];
        self::assertSame([], CollectionDownloadEligibility::filter(
            self::IMAGES, $grants, 7, false, false
        ));
    }

    public function testAdminAndOwnedUploaderCanDownloadManagedAlbums(): void {
        self::assertCount(3, CollectionDownloadEligibility::filter(
            self::IMAGES, [], 1, true, false
        ));
        self::assertSame([101, 102], array_map('intval', array_column(
            CollectionDownloadEligibility::filter(self::IMAGES, [], 4, false, true), 'id'
        )));
    }

    public function testGuestIpFavoriteIdentityDoesNotCreateDownloadPermission(): void {
        $grants = [['user' => '192.0.2.5', 'album' => '12', 'image' => '201']];
        // Download rights use account IDs or public user 0, unlike guest
        // favorite identity which is IP-based.
        self::assertSame([], CollectionDownloadEligibility::filter(
            self::IMAGES, $grants, 0, false, false
        ));
    }

    public function testIdenticallyNamedAlbumsGetDifferentArchiveFolders(): void {
        $images = [
            ['album' => 11, 'albumName' => 'Ceremony'],
            ['album' => 11, 'albumName' => 'Ceremony'],
            ['album' => 12, 'albumName' => 'Ceremony'],
            ['album' => 13, 'albumName' => 'Reception']
        ];
        self::assertSame([
            11 => 'Ceremony-11',
            12 => 'Ceremony-12',
            13 => 'Reception'
        ], CollectionDownloadEligibility::folderNames($images));
    }

    public function testArchiveNamesAreGroupedAndCollisionSafe(): void {
        self::assertSame('Ceremony/101-IMG_001.jpg',
            CollectionDownloadEligibility::archiveName('Ceremony', self::IMAGES[0]));
        self::assertSame('Reception/201-IMG_001.jpg',
            CollectionDownloadEligibility::archiveName('Reception', self::IMAGES[2]));
        self::assertSame('Unsafe/201-IMG_001.jpg',
            CollectionDownloadEligibility::archiveName('../Unsafe', self::IMAGES[2]));
    }
}
