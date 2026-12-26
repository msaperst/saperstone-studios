<?php
require_once dirname(__DIR__, 2) . '/src/autoloader.php';

if (!Api::requireMethod('GET')) {
    exit();
}
$session = new Session();
$session->initialize();
$token = $_GET['token'] ?? '';
if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
    http_response_code(404);
    exit();
}
$item = $_SESSION['collection_download_tokens'][$token] ?? null;
if (!is_array($item)) {
    http_response_code(404);
    exit();
}

$path = $item['path'] ?? '';
$remove = static function () use ($token, $path): void {
    unset($_SESSION['collection_download_tokens'][$token]);
    CollectionDownloadArchive::remove($path);
};

if ((int)$item['expires'] < time()) {
    $remove();
    http_response_code(410);
    exit();
}

try {
    $viewer = User::fromSystem();
    if (!hash_equals((string)$item['viewer'], (string)$viewer->getIdentifier())) {
        throw new AlbumException('Viewer changed');
    }
    $collection = Album::withId((int)$item['collection']);
    $snapshot = CollectionDownloads::preview($collection, $viewer);
    if (!hash_equals((string)$item['fingerprint'], CollectionDownloads::fingerprint($snapshot['eligible']))) {
        throw new AlbumException('Permissions or membership changed');
    }
    if (dirname($path) !== CollectionDownloadArchive::privateDirectory()
        || !is_file($path) || !is_readable($path)) {
        throw new RuntimeException('Download archive unavailable');
    }

    $name = trim((string)preg_replace('/[^A-Za-z0-9 _-]/', '', $collection->getName()));
    if ($name === '') {
        $name = 'Collection';
    }
    unset($_SESSION['collection_download_tokens'][$token]);
    session_write_close();

    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . substr($name, 0, 90) . '.zip"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');

    $stream = fopen($path, 'rb');
    if ($stream !== false) {
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 1024 * 1024);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                flush();
            }
        } finally {
            fclose($stream);
            CollectionDownloadArchive::remove($path);
        }
    } else {
        CollectionDownloadArchive::remove($path);
    }
} catch (AlbumException $exception) {
    $remove();
    http_response_code(403);
    echo 'This collection download is no longer authorized. Please prepare a new one.';
} catch (Throwable $exception) {
    $remove();
    http_response_code(404);
    echo 'Collection download unavailable.';
}
