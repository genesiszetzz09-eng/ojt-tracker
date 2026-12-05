<?php
/* ============================================================
   OJTRACK - SUPERADMIN PROFILE
   FILE: superadmin_profile.php

   FEATURES:
   - Superadmin profile information
   - Edit profile
   - Change password
   - Multifactor Authentication (MFA)
   - MongoDB Atlas compatible
   - All processing handled in THIS FILE
============================================================ */

session_start();

require_once __DIR__ . "/db_connect.php";

/* ============================================================
   ACCESS CONTROL
============================================================ */

if (!isset($_SESSION['superadmin']) && !isset($_SESSION['superadmin_id'])) {
    header("Location: superadminlogin.php");
    exit();
}

/* ============================================================
   DATABASE
============================================================ */

$collection = getSuperadminCollection();

/* ============================================================
   HELPER FUNCTIONS
============================================================ */

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function getField($document, $fields, $default = "")
{
    foreach ($fields as $field) {
        if (isset($document[$field]) && $document[$field] !== "") {
            return (string)$document[$field];
        }
    }

    return $default;
}

/* ============================================================
   FIND CURRENT SUPERADMIN
============================================================ */

$superadmin = null;

/*
   Possible session formats:
   $_SESSION['superadmin_id']
   $_SESSION['superadmin']
*/

$sessionValue = $_SESSION['superadmin_id']
    ?? $_SESSION['superadmin']
    ?? null;
$sessionUsername = trim((string)($_SESSION['superadmin_name'] ?? ''));
$sessionEmail = '';
$sessionId = '';

if (is_array($sessionValue)) {
    $sessionId = (string)(
        $sessionValue['_id']['$oid']
        ?? $sessionValue['_id']
        ?? $sessionValue['id']['$oid']
        ?? $sessionValue['id']
        ?? $sessionValue['superadmin_id']
        ?? ''
    );
    $sessionUsername = trim((string)(
        $sessionValue['username']
        ?? $sessionValue['user_name']
        ?? $sessionValue['name']
        ?? $sessionUsername
    ));
    $sessionEmail = trim((string)(
        $sessionValue['email']
        ?? $sessionValue['email_address']
        ?? ''
    ));
} elseif ($sessionValue instanceof MongoDB\BSON\ObjectId) {
    $sessionId = (string)$sessionValue;
} elseif (is_scalar($sessionValue)) {
    $sessionString = trim((string)$sessionValue);
    if (preg_match('/^[a-f0-9]{24}$/i', $sessionString)) {
        $sessionId = $sessionString;
    } elseif ($sessionUsername === '') {
        $sessionUsername = $sessionString;
    }
}

/* ------------------------------------------------------------
   1. Try ObjectId if applicable
------------------------------------------------------------ */

if ($sessionId !== '') {

    try {

        $superadmin = $collection->findOne([
            '_id' => new MongoDB\BSON\ObjectId($sessionId)
        ]);

    } catch (Throwable $e) {
        error_log('Superadmin profile ObjectId lookup failed: ' . $e->getMessage());
    }
}

/* ------------------------------------------------------------
   2. Try username/email/session value
------------------------------------------------------------ */

if (!$superadmin) {
    $identityQueries = [];
    foreach (['username', 'user_name', 'admin_id', 'id'] as $field) {
        if ($sessionUsername !== '') {
            $identityQueries[] = [$field => $sessionUsername];
        }
    }
    foreach (['email', 'email_address'] as $field) {
        if ($sessionEmail !== '') {
            $identityQueries[] = [$field => $sessionEmail];
        }
    }

    if ($identityQueries) {
        try {
            $superadmin = $collection->findOne(['$or' => $identityQueries]);
        } catch (Throwable $e) {
            error_log('Superadmin profile identity lookup failed: ' . $e->getMessage());
        }
    }
}

/* Support installations whose superadmin records use the legacy collection. */
if (!$superadmin && $collection->getCollectionName() !== 'superadmin') {
    $legacyCollection = $conn->selectCollection('superadmin');
    $legacyIdentityQueries = [];

    if ($sessionId !== '') {
        $legacyIdentityQueries[] = [
            '_id' => new MongoDB\BSON\ObjectId($sessionId)
        ];
    }
    foreach (['username', 'user_name', 'admin_id', 'id'] as $field) {
        if ($sessionUsername !== '') {
            $legacyIdentityQueries[] = [$field => $sessionUsername];
        }
    }
    foreach (['email', 'email_address'] as $field) {
        if ($sessionEmail !== '') {
            $legacyIdentityQueries[] = [$field => $sessionEmail];
        }
    }

    if ($legacyIdentityQueries) {
        try {
            $superadmin = $legacyCollection->findOne(['$or' => $legacyIdentityQueries]);
            if ($superadmin) {
                $collection = $legacyCollection;
            }
        } catch (Throwable $e) {
            error_log('Legacy superadmin profile lookup failed: ' . $e->getMessage());
        }
    }
}

/* ------------------------------------------------------------
   No account found
------------------------------------------------------------ */

