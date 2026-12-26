<?php

namespace coverage\integration;

use CollectionDownloadArchive;
use CollectionDownloads;
use PHPUnit\Framework\TestCase;
use ZipArchive;

require_once dirname(__DIR__, 3) . '/src/autoloader.php';

/**
 * Exercises the real albums filesystem and the private ZIP lifecycle.
 * Each test creates uniquely named media and deletes only those fixtures.
 */
class CollectionDownloadArchiveIntegrationTest extends TestCase {
    private string $root;
    private string $firstDir;
    private string $secondDir;
    private array $archives = [];
    private bool $createdRoot = false;

    protected function setUp(): void {
        $this->root = dirname(__DIR__, 3) . '/public/albums';
        // The integration runner tests PHP directly, without the Docker
        // volume/symlink used in production. Create a local test-only albums
        // root when absent, and remove it after the test.
        if (!file_exists($this->root) && !is_link($this->root)) {
            self::assertTrue(mkdir($this->root, 0700, true));
            $this->createdRoot = true;
        }
        self::assertTrue(is_dir($this->root) && is_writable($this->root),
            'Album fixture storage must be writable; do not silently skip archive tests');
        $suffix = bin2hex(random_bytes(8));
        $this->firstDir = $this->root . '/collection-archive-a-' . $suffix;
        $this->secondDir = $this->root . '/collection-archive-b-' . $suffix;
        mkdir($this->firstDir, 0700);
        mkdir($this->secondDir, 0700);
        file_put_contents($this->firstDir . '/same.jpg', 'original 1');
        file_put_contents($this->secondDir . '/same.jpg', 'original 2');
    }

    protected function tearDown(): void {
        foreach ($this->archives as $archive) {
            CollectionDownloadArchive::remove($archive);
        }
        foreach ([$this->firstDir ?? '', $this->secondDir ?? ''] as $dir) {
            if (!is_dir($dir)) continue;
            foreach (glob($dir . '/*') ?: [] as $file) unlink($file);
            rmdir($dir);
        }
        if ($this->createdRoot) {
            rmdir($this->root);
        }
    }

    private function image(string $directory, int $albumId, int $imageId): array {
        return [
            'id' => $imageId,
            'album' => $albumId,
            'albumName' => 'Same name',
            'albumLocation' => basename($directory),
            'location' => '/albums/' . basename($directory) . '/same.jpg'
        ];
    }

    public function testBuildPublishesPrivateGroupedZipWithDistinctAlbumFolders(): void {
        $path = CollectionDownloadArchive::build([
            $this->image($this->firstDir, 301, 401),
            $this->image($this->secondDir, 302, 402)
        ]);
        $this->archives[] = $path;
        self::assertSame(CollectionDownloadArchive::privateDirectory(), dirname($path));
        self::assertFileExists($path);

        $zip = new ZipArchive();
        self::assertTrue($zip->open($path) === true);
        self::assertSame('original 1', $zip->getFromName('Same name-301/401-same.jpg'));
        self::assertSame('original 2', $zip->getFromName('Same name-302/402-same.jpg'));
        self::assertSame(2, $zip->numFiles);
        $zip->close();
    }

    public function testPreviewAndBuildUseSameBoundedProtectedSourceSelection(): void {
        $images = [
            $this->image($this->firstDir, 301, 401),
            $this->image($this->secondDir, 302, 402)
        ];
        $inspection = CollectionDownloadArchive::inspectSelection($images);
        self::assertFalse($inspection['overBytes']);
        self::assertSame(strlen('original 1') + strlen('original 2'), $inspection['bytes']);
        self::assertCount(2, $inspection['entries']);

        $fullDir = $this->firstDir . '/full';
        self::assertTrue(mkdir($fullDir, 0700));
        file_put_contents($fullDir . '/same.jpg', str_repeat('x', 80));
        try {
            $inspection = CollectionDownloadArchive::inspectSelection($images);
            self::assertSame(80 + strlen('original 2'), $inspection['bytes']);
            self::assertSame(realpath($fullDir . '/same.jpg'), $inspection['entries'][0]['source']);
        } finally {
            unlink($fullDir . '/same.jpg');
            rmdir($fullDir);
        }
    }

    public function testPreviewBlocksOversizedZipBeforePublication(): void {
        $large = $this->firstDir . '/large.jpg';
        $handle = fopen($large, 'wb');
        self::assertNotFalse($handle);
        try {
            self::assertTrue(ftruncate($handle, CollectionDownloadArchive::MAX_BYTES + 1));
        } finally {
            fclose($handle);
        }
        $row = $this->image($this->firstDir, 301, 401);
        $row['location'] = '/albums/' . basename($this->firstDir) . '/large.jpg';
        $inspection = CollectionDownloadArchive::inspectSelection([$row]);
        self::assertTrue($inspection['overBytes']);
        self::assertGreaterThan(CollectionDownloadArchive::MAX_BYTES, $inspection['bytes']);
        self::assertSame([], $inspection['entries']);
    }

