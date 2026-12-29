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

    /** Namespaced folder labels when galleries happen to share the same name. */
    public static function folderNames(array $images): array {
        $folders = [];
        $counts = [];
        foreach ($images as $image) {
            $id = (int)$image['album'];
            if (isset($folders[$id])) {
                continue;
            }
            $folder = self::safeFolder((string)$image['albumName']);
            $folders[$id] = $folder;
            $key = strtolower($folder);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        foreach ($folders as $id => $folder) {
            if ($counts[strtolower($folder)] > 1) {
                $folders[$id] = substr($folder, 0, 80) . '-' . $id;
            }
        }
        return $folders;
    }

    private static function safeFolder(string $albumName): string {
        $folder = basename(str_replace('\\', '/', $albumName));
        $folder = trim((string)preg_replace('/[^A-Za-z0-9 _.\-]/', '_', $folder), '. ');
        return $folder === '' ? 'Album' : substr($folder, 0, 90);
    }

    /** A normalized, flat filename in a grouping folder; no path traversal. */
    public static function archiveName(string $albumName, array $image): string {
        $folder = self::safeFolder($albumName);
        $filename = basename(str_replace('\\', '/', (string)$image['location']));
        $filename = trim((string)preg_replace('/[^A-Za-z0-9 _.\-]/', '_', $filename), '. ');
        if ($filename === '') {
            $filename = 'image';
        }
        return $folder . '/' . (int)$image['id'] . '-' . $filename;
    }
}
