<?php

/**
 * Read-only projection of existing album favorites for a collection.
 * Favorites themselves always remain owned by an album/image and viewer.
 */
class CollectionFavorites {
    public static function forViewer(
        Album $collection,
        string $viewerIdentifier,
        int $offset = 0,
        int $limit = 60
    ): array {
        if (!$collection->isCollection()) {
            throw new BadAlbumException('Album is not a collection');
        }
        if (!$collection->canUserAccess()) {
            throw new AlbumException('User not authorized to view collection');
        }
        if ($offset < 0 || $limit < 1 || $limit > 100) {
            throw new BadAlbumException('Invalid favorites page');
        }

        $sql = new Sql();
        try {
            $images = $sql->getRows(
                'SELECT m.album_id AS albumId, a.name AS albumName,
                        ai.id AS imageId, ai.sequence, ai.location, ai.title
                 FROM album_collection_memberships m
                 JOIN albums a ON a.id = m.album_id
                 JOIN album_images ai ON ai.album = a.id
                 JOIN favorites f ON f.album = a.id AND f.image = ai.id
                 WHERE m.collection_id = ? AND f.user = ? AND ai.active = 1
                 ORDER BY m.sortOrder, m.album_id, ai.sequence, ai.id
                 LIMIT ?, ?',
                [$collection->getId(), $viewerIdentifier, $offset, $limit]
            );
            $root = dirname(__DIR__) . '/public';
            foreach ($images as &$image) {
                $original = (string)$image['location'];
                $image['thumbnail'] = $original;
                if (!str_starts_with($original, '/albums/') || str_contains($original, '..')) {
                    continue;
                }
                $folder = dirname($original);
                $thumb = $folder . '/thumbs/400/' . basename($original);
                if (is_file($root . $thumb) && filesize($root . $thumb) > 0) {
                    $image['thumbnail'] = $thumb;
                }
            }
            unset($image);
            return $images;
        } finally {
            $sql->disconnect();
        }
    }
}
