<?php

class DownloadArchive {
    /**
     * Store original image bytes without recompressing them. Keep every path
     * as a separate shell argument, including paths containing spaces.
     */
    public static function command(string $archivePath, array $imagePaths): string {
        return 'zip -0 -j -q ' . escapeshellarg($archivePath) . ' '
            . implode(' ', array_map('escapeshellarg', $imagePaths));
    }
}
