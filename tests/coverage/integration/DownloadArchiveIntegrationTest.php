<?php

namespace coverage\integration;

use DownloadArchive;
use PHPUnit\Framework\TestCase;
use ZipArchive;

require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'autoloader.php';

class DownloadArchiveIntegrationTest extends TestCase {
    private string $directory;

    protected function setUp(): void {
        $this->directory = sys_get_temp_dir() . '/download-archive-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0700));
    }

    protected function tearDown(): void {
        foreach (scandir($this->directory) as $name) {
            if ($name !== '.' && $name !== '..') {
                unlink($this->directory . '/' . $name);
            }
        }
        rmdir($this->directory);
    }

    public function testPublishesStoredOriginalsWithLiteralFilenames(): void {
        $first = $this->directory . '/first [image].jpg';
        $second = $this->directory . "/second's image.jpg";
        $archive = $this->directory . '/album.zip';
        $bytes = str_repeat('original image bytes', 4096);
        file_put_contents($first, $bytes);
        file_put_contents($second, 'second original');

        exec(DownloadArchive::publishCommand($archive, [$first, $second]) . ' 2>&1', $output, $status);

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame([], glob($this->directory . '/.*.zip'));
        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive));
        try {
            self::assertSame(2, $zip->numFiles);
            self::assertSame($bytes, $zip->getFromName(basename($first)));
            self::assertSame('second original', $zip->getFromName(basename($second)));
            self::assertSame(ZipArchive::CM_STORE, $zip->statIndex(0)['comp_method']);
            self::assertSame(ZipArchive::CM_STORE, $zip->statIndex(1)['comp_method']);
        } finally {
            $zip->close();
        }
    }

    public function testMissingInputDoesNotPublishAnIncompleteArchive(): void {
        $first = $this->directory . '/first.jpg';
        $missing = $this->directory . '/missing.jpg';
        $archive = $this->directory . '/album.zip';
        file_put_contents($first, 'original');

        exec(DownloadArchive::publishCommand($archive, [$first, $missing]) . ' 2>&1', $output, $status);

        self::assertNotSame(0, $status);
        self::assertFileDoesNotExist($archive);
        self::assertSame([], glob($this->directory . '/.*.zip'));
    }
}
