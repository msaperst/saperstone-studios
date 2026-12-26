<?php

namespace coverage\unit;

use CollectionDownloadArchive;
use CollectionDownloads;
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
        $gib = 1024 * 1024 * 1024;
        self::assertSame(2 * $gib, CollectionDownloadArchive::MAX_BYTES);
        self::assertSame(8 * $gib, CollectionDownloadArchive::MAX_PENDING_BYTES);
        CollectionDownloadArchive::assertCapacity(0, 0, 5 * $gib, 2 * $gib);
        CollectionDownloadArchive::assertCapacity(7, 5 * $gib, 5 * $gib, 2 * $gib);
        foreach ([
            [8, 0, 5 * $gib, 0],
            [0, 8 * $gib, 5 * $gib, 0],
            [0, 0, 3 * $gib, 0],
            [0, 7 * $gib, 5 * $gib, 1 * $gib]
        ] as $limits) {
            try {
                CollectionDownloadArchive::assertCapacity(...$limits);
                self::fail('Expected capacity limit rejection');
            } catch (\\RuntimeException $exception) {
                self::assertSame('Download storage is busy. Please try again later.', $exception->getMessage());
            }
        }
    }

    public function testFailedAtomicPublicationRemovesStagingFile(): void {
        $root = sys_get_temp_dir() . '/archive-publish-failure-' . bin2hex(random_bytes(12));
        mkdir($root);
        mkdir($root . '/destination');
        file_put_contents($root . '/image.jpg', 'original bytes');
        try {
            try {
                CollectionDownloadArchive::createFromFiles($root . '/destination', [
                    ['source' => $root . '/image.jpg', 'entry' => 'Album/101-image.jpg']
                ]);
                self::fail('Replacing an existing directory with a ZIP should fail');
            } catch (\RuntimeException $exception) {
                self::assertSame('Unable to publish archive', $exception->getMessage());
            }
            self::assertSame([], glob($root . '/.*.zip') ?: [],
                'Failed archive must not leave a partial staging ZIP');
            self::assertDirectoryExists($root . '/destination');
        } finally {
            unlink($root . '/image.jpg');
            rmdir($root . '/destination');
            rmdir($root);
        }
    }

    public function testArchiveCannotBePublishedIntoMissingDirectory(): void {
        $root = sys_get_temp_dir() . '/archive-invalid-output-' . bin2hex(random_bytes(12));
        $source = tempnam(sys_get_temp_dir(), 'archive-image-');
        file_put_contents($source, 'original bytes');
        try {
            $target = $root . '/not-created.zip';
            try {
                CollectionDownloadArchive::createFromFiles($target, [
                    ['source' => $source, 'entry' => 'Album/5.jpg']
                ]);
                self::fail('Archive unexpectedly published to missing directory');
            } catch (\RuntimeException $exception) {
                self::assertContains($exception->getMessage(), [
                    'Unable to create archive', 'Archive creation failed'
                ]);
                self::assertFileDoesNotExist($target);
            }
        } finally {
            unlink($source);
            self::assertDirectoryDoesNotExist($root);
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
    public function testArchiveValidationRejectsUnsafeNamesEmptySelectionAndMissingFiles(): void {
        $root = sys_get_temp_dir() . '/collection-invalid-' . bin2hex(random_bytes(8));
        mkdir($root);
        file_put_contents($root . '/image.jpg', 'image');
        try {
            foreach ([
                [],
                [['source' => $root . '/image.jpg', 'entry' => '../image.jpg']],
                [['source' => $root . '/image.jpg', 'entry' => '/absolute.jpg']],
                [['source' => $root . '/image.jpg', 'entry' => '']],
                [['source' => $root . '/image.jpg', 'entry' => "safe/invalid\0.jpg"]],
                [['source' => $root . '/missing.jpg', 'entry' => 'safe/1.jpg']]
            ] as $entries) {
                $target = $root . '/invalid.zip';
                try {
                    CollectionDownloadArchive::createFromFiles($target, $entries);
                    self::fail('Unsafe archive entry was accepted');
                } catch (\RuntimeException $exception) {
                    self::assertFileDoesNotExist($target);
                }
            }
        } finally {
            unlink($root . '/image.jpg');
            rmdir($root);
        }
    }

    public function testExpiredArchiveCleanupRetainsRecentFiles(): void {
        $directory = CollectionDownloadArchive::privateDirectory();
        $old = $directory . '/' . bin2hex(random_bytes(12)) . '.zip';
        $recent = $directory . '/' . bin2hex(random_bytes(12)) . '.zip';
        $staging = $directory . '/.' . bin2hex(random_bytes(12)) . '.zip';
        foreach ([$old, $recent, $staging] as $path) {
            file_put_contents($path, 'dummy');
        }
        try {
            touch($old, time() - CollectionDownloadArchive::LIFETIME_SECONDS - 20);
            touch($staging, time() - CollectionDownloadArchive::LIFETIME_SECONDS - 20);
            CollectionDownloadArchive::cleanupExpired();
            self::assertFileDoesNotExist($old);
            self::assertFileDoesNotExist($staging);
            self::assertFileExists($recent);
        } finally {
            foreach ([$old, $recent, $staging] as $path) {
                if (is_file($path)) unlink($path);
            }
        }
    }

    public function testInvalidProtectedSourcePathsAreRejected(): void {
        foreach (['', '/etc/passwd', '/albums/../secrets.jpg',
            '/albums/personal/../secret.jpg', "/albums/private/invalid\0.jpg"] as $path) {
            try {
                CollectionDownloadArchive::resolveSource($path);
                self::fail('Invalid protected image location was allowed');
            } catch (\RuntimeException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testBuildRejectsEmptyAndExcessivelyLargeSelectionsBeforeIO(): void {
        foreach ([[], array_fill(0, CollectionDownloads::MAX_IMAGES + 1, [
            'id' => 1, 'album' => 1, 'albumName' => 'Album',
            'albumLocation' => 'album', 'location' => '/albums/album/test.jpg'
        ])] as $selection) {
            try {
                CollectionDownloadArchive::build($selection);
                self::fail('Invalid archive selection accepted');
            } catch (\RuntimeException $exception) {
                self::assertSame('Invalid download selection', $exception->getMessage());
            }
        }
    }

}