if (!$superadmin) {
    die("
        <div style='
            font-family:Arial;
            padding:50px;
            text-align:center;
        '>
            <h2>Director/OJT Head account not found</h2>
            <p>Please login again.</p>
            <a href='superadminlogin.php'>Back to Login</a>
        </div>
    ");
}

/* ============================================================
   CURRENT SUPERADMIN INFORMATION
============================================================ */

$superadminId = $superadmin['_id'] ?? null;

$firstName = getField(
    $superadmin,
    ['first_name', 'firstname', 'firstName'],
    'Super'
);

$lastName = getField(
    $superadmin,
    ['last_name', 'lastname', 'lastName'],
    'Admin'
);

$username = getField(
    $superadmin,
    ['username', 'user_name'],
    'superadmin'
);

$email = getField(
    $superadmin,
    ['email', 'email_address'],
    ''
);

$contact = getField(
    $superadmin,
    ['contact_number', 'contact', 'phone'],
    ''
);

$role = "Director/OJT Head";

$department = getField(
    $superadmin,
    ['department'],
    'Administration'
);

/* ============================================================
   MFA STATUS
============================================================ */

$mfaRaw = $superadmin['mfa_enabled'] ?? false;

$mfaEnabled = (
    $mfaRaw === true ||
    $mfaRaw === 1 ||
    $mfaRaw === "1" ||
    $mfaRaw === "true" ||
    $mfaRaw === "enabled"
);

/* ============================================================
   INITIALS
============================================================ */

$initials = "";

if ($firstName !== "") {
    $initials .= strtoupper(substr($firstName, 0, 1));
}

if ($lastName !== "") {
    $initials .= strtoupper(substr($lastName, 0, 1));
}

if ($initials === "") {
    $initials = "SA";
}

$fullName = trim($firstName . " " . $lastName);

/* ============================================================
   MESSAGE VARIABLES
============================================================ */

$message = "";
$messageType = "";

/* ============================================================
   FORM PROCESSING
============================================================ */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = $_POST['action'] ?? '';

    /* ========================================================
       UPDATE PROFILE
    ======================================================== */

    if ($action === 'update_profile') {

        $newFirstName = trim($_POST['first_name'] ?? '');
        $newLastName  = trim($_POST['last_name'] ?? '');
        $newUsername  = trim($_POST['username'] ?? '');
        $newEmail     = trim($_POST['email'] ?? '');
        $newContact   = trim($_POST['contact'] ?? '');

        /* Validation */

        if ($newFirstName === '' || $newLastName === '') {

            $message = "First name and last name are required.";
            $messageType = "error";

        } elseif ($newUsername === '') {

            $message = "Username is required.";
            $messageType = "error";

        } elseif ($newEmail === '' || !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {

            $message = "Please enter a valid email address.";
            $messageType = "error";

        } else {

            try {

                /* Check if username is already used */

                $existingUsername = $collection->findOne([
                    'username' => $newUsername,
                    '_id' => ['$ne' => $superadminId]
                ]);

                if ($existingUsername) {

                    $message = "Username is already being used.";
                    $messageType = "error";

                } else {

                    /* Check email */

                    $existingEmail = $collection->findOne([
                        '$or' => [
                            ['email' => $newEmail],
                            ['email_address' => $newEmail]
                        ],
                        '_id' => ['$ne' => $superadminId]
                    ]);

                    if ($existingEmail) {

                        $message = "Email address is already being used.";
                        $messageType = "error";

                    } else {

                        /* Update MongoDB */

                        $collection->updateOne(
                            ['_id' => $superadminId],
                            [
                                '$set' => [
                                    'first_name' => $newFirstName,
                                    'last_name' => $newLastName,
                                    'username' => $newUsername,
                                    'email' => $newEmail,
                                    'email_address' => $newEmail,
                                    'contact_number' => $newContact,
                                    'updated_at' => new MongoDB\BSON\UTCDateTime()
                                ]
                            ]
                        );

                        /* Update local variables */

                        $firstName = $newFirstName;
                        $lastName = $newLastName;
                        $username = $newUsername;
                        $email = $newEmail;
                        $contact = $newContact;

                        $fullName = trim($firstName . " " . $lastName);

                        $initials =
                            strtoupper(substr($firstName, 0, 1)) .
                            strtoupper(substr($lastName, 0, 1));

                        /* Update session when applicable */

                        if (isset($_SESSION['superadmin_id'])) {
                            $_SESSION['superadmin_id'] =
                                (string)$superadminId;
                        }

                        /*
                           If the session contains the username,
                           keep the username synchronized.
                        */

                        if (
                            isset($_SESSION['superadmin']) &&
                            is_string($_SESSION['superadmin'])
                        ) {

                            $sessionSuperadmin =
                                $_SESSION['superadmin'];

                            if (
                                $sessionSuperadmin === $username ||
                                $sessionSuperadmin === $email
                            ) {
                                $_SESSION['superadmin'] = $newUsername;
                            }
                        }

                        $message = "Your profile has been updated successfully.";
                        $messageType = "success";
                    }
                }

            } catch (Exception $e) {

                $message = "Unable to update profile: " . $e->getMessage();
                $messageType = "error";
            }
        }
    }

    /* ========================================================
       CHANGE PASSWORD
    ======================================================== */

    elseif ($action === 'change_password') {

        $currentPassword = is_string($_POST['current_password'] ?? null)
            ? $_POST['current_password']
            : '';

        $newPassword = is_string($_POST['new_password'] ?? null)
            ? $_POST['new_password']
            : '';

        $confirmPassword = is_string($_POST['confirm_password'] ?? null)
            ? $_POST['confirm_password']
            : '';

        /* Validation */

        if (
            $currentPassword === '' ||
            $newPassword === '' ||
            $confirmPassword === ''
        ) {

            $message = "Please complete all password fields.";
            $messageType = "error";

        } elseif ($newPassword !== $confirmPassword) {

            $message = "New password and confirmation do not match.";
            $messageType = "error";

        } elseif (strlen($newPassword) < 8) {

            $message =
                "New password must contain at least 8 characters.";

            $messageType = "error";

        } else {

            /* Find stored password */

            $storedPasswords = [];
            foreach (['password', 'password_hash'] as $passwordField) {
                $storedPassword = getField($superadmin, [$passwordField], '');
                if ($storedPassword !== '' && !in_array($storedPassword, $storedPasswords, true)) {
                    $storedPasswords[] = $storedPassword;
                }
            }

            $currentPasswordMatches = false;
            foreach ($storedPasswords as $storedPassword) {
                if (
                    password_verify($currentPassword, $storedPassword) ||
                    hash_equals($storedPassword, $currentPassword)
                ) {
                    $currentPasswordMatches = true;
                    break;
                }
            }

            if ($storedPasswords === []) {

                $message =
                    "No password record was found for this account.";

                $messageType = "error";

            } elseif (!$currentPasswordMatches) {

                $message = "Current password is incorrect.";
                $messageType = "error";

            } else {

                try {

                    $hashedPassword =
                        password_hash(
                            $newPassword,
                            PASSWORD_DEFAULT
                        );

                    $collection->updateOne(
                        ['_id' => $superadminId],
                        [
                            '$set' => [
                                'password' => $hashedPassword,
                                'password_hash' => $hashedPassword,
                                'password_updated_at' =>
                                    new MongoDB\BSON\UTCDateTime()
                            ]
                        ]
                    );

                    $message =
                        "Password changed successfully.";

                    $messageType = "success";

                } catch (Exception $e) {

                    $message =
                        "Unable to change password: " .
                        $e->getMessage();

                    $messageType = "error";
                }
            }
        }
    }

    /* ========================================================
       TOGGLE MFA
    ======================================================== */

    elseif ($action === 'toggle_mfa') {

        $requestedStatus =
            $_POST['mfa_status'] ?? '0';

        $newMfaStatus =
            ($requestedStatus === '1');

        try {

            $collection->updateOne(
                ['_id' => $superadminId],
                [
                    '$set' => [
                        'mfa_enabled' => $newMfaStatus,
                        'mfa_updated_at' =>
                            new MongoDB\BSON\UTCDateTime()
                    ]
                ]
            );

            $mfaEnabled = $newMfaStatus;

            if ($mfaEnabled) {

                $message =
                    "Multifactor Authentication has been enabled.";

            } else {

                $message =
                    "Multifactor Authentication has been disabled.";
            }

            $messageType = "success";

        } catch (Exception $e) {

            $message =
                "Unable to update MFA: " .
                $e->getMessage();

            $messageType = "error";
        }
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1.0"
>

<title>Director/OJT Head Profile | OJTRACK</title>

<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"
>

<style>

/* ============================================================
   GLOBAL
============================================================ */

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: Arial, Helvetica, sans-serif;
    background: #f1f8f1;
    color: #1d2b1d;
}

/* ============================================================
   SIDEBAR
============================================================ */

.sidebar {
    position: fixed;
    left: 0;
    top: 0;

    width: 260px;
    height: 100vh;

    background:
        linear-gradient(
            180deg,
            #145214 0%,
            #0d3d0d 100%
        );

    color: white;

    padding: 25px 15px;

    z-index: 1000;

    box-shadow:
        4px 0 20px rgba(0,0,0,.12);
}

.logo {
    display: flex;
    align-items: center;

    gap: 12px;

    padding: 0 12px 28px;

    border-bottom:
        1px solid rgba(255,255,255,.15);

    margin-bottom: 20px;
}

.logo-icon {
    width: 44px;
    height: 44px;

    border-radius: 12px;

    display: flex;
    align-items: center;
    justify-content: center;

    background: white;
    color: #145214;

    font-size: 21px;

    box-shadow:
        0 5px 15px rgba(0,0,0,.18);
}

.logo h2 {
    font-size: 18px;
}

.logo small {
    display: block;

    margin-top: 3px;

    color: #bfe7bf;

    font-size: 11px;
}

/* ============================================================
   NAVIGATION
============================================================ */

.nav {
    display: flex;
    flex-direction: column;
    gap: 7px;
}

.nav a {
    text-decoration: none;
    color: #dcefdc;

    display: flex;
    align-items: center;

    gap: 13px;

    padding: 13px 15px;

    border-radius: 10px;

    font-size: 14px;

    transition: .25s;
}

.nav a i {
    width: 20px;
    text-align: center;
}

.nav a:hover {
    background: rgba(255,255,255,.10);

    color: white;

    transform: translateX(3px);
}

.nav a.active {
    background: white;
    color: #145214;

    font-weight: bold;

    box-shadow:
        0 6px 15px rgba(0,0,0,.15);
}

/* ============================================================
   MAIN
============================================================ */

.main {
    margin-left: 260px;

    min-height: 100vh;

    padding: 30px;
}

/* ============================================================
   TOP HEADER
============================================================ */

.top-header {
    display: flex;
    justify-content: space-between;
    align-items: center;

    margin-bottom: 25px;
    padding: 22px 26px;
    position: relative;
    overflow: hidden;
    border: 1px solid rgba(31, 122, 31, 0.12);
    border-radius: 18px;
    background: linear-gradient(135deg, #ffffff 0%, #f3faf4 100%);
    box-shadow: 0 10px 26px rgba(20, 82, 20, 0.08);
}

.top-header::before {
    content: "";
    position: absolute;
    inset: 0 auto 0 0;
    width: 5px;
    background: linear-gradient(180deg, #145214, #39b54a);
}

.page-title {
    position: relative;
}

.page-title h1 {
    font-size: 28px;
    color: #145214;
    margin: 0;
}

.page-title p {
    color: #718071;
    font-size: 14px;
    margin-top: 5px;
}

.back-btn {
    text-decoration: none;

    display: inline-flex;
    align-items: center;
    gap: 8px;

    padding: 11px 17px;

    border-radius: 10px;

    background: white;
    color: #145214;

    border: 1px solid #d8e8d8;

    transition: .25s;
}

.back-btn:hover {
    background: #145214;
    color: white;

    transform: translateY(-2px);
}

/* ============================================================
   MESSAGE
============================================================ */

.message {
    padding: 14px 17px;

    border-radius: 12px;

    margin-bottom: 22px;

    display: flex;
    align-items: center;

    gap: 10px;

    font-size: 14px;

    animation: slideDown .3s ease;
}

.message.success {
    background: #e8f7e8;
    color: #146414;

    border: 1px solid #bce2bc;
}

.message.error {
    background: #fff0f0;
    color: #b52b2b;

    border: 1px solid #efc2c2;
}

@keyframes slideDown {
    from {
        opacity: 0;
        transform: translateY(-8px);
    }

    to {
        opacity: 1;
        transform: translateY(0);
    }
}

/* ============================================================
   PROFILE GRID
============================================================ */

.profile-grid {
    display: grid;

    grid-template-columns:
        minmax(280px, 380px)
        1fr;

    gap: 25px;

    align-items: start;
}

/* ============================================================
   CARDS
============================================================ */

.card {
    background: white;

    border-radius: 18px;

    padding: 25px;

    border: 1px solid #dceadc;

    box-shadow:
        0 8px 30px rgba(20,82,20,.07);

    transition: .25s;
}

.card:hover {
    box-shadow:
        0 12px 35px rgba(20,82,20,.11);
}

.card-title {
    display: flex;
    align-items: center;

    gap: 11px;

    margin-bottom: 22px;
}

.card-title-icon {
    width: 40px;
    height: 40px;

    border-radius: 11px;

    background: #e9f6e9;
    color: #145214;

    display: flex;
    align-items: center;
    justify-content: center;
}

.card-title h2 {
    font-size: 17px;
}

.card-title p {
    color: #7b897b;
    font-size: 12px;
    margin-top: 3px;
}

/* ============================================================
   PROFILE CARD
============================================================ */

.profile-card {
    text-align: center;
}

.avatar {
    width: 105px;
    height: 105px;

    border-radius: 50%;

    margin: 5px auto 18px;

    background:
        linear-gradient(
            135deg,
            #145214,
            #3da53d
        );

    color: white;

    display: flex;
    align-items: center;
    justify-content: center;

    font-size: 34px;
    font-weight: bold;

    border: 5px solid #e5f2e5;

    box-shadow:
        0 8px 20px rgba(20,82,20,.2);
}

.profile-name {
    font-size: 22px;
    font-weight: bold;

    color: #163b16;
}

.profile-role {
    display: inline-block;

    margin-top: 8px;

    padding: 6px 12px;

    background: #e9f6e9;
    color: #145214;

    border-radius: 20px;

    font-size: 12px;
    font-weight: bold;
}

.profile-details {
    text-align: left;

    margin-top: 25px;

    border-top: 1px solid #edf2ed;

    padding-top: 8px;
}

.detail-row {
    display: flex;
    align-items: center;

    gap: 13px;

    padding: 13px 0;

    border-bottom: 1px solid #edf2ed;
}

.detail-row:last-child {
    border-bottom: none;
}

.detail-icon {
    width: 34px;
    height: 34px;

    border-radius: 9px;

    background: #f0f8f0;
    color: #145214;

    display: flex;
    align-items: center;
    justify-content: center;

    flex-shrink: 0;
}

.detail-label {
    font-size: 11px;
    color: #849184;

    margin-bottom: 2px;
}

.detail-value {
    font-size: 13px;

    color: #243324;

    word-break: break-word;
}

/* ============================================================
   BUTTONS
============================================================ */

.btn {
    border: none;

    cursor: pointer;

    border-radius: 10px;

    padding: 11px 16px;

    font-size: 13px;

    font-weight: bold;

    display: inline-flex;
    align-items: center;
    justify-content: center;

    gap: 8px;

    transition: .25s;
}

.btn-primary {
    background: #145214;
    color: white;
}

.btn-primary:hover {
    background: #0e3e0e;

    transform: translateY(-2px);

    box-shadow:
        0 7px 18px rgba(20,82,20,.2);
}

.btn-secondary {
    background: #eef5ee;
    color: #145214;
}

.btn-secondary:hover {
    background: #dcebdc;
}

.btn-full {
    width: 100%;
}

/* ============================================================
   RIGHT SIDE
============================================================ */

.right-column {
    display: flex;
    flex-direction: column;

    gap: 25px;
}

/* ============================================================
   FORM
============================================================ */

.form-grid {
    display: grid;

    grid-template-columns: 1fr 1fr;

    gap: 16px;
}

.form-group {
    display: flex;
    flex-direction: column;

    gap: 7px;
}

.form-group.full {
    grid-column: 1 / -1;
}

.form-group label {
    font-size: 12px;

    font-weight: bold;

    color: #566456;
}

.form-group input {
    width: 100%;

    padding: 12px 13px;

    border: 1px solid #d6e3d6;

    border-radius: 10px;

    outline: none;

    font-size: 13px;

    background: #fbfdfb;

    transition: .2s;
}

.form-group input:focus {
    border-color: #3b9b3b;

    box-shadow:
        0 0 0 3px rgba(59,155,59,.10);

    background: white;
}

.form-actions {
    display: flex;

    justify-content: flex-end;

    gap: 10px;

    margin-top: 20px;
}

/* ============================================================
   PASSWORD
============================================================ */

.password-info {
    background: #f5faf5;

    border: 1px solid #e1eee1;

    border-radius: 11px;

    padding: 13px;

    margin-bottom: 18px;

    color: #657365;

    font-size: 12px;

    line-height: 1.6;
}

.password-wrapper {
    position: relative;
}

.password-wrapper input {
    padding-right: 42px;
}

.password-toggle {
    position: absolute;

    right: 13px;
    top: 50%;

    transform: translateY(-50%);

    border: none;
    background: transparent;

    cursor: pointer;

    color: #738073;
}

.password-toggle:hover {
    color: #145214;
}

.password-rules {
    margin-top: 15px;

    display: grid;

    grid-template-columns: 1fr 1fr;

    gap: 7px;

    font-size: 11px;

    color: #7b887b;
}

.password-rule {
    display: flex;
    gap: 6px;
    align-items: center;
}

.password-rule.valid {
    color: #228022;
}

/* ============================================================
   SECURITY CARD
============================================================ */

.security-card {
    position: relative;

    overflow: hidden;
}

.security-card::after {
    content: "";

    position: absolute;

    width: 160px;
    height: 160px;

    border-radius: 50%;

    right: -75px;
    top: -75px;

    background: rgba(31,122,31,.06);

    pointer-events: none;
}

.security-header {
    display: flex;

    justify-content: space-between;
    align-items: center;

    gap: 20px;
}

.security-info {
    display: flex;

    gap: 15px;

    align-items: center;
}

.security-icon {
    width: 55px;
    height: 55px;

    border-radius: 15px;

    background: #e9f6e9;

    color: #145214;

    display: flex;
    align-items: center;
    justify-content: center;

    font-size: 23px;

    flex-shrink: 0;
}

.security-info h3 {
    font-size: 16px;
}

.security-info p {
    margin-top: 4px;

    color: #7b887b;

    font-size: 12px;

    line-height: 1.5;
}

/* ============================================================
   TOGGLE
============================================================ */

.switch {
    position: relative;

    width: 55px;
    height: 30px;

    flex-shrink: 0;
}

.switch input {
    opacity: 0;

    width: 0;
    height: 0;
}

.slider {
    position: absolute;

    cursor: pointer;

    inset: 0;

    background: #ccd6cc;

    border-radius: 30px;

    transition: .3s;
}

.slider::before {
    content: "";

    position: absolute;

    height: 22px;
    width: 22px;

    left: 4px;
    top: 4px;

    background: white;

    border-radius: 50%;

    box-shadow:
        0 2px 5px rgba(0,0,0,.2);

    transition: .3s;
}

.switch input:checked + .slider {
    background: #1f7a1f;
}

.switch input:checked + .slider::before {
    transform: translateX(25px);
}

/* ============================================================
   MFA STATUS
============================================================ */

.mfa-status {
    margin-top: 22px;

    padding: 14px;

    border-radius: 12px;

    display: flex;

    align-items: center;

    gap: 10px;

    font-size: 12px;

    font-weight: bold;
}

.mfa-status.enabled {
    background: #e8f7e8;
    color: #176617;

    border: 1px solid #c7e7c7;
}

.mfa-status.disabled {
    background: #fff8e9;
    color: #996c12;

    border: 1px solid #f0dfb6;
}

.security-list {
    margin-top: 18px;

    display: grid;

    gap: 10px;
}

.security-item {
    display: flex;

    align-items: center;

    gap: 10px;

    color: #596659;

    font-size: 12px;
}

.security-item i {
    color: #1f7a1f;
}

/* ============================================================
   MODAL
============================================================ */

.modal {
    position: fixed;

    inset: 0;

    background: rgba(0,0,0,.48);

    display: none;

    align-items: center;
    justify-content: center;

    padding: 20px;

    z-index: 3000;

    backdrop-filter: blur(4px);
}

.modal.show {
    display: flex;

    animation: fadeIn .2s ease;
}

@keyframes fadeIn {
    from {
        opacity: 0;
    }

    to {
        opacity: 1;
    }
}

.modal-box {
    width: 100%;
    max-width: 520px;

    background: white;

    border-radius: 18px;

    padding: 25px;

    box-shadow:
        0 20px 60px rgba(0,0,0,.22);

    animation: modalUp .25s ease;
}

@keyframes modalUp {
    from {
        transform: translateY(15px) scale(.98);
        opacity: 0;
    }

    to {
        transform: translateY(0) scale(1);
        opacity: 1;
    }
}

.modal-header {
    display: flex;

    align-items: center;

    justify-content: space-between;

    margin-bottom: 20px;
}

.modal-header h2 {
    color: #145214;

    font-size: 19px;
}

.close-modal {
    border: none;

    background: #f0f5f0;

    color: #566456;

    width: 34px;
    height: 34px;

    border-radius: 9px;

    cursor: pointer;
}

.close-modal:hover {
    background: #e2ece2;

    color: #145214;
}

/* ============================================================
   RESPONSIVE
============================================================ */

@media (max-width: 950px) {

    .profile-grid {
        grid-template-columns: 1fr;
    }

    .profile-card {
        text-align: center;
    }
}

@media (max-width: 700px) {

    .sidebar {
        width: 220px;
    }

    .main {
        margin-left: 220px;

        padding: 20px;
    }

    .form-grid {
        grid-template-columns: 1fr;
    }

    .form-group.full {
        grid-column: auto;
    }

    .top-header {
        align-items: flex-start;

        gap: 15px;

        flex-direction: column;
        padding: 18px 20px;
    }
}

@media (max-width: 550px) {

    .sidebar {
        position: relative;

        width: 100%;
        height: auto;
    }

    .main {
        margin-left: 0;
    }

    .profile-grid {
        grid-template-columns: 1fr;
    }

    .security-header {
        align-items: flex-start;
    }

    .password-rules {
        grid-template-columns: 1fr;
    }
}

</style>

</head>

<body>

<!-- ============================================================
     SIDEBAR
============================================================ -->

<?php include __DIR__ . '/superadmin_sidebar.php'; ?>
<!-- ============================================================
     MAIN CONTENT
============================================================ -->

<main class="main">

    <div class="top-header">

        <div class="page-title">

            <h1>My Profile</h1>

            <p>
                Manage your Director/OJT Head account and security settings.
            </p>

        </div>

    </div>


    <!-- ========================================================
         MESSAGE
    ========================================================= -->

    <?php if ($message !== ""): ?>

        <div class="message <?= e($messageType) ?>">

            <?php if ($messageType === "success"): ?>

                <i class="fa-solid fa-circle-check"></i>

            <?php else: ?>

                <i class="fa-solid fa-circle-exclamation"></i>

            <?php endif; ?>

            <span><?= e($message) ?></span>

        </div>

    <?php endif; ?>


    <!-- ========================================================
         PROFILE GRID
    ========================================================= -->

    <div class="profile-grid">


        <!-- ====================================================
             LEFT PROFILE CARD
        ==================================================== -->

        <section class="card profile-card">

            <div class="avatar">
                <?= e($initials) ?>
            </div>

            <div class="profile-name">
                <?= e($fullName) ?>
            </div>

            <span class="profile-role">
                <i class="fa-solid fa-shield-halved"></i>
                <?= e($role) ?>
            </span>


            <div class="profile-details">

                <div class="detail-row">

                    <div class="detail-icon">
                        <i class="fa-solid fa-user"></i>
                    </div>

                    <div>

                        <div class="detail-label">
                            Username
                        </div>

                        <div class="detail-value">
                            <?= e($username) ?>
                        </div>

                    </div>

                </div>


                <div class="detail-row">

                    <div class="detail-icon">
                        <i class="fa-solid fa-envelope"></i>
                    </div>

                    <div>

                        <div class="detail-label">
                            Email Address
                        </div>

                        <div class="detail-value">

                            <?= $email !== ""
                                ? e($email)
                                : "Not provided"
                            ?>

                        </div>

                    </div>

                </div>


                <div class="detail-row">

                    <div class="detail-icon">
                        <i class="fa-solid fa-phone"></i>
                    </div>

                    <div>

                        <div class="detail-label">
                            Contact Number
                        </div>

                        <div class="detail-value">

                            <?= $contact !== ""
                                ? e($contact)
                                : "Not provided"
                            ?>

                        </div>

                    </div>

                </div>


                <div class="detail-row">

                    <div class="detail-icon">
                        <i class="fa-solid fa-building"></i>
                    </div>

                    <div>

                        <div class="detail-label">
                            Department
                        </div>

                        <div class="detail-value">
                            <?= e($department) ?>
                        </div>

                    </div>

                </div>


                <div class="detail-row">

                    <div class="detail-icon">
                        <i class="fa-solid fa-user-shield"></i>
                    </div>

                    <div>

                        <div class="detail-label">
                            Account Role
                        </div>

                        <div class="detail-value">
                            <?= e($role) ?>
                        </div>

                    </div>

                </div>

            </div>


            <button
                type="button"
                class="btn btn-primary btn-full"
                style="margin-top:20px;"
                onclick="openEditModal()"
            >

                <i class="fa-solid fa-pen"></i>

                Edit Profile

            </button>

        </section>


        <!-- ====================================================
             RIGHT COLUMN
        ==================================================== -->

        <div class="right-column">


            <!-- =================================================
                 ACCOUNT INFORMATION
            ================================================= -->

            <section class="card">

                <div class="card-title">

                    <div class="card-title-icon">
                        <i class="fa-solid fa-id-card"></i>
                    </div>

                    <div>

                        <h2>Account Information</h2>

                        <p>
                            Update your personal account information.
                        </p>

                    </div>

                </div>


                <div class="form-grid">

                    <div class="form-group">

                        <label>First Name</label>

                        <input
                            type="text"
                            value="<?= e($firstName) ?>"
                            readonly
                        >

                    </div>


                    <div class="form-group">

                        <label>Last Name</label>

                        <input
                            type="text"
                            value="<?= e($lastName) ?>"
                            readonly
                        >

                    </div>


                    <div class="form-group">

                        <label>Username</label>

                        <input
                            type="text"
                            value="<?= e($username) ?>"
                            readonly
                        >

                    </div>


                    <div class="form-group">

                        <label>Email</label>

                        <input
                            type="text"
                            value="<?= e($email) ?>"
                            readonly
                        >

                    </div>

                </div>

            </section>


            <!-- =================================================
                 CHANGE PASSWORD
            ================================================= -->

            <section class="card">

                <div class="card-title">

                    <div class="card-title-icon">
                        <i class="fa-solid fa-key"></i>
                    </div>

                    <div>

                        <h2>Change Password</h2>

                        <p>
                            Keep your account protected with a strong password.
                        </p>

                    </div>

                </div>


                <div class="password-info">

                    <i class="fa-solid fa-circle-info"></i>

                    Your password must contain at least
                    <strong>8 characters</strong>.
                    Use a combination of letters, numbers,
                    and special characters for better security.

                </div>


                <form method="POST">

                    <input
                        type="hidden"
                        name="action"
                        value="change_password"
                    >


                    <div class="form-grid">


                        <div class="form-group full">

                            <label>
                                Current Password
                            </label>

                            <div class="password-wrapper">

                                <input
                                    type="password"
                                    name="current_password"
                                    id="currentPassword"
                                    placeholder="Enter current password"
                                    required
                                >

                                <button
                                    type="button"
                                    class="password-toggle"
                                    onclick="togglePassword('currentPassword', this)"
                                >
                                    <i class="fa-solid fa-eye"></i>
                                </button>

                            </div>

                        </div>


                        <div class="form-group">

                            <label>
                                New Password
                            </label>

                            <div class="password-wrapper">

                                <input
                                    type="password"
                                    name="new_password"
                                    id="newPassword"
                                    placeholder="Enter new password"
                                    minlength="8"
                                    required
                                    oninput="checkPassword()"
                                >

                                <button
                                    type="button"
                                    class="password-toggle"
                                    onclick="togglePassword('newPassword', this)"
                                >
                                    <i class="fa-solid fa-eye"></i>
                                </button>

                            </div>

                        </div>


                        <div class="form-group">

                            <label>
                                Confirm New Password
                            </label>

                            <div class="password-wrapper">

                                <input
                                    type="password"
                                    name="confirm_password"
                                    id="confirmPassword"
                                    placeholder="Confirm new password"
                                    minlength="8"
                                    required
                                >

                                <button
                                    type="button"
                                    class="password-toggle"
                                    onclick="togglePassword('confirmPassword', this)"
                                >
                                    <i class="fa-solid fa-eye"></i>
                                </button>

                            </div>

                        </div>

                    </div>


                    <div class="password-rules">

                        <div
                            class="password-rule"
                            id="ruleLength"
                        >
                            <i class="fa-solid fa-circle"></i>
                            At least 8 characters
                        </div>

                        <div
                            class="password-rule"
                            id="ruleNumber"
                        >
                            <i class="fa-solid fa-circle"></i>
                            Contains a number
                        </div>

                        <div
                            class="password-rule"
                            id="ruleUpper"
                        >
                            <i class="fa-solid fa-circle"></i>
                            Contains uppercase
                        </div>

                        <div
                            class="password-rule"
                            id="ruleSpecial"
                        >
                            <i class="fa-solid fa-circle"></i>
                            Contains special character
                        </div>

                    </div>


                    <div class="form-actions">

                        <button
                            type="submit"
                            class="btn btn-primary"
                        >

                            <i class="fa-solid fa-lock"></i>

                            Change Password

                        </button>

                    </div>

                </form>

            </section>


            <!-- =================================================
                 SECURITY / MFA
            ================================================= -->

            <section class="card security-card">

                <div class="card-title">

                    <div class="card-title-icon">
                        <i class="fa-solid fa-shield-halved"></i>
                    </div>

                    <div>

                        <h2>Security</h2>

                        <p>
                            Protect your Director/OJT Head account.
                        </p>

                    </div>

                </div>


                <div class="security-header">

                    <div class="security-info">

                        <div class="security-icon">

                            <i class="fa-solid fa-mobile-screen-button"></i>

                        </div>

                        <div>

                            <h3>
                                Multifactor Authentication
                            </h3>

                            <p>
                                Require an additional verification
                                step when signing in.
                            </p>

                        </div>

                    </div>


                    <form
                        method="POST"
                        id="mfaForm"
                    >

                        <input
                            type="hidden"
                            name="action"
                            value="toggle_mfa"
                        >

                        <input
                            type="hidden"
                            name="mfa_status"
                            id="mfaStatus"
                            value="<?= $mfaEnabled ? '1' : '0' ?>"
                        >

                        <label class="switch">

                            <input
                                type="checkbox"
                                id="mfaToggle"
                                <?= $mfaEnabled ? 'checked' : '' ?>
                                onchange="toggleMFA(this)"
                            >

                            <span class="slider"></span>

                        </label>

                    </form>

                </div>


                <?php if ($mfaEnabled): ?>

                    <div class="mfa-status enabled">

                        <i class="fa-solid fa-circle-check"></i>

                        <span>
                            MFA is currently enabled.
                            Your account has an additional
                            security layer.
                        </span>

                    </div>

                <?php else: ?>

                    <div class="mfa-status disabled">

                        <i class="fa-solid fa-triangle-exclamation"></i>

                        <span>
                            MFA is currently disabled.
                            Enable it to provide stronger
                            account protection.
                        </span>

                    </div>

                <?php endif; ?>


                <div class="security-list">

                    <div class="security-item">

                        <i class="fa-solid fa-check-circle"></i>

                        Additional verification during login

                    </div>

                    <div class="security-item">

                        <i class="fa-solid fa-check-circle"></i>

                        Helps prevent unauthorized account access

                    </div>

                    <div class="security-item">

                        <i class="fa-solid fa-check-circle"></i>

                        Protects sensitive OJTRACK administration data

                    </div>

                    <div class="security-item">

                        <i class="fa-solid fa-check-circle"></i>

                        Recommended for Director/OJT Head accounts

                    </div>

                </div>

            </section>

        </div>

    </div>

</main>


<!-- ============================================================
     EDIT PROFILE MODAL
============================================================ -->

<div
    class="modal"
    id="editModal"
>

    <div class="modal-box">

        <div class="modal-header">

            <h2>
                <i class="fa-solid fa-user-pen"></i>
                Edit Profile
            </h2>

            <button
                type="button"
                class="close-modal"
                onclick="closeEditModal()"
            >

                <i class="fa-solid fa-xmark"></i>

            </button>

        </div>


        <form method="POST">

            <input
                type="hidden"
                name="action"
                value="update_profile"
            >


            <div class="form-grid">


                <div class="form-group">

                    <label>
                        First Name
                    </label>

                    <input
                        type="text"
                        name="first_name"
                        value="<?= e($firstName) ?>"
                        required
                    >

                </div>


                <div class="form-group">

                    <label>
                        Last Name
                    </label>

                    <input
                        type="text"
                        name="last_name"
                        value="<?= e($lastName) ?>"
                        required
                    >

                </div>


                <div class="form-group full">

                    <label>
                        Username
                    </label>

                    <input
                        type="text"
                        name="username"
                        value="<?= e($username) ?>"
                        required
                    >

                </div>


                <div class="form-group full">

                    <label>
                        Email Address
                    </label>

                    <input
                        type="email"
                        name="email"
                        value="<?= e($email) ?>"
                        required
                    >

                </div>


                <div class="form-group full">

                    <label>
                        Contact Number
                    </label>

                    <input
                        type="text"
                        name="contact"
                        value="<?= e($contact) ?>"
                        placeholder="Enter contact number"
                    >

                </div>

            </div>


            <div class="form-actions">

                <button
                    type="button"
                    class="btn btn-secondary"
                    onclick="closeEditModal()"
                >

                    Cancel

                </button>

                <button
                    type="submit"
                    class="btn btn-primary"
                >

                    <i class="fa-solid fa-floppy-disk"></i>

                    Save Changes

                </button>

            </div>

        </form>

    </div>

</div>


<script>

/* ============================================================
   EDIT PROFILE MODAL
============================================================ */

function openEditModal()
{
    document
        .getElementById("editModal")
        .classList.add("show");
}

function closeEditModal()
{
    document
        .getElementById("editModal")
        .classList.remove("show");
}


/* Close when clicking outside */

document
    .getElementById("editModal")
    .addEventListener("click", function(event)
    {
        if (event.target === this)
        {
            closeEditModal();
        }
    });


/* ============================================================
   PASSWORD SHOW / HIDE
============================================================ */

function togglePassword(inputId, button)
{
    const input =
        document.getElementById(inputId);

    const icon =
        button.querySelector("i");

    if (input.type === "password")
    {
        input.type = "text";

        icon.classList.remove("fa-eye");

        icon.classList.add("fa-eye-slash");
    }
    else
    {
        input.type = "password";

        icon.classList.remove("fa-eye-slash");

        icon.classList.add("fa-eye");
    }
}


/* ============================================================
   PASSWORD RULES
============================================================ */

function checkPassword()
{
    const password =
        document.getElementById("newPassword").value;

    updateRule(
        "ruleLength",
        password.length >= 8
    );

    updateRule(
        "ruleNumber",
        /[0-9]/.test(password)
    );

    updateRule(
        "ruleUpper",
        /[A-Z]/.test(password)
    );

    updateRule(
        "ruleSpecial",
        /[^A-Za-z0-9]/.test(password)
    );
}


function updateRule(id, valid)
{
    const rule =
        document.getElementById(id);

    const icon =
        rule.querySelector("i");

    if (valid)
    {
        rule.classList.add("valid");

        icon.classList.remove("fa-circle");

        icon.classList.add("fa-circle-check");
    }
    else
    {
        rule.classList.remove("valid");

        icon.classList.remove("fa-circle-check");

        icon.classList.add("fa-circle");
    }
}


/* ============================================================
   MFA
============================================================ */

function toggleMFA(toggle)
{
    const form =
        document.getElementById("mfaForm");

    const status =
        document.getElementById("mfaStatus");

    /* -----------------------------------------
       Disable confirmation
    ----------------------------------------- */

    if (!toggle.checked)
    {
        const confirmDisable = confirm(
            "Are you sure you want to disable Multifactor Authentication? This will reduce the security of your Director/OJT Head account."
        );

        if (!confirmDisable)
        {
            toggle.checked = true;

            return;
        }
    }

    status.value =
        toggle.checked ? "1" : "0";

    form.submit();
}


/* ============================================================
   PASSWORD MATCH VALIDATION
============================================================ */

document
    .getElementById("confirmPassword")
    .addEventListener("input", function()
    {
        const newPassword =
            document.getElementById("newPassword").value;

        if (
            this.value !== "" &&
            this.value !== newPassword
        )
        {
            this.style.borderColor = "#d44";
        }
        else
        {
            this.style.borderColor = "";
        }
    });


/* ============================================================
   AUTO HIDE MESSAGE
============================================================ */

const message =
    document.querySelector(".message");

if (message)
{
    setTimeout(function()
    {
        message.style.transition =
            "opacity .4s ease";

        message.style.opacity = "0";

    }, 5000);
}

</script>

</body>

</html>