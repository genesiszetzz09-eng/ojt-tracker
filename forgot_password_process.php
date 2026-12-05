<?php

session_start();
require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/gmail_otp.php';

function redirectWithResetMessage(string $message, string $type): never
{
    $_SESSION['reset_message'] = $message;
    $_SESSION['reset_message_type'] = $type;
    header('Location: forgot_password.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: forgot_password.php');
    exit();
}

$studentId = trim((string)($_POST['student_id'] ?? ''));
$department = strtoupper(trim((string)($_POST['department'] ?? '')));
$email = strtolower(trim((string)($_POST['email'] ?? '')));

$validDepartments = ['CCSE', 'CCST', 'COA', 'CTED', 'HM', 'BA', 'CAS'];
if (
    $studentId === '' ||
    !in_array($department, $validDepartments, true) ||
    !filter_var($email, FILTER_VALIDATE_EMAIL)
) {
    redirectWithResetMessage(
        'Enter a valid Student ID, department, and registered email address.',
        'error'
    );
}

try {
    $students = getStudentsCollection();
    $identityFields = ['student_id', 'student_number', 'studentId', 'studentID'];
    $identityQueries = [];
    foreach ($identityFields as $field) {
        $identityQueries[] = [$field => $studentId];
    }

    $student = $students->findOne([
        '$and' => [
            ['$or' => $identityQueries],
            [
                'department' => new MongoDB\BSON\Regex(
                    '^' . preg_quote($department, '/') . '$',
                    'i'
                )
            ],
            [
                '$or' => [
                    [
                        'email_address' => new MongoDB\BSON\Regex(
                            '^' . preg_quote($email, '/') . '$',
                            'i'
                        )
                    ],
                    [
                        'email' => new MongoDB\BSON\Regex(
                            '^' . preg_quote($email, '/') . '$',
                            'i'
                        )
                    ]
                ]
            ]
        ]
    ]);

    if (!$student) {
        redirectWithResetMessage(
            'The details could not be verified. Check your Student ID, department, and registered email, or contact your administrator.',
            'error'
        );
    }

    $missingGmailSettings = gmailMissingSettings();
    if ($missingGmailSettings !== []) {
        error_log(
            'Password recovery email is not configured; missing Gmail settings: ' .
            implode(', ', $missingGmailSettings)
        );
        redirectWithResetMessage(
            'Password recovery email is currently unavailable. Please contact your administrator.',
            'error'
        );
    }

    $recoveryToken = bin2hex(random_bytes(32));
    $otp = (string)random_int(100000, 999999);
    $expiresAt = new MongoDB\BSON\UTCDateTime((time() + 600) * 1000);

    $result = $students->updateOne(
        ['_id' => $student['_id']],
        [
            '$set' => [
                'password_reset_token_hash' => hash('sha256', $recoveryToken),
                'password_reset_otp_hash' => password_hash($otp, PASSWORD_DEFAULT),
                'password_reset_expires_at' => $expiresAt,
                'password_reset_attempts' => 0,
                'password_reset_created_at' => new MongoDB\BSON\UTCDateTime()
            ],
            '$unset' => [
                'reset_token' => '',
                'reset_token_expiry' => ''
            ]
        ]
    );

    if ($result->getMatchedCount() !== 1) {
        throw new RuntimeException('The student account could not be updated for recovery.');
    }

    try {
        sendGmailOtp($email, $otp, 'password_recovery');
    } catch (Throwable $e) {
        $students->updateOne(
            ['_id' => $student['_id'], 'password_reset_token_hash' => hash('sha256', $recoveryToken)],
            [
                '$unset' => [
                    'password_reset_token_hash' => '',
                    'password_reset_otp_hash' => '',
                    'password_reset_expires_at' => '',
                    'password_reset_attempts' => '',
                    'password_reset_created_at' => ''
                ]
            ]
        );
        throw $e;
    }

    header('Location: reset_password.php?token=' . rawurlencode($recoveryToken));
    exit();
} catch (Throwable $e) {
    error_log('Student password recovery could not be started: ' . $e->getMessage());
    redirectWithResetMessage(
        'We could not start account recovery right now. Please try again later or contact your administrator.',
        'error'
    );
}
