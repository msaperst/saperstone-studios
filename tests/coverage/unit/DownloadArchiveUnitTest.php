<?php

namespace coverage\unit;

use DownloadArchive;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'autoloader.php';

class DownloadArchiveUnitTest extends TestCase {
    public function testArchivePathsAreUniqueAndKeepAlbumName(): void {
        $first = DownloadArchive::path('Family album');
        $second = DownloadArchive::path('Family album');

        self::assertMatchesRegularExpression(
            '#^\.\./tmp/Family album \d{4}-\d{2}-\d{2} \d{2}-\d{2}-\d{2}\.[a-f0-9]{32}\.zip$#D',
            $first
        );
        self::assertNotSame($first, $second);
    }

    public function testArchivePathRemovesDirectorySeparatorsAndQuotes(): void {
        $path = DownloadArchive::path("Family/album\\\"'");
        self::assertSame('../tmp', dirname($path));
        self::assertStringStartsWith('Familyalbum ', basename($path));
    }

    public function testCleanupCommandEscapesPathAndNormalizesDelay(): void {
        $path = "../tmp/test's; dangerous.zip";
        self::assertSame(
            'sleep 60; rm -f -- ' . escapeshellarg($path),
            DownloadArchive::cleanupCommand($path, 60)
        );
        self::assertSame(
            'sleep 0; rm -f -- ' . escapeshellarg($path),
            DownloadArchive::cleanupCommand($path, -1)
        );
    }

    public function testCommandStoresImagesAndEscapesEachPath(): void {
        $archive = '../tmp/Family album.zip';
        $images = [
            '../albums/Family album/full/first image.jpg',
            "../albums/Family album/full/second's image; \$(echo unsafe).jpg"
        ];

        self::assertSame(
            'zip -0 -j -q -MM -nw ' . escapeshellarg($archive) . ' '
            . escapeshellarg($images[0]) . ' ' . escapeshellarg($images[1]),
            DownloadArchive::command($archive, $images)
        );
    }
}
