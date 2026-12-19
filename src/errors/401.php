<?php
require_once dirname($_SERVER ['DOCUMENT_ROOT']) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'autoloader.php';
$session = new Session();
$session->initialize();
$sql = new Sql ();
$user = User::fromSystem();

$title = "401";
$subtitle = "Unauthorized";

$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if (in_array($path, ['/user/album.php', '/user/collection.php'], true)) {
    $message = "Your access to this album or collection may have expired. "
        . "Please <a href='/#album'>enter your album or collection code</a> to continue.<br/>\\n";
} else {
    $message = "Your request requires user authentication.<br/>\\n";
    if (!$user->isLoggedIn()) {
        $message .= "Please <a href='#' data-toggle='modal' data-target='#login-modal'>Login</a> to access that page.<br/>\\n";
    } else {
        $message .= "Despite being logged in, your credentials do not give you access to this section of the site.<br/>\\n";
    }
}

require dirname($_SERVER ['DOCUMENT_ROOT']) . DIRECTORY_SEPARATOR . "templates/error.php";
?>
