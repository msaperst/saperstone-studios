<?php

namespace coverage\unit;

use DownloadArchive;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'autoloader.php';

class DownloadArchiveUnitTest extends TestCase {
    public function testCommandStoresImagesAndEscapesEachPath(): void {
        $archive = '../tmp/Family album.zip';
        $images = [
            '../albums/Family album/full/first image.jpg',
            "../albums/Family album/full/second's image; \$(echo unsafe).jpg"
        ];

        self::assertSame(
            'zip -0 -j -q ' . escapeshellarg($archive) . ' '
            . escapeshellarg($images[0]) . ' ' . escapeshellarg($images[1]),
            DownloadArchive::command($archive, $images)
        );
    }
}
