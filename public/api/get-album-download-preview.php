<?php
require_once dirname(__DIR__, 2) . '/src/autoloader.php';

if (!Api::requireMethod('GET')) {
    exit();
}
$api = new Api();
try {
    $album = Album::withId($api->retrieveGetInt('album', 'Album id'));
    $what = $api->retrieveGetString('what', 'What to download');
    $preview = AlbumDownloadPreview::forViewer($album, User::fromSystem(), $what);
    header('Content-Type: application/json');
    header('Cache-Control: private, no-store');
    echo json_encode($preview);
} catch (BadAlbumException $exception) {
    http_response_code(400);
    echo json_encode(['error' => $exception->getMessage()]);
} catch (AlbumException $exception) {
    http_response_code(403);
    echo json_encode(['error' => 'Album access denied']);
} catch (Throwable $exception) {
    error_log('Album download preview failed: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Unable to check downloads']);
}
