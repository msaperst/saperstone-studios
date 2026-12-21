<?php

/**
 * Pure, testable selection rules. A collection code grants viewing only.
 * Download grants are evaluated against the original album and image.
 */
class CollectionDownloadEligibility {
    public static function filter(
        array $images,
        array $grants,
        int|string $userId,
        bool $isAdmin,
        bool $isUploader
    ): array {
        $allowed = [];
        foreach ($images as $image) {
            if ($isAdmin || ($isUploader && (int)$image['owner'] === (int)$userId)) {
                $allowed[] = $image;
                continue;
            }
            foreach ($grants as $grant) {
                if ((string)$grant['user'] !== (string)$userId && (string)$grant['user'] !== '0') {
                    continue;
                }
                if ((string)$grant['user'] === '0' && (string)$grant['album'] === '*') {
                    // Match the actual legacy download endpoint, not its
                    // broader is-downloadable UI hint.
                    continue;
                }
                if ((string)$grant['album'] !== '*' && (int)$grant['album'] !== (int)$image['album']) {
                    continue;
                }
                if ((string)$grant['image'] !== '*' && (int)$grant['image'] !== (int)$image['id']) {
                    continue;
                }
                $allowed[] = $image;
                break;
            }
        }
        return $allowed;
    }

    /** A normalized, flat filename in a grouping folder; no path traversal. */
    public static function archiveName(string $albumName, array $image): string {
        $folder = basename(str_replace('\\', '/', $albumName));
        $folder = trim((string)preg_replace('/[^A-Za-z0-9 _.\-]/', '_', $folder), '. ');
        if ($folder === '') {
            $folder = 'Album';
        }
        $folder = substr($folder, 0, 90);
        $filename = basename(str_replace('\\', '/', (string)$image['location']));
        $filename = trim((string)preg_replace('/[^A-Za-z0-9 _.\-]/', '_', $filename), '. ');
        if ($filename === '') {
            $filename = 'image';
        }
        return $folder . '/' . (int)$image['id'] . '-' . $filename;
    }
}
