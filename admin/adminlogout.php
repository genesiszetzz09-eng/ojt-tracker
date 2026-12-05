<?php
session_start();

if (isset($_SESSION['admin'])) {
    try {
        require_once __DIR__ . '/../db_connect.php';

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
session_unset();
session_destroy();

header('Location: ../index.php');
exit;
