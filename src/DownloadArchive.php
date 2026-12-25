<?php

class DownloadArchive {
    public static function path(string $albumName): string {
        $name = str_replace(['"', "'", '/', '\\'], '', $albumName);
        return '../tmp/' . $name . ' ' . date('Y-m-d H-i-s') . '.' . bin2hex(random_bytes(16)) . '.zip';
    }

    /** Escape a ZIP path for delayed deletion; shared by both download flows. */
    public static function cleanupCommand(string $archivePath, int $delay): string {
        return sprintf('sleep %d; rm -f -- %s', max(0, $delay), escapeshellarg($archivePath));
    }

    /**
     * Store original bytes without recompressing. Require every selected path
     * to be readable and treat wildcard characters as literal filename bytes.
     */
    public static function command(string $archivePath, array $imagePaths): string {
        return 'zip -0 -j -q -MM -nw ' . escapeshellarg($archivePath) . ' '
            . implode(' ', array_map('escapeshellarg', $imagePaths));
    }

    /**
     * Build in the same filesystem under an independent temporary name, then
     * publish atomically. A failed build must never expose a partial archive.
     */
    public static function publishCommand(string $archivePath, array $imagePaths): string {
        $stagingPath = dirname($archivePath) . '/.' . bin2hex(random_bytes(16)) . '.zip';
        $staging = escapeshellarg($stagingPath);
        return '(' . self::command($stagingPath, $imagePaths)
            . ' && mv -T -- ' . $staging . ' ' . escapeshellarg($archivePath)
            . ' || { status=$?; rm -f -- ' . $staging . '; exit "$status"; })';
    }
}
