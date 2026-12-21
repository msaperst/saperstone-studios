<?php
require_once dirname(__DIR__, 2) . '/src/autoloader.php';

if (!Api::requireMethod('GET')) {
    exit();
}

$api = new Api();
try {
    $collection = Album::withId($api->retrieveGetInt('collection', 'Collection id'));
    $preview = CollectionDownloads::preview($collection, User::fromSystem());
    header('Content-Type: application/json');
    header('Cache-Control: private, no-store');
    echo json_encode([
        'total' => $preview['total'],
        'eligible' => $preview['eligibleCount'],
        'overLimit' => $preview['overLimit'],
        'maxImages' => CollectionDownloads::MAX_IMAGES,
        'groups' => $preview['groups']
    ]);
} catch (BadAlbumException $exception) {
    http_response_code(400);
    echo json_encode(['error' => $exception->getMessage()]);
} catch (AlbumException $exception) {
    http_response_code(403);
    echo json_encode(['error' => 'Collection access denied']);
} catch (Throwable $exception) {
    error_log('Collection download preview failed: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Unable to check downloads']);
}
