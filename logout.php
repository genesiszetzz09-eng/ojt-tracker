<?php
session_start();

if (isset($_SESSION['student_id']) && trim((string)$_SESSION['student_id']) !== '') {
    try {
        require_once __DIR__ . '/db_connect.php';

        $studentId = trim((string)$_SESSION['student_id']);
        logAccountActivity(
            'student',
            $studentId,
            'Student Logout',
            'Student signed out.',
            $studentId
        );
    } catch (Throwable $logError) {
        error_log('Student logout activity could not be recorded: ' . $logError->getMessage());
    }
}

if (isset($_SESSION['superadmin'])) {
    try {
        require_once __DIR__ . '/db_connect.php';

        $superadminSession = $_SESSION['superadmin'];
        $superadminId = is_array($superadminSession)
            ? (string)($superadminSession['superadmin_id'] ?? $superadminSession['id'] ?? $superadminSession['username'] ?? '')
            : (string)$superadminSession;

        logAccountActivity(
            'superadmin',
            (string)($_SESSION['superadmin_name'] ?? $superadminId),
            'Superadmin Logout',
            'Superadmin signed out.'
        );

        if ($superadminId !== '') {
            try {
                $superadminFilter = ['_id' => new MongoDB\BSON\ObjectId($superadminId)];
            } catch (Throwable $invalidObjectId) {
                $superadminFilter = [
                    '$or' => [
                        ['superadmin_id' => $superadminId],
                        ['id' => $superadminId],
                        ['username' => $superadminId]
                    ]
                ];
            }

            getSuperadminCollection()->updateOne(
                $superadminFilter,
                [
                    '$set' => [
                        'last_logout' => new MongoDB\BSON\UTCDateTime()
                    ]
                ]
            );
        }
    } catch (Throwable $logError) {
        error_log('Superadmin logout timestamp update failed: ' . $logError->getMessage());
    }
}

// OPTIONAL: If you also want to fully clear ALL sessions
$_SESSION = array();

// Destroy session cookie (more secure logout)
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params["path"],
        $params["domain"],
        $params["secure"],
        $params["httponly"]
    );
}

// Destroy session
$redirect = ($_GET['redirect'] ?? '') === 'main_login'
    ? 'main_login.php'
    : 'index.php';

session_destroy();

header('Location: ' . $redirect, true, 302);
exit();
?>