    public function testPreviewRejectsMissingOriginalWithoutLeakingLocation(): void {
        $row = $this->image($this->firstDir, 301, 401);
        $row['location'] = '/albums/' . basename($this->firstDir) . '/absent.jpg';
        $this->expectException(\\RuntimeException::class);
        $this->expectExceptionMessage('Album image is missing');
        CollectionDownloadArchive::inspectSelection([$row]);
    }

    public function testBuildRejectsOversizedOriginalWithoutPublishingArchive(): void {
        $huge = $this->firstDir . '/large.jpg';
        $handle = fopen($huge, 'wb');
        self::assertNotFalse($handle);
        try {
            self::assertTrue(ftruncate($handle, CollectionDownloadArchive::MAX_BYTES + 1));
        } finally {
            fclose($handle);
        }
        $row = $this->image($this->firstDir, 301, 401);
        $row['location'] = '/albums/' . basename($this->firstDir) . '/large.jpg';
        try {
            CollectionDownloadArchive::build([$row]);
            self::fail('Oversize private ZIP was accepted');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('too large', $exception->getMessage());
        }
    }

    public function testBuildRefusesWhenTooManyArchivesArePending(): void {
        $directory = CollectionDownloadArchive::privateDirectory();
        $pending = [];
        try {
            for ($i = 0; $i < CollectionDownloadArchive::MAX_PENDING_ARCHIVES; ++$i) {
                $path = $directory . '/' . bin2hex(random_bytes(16)) . '.zip';
                file_put_contents($path, 'pending private archive');
                $pending[] = $path;
            }
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Download storage is busy');
            CollectionDownloadArchive::build([
                $this->image($this->firstDir, 301, 401)
            ]);
        } finally {
            foreach ($pending as $path) {
                if (is_file($path)) unlink($path);
            }
        }
    }

    public function testResolveSourceUsesOriginalFullResolutionWhenPresent(): void {
        $fullDir = $this->firstDir . '/full';
        mkdir($fullDir, 0700);
        file_put_contents($fullDir . '/same.jpg', 'full resolution original');
        try {
            $location = '/albums/' . basename($this->firstDir) . '/same.jpg';
            self::assertSame(realpath($fullDir . '/same.jpg'),
                CollectionDownloadArchive::resolveSource($location));
            unlink($fullDir . '/same.jpg');
            self::assertSame(realpath($this->firstDir . '/same.jpg'),
                CollectionDownloadArchive::resolveSource($location));
        } finally {
            if (is_file($fullDir . '/same.jpg')) unlink($fullDir . '/same.jpg');
            rmdir($fullDir);
        }
    }

    public function testResolveSourceRejectsMissingAndEscapingSymlink(): void {
        $folder = basename($this->firstDir);
        try {
            CollectionDownloadArchive::resolveSource('/albums/' . $folder . '/missing.jpg');
            self::fail('Missing original must not resolve');
        } catch (\RuntimeException $exception) {
            self::assertSame('Album image is missing', $exception->getMessage());
        }
        $outside = tempnam(sys_get_temp_dir(), 'private-original-');
        file_put_contents($outside, 'private outside photo');
        $link = $this->firstDir . '/external.jpg';
        try {
            self::assertTrue(symlink($outside, $link));
            try {
                CollectionDownloadArchive::resolveSource('/albums/' . $folder . '/external.jpg');
                self::fail('Symlink outside protected album root must not resolve');
            } catch (\RuntimeException $exception) {
                self::assertSame('Album image is missing', $exception->getMessage());
            }
        } finally {
            if (is_link($link)) unlink($link);
            unlink($outside);
        }
    }

    public function testRemoveOnlyDeletesArchivesInPrivateDirectory(): void {
        $outside = tempnam(sys_get_temp_dir(), 'keep-external-');
        $private = CollectionDownloadArchive::privateDirectory() . '/' .
            bin2hex(random_bytes(16)) . '.zip';
        file_put_contents($private, 'temporary archive');
        try {
            CollectionDownloadArchive::remove($outside);
            self::assertFileExists($outside);
            CollectionDownloadArchive::remove($private);
            self::assertFileDoesNotExist($private);
            CollectionDownloadArchive::remove($private); // Repeated cleanup is safe.
        } finally {
            if (is_file($outside)) unlink($outside);
            if (is_file($private)) unlink($private);
        }
    }

    public function testBuildRejectsMissingOriginalWithoutPublishingArchive(): void {
        $image = $this->image($this->firstDir, 301, 401);
        $image['location'] = '/albums/' . basename($this->firstDir) . '/missing.jpg';
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Album image is missing');
        CollectionDownloadArchive::build([$image]);
    }

}
