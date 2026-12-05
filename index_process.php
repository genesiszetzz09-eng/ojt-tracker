<?php

session_start();
include "db_connect.php";
require_once __DIR__ . '/student_biometric_helpers.php';

if (!isset($_POST['student_id'], $_POST['department'], $_POST['password'])) {
    echo "
    <script>
        alert('Please fill in all fields');
        window.location.href='index.php';
    </script>
    ";
    exit;
}

$student_id = trim($_POST['student_id']);
$department = trim($_POST['department']);
$password = trim($_POST['password']);

if (!$conn) {
    $mongoUri = getenv('MONGODB_URI') ?: '';
    $mongoDbName = getenv('MONGODB_DB') ?: 'ojtrack';

    echo "
    <script>
        alert('MongoDB is currently unavailable. The app will continue to show this message until Atlas is reachable and the database user credentials are accepted.');
        window.location.href='index.php';
    </script>
    ";
    exit;
}

try {
    $students = $conn->selectCollection('students');
    $user = $students->findOne([
        'student_id' => $student_id,
        'department' => $department
    ]);
} catch (Throwable $e) {
    error_log('MongoDB query failed: ' . $e->getMessage());
    echo "
    <script>
        alert('MongoDB is currently unavailable. Please try again in a moment.');
        window.location.href='index.php';
    </script>
    ";
    exit;
}

if ($user) {
    $storedPassword = isset($user['password']) ? (string) $user['password'] : '';
    $passwordValid = false;

    if ($storedPassword !== '' && password_verify($password, $storedPassword)) {
        $passwordValid = true;
    } elseif ($storedPassword !== '' && $storedPassword === $password) {
        $passwordValid = true;
    }

    if ($passwordValid) {
        $studentIdentity = trim((string)($user['student_number'] ?? $student_id));
        $profileIncomplete = isset($user['profile_completed'])
            && $user['profile_completed'] === false;
        if ($profileIncomplete && isset($user['_id'])) {
            $studentIdentity = (string)$user['_id'];
        }

        session_regenerate_id(true);
        unset(
            $_SESSION['student_id'],
            $_SESSION['admin'],
            $_SESSION['adviser'],
            $_SESSION['adviser_id'],
            $_SESSION['adviser_collection'],
            $_SESSION['department'],
            $_SESSION['adviser_dashboard'],
            $_SESSION['superadmin'],
            $_SESSION['superadmin_name'],
            $_SESSION['pending_student_biometric'],
            $_SESSION['student_biometric_csrf'],
            $_SESSION['student_biometric_challenge'],
            $_SESSION['student_biometric_manage_authorized']
        );
        $biometricDestination = studentBiometricBeginLogin(
            $user,
            $studentIdentity,
            $profileIncomplete
        );
        if ($biometricDestination !== null) {
            header('Location: ' . $biometricDestination);
            exit();
        }

        $_SESSION['student_id'] = $studentIdentity;
        $studentIdentityJson = json_encode(
            $studentIdentity,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );

        echo '<script>localStorage.setItem("student_id", ' . $studentIdentityJson . ');'
            . 'window.location.href="Homepage.php";</script>';
        exit;
    }

    echo "
    <script>
        alert('Incorrect Password');
        window.location.href='index.php';
    </script>
    ";
    exit;
}

echo "
<script>
    alert('Student ID or Department not found');
    window.location.href='index.php';
</script>
";

?>