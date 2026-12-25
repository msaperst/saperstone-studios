<?php

/**
 * A bounded summary of the existing standalone-album download contract.
 *
 * This preview must never expose original paths or grant download permissions.
 * The existing download-selected-images endpoint remains authoritative.
 */
class AlbumDownloadPreview {
    public static function forViewer(Album $album, User $viewer, string $what): array {
        if ($album->isCollection()) {
            throw new BadAlbumException('Album is a collection');
        }
        if (!$album->canUserAccess()) {
            throw new AlbumException('User not authorized to view album');
        }
        if ($what !== 'all' && $what !== 'favorites'
            && (!ctype_digit($what) || (int)$what < 0)) {
            throw new BadAlbumException('Invalid download selection');
        }

        $id = (int)$album->getId();
        $userId = (string)($viewer->getId() ?? '');
        // Match the existing album download endpoint: public grants are
        // album-specific, while an authenticated user's grants may be global.
        $allowed = '(? = 1 OR EXISTS (
            SELECT 1 FROM download_rights r
            WHERE (r.user = ? OR (r.user = \'0\' AND r.album <> \'*\'))
              AND ((r.album = \'*\' AND r.image = \'*\')
                OR (r.album = CAST(ai.album AS CHAR)
                    AND (r.image = \'*\' OR r.image = CAST(ai.id AS CHAR))))
        ))';
        $conditions = 'ai.album = ?';
        $params = [$viewer->isAdmin() ? 1 : 0, $userId, $id];
        if ($what === 'favorites') {
            $conditions .= ' AND EXISTS (
                SELECT 1 FROM favorites f
                WHERE f.album = ai.album AND f.image = ai.id AND f.user = ?
            )';
            $params[] = (string)$viewer->getIdentifier();
        } elseif ($what !== 'all') {
            $conditions .= ' AND ai.sequence = ?';
            $params[] = (int)$what;
        }

        $sql = new Sql();
        try {
            $row = $sql->getRow(
                'SELECT COUNT(*) AS total,
                        COALESCE(SUM(CASE WHEN ' . $allowed . '
                                     THEN 1 ELSE 0 END), 0) AS eligible
                 FROM album_images ai WHERE ' . $conditions,
                $params
            );
            return [
                'total' => (int)$row['total'],
                'eligible' => (int)$row['eligible']
            ];
        } finally {
            $sql->disconnect();
        }
    }
}
