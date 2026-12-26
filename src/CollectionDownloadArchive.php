<?php

/**
 * ZIP assembly outside the public document root. Only PHP can serve the
 * resulting archive, after rechecking membership and download authorization.
 */
class CollectionDownloadArchive {
    public const MAX_BYTES = 536870912; // 512 MiB
    public const LIFETIME_SECONDS = 600;

    public const MAX_PENDING_ARCHIVES = 8;
    public const MAX_PENDING_BYTES = 1073741824; // 1 GiB

    public static function assertCapacity(int $archives, int $bytes, int|float $freeBytes, int $incomingBytes = 0): void {
        if ($archives >= self::MAX_PENDING_ARCHIVES
            || $bytes + $incomingBytes >= self::MAX_PENDING_BYTES
            || $freeBytes < self::MAX_BYTES * 2) {
            throw new RuntimeException('Download storage is busy. Please try again later.');
        }
    }

    public static function privateDirectory(): string {
        $directory = dirname(__DIR__) . '/private-downloads';
        if (!is_dir($directory) && !mkdir($directory, 0700) && !is_dir($directory)) {
            throw new RuntimeException('Unable to prepare download directory');
        }
        if (is_link($directory)) {
            throw new RuntimeException('Download directory cannot be a symlink');
        }
        return $directory;
    }

    public static function cleanupExpired(): void {
        $directory = self::privateDirectory();
        foreach (array_merge(
            glob($directory . '/*.zip') ?: [],
            glob($directory . '/.*.zip') ?: []
        ) as $file) {
            if (is_file($file) && filemtime($file) < time() - self::LIFETIME_SECONDS) {
                unlink($file);
            }
        }
    }

    /** Resolve only existing image files within the protected albums tree. */
    public static function resolveSource(string $location): string {
        if (!str_starts_with($location, '/albums/')
            || str_contains($location, '..')
            || str_contains($location, "\0")
        ) {
            throw new RuntimeException('Invalid image location');
        }
        $root = realpath(dirname(__DIR__) . '/public/albums');
        if ($root === false) {
            throw new RuntimeException('Album storage unavailable');
        }
        $relative = substr($location, strlen('/albums/'));
        $normal = $root . '/' . $relative;
        $full = dirname($normal) . '/full/' . basename($normal);
        $source = realpath(is_file($full) ? $full : $normal);
        if ($source === false || !str_starts_with($source, $root . '/')
            || !is_file($source) || !is_readable($source)) {
            throw new RuntimeException('Album image is missing');
        }
        return $source;
    }

    /**
     * Check an already authorized, bounded selection before the user commits
     * to a potentially impossible ZIP. Paths never leave the server.
     * Actual archive creation rechecks paths and bytes to handle file changes.
     */
    public static function inspectSelection(array $eligible): array {
        if ($eligible === [] || count($eligible) > CollectionDownloads::MAX_IMAGES) {
            throw new RuntimeException('Invalid download selection');
        }
        $entries = [];
        $bytes = 0;
        $folders = CollectionDownloadEligibility::folderNames($eligible);
        foreach ($eligible as $image) {
            $albumFolder = trim(str_replace('\\\\', '/', (string)($image['albumLocation'] ?? '')), '/');
            $location = (string)$image['location'];
            if ($albumFolder === '' || str_contains($albumFolder, '..')
                || !str_starts_with($location, '/albums/' . $albumFolder . '/')) {
                throw new RuntimeException('Album file is outside its authorized directory');
            }
            $source = self::resolveSource($location);
            $bytes += filesize($source);
            if ($bytes > self::MAX_BYTES) {
                return ['overBytes' => true, 'bytes' => $bytes, 'entries' => []];
            }
            $entries[] = [
                'source' => $source,
                'entry' => CollectionDownloadEligibility::archiveName(
                    $folders[(int)$image['album']], $image
                )
            ];
        }
        return ['overBytes' => false, 'bytes' => $bytes, 'entries' => $entries];
    }

    /** Create an archive with bounded input, no public URLs, and atomic publication. */
    public static function build(array $eligible): string {
        $selection = self::inspectSelection($eligible);
        if ($selection['overBytes']) {
            throw new RuntimeException('Download is too large; download individual galleries');
        }
        $entries = $selection['entries'];
        $bytes = $selection['bytes'];
        $directory = self::privateDirectory();
        $lock = fopen($directory . '/.download-lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Unable to lock download storage');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Download storage is busy. Please try again later.');
            }
            self::cleanupExpired();
            $archives = glob($directory . '/*.zip') ?: [];
            $pendingBytes = array_sum(array_map('filesize', $archives));
            self::assertCapacity(
                count($archives),
                $pendingBytes,
                disk_free_space($directory),
                $bytes
            );
            $path = $directory . '/' . bin2hex(random_bytes(24)) . '.zip';
            self::createFromFiles($path, $entries);
            // The same delayed cleanup mechanism used by standalone album
            // downloads prevents abandoned one-use tokens from filling disk.
            $cleanup = DownloadArchive::cleanupCommand($path, self::LIFETIME_SECONDS);
            system('(' . $cleanup . ') > /dev/null 2>&1 &');
            return $path;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Internal archive publisher: validate every source before writing;
     * failed or incomplete ZIP files are never made visible.
     */
    public static function createFromFiles(string $destination, array $entries): void {
        if ($entries === []) {
            throw new RuntimeException('Empty archive');
        }
        foreach ($entries as $entry) {
            $name = $entry['entry'] ?? '';
            if (!is_file($entry['source'] ?? '') || !is_readable($entry['source'])
                || !is_string($name) || $name === '' || str_starts_with($name, '/')
                || str_contains($name, '..') || str_contains($name, "\0")) {
                throw new RuntimeException('Invalid archive entry');
            }
        }
        $staging = dirname($destination) . '/.' . bin2hex(random_bytes(16)) . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($staging, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create archive');
        }
        $closeAttempted = false;
        try {
            foreach ($entries as $entry) {
                if (!$zip->addFile($entry['source'], $entry['entry'])
                    || !$zip->setCompressionName($entry['entry'], ZipArchive::CM_STORE)) {
                    throw new RuntimeException('Unable to add archive image');
                }
            }
            $closeAttempted = true;
            if (!$zip->close() || !is_file($staging)) {
                throw new RuntimeException('Archive creation failed');
            }
            if (!chmod($staging, 0600)) {
                throw new RuntimeException('Unable to protect archive');
            }
            if (!@rename($staging, $destination)) {
                throw new RuntimeException('Unable to publish archive');
            }
        } catch (Throwable $exception) {
            if (!$closeAttempted) {
                $zip->close();
            }
            if (is_file($staging)) {
                unlink($staging);
            }
            throw $exception;
        }
    }

    public static function remove(string $path): void {
        if (dirname($path) === self::privateDirectory() && is_file($path)) {
            unlink($path);
        }
    }
}
