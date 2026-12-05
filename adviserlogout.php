<?php
session_start();
include "db_connect.php";

try {
    $adviserName = $_SESSION['adviser'] ?? '';
    if (is_array($adviserName)) {
        $adviserName = $adviserName['adviser_name']
            ?? $adviserName['full_name']
            ?? $adviserName['name']
            ?? $adviserName['username']
            ?? '';
    }
    logAccountActivity('adviser', (string)$adviserName, 'Adviser Logout', 'Adviser signed out.');

    if (isset($_SESSION['adviser_id'])) {
        $adviser_id = $_SESSION['adviser_id'];

        if (isset($conn) && is_object($conn) && method_exists($conn, 'selectCollection')) {
            try {
                $filterId = new MongoDB\BSON\ObjectId($adviser_id);
            } catch (Throwable $e) {
                $filterId = $adviser_id;
            }

            $now = new MongoDB\BSON\UTCDateTime((int)(microtime(true) * 1000));
            $collectionNames = array_values(array_unique(array_filter([
                $_SESSION['adviser_collection'] ?? '',
                $advisersCollection,
                'adviser',
                'advisers'
            ])));

            foreach ($collectionNames as $collectionName) {
                $collection = $conn->selectCollection($collectionName);
                $result = $collection->updateOne(
                    ['_id' => $filterId],
                    ['$set' => ['status' => 'Offline', 'last_logout' => $now]]
                );

                if ($result->getMatchedCount() > 0) {
                    break;
                }
            }
        }
    }
} catch (Throwable $e) {
    error_log('Adviser logout failed: ' . $e->getMessage());
}

// Clear session data and cookie, then destroy session
$_SESSION = [];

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

session_destroy();

header('Location: ' . (defined('ADVISER_LOGOUT_REDIRECT') ? ADVISER_LOGOUT_REDIRECT : 'index.php'));
exit();
?>