<?php

/**
 * Collection download snapshot. The snapshot contains filenames ONLY on the
 * server; never send original paths to the browser or trust a client-supplied ID.
 */
class CollectionDownloads {
    public const MAX_IMAGES = 1000;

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
                        a.owner, a.name AS albumName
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
            $grants = $sql->getRows(
                "SELECT user, album, image FROM download_rights WHERE user = ? OR user = '0'",
                [$viewer->getIdentifier()]
            );
            $eligible = CollectionDownloadEligibility::filter(
                $rows,
                $grants,
                (int)$viewer->getId(),
                $viewer->isAdmin(),
                $viewer->isUploader()
            );

            return [
                'total' => count($rows),
                'eligible' => $eligible
            ];
        } finally {
            $sql->disconnect();
        }
    }
}
