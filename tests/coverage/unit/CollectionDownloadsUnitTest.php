<?php

namespace coverage\unit;

use CollectionDownloads;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/src/autoloader.php';

/**
 * Download tokens are bound to the exact eligible media selection.
 * A collection membership, entitlement or source change must invalidate it.
 */
class CollectionDownloadsUnitTest extends TestCase {
    public function testFingerprintChangesWhenAlbumImageOrSourceChanges(): void {
        $initial = [
            ['album' => 11, 'id' => 41, 'location' => '/albums/a/image.jpg'],
            ['album' => 12, 'id' => 42, 'location' => '/albums/b/image.jpg']
        ];
        $fingerprint = CollectionDownloads::fingerprint($initial);
        self::assertSame(64, strlen($fingerprint));
        self::assertSame($fingerprint, CollectionDownloads::fingerprint($initial));

        foreach ([
            [['album' => 11, 'id' => 41, 'location' => '/albums/a/image.jpg']],
            array_reverse($initial),
            [
                ['album' => 13, 'id' => 41, 'location' => '/albums/a/image.jpg'],
                $initial[1]
            ],
            [
                ['album' => 11, 'id' => 41, 'location' => '/albums/a/changed.jpg'],
                $initial[1]
            ],
            [
                ['album' => 11, 'id' => 99, 'location' => '/albums/a/image.jpg'],
                $initial[1]
            ]
        ] as $changed) {
            self::assertNotSame($fingerprint, CollectionDownloads::fingerprint($changed));
        }
    }

    public function testFingerprintUsesOnlyPermissionRelevantIdentityFields(): void {
        $row = [
            'album' => '11',
            'id' => '42',
            'location' => '/albums/a/image.jpg',
            'albumName' => 'My gallery',
            'title' => 'Original'
        ];
        $renamed = $row;
        $renamed['albumName'] = 'Renamed gallery';
        $renamed['title'] = 'Renamed image';
        self::assertSame(
            CollectionDownloads::fingerprint([$row]),
            CollectionDownloads::fingerprint([$renamed])
        );
    }
}
