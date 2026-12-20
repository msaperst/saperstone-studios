<?php
require_once dirname(__DIR__, 2) . '/src/autoloader.php';

if (!Api::requireMethod('POST')) {
    exit();
}
$api = new Api();
$api->forceLoggedIn();
try {
    $album = Album::withId($api->retrievePostInt('album', 'Album id'));
    if (isset($_POST['parent']) && $_POST['parent'] !== '') {
        $album->setParent($api->retrievePostInt('parent', 'Parent collection'));
    } else {
        // Detaching without an explicit collection would remove unrelated memberships.
        $album->removeFromCollection($api->retrievePostInt('collection', 'Collection id'));
    }
} catch (BadAlbumException $exception) {
    Api::setErrorResponseCode($exception);
    echo $exception->getMessage();
} catch (AlbumException $exception) {
    http_response_code(403);
    echo $exception->getMessage();
} catch (Exception $exception) {
    Api::setErrorResponseCode($exception);
    echo $exception->getMessage();
}
