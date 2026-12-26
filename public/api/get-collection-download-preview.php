<?php
require_once dirname(__DIR__, 2) . '/src/autoloader.php';

if (!Api::requireMethod('GET')) {
    exit();
}

$api = new Api();
try {
    $collection = Album::withId($api->retrieveGetInt('collection', 'Collection id'));
    $preview = CollectionDownloads::preview($collection, User::fromSystem());
    // Large collections stay cheap: never load original paths when the
    // authorized photo count already exceeds the count limit.
    $overBytes = false;
    $unavailable = false;
    if (!$preview['overLimit'] && $preview['eligible'] !== []) {
        try {
            $overBytes = CollectionDownloadArchive::inspectSelection($preview['eligible'])['overBytes'];
        } catch (RuntimeException $exception) {
            // A missing/unsafe original cannot produce a complete ZIP.
            // Do not expose private paths or infrastructure details.
            $unavailable = true;
        }
    }
    header('Content-Type: application/json');
    header('Cache-Control: private, no-store');
    echo json_encode([
        'total' => $preview['total'],
        'eligible' => $preview['eligibleCount'],
        'overLimit' => $preview['overLimit'],
        'overBytes' => $overBytes,
        'unavailable' => $unavailable,
        'maxBytesMiB' => (int)(CollectionDownloadArchive::MAX_BYTES / 1048576),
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
