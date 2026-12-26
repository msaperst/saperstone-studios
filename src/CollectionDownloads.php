<?php

/**
 * Collection download snapshot. The snapshot contains filenames ONLY on the
 * server; never send original paths to the browser or trust a client-supplied ID.
 */
class CollectionDownloads {
    public const MAX_IMAGES = 1000;

    /** Bind an archive to its original albums, images, and file locations. */
    public static function fingerprint(array $images): string {
        return hash('sha256', json_encode(array_map(
            static fn(array $image): array => [
                (int)$image['album'], (int)$image['id'], (string)$image['location']
            ],
            $images
        ), JSON_THROW_ON_ERROR));
    }

    public static function preview(Album $collection, User $viewer): array {
        if (!$collection->isCollection()) {
            throw new BadAlbumException('Album is not a collection');
        }
        if (!$collection->canUserAccess()) {
            throw new AlbumException('User not authorized to view collection');
        }

        $sql = new Sql();
        try {
            $userId = $viewer->isLoggedIn() ? (string)$viewer->getId() : '0';
            $isAdmin = $viewer->isAdmin() ? 1 : 0;
            $isUploader = $viewer->isUploader() ? 1 : 0;

            // SQL evaluates the existing per-album/per-image rights without
            // materializing the entire collection in PHP. Even a 10k-image
            // collection produces a compact summary of its ~100 albums.
            $canDownload = "(? = 1 OR (? = 1 AND a.owner = ?)
                OR EXISTS (
                    SELECT 1 FROM download_rights r
                    WHERE (r.user = ? OR r.user = '0')
                        AND (r.album = CAST(a.id AS CHAR) OR (r.album = '*' AND r.user <> '0'))
                        AND (r.image = CAST(ai.id AS CHAR) OR r.image = '*')
                ))";
            $rightsParams = [$isAdmin, $isUploader, (int)$viewer->getId(), $userId];

            $summary = $sql->getRows(
                'SELECT a.id AS albumId, a.name, COUNT(ai.id) AS total,
                        SUM(CASE WHEN ai.id IS NOT NULL AND ' . $canDownload . '
                                 THEN 1 ELSE 0 END) AS eligible
                 FROM album_collection_memberships m
                 JOIN albums a ON a.id = m.album_id
                 LEFT JOIN album_images ai ON ai.album = a.id AND ai.active = 1
                 WHERE m.collection_id = ?
                 GROUP BY a.id, a.name, m.sortOrder
                 ORDER BY m.sortOrder, a.id',
                array_merge($rightsParams, [$collection->getId()])
            );

            $total = 0;
            $eligibleCount = 0;
            $groups = [];
            foreach ($summary as $group) {
                $count = (int)$group['total'];
                $allowed = (int)$group['eligible'];
                $total += $count;
                $eligibleCount += $allowed;
                $groups[] = [
                    'albumId' => (int)$group['albumId'],
                    'name' => $group['name'],
                    'total' => $count,
                    'eligible' => $allowed
                ];
            }

            $overLimit = $eligibleCount > self::MAX_IMAGES;
            $eligible = [];
            if ($eligibleCount > 0 && !$overLimit) {
                // Fetch original locations only when a bounded download is
                // possible. This is intentionally not returned by the API.
                $eligible = $sql->getRows(
                    'SELECT ai.id, ai.album, ai.location, ai.sequence,
                            a.owner, a.name AS albumName, a.location AS albumLocation
                     FROM album_collection_memberships m
                     JOIN albums a ON a.id = m.album_id
                     JOIN album_images ai ON ai.album = a.id
                     WHERE m.collection_id = ? AND ai.active = 1
                       AND ' . $canDownload . '
                     ORDER BY m.sortOrder, m.album_id, ai.sequence, ai.id
                     LIMIT ?',
                    array_merge([$collection->getId()], $rightsParams, [self::MAX_IMAGES])
                );
            }

            return [
                'total' => $total,
                'eligibleCount' => $eligibleCount,
                'overLimit' => $overLimit,
                'eligible' => $eligible,
                'groups' => $groups
            ];
        } finally {
            $sql->disconnect();
        }
    }
}
