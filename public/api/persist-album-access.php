<?php
require_once dirname(__DIR__, 2) . '/src/autoloader.php';

if (!Api::requireMethod('POST')) {
    exit();
}
if (!Api::requireCsrfProtection()) {
    exit();
}

// Preference consent is required for persistent album authorization.
if (!isset($_COOKIE['CookiePreferences']) || !Session::allowsPreferenceCookies()) {
    http_response_code(403);
    exit();
}

$session = new Session();
$session->initialize();
$grants = $_SESSION['searched'] ?? [];
if (!is_array($grants)) {
    $grants = [];
}

$searched = isset($_COOKIE['searched']) && is_string($_COOKIE['searched'])
    ? json_decode($_COOKIE['searched'], true) : [];
if (!is_array($searched)) {
    $searched = [];
}

$sql = new Sql();
try {
    foreach ($grants as $id => $hash) {
        if (!ctype_digit((string)$id) || !is_string($hash)) {
            continue;
        }
        $row = $sql->getRow('SELECT code FROM albums WHERE id = ?', [(int)$id]);
        if (!isset($row['code']) || $row['code'] === null) {
            continue;
        }
        $expected = hash('sha256', 'album' . $row['code']);
        if (hash_equals($expected, $hash)) {
            $searched[$id] = $hash;
        }
    }
} finally {
    $sql->disconnect();
}

if ($searched !== []) {
    CookieManager::set('searched', json_encode($searched), time() + 30 * 24 * 60 * 60);
}
http_response_code(204);
