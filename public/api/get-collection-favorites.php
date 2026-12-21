<?php
require_once dirname(__DIR__, 2) . '/src/autoloader.php';

if (!Api::requireMethod('GET')) {
    exit();
}

$api = new Api();
try {
    $collection = Album::withId($api->retrieveGetInt('collection', 'Collection id'));
    $offset = isset($_GET['offset']) ? $api->retrieveGetInt('offset', 'Offset') : 0;
    $items = CollectionFavorites::forViewer(
        $collection,
        (string)User::fromSystem()->getIdentifier(),
        $offset,
        60
    );
    header('Content-Type: application/json');
    header('Cache-Control: private, no-store');
    echo json_encode(['images' => $items, 'hasMore' => count($items) === 60]);
} catch (BadAlbumException $exception) {
    http_response_code(400);
    echo json_encode(['error' => $exception->getMessage()]);
} catch (AlbumException $exception) {
    http_response_code(403);
    echo json_encode(['error' => 'Collection access denied']);
} catch (Throwable $exception) {
    Api::setErrorResponseCode($exception);
    echo json_encode(['error' => 'Unable to load collection favorites']);
}
