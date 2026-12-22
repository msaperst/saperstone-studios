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
}
