<?php
require_once 'config.php';
auditLog('logout', 'Staff logged out');
$_SESSION = [];
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        true, true
    );
}
session_destroy();
header('Location: login.php');
exit;
