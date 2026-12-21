<?php

namespace coverage\unit;

use CollectionDownloadArchive;
use PHPUnit\Framework\TestCase;
use ZipArchive;

require_once dirname(__DIR__, 3) . '/src/autoloader.php';

class CollectionDownloadArchiveUnitTest extends TestCase {
    public function testArchiveRetainsSeparateAlbumFoldersAndOriginalBytes(): void {
        $root = sys_get_temp_dir() . '/collection-archive-' . bin2hex(random_bytes(8));
        mkdir($root);
        file_put_contents($root . '/first.jpg', 'first original');
        file_put_contents($root . '/second.jpg', 'second original');
        try {
            $archive = $root . '/collection.zip';
            CollectionDownloadArchive::createFromFiles($archive, [
                ['source' => $root . '/first.jpg', 'entry' => 'Ceremony/101-IMG_001.jpg'],
                ['source' => $root . '/second.jpg', 'entry' => 'Reception/201-IMG_001.jpg']
            ]);
            $reader = new ZipArchive();
            self::assertTrue($reader->open($archive) === true);
            self::assertSame('first original', $reader->getFromName('Ceremony/101-IMG_001.jpg'));
            self::assertSame('second original', $reader->getFromName('Reception/201-IMG_001.jpg'));
            self::assertSame(2, $reader->numFiles);
            $reader->close();
        } finally {
            foreach (glob($root . '/*') ?: [] as $path) unlink($path);
            rmdir($root);
        }
    }

    public function testArchiveRejectsImagePathsOutsideTheirOwningAlbum(): void {
        $this->expectException(\RuntimeException::class);
        CollectionDownloadArchive::build([
            [
                'id' => 101, 'album' => 11, 'albumName' => 'Ceremony',
                'albumLocation' => 'ceremony',
                'location' => '/albums/someone-else/secret.jpg'
            ]
        ]);
    }

    public function testArchiveCapacityEnforcesGlobalDiskAndConcurrencyLimits(): void {
        CollectionDownloadArchive::assertCapacity(0, 0, 4 * 1024 * 1024 * 1024);
        foreach ([
            [8, 0, 4 * 1024 * 1024 * 1024],
            [0, 1024 * 1024 * 1024, 4 * 1024 * 1024 * 1024],
            [0, 0, 100],
            [0, 950 * 1024 * 1024, 4 * 1024 * 1024 * 1024, 100 * 1024 * 1024]
        ] as $limits) {
            try {
                CollectionDownloadArchive::assertCapacity(...$limits);
                self::fail('Expected capacity limit rejection');
            } catch (\RuntimeException $exception) {
                self::assertSame('Download storage is busy. Please try again later.', $exception->getMessage());
            }
        }
    }

    public function testMissingSourceNeverPublishesIncompleteArchive(): void {
        $path = sys_get_temp_dir() . '/collection-missing-' . bin2hex(random_bytes(8)) . '.zip';
        try {
            $this->expectException(\RuntimeException::class);
            CollectionDownloadArchive::createFromFiles($path, [
                ['source' => '/nonexistent/image.jpg', 'entry' => 'Album/1-image.jpg']
            ]);
        } finally {
            self::assertFileDoesNotExist($path);
        }
    }
}
