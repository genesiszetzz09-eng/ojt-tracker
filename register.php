<?php

include "db_connect.php";
require_once __DIR__ . '/gmail_otp.php';

if (!isset($_POST['submit'])) {
    header('Location: Registrationpage.html');
    exit();
}

$registration = [
    'email_address' => strtolower(trim($_POST['email_address'] ?? ''))
];
$password = $_POST['password'] ?? '';
$confirmPassword = $_POST['confirm_password'] ?? '';
$pendingRegistrationSaved = false;

function registrationError(string $message): never
{
    echo '<script>alert(' . json_encode($message) . "); window.location.href='Registrationpage.html';</script>";
    exit();
}

if (!is_string($password) || strlen($password) < 8) {
    registrationError('Please use a password with at least 8 characters.');
}
if (!is_string($confirmPassword) || !is_string($password) || $password !== $confirmPassword) {
    registrationError('The passwords do not match.');
}
if (!filter_var($registration['email_address'], FILTER_VALIDATE_EMAIL)) {
    registrationError('Please enter a valid email address.');
}

$missingGmailSettings = gmailMissingSettings();
if ($missingGmailSettings) {
    registrationError('Registration email is not configured. Add the Gmail settings in monngodb/.env: ' . implode(', ', $missingGmailSettings));
}

try {
    $students = getStudentsCollection();
    $pending = $conn->selectCollection('pending_registrations');
    $identityConditions = [];
    $emailPattern = new MongoDB\BSON\Regex(
        '^' . preg_quote($registration['email_address'], '/') . '$',
        'i'
    );
    foreach (['email', 'email_address', 'emailAddress'] as $field) {
        $identityConditions[] = [$field => $emailPattern];
    }
    if ($students->findOne(['$or' => $identityConditions])) {
        registrationError('An account with that email already exists.');
    }

    $otp = (string) random_int(100000, 999999);
    $pendingRegistration = [
        'email_address' => $registration['email_address'],
        'password' => password_hash($password, PASSWORD_DEFAULT),
        'otp_hash' => password_hash($otp, PASSWORD_DEFAULT),
        'otp_expires_at' => new MongoDB\BSON\UTCDateTime((time() + 600) * 1000),
        'date_created' => new MongoDB\BSON\UTCDateTime()
    ];
    $pending->replaceOne(
        ['email_address' => $registration['email_address']],
        $pendingRegistration,
        ['upsert' => true]
    );
    $pendingRegistrationSaved = true;

    sendGmailOtp($registration['email_address'], $otp);
    header('Location: verify_registration.php?email=' . rawurlencode($registration['email_address']));
    exit();
} catch (Throwable $e) {
    error_log('Student registration failed: ' . $e->getMessage());
    if ($pendingRegistrationSaved) {
        registrationError(
            'Your registration details were saved but email verification could not be sent. ' .
            'Please contact the administrator to resolve the Gmail OAuth settings. ' .
            $e->getMessage()
        );
    }
    registrationError('Registration could not be started: ' . $e->getMessage());
}