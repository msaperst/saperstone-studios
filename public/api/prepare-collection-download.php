<?php
require_once dirname(__DIR__, 2) . '/src/autoloader.php';

if (!Api::requireMethod('POST')) {
    exit();
}
if (!Api::requireCsrfProtection()) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid request']);
    exit();
}

$session = new Session();
$session->initialize();
$api = new Api();
$path = null;

try {
    $collection = Album::withId($api->retrievePostInt('collection', 'Collection id'));
    $viewer = User::fromSystem();
    $snapshot = CollectionDownloads::preview($collection, $viewer);
    if ($snapshot['overLimit']) {
        http_response_code(413);
        echo json_encode(['error' => 'Too many eligible images for one download. Download galleries individually.']);
        exit();
    }
    if ($snapshot['eligible'] === []) {
        http_response_code(400);
        echo json_encode(['error' => 'No photos in this collection are available for download']);
        exit();
    }
    // Existing ZIP utility supports stored image bytes; this variant creates
    // private, grouped ZIPs rather than a publicly addressable /tmp URL.
    $path = CollectionDownloadArchive::build($snapshot['eligible']);
    $token = bin2hex(random_bytes(32));

    // Keep at most five one-use download tokens per browser session.
    $tokens = $_SESSION['collection_download_tokens'] ?? [];
    foreach ($tokens as $oldToken => $item) {
        if (($item['expires'] ?? 0) < time()) {
            CollectionDownloadArchive::remove($item['path'] ?? '');
            unset($tokens[$oldToken]);
        }
    }
    while (count($tokens) >= 5) {
        $oldToken = array_key_first($tokens);
        CollectionDownloadArchive::remove($tokens[$oldToken]['path']);
        unset($tokens[$oldToken]);
    }
    $fingerprint = CollectionDownloads::fingerprint($snapshot['eligible']);
    $tokens[$token] = [
        'collection' => (int)$collection->getId(),
        'path' => $path,
        'viewer' => (string)$viewer->getIdentifier(),
        'fingerprint' => $fingerprint,
        'expires' => time() + CollectionDownloadArchive::LIFETIME_SECONDS
    ];
    $_SESSION['collection_download_tokens'] = $tokens;

    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode([
        'url' => '/api/download-collection-file.php?token=' . $token,
        'count' => count($snapshot['eligible'])
    ]);
} catch (BadAlbumException $exception) {
    if ($path !== null) CollectionDownloadArchive::remove($path);
    http_response_code(400);
    echo json_encode(['error' => $exception->getMessage()]);
} catch (AlbumException $exception) {
    if ($path !== null) CollectionDownloadArchive::remove($path);
    http_response_code(403);
    echo json_encode(['error' => 'Collection access denied']);
} catch (RuntimeException $exception) {
    if ($path !== null) CollectionDownloadArchive::remove($path);
    // Differentiate predictable file/disk limits from unknown failures.
    // Never disclose private filesystem paths or internal exception details.
    if (str_contains($exception->getMessage(), 'too large')) {
        http_response_code(413);
        echo json_encode(['error' => 'The originals exceed the 512 MiB ZIP limit. Download individual galleries instead.']);
    } elseif (str_contains($exception->getMessage(), 'busy')) {
        http_response_code(503);
        echo json_encode(['error' => 'Download storage is busy. Please try again later.']);
    } elseif (str_contains($exception->getMessage(), 'missing') ||
        str_contains($exception->getMessage(), 'unavailable')) {
        http_response_code(422);
        echo json_encode(['error' => 'One or more original photos are unavailable. Please contact the photographer.']);
    } else {
        error_log('Collection archive preparation failed: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Unable to prepare download. Please try again later.']);
    }
} catch (Throwable $exception) {
    if ($path !== null) CollectionDownloadArchive::remove($path);
    error_log('Collection archive creation failed: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Unable to prepare download. Try individual galleries.']);
}
