<?php
session_start();

if (isset($_SESSION['admin'])) {
    try {
        require_once __DIR__ . '/db_connect.php';

        $adminSession = $_SESSION['admin'];
        $adminUsername = is_array($adminSession)
            ? (string)($adminSession['username'] ?? $adminSession['name'] ?? '')
            : (string)$adminSession;

        logAccountActivity('admin', $adminUsername, 'Admin Logout', 'Admin signed out.');

        if ($adminUsername !== '') {
            getAdminsCollection()->updateOne(
                ['username' => $adminUsername],
                [
                    '$set' => [
                        'last_logout' => new MongoDB\BSON\UTCDateTime()
                    ]
                ]
            );
        }
    } catch (Throwable $logError) {
        error_log('Admin logout timestamp update failed: ' . $logError->getMessage());
    }
}

$redirect = ($_GET['redirect'] ?? '') === 'main_login'
    ? 'main_login.php'
    : 'index.php';

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $cookieParameters = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $cookieParameters['path'],
        $cookieParameters['domain'],
        $cookieParameters['secure'],
        $cookieParameters['httponly']
    );
}
session_destroy();

header('Location: ' . $redirect, true, 302);
exit();
?>