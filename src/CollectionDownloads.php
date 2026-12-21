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
            $rows = $sql->getRows(
                'SELECT ai.id, ai.album, ai.location, ai.sequence,
                        a.owner, a.name AS albumName, a.location AS albumLocation
                 FROM album_collection_memberships m
                 JOIN albums a ON a.id = m.album_id
                 JOIN album_images ai ON ai.album = a.id
                 WHERE m.collection_id = ? AND ai.active = 1
                 ORDER BY m.sortOrder, m.album_id, ai.sequence, ai.id
                 LIMIT ?',
                [$collection->getId(), self::MAX_IMAGES + 1]
            );
            if (count($rows) > self::MAX_IMAGES) {
                throw new BadAlbumException('Collection exceeds the download limit; download galleries separately');
            }
            // Match the actual standalone ZIP contract: account ID grants
            // when logged in, or public user-0 grants for guests. Guest
            // favorites still use the separate IP-based identifier.
            $grantUserId = $viewer->isLoggedIn() ? (string)$viewer->getId() : '0';
            $grants = $sql->getRows(
                "SELECT user, album, image FROM download_rights WHERE user = ? OR user = '0'",
                [$grantUserId]
            );
            $eligible = CollectionDownloadEligibility::filter(
                $rows,
                $grants,
                $grantUserId,
                $viewer->isAdmin(),
                $viewer->isUploader()
            );

            $groups = [];
            foreach ($rows as $row) {
                $key = (int)$row['album'];
                if (!isset($groups[$key])) {
                    $groups[$key] = [
                        'albumId' => $key, 'name' => $row['albumName'],
                        'total' => 0, 'eligible' => 0
                    ];
                }
                ++$groups[$key]['total'];
            }
            foreach ($eligible as $row) {
                ++$groups[(int)$row['album']]['eligible'];
            }

            return [
                'total' => count($rows),
                'eligible' => $eligible,
                'groups' => array_values($groups)
            ];
        } finally {
            $sql->disconnect();
        }
    }
}
