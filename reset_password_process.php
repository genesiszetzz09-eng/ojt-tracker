<?php

require_once __DIR__ . '/db_connect.php';

function redirectToRecovery(string $token, string $message, string $type = 'error'): never
{
    $query = http_build_query([
        'token' => $token,
        'message' => $message,
        'type' => $type
    ]);
    header('Location: reset_password.php?' . $query);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: forgot_password.php');
    exit();
}

$token = trim((string)($_POST['token'] ?? ''));
$otp = trim((string)($_POST['otp'] ?? ''));
$password = (string)($_POST['password'] ?? '');
$confirmPassword = (string)($_POST['confirm_password'] ?? '');

if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
    header('Location: forgot_password.php');
    exit();
}

if (!preg_match('/^[0-9]{6}$/', $otp)) {
    redirectToRecovery($token, 'Enter the six-digit code sent to your email.');
}

if ($password !== $confirmPassword) {
    redirectToRecovery($token, 'The new password and confirmation do not match.');
}

if (strlen($password) < 8) {
    redirectToRecovery($token, 'Your new password must contain at least 8 characters.');
}

try {
    $students = getStudentsCollection();
    $tokenHash = hash('sha256', $token);
    $filter = [
        'password_reset_token_hash' => $tokenHash,
        'password_reset_expires_at' => [
            '$gt' => new MongoDB\BSON\UTCDateTime()
        ],
        'password_reset_attempts' => ['$lt' => 5]
    ];
    $student = $students->findOne($filter);

    if (!$student) {
        header('Location: forgot_password.php');
        exit();
    }

    $storedOtpHash = (string)($student['password_reset_otp_hash'] ?? '');
    if ($storedOtpHash === '' || !password_verify($otp, $storedOtpHash)) {
        $students->updateOne(
            $filter,
            ['$inc' => ['password_reset_attempts' => 1]]
        );
        redirectToRecovery(
            $token,
            'The recovery code is incorrect. You have a limited number of attempts.'
        );
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    $passwordUpdatedAt = new MongoDB\BSON\UTCDateTime();
    $result = $students->updateOne(
        $filter,
        [
            '$set' => [
                'password' => $passwordHash,
                'password_updated_at' => $passwordUpdatedAt,
                'updated_at' => $passwordUpdatedAt,
                'biometric_enrollment_required' => true
            ],
            '$unset' => [
                'password_reset_token_hash' => '',
                'password_reset_otp_hash' => '',
                'password_reset_expires_at' => '',
                'password_reset_attempts' => '',
                'password_reset_created_at' => '',
                'reset_token' => '',
                'reset_token_expiry' => '',
                'webauthn_credentials' => '',
                'biometric_enrolled_at' => ''
            ]
        ]
    );

    if ($result->getModifiedCount() !== 1) {
        throw new RuntimeException('Password recovery update did not modify the student account.');
    }

    header('Location: index.php?password_reset=success');
    exit();
} catch (Throwable $e) {
    error_log('Student password reset failed: ' . $e->getMessage());
    redirectToRecovery(
        $token,
        'We could not update your password right now. Please try again.'
    );
}
