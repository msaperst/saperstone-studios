<?php
require_once dirname(__DIR__, 2) . '/src/autoloader.php';

if (!Api::requireMethod('GET')) {
    exit();
}
$api = new Api();
$api->forceLoggedIn();
try {
    $collection = Album::withId($api->retrieveGetInt('collection', 'Collection id'));
    if (!$collection->isCollection()) {
        throw new BadAlbumException('Album is not a collection');
    }
    $user = User::fromSystem();
    if (!$collection->canUserGetData() || (!$user->isAdmin() && $collection->isShared())) {
        throw new AlbumException('User not authorized to organize this collection');
    }

    // Unlike My Albums, this picker includes albums already attached elsewhere.
    // Return only minimal authorized metadata and exclude current members.
    $sql = new Sql();
    try {
        $ownerFilter = $user->isAdmin() ? '' : ' AND a.owner = ?';
        $params = [$collection->getId()];
        if (!$user->isAdmin()) {
            $params[] = $user->getId();
        }
        $rows = $sql->getRows(
            'SELECT a.id, a.name, a.owner FROM albums a
             WHERE a.isCollection = 0 AND NOT EXISTS (
                 SELECT 1 FROM album_collection_memberships m
                 WHERE m.collection_id = ? AND m.album_id = a.id
             )' . $ownerFilter . ' ORDER BY a.name, a.id',
            $params
        );
    } finally {
        $sql->disconnect();
    }
    header('Content-Type: application/json');
    header('Cache-Control: private, no-store');
    echo json_encode(['data' => $rows]);
} catch (BadAlbumException $exception) {
    Api::setErrorResponseCode($exception);
    echo $exception->getMessage();
} catch (AlbumException $exception) {
    http_response_code(403);
    echo $exception->getMessage();
} catch (Exception $exception) {
    Api::setErrorResponseCode($exception);
    echo 'Unable to load available albums.';
}
