<?php
/* ============================================================
   OJTRACK - ADVISER PROFILE
   FILE: adviserprofile.php
   DATABASE: MongoDB Atlas
============================================================ */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

include __DIR__ . "/../db_connect.php";
require_once __DIR__ . '/adviser_assignment.php';

/* ============================================================
   SESSION SECURITY
============================================================ */

if (!isset($_SESSION['adviser']) || !isset($_SESSION['department'])) {
    header("Location: adviserlogin.php");
    exit();
}

$sessionAdviser  = $_SESSION['adviser'];
$sessionAdviserId = trim((string)($_SESSION['adviser_id'] ?? ''));
$sessionAdviserCollection = trim((string)($_SESSION['adviser_collection'] ?? ''));

/* ============================================================
   DATABASE
============================================================ */

$configuredAdvisersCollection = (string)$advisersCollection;
$advisersCollection = null;
$profileLoadError = '';

/* ============================================================
   HELPERS
============================================================ */

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function getValue($data, array $keys, string $default = ''): string
{
    foreach ($keys as $key) {
        if (isset($data[$key]) && $data[$key] !== '') {
            return (string)$data[$key];
        }
    }

    $normalizedKeys = array_fill_keys(
        array_map(
            static fn($key) => strtolower(preg_replace('/[^a-z0-9]/i', '', $key) ?? ''),
            $keys
        ),
        true
    );

    foreach ($data as $key => $value) {
        $normalizedKey = strtolower(
            preg_replace('/[^a-z0-9]/i', '', (string)$key) ?? ''
        );

        if (
            isset($normalizedKeys[$normalizedKey]) &&
            $value !== null &&
            $value !== ''
        ) {
            return (string)$value;
        }
    }

    return $default;
}

function getAdviserFieldName(array|object $data, array $aliases, string $default): string
{
    $normalizedAliases = array_fill_keys(
        array_map(
            static fn($key) => strtolower(preg_replace('/[^a-z0-9]/i', '', $key) ?? ''),
            $aliases
        ),
        true
    );

    foreach ($data as $key => $value) {
        $normalizedKey = strtolower(
            preg_replace('/[^a-z0-9]/i', '', (string)$key) ?? ''
        );

        if (isset($normalizedAliases[$normalizedKey])) {
            return (string)$key;
        }
    }

    return $default;
}

function formatAdviserProfileDate($value): string
{
    try {
        if ($value instanceof MongoDB\BSON\UTCDateTime) {
            return $value->toDateTime()
                ->setTimezone(new DateTimeZone('Asia/Manila'))
                ->format('M d, Y h:i A');
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)
                ->setTimezone(new DateTimeZone('Asia/Manila'))
                ->format('M d, Y h:i A');
        }

        if (is_string($value) && trim($value) !== '') {
            $timestamp = strtotime($value);
            if ($timestamp !== false) {
                return (new DateTimeImmutable('@' . $timestamp))
                    ->setTimezone(new DateTimeZone('Asia/Manila'))
                    ->format('M d, Y h:i A');
            }
        }
    } catch (Throwable $e) {
        error_log('Adviser profile date formatting failed: ' . $e->getMessage());
    }

    return '';
}

/* ============================================================
   FIND CURRENT ADVISER
============================================================ */

$adviser = null;

try {

    $collectionNames = array_values(array_unique(array_filter([
        $sessionAdviserCollection,
        $configuredAdvisersCollection,
        'adviser',
        'advisers'
    ])));

    $sessionUsername = is_array($sessionAdviser)
        ? trim((string)($sessionAdviser['username'] ?? $sessionAdviser['user_name'] ?? ''))
        : '';
    $sessionEmail = is_array($sessionAdviser)
        ? trim((string)($sessionAdviser['email'] ?? $sessionAdviser['email_address'] ?? ''))
        : '';
    $sessionName = is_array($sessionAdviser)
        ? trim((string)($sessionAdviser['adviser_name'] ?? $sessionAdviser['full_name'] ?? $sessionAdviser['name'] ?? ''))
        : trim((string)$sessionAdviser);

    foreach ($collectionNames as $collectionName) {
        $candidateCollection = $conn->selectCollection($collectionName);

        if ($sessionAdviserId !== '') {
            try {
                $adviser = $candidateCollection->findOne([
                    '_id' => new MongoDB\BSON\ObjectId($sessionAdviserId)
                ]);
            } catch (Throwable $e) {
                $adviser = null;
            }
        }

        if (!$adviser) {
            $identifiers = array_values(array_filter([
                $sessionUsername,
                $sessionEmail,
                $sessionName
            ], static fn($value) => $value !== ''));

            foreach ($identifiers as $identifier) {
                $identityRegex = new MongoDB\BSON\Regex(
                    '^' . preg_quote($identifier, '/') . '$',
                    'i'
                );
                $adviser = $candidateCollection->findOne([
                    '$or' => [
                        ['username' => $identityRegex],
                        ['user_name' => $identityRegex],
                        ['email' => $identityRegex],
                        ['email_address' => $identityRegex],
                        ['adviser_name' => $identityRegex],
                        ['name' => $identityRegex],
                        ['full_name' => $identityRegex]
                    ]
                ]);

                if ($adviser) {
                    break;
                }
            }
        }

        if ($adviser) {
            $advisersCollection = $candidateCollection;
            $_SESSION['adviser_collection'] = $collectionName;
            if (isset($adviser['_id'])) {
                $_SESSION['adviser_id'] = (string)$adviser['_id'];
            }
            break;
        }
    }

} catch (Throwable $e) {
    error_log('Adviser profile lookup failed: ' . $e->getMessage());
    $adviser = null;
    $profileLoadError = 'Unable to load adviser information from the database.';
}

/* ============================================================
   PROFILE LOOKUP STATUS
============================================================ */

if (!$adviser) {
    $profileLoadError = $profileLoadError !== ''
        ? $profileLoadError
        : 'Your adviser account could not be matched to a record in the adviser database.';
    $adviser = [];
}

/* ============================================================
   ADVISER INFORMATION
============================================================ */

$fullName = getValue(
    $adviser,
    ['adviser_name', 'full_name', 'name', 'fullname']
);

if ($fullName === '') {
    $fullName = is_array($sessionAdviser)
        ? ($sessionAdviser['adviser_name'] ?? $sessionAdviser['name'] ?? $sessionAdviser['username'] ?? 'Adviser')
        : (string)$sessionAdviser;
}

$username = getValue(
    $adviser,
    ['username', 'user_name']
);

$email = getValue(
    $adviser,
    ['email', 'email_address', 'emailAddress']
);

$section = getValue(
    $adviser,
    ['section', 'section_name', 'adviser_section', 'adviserSection', 'class_section', 'class']
);

$program = getValue(
    $adviser,
    ['program', 'academic_program', 'academicProgram', 'program_name', 'course']
);

$assignedProgramSections = adviserAssignedProgramSections((array)$adviser);
if ($assignedProgramSections !== []) {
    $assignedPrograms = [];
    $assignedSections = [];
    foreach ($assignedProgramSections as $assignment) {
        $assignedPrograms[adviserNormalizeAssignmentValue($assignment['program'])] = $assignment['program'];
        $assignedSections[adviserNormalizeAssignmentValue($assignment['section'])] = $assignment['section'];
    }
    $program = implode(', ', array_values($assignedPrograms));
    $section = implode(', ', array_values($assignedSections));
}

$department = getValue(
    $adviser,
    ['department']
);

$contactNumber = getValue(
    $adviser,
    [
        'contact_number',
        'contact_no',
        'contact',
        'contactNumber',
        'contactNo',
        'contact_num',
        'contactnum',
        'contact_no.',
        'phone_number',
        'phoneNumber',
        'phone_no',
        'phone',
        'mobile_number',
        'mobileNumber',
        'mobile_no',
        'mobile',
        'cell_no',
        'cell_number',
        'cellphone_number',
        'cellphone',
        'telephone_number',
        'telephone'
    ]
);

$role = getValue(
    $adviser,
    ['role', 'user_role', 'account_type'],
    'Adviser'
);

$status = getValue(
    $adviser,
    ['status', 'account_status'],
    'Offline'
);

$lastLogin = formatAdviserProfileDate($adviser['last_login'] ?? null);
$lastLogout = formatAdviserProfileDate($adviser['last_logout'] ?? null);

$avatar = getValue($adviser, ['avatar', 'profile_picture', 'profile_image']);

/* ============================================================
   INITIALS
============================================================ */

$initials = '';
$nameParts = preg_split('/\s+/', trim($fullName)) ?: [];
foreach (array_slice($nameParts, 0, 2) as $namePart) {
    $initials .= strtoupper(substr($namePart, 0, 1));
}
if ($initials === '') {
    $initials = 'A';
}

/* ============================================================
   FORM MESSAGES
============================================================ */

$message = '';
$error = '';

/* ============================================================
   UPDATE PROFILE
============================================================ */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = $_POST['action'] ?? '';

    /* ========================================================
       EDIT PROFILE
    ======================================================== */

    if ($action === 'update_profile') {

        $newAdviserName = trim($_POST['adviser_name'] ?? '');
        $newEmail = trim($_POST['email'] ?? '');
        $newContactNumber = trim($_POST['contact_number'] ?? '');

        if ($newAdviserName === '') {

            $error = "Adviser name is required.";

        } elseif (
            $newEmail !== '' &&
            !filter_var($newEmail, FILTER_VALIDATE_EMAIL)
        ) {

            $error = "Please enter a valid email address.";

        } elseif (
            !$advisersCollection ||
            !isset($adviser['_id'])
        ) {

            $error = "Your adviser record could not be identified in the database.";

        } else {

            try {

                $emailField = getAdviserFieldName(
                    $adviser,
                    ['email', 'email_address', 'emailAddress'],
                    'email'
                );
                $contactField = getAdviserFieldName(
                    $adviser,
                    [
                        'contact_number', 'contact_no', 'contact', 'contactNumber',
                        'contactNo', 'contact_num', 'contactnum', 'phone_number',
                        'phoneNumber', 'phone_no', 'phone', 'mobile_number',
                        'mobileNumber', 'mobile_no', 'mobile', 'cell_no',
                        'cell_number', 'cellphone_number', 'cellphone',
                        'telephone_number', 'telephone'
                    ],
                    'contact_number'
                );

                $profileUpdates = [
                    'adviser_name' => $newAdviserName,
                    $emailField => $newEmail,
                    $contactField => $newContactNumber,
                    'updated_at' => new MongoDB\BSON\UTCDateTime()
                ];

                $updateResult = $advisersCollection->updateOne(
                    ['_id' => $adviser['_id']],
                    [
                        '$set' => $profileUpdates
                    ]
                );

                if ($updateResult->getMatchedCount() > 0) {

                    $fullName = $newAdviserName;
                    $adviser['adviser_name'] = $newAdviserName;
                    $adviser[$emailField] = $newEmail;
                    $adviser[$contactField] = $newContactNumber;
                    $email = $newEmail;
                    $contactNumber = $newContactNumber;
                    $_SESSION['adviser'] = $newAdviserName;

                    $initials = strtoupper(
                        substr($fullName, 0, 2)
                    );

                    $message = "Profile updated successfully.";

                } else {

                    $error = "No adviser account was updated.";

                }

            } catch (Throwable $e) {

                error_log('Adviser profile update failed: ' . $e->getMessage());
                $error = "Unable to update profile. Please try again.";
            }
        }
    }

    /* ========================================================
       CHANGE PASSWORD
    ======================================================== */

    if ($action === 'change_password') {

        $currentPassword = $_POST['current_password'] ?? '';
        $newPassword = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if (
            $currentPassword === '' ||
            $newPassword === '' ||
            $confirmPassword === ''
        ) {

            $error = "Please complete all password fields.";

        } elseif (strlen($newPassword) < 8) {

            $error = "New password must be at least 8 characters.";

        } elseif ($newPassword !== $confirmPassword) {

            $error = "New passwords do not match.";

        } else {

            try {

                $storedPassword = getValue(
                    $adviser,
                    ['password', 'password_hash', 'hashed_password']
                );

                if (
                    $storedPassword === '' ||
                    !password_verify(
                        $currentPassword,
                        $storedPassword
                    )
                ) {

                    $error = "Current password is incorrect.";

                } elseif (
                    !empty($_SESSION['password_change_required']) &&
                    password_verify($newPassword, $storedPassword)
                ) {

                    $error = "Choose a new password instead of reusing the temporary password.";

                } else {

                    if (
                        !$advisersCollection ||
                        !isset($adviser['_id'])
                    ) {

                        $error = "Unable to identify your adviser account.";

                    } else {

                        $hashedPassword = password_hash(
                            $newPassword,
                            PASSWORD_DEFAULT
                        );

                        $passwordUpdatedAt = new MongoDB\BSON\UTCDateTime();
                        $passwordUpdateResult = $advisersCollection->updateOne(
                            ['_id' => $adviser['_id']],
                            [
                                '$set' => [
                                    'password' => $hashedPassword,
                                    'password_hash' => $hashedPassword,
                                    'password_updated_at' => $passwordUpdatedAt,
                                    'password_change_required' => false,
                                    'updated_at' => $passwordUpdatedAt
                                ]
                            ]
                        );

                        if ($passwordUpdateResult->getMatchedCount() > 0) {
                            unset(
                                $_SESSION['password_change_required'],
                                $_SESSION['password_change_role']
                            );
                            $message = "Password changed successfully.";
                        } else {
                            $error = "No adviser account was updated.";
                        }
                    }
                }

            } catch (Throwable $e) {

                error_log('Adviser password update failed: ' . $e->getMessage());
                $error =
                    "Unable to change password. Please try again.";
            }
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

<title>Adviser Profile | OJTRACK</title>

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

    font-family:
        Inter,
        "Segoe UI",
        Arial,
        sans-serif;

    background:
        linear-gradient(
            135deg,
            #edf8ef 0%,
            #f7fbf8 50%,
            #eef7f0 100%
        );

    color: #1d2b1f;

    min-height: 100vh;
}

/* ============================================================
   SIDEBAR
============================================================ */

.sidebar {

    position: fixed;

    top: 0;
    left: 0;

    width: 260px;
    height: 100vh;

    background:
        linear-gradient(
            180deg,
            #145214,
            #1f7a1f
        );

    color: white;

    padding: 25px 18px;

    box-shadow:
        4px 0 20px
        rgba(20, 82, 20, 0.12);

    z-index: 1000;

    overflow-y: auto;
}

.logo {

    display: flex;

    align-items: center;

    gap: 12px;

    padding: 5px 10px 28px;

    border-bottom:
        1px solid
        rgba(255,255,255,.18);

    margin-bottom: 20px;
}

.logo-icon {

    width: 43px;
    height: 43px;

    display: flex;

    align-items: center;
    justify-content: center;

    border-radius: 12px;

    background: rgba(255,255,255,.16);

    font-size: 20px;
}

.logo-text {

    font-size: 20px;

    font-weight: 800;

    letter-spacing: .5px;
}

.logo-subtitle {

    font-size: 11px;

    opacity: .75;

    margin-top: 2px;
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

    display: flex;

    align-items: center;

    gap: 13px;

    padding: 13px 15px;

    color: white;

    text-decoration: none;

    border-radius: 11px;

    font-size: 14px;

    font-weight: 600;

    transition:
        .25s ease;
}

.nav a i {

    width: 20px;

    text-align: center;

    font-size: 16px;
}

.nav a:hover {

    background:
        rgba(255,255,255,.14);

    transform:
        translateX(4px);
}

.nav a.active {

    background: white;

    color: #145214;

    box-shadow:
        0 5px 15px
        rgba(0,0,0,.10);
}

/* ============================================================
   MAIN
============================================================ */

.main {

    margin-left: 260px;

    padding:
        35px 40px;

    min-height: 100vh;
}

/* ============================================================
   PAGE HEADER
============================================================ */

.page-header {

    background: white;

    border-radius: 18px;

    padding: 24px 28px;

    margin-bottom: 25px;

    display: flex;

    align-items: center;

    justify-content: space-between;

    gap: 20px;

    box-shadow:
        0 8px 25px
        rgba(20,82,20,.08);

    border:
        1px solid
        #e4eee5;
}

.header-title h1 {

    font-size: 26px;

    color: #145214;

    margin-bottom: 5px;
}

.header-title p {

    color: #708070;

    font-size: 14px;
}

.header-user {

    display: flex;

    align-items: center;

    gap: 12px;
}

.header-avatar {

    width: 46px;
    height: 46px;

    border-radius: 50%;

    background:
        linear-gradient(
            135deg,
            #145214,
            #39b54a
        );

    color: white;

    display: flex;

    align-items: center;
    justify-content: center;

    font-weight: 800;

    font-size: 15px;

    overflow: hidden;
}

.header-avatar img {

    width: 100%;
    height: 100%;

    object-fit: cover;
}

.header-user-info strong {

    display: block;

    font-size: 14px;

    color: #1f2e22;
}

.header-user-info span {

    display: block;

    font-size: 12px;

    color: #7b897c;

    margin-top: 2px;
}

/* ============================================================
   PROFILE LAYOUT
============================================================ */

.profile-grid {

    display: grid;

    grid-template-columns:
        320px
        1fr;

    gap: 25px;

    align-items: start;
}

/* ============================================================
   PROFILE CARD
============================================================ */

.profile-card {

    background: white;

    border-radius: 18px;

    padding: 30px;

    text-align: center;

    border:
        1px solid
        #e4eee5;

    box-shadow:
        0 8px 25px
        rgba(20,82,20,.08);
}

.profile-avatar {

    width: 115px;
    height: 115px;

    margin: 0 auto 18px;

    border-radius: 50%;

    background:
        linear-gradient(
            135deg,
            #145214,
            #39b54a
        );

    color: white;

    display: flex;

    align-items: center;
    justify-content: center;

    font-size: 35px;

    font-weight: 800;

    overflow: hidden;

    border:
        5px solid
        #edf8ef;

    box-shadow:
        0 6px 20px
        rgba(20,82,20,.15);
}

.profile-avatar img {

    width: 100%;
    height: 100%;

    object-fit: cover;
}

.profile-card h2 {

    font-size: 21px;

    color: #145214;

    margin-bottom: 6px;
}

.profile-role {

    font-size: 13px;

    color: #758277;

    margin-bottom: 18px;
}

.profile-status {

    display: inline-flex;

    align-items: center;

    gap: 7px;

    padding: 7px 13px;

    background: #eaf7ea;

    color: #1f7a1f;

    border-radius: 30px;

    font-size: 12px;

    font-weight: 700;
}

.profile-status::before {

    content: "";

    width: 7px;
    height: 7px;

    border-radius: 50%;

    background: #39b54a;
}

/* ============================================================
   INFO CARD
============================================================ */

.info-card {

    background: white;

    border-radius: 18px;

    padding: 28px;

    border:
        1px solid
        #e4eee5;

    box-shadow:
        0 8px 25px
        rgba(20,82,20,.08);

    margin-bottom: 25px;
}

.card-title {

    display: flex;

    align-items: center;

    justify-content: space-between;

    gap: 11px;

    color: #145214;

    font-size: 18px;

    font-weight: 800;

    margin-bottom: 22px;

    padding-bottom: 15px;

    border-bottom:
        1px solid
        #e7eee8;
}

.card-title-left {

    display: flex;
    align-items: center;
    gap: 11px;
}

.card-title i {

    width: 38px;
    height: 38px;

    border-radius: 10px;

    background: #eaf7ea;

    color: #1f7a1f;

    display: flex;

    align-items: center;
    justify-content: center;
}

.edit-profile-btn {

    border: 1px solid rgba(20, 82, 20, 0.12);
    border-radius: 10px;
    background: linear-gradient(135deg, #ffffff 0%, #f2f9f3 100%);
    color: #145214;
    width: 36px;
    height: 36px;
    padding: 0;
    font-size: 11px;
    font-weight: 700;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    box-shadow: 0 4px 12px rgba(20, 82, 20, 0.08);
    transition: transform 0.18s ease, box-shadow 0.18s ease, background 0.18s ease, color 0.18s ease, border-color 0.18s ease;
    position: relative;
    overflow: hidden;
}

.edit-profile-btn:hover,
.edit-profile-btn:focus-visible {

    transform: translateY(-1px);
    box-shadow: 0 8px 16px rgba(20, 82, 20, 0.14);
    background: linear-gradient(135deg, #1f7a1f 0%, #145214 100%);
    color: #ffffff;
    border-color: rgba(20, 82, 20, 0.15);
    outline: none;
}

.edit-profile-btn:active {

    transform: translateY(0) scale(0.98);
}

.profile-overlay {

    position: fixed;
    inset: 0;
    background: rgba(9, 21, 12, 0.58);
    backdrop-filter: blur(6px);
    -webkit-backdrop-filter: blur(6px);
    display: none;
    align-items: center;
    justify-content: center;
    padding: 24px;
    z-index: 2000;
    animation: fadeInOverlay 0.22s ease forwards;
}

.profile-overlay.show {

    display: flex;
}

@keyframes fadeInOverlay {
    from {
        opacity: 0;
    }
    to {
        opacity: 1;
    }
}

.profile-modal {

    width: min(700px, 100%);
    max-height: 88vh;
    overflow-y: auto;
    background: linear-gradient(180deg, #ffffff 0%, #f7faf7 100%);
    border-radius: 18px;
    box-shadow: 0 16px 42px rgba(15, 35, 19, 0.18), 0 8px 18px rgba(20, 82, 20, 0.08);
    padding: 18px 18px 16px;
    border: 1px solid rgba(20, 82, 20, 0.08);
    transform: translateY(10px) scale(0.98);
    animation: modalRise 0.22s ease forwards;
}

@keyframes modalRise {
    to {
        transform: translateY(0) scale(1);
    }
}

.profile-modal-header {

    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 18px;
    padding: 6px 4px 16px;
    border-bottom: 1px solid rgba(20, 82, 20, 0.08);
}

.profile-modal-header h3 {

    margin: 0;
    color: #145214;
    font-size: 22px;
    display: flex;
    align-items: center;
    gap: 10px;
}

.profile-modal-header h3::before {

    content: "\f4ff";
    font-family: "Font Awesome 6 Free";
    font-weight: 900;
    font-size: 16px;
    width: 34px;
    height: 34px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: 10px;
    background: linear-gradient(135deg, #eaf7ea, #dff5df);
    color: #145214;
}

.modal-close {

    width: 38px;
    height: 38px;
    border: none;
    border-radius: 12px;
    background: linear-gradient(135deg, #edf7ee, #e3f3e4);
    color: #145214;
    font-size: 26px;
    line-height: 1;
    cursor: pointer;
    transition: transform 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
    box-shadow: 0 6px 16px rgba(20, 82, 20, 0.08);
}

.modal-close:hover {

    transform: rotate(90deg) scale(1.04);
    background: linear-gradient(135deg, #e3f3e4, #d3eed8);
    box-shadow: 0 10px 18px rgba(20, 82, 20, 0.12);
}

/* ============================================================
   INFORMATION GRID
============================================================ */

.info-grid {

    display: grid;

    grid-template-columns:
        repeat(2, 1fr);

    gap: 20px;
}

.info-item {

    padding: 15px 17px;

    background: #f8fbf8;

    border:
        1px solid
        #e6eee7;

    border-radius: 12px;
}

.info-label {

    font-size: 11px;

    text-transform: uppercase;

    letter-spacing: .7px;

    color: #7a897c;

    font-weight: 700;

    margin-bottom: 7px;
}

.info-value {

    font-size: 14px;

    color: #203124;

    font-weight: 600;

    word-break: break-word;
}

/* ============================================================
   FORMS
============================================================ */

.form-grid {

    display: grid;

    grid-template-columns:
        repeat(2, 1fr);

    gap: 18px;
}

.form-group {

    display: flex;

    flex-direction: column;

    gap: 7px;
}

.form-group.full {

    grid-column:
        1 / -1;
}

.form-group label {

    font-size: 13px;

    font-weight: 700;

    color: #445448;
}

.form-group input {

    width: 100%;

    padding: 12px 14px;

    border:
        1px solid
        #d9e5da;

    border-radius: 10px;

    background: #fbfdfb;

    color: #203124;

    outline: none;

    font-size: 14px;

    transition: .2s;
}

.form-group input:focus {

    border-color: #39b54a;

    box-shadow:
        0 0 0 3px
        rgba(57,181,74,.12);

    background: white;
}

.form-group input:disabled {

    background: #f0f4f1;

    color: #718074;

    cursor: not-allowed;
}

.form-help {

    grid-column: 1 / -1;

    margin: -8px 0 0;

    color: #647568;

    font-size: 12px;

    line-height: 1.5;
}

/* ============================================================
   BUTTONS
============================================================ */

.form-actions {

    display: flex;

    justify-content: flex-end;

    gap: 10px;

    margin-top: 22px;
}

.btn {

    border: none;

    padding:
        11px 18px;

    border-radius: 10px;

    cursor: pointer;

    font-size: 13px;

    font-weight: 700;

    display: inline-flex;

    align-items: center;

    gap: 8px;

    transition: .25s;
}

.btn-green {

    color: white;

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );

    box-shadow:
        0 5px 14px
        rgba(20,82,20,.15);
}

.btn-secondary {

    color: #145214;
    background: linear-gradient(135deg, #edf7ee 0%, #e4f3e7 100%);
    border: 1px solid rgba(20, 82, 20, 0.08);
    box-shadow: 0 4px 12px rgba(20, 82, 20, 0.08);
}

.btn-green:hover {

    transform:
        translateY(-2px);

    box-shadow:
        0 8px 18px
        rgba(20,82,20,.22);
}

.btn-secondary:hover {

    transform: translateY(-2px);
    box-shadow: 0 8px 18px rgba(20, 82, 20, 0.12);
}

/* ============================================================
   PASSWORD BOX
============================================================ */

.password-input {

    position: relative;
}

.password-input input {

    padding-right: 45px;
}

.password-toggle {

    position: absolute;

    right: 14px;

    top: 50%;

    transform:
        translateY(-50%);

    color: #718074;

    cursor: pointer;

    font-size: 14px;
}

/* ============================================================
   ALERTS
============================================================ */

.alert {

    padding: 13px 16px;

    border-radius: 11px;

    margin-bottom: 20px;

    font-size: 13px;

    font-weight: 600;

    display: flex;

    align-items: center;

    gap: 9px;
}

.alert-success {

    background: #eaf7ea;

    border:
        1px solid
        #cce8ce;

    color: #17631c;
}

.alert-error {

    background: #fff1f1;

    border:
        1px solid
        #f0cccc;

    color: #a62929;
}

/* ============================================================
   ACCOUNT SUMMARY
============================================================ */

.summary-list {

    display: flex;

    flex-direction: column;

    gap: 11px;

    margin-top: 22px;

    text-align: left;
}

.summary-item {

    display: flex;

    align-items: center;

    gap: 11px;

    padding: 11px 12px;

    border-radius: 10px;

    background: #f7faf7;

    color: #58665a;

    font-size: 12px;
}

.summary-item i {

    color: #1f7a1f;

    width: 18px;

    text-align: center;
}

/* ============================================================
   MOBILE MENU
============================================================ */

.mobile-toggle {

    display: none;

    position: fixed;

    top: 16px;
    left: 16px;

    width: 43px;
    height: 43px;

    border: none;

    border-radius: 10px;

    background: #145214;

    color: white;

    z-index: 1100;

    cursor: pointer;

    font-size: 17px;
}

/* ============================================================
   RESPONSIVE
============================================================ */

@media (max-width: 1000px) {

    .profile-grid {

        grid-template-columns: 1fr;
    }

    .profile-card {

        text-align: center;
    }
}

@media (max-width: 850px) {

    .sidebar {

        transform:
            translateX(-100%);

        transition:
            .3s ease;
    }

    .sidebar.open {

        transform:
            translateX(0);
    }

    .main {

        margin-left: 0;

        padding:
            25px 20px;
    }

    .mobile-toggle {

        display: flex;

        align-items: center;
        justify-content: center;
    }

    .page-header {

        padding-left: 70px;
    }
}

@media (max-width: 650px) {

    .main {

        padding:
            20px 15px;
    }

    .page-header {

        flex-direction: column;

        align-items: flex-start;

        padding:
            20px;
    }

    .header-user {

        width: 100%;
    }

    .info-grid,
    .form-grid {

        grid-template-columns: 1fr;
    }

    .form-group.full {

        grid-column: auto;
    }

    .info-card {

        padding: 20px;
    }

    .profile-card {

        padding: 25px 20px;
    }

    .form-actions {

        justify-content: stretch;

        flex-direction: column;
    }

    .btn {

        justify-content: center;

        width: 100%;
    }
}

</style>

</head>

<body>

<!-- ============================================================
     MOBILE MENU BUTTON
============================================================ -->

<button
    class="mobile-toggle"
    onclick="toggleSidebar()"
    aria-label="Open menu"
>
    <i class="fas fa-bars"></i>
</button>

<!-- ============================================================
     SIDEBAR
============================================================ -->

<?php include __DIR__ . '/adviser_sidebar.php'; ?>
<aside class="sidebar" id="sidebar">

    <div class="logo">

        <div class="logo-icon">
            <i class="fas fa-location-dot"></i>
        </div>

        <div>
            <div class="logo-text">
                OJTRACK
            </div>

            <div class="logo-subtitle">
                ADVISER PORTAL
            </div>
        </div>

    </div>

    <nav class="nav">

        <a href="adviserpage.php">
            <i class="fas fa-chart-pie"></i>
            <span>Dashboard</span>
        </a>

        <a href="adviser_documents.php">
            <i class="fas fa-file-lines"></i>
            <span>Student Documents</span>
        </a>

        <a href="adviser_intern_monitoring.php">
            <i class="fas fa-location-crosshairs"></i>
            <span>OJT Monitoring</span>
        </a>

        <a href="adviser_student_evaluation.php">
            <i class="fas fa-clipboard-check"></i>
            <span>Student Evaluation</span>
        </a>

        <a
            href="adviserprofile.php"
            class="active"
        >
            <i class="fas fa-user-circle"></i>
            <span>Profile</span>
        </a>

        <a href="adviserlogout.php">
            <i class="fas fa-right-from-bracket"></i>
            <span>Logout</span>
        </a>

    </nav>

</aside>

<!-- ============================================================
     MAIN
============================================================ -->

<main class="main">

    <!-- ========================================================
         PAGE HEADER
    ======================================================== -->

    <div class="page-header">

        <div class="header-title">

            <h1>
                Adviser Profile
            </h1>

            <p>
                Manage your adviser account information and security.
            </p>

        </div>

    </div>

    <!-- ========================================================
         ALERTS
    ======================================================== -->

    <?php if ($message !== ''): ?>

        <div class="alert alert-success">

            <i class="fas fa-circle-check"></i>

            <?= e($message) ?>

        </div>

    <?php endif; ?>

    <?php if ($error !== ''): ?>

        <div class="alert alert-error">

            <i class="fas fa-circle-exclamation"></i>

            <?= e($error) ?>

        </div>

    <?php endif; ?>

    <?php if ($profileLoadError !== ''): ?>

        <div class="alert alert-error">

            <i class="fas fa-circle-exclamation"></i>

            <?= e($profileLoadError) ?>

        </div>

    <?php endif; ?>

    <!-- ========================================================
         PROFILE LAYOUT
    ======================================================== -->

    <div class="profile-grid">

        <!-- ====================================================
             LEFT PROFILE CARD
        ==================================================== -->

        <div class="profile-card">

            <div class="profile-avatar">

                <?php if ($avatar !== ''): ?>

                    <img
                        src="<?= e($avatar) ?>"
                        alt="Profile Picture"
                    >

                <?php else: ?>

                    <?= e($initials) ?>

                <?php endif; ?>

            </div>

            <h2>
                <?= e($fullName) ?>
            </h2>

            <div class="profile-role">
                OJT Adviser
            </div>

            <div class="profile-status">
                <?= e($status) ?>
            </div>

            <div class="summary-list">

                <div class="summary-item">

                    <i class="fas fa-building"></i>

                    <span>
                        Department:
                        <strong>
                            <?= e($department ?: 'Not Set') ?>
                        </strong>
                    </span>

                </div>

                <div class="summary-item">

                    <i class="fas fa-user"></i>

                    <span>
                        Username:
                        <strong>
                            <?= e($username ?: 'Not Set') ?>
                        </strong>
                    </span>

                </div>

                <div class="summary-item">

                    <i class="fas fa-signal"></i>

                    <span>
                        Status:
                        <strong>
                            <?= e($status) ?>
                        </strong>
                    </span>

                </div>

            </div>

        </div>

        <!-- ====================================================
             RIGHT SIDE
        ==================================================== -->

        <div>

            <!-- ================================================
                 ACCOUNT INFORMATION
            ================================================ -->

            <div class="info-card">

                <div class="card-title">

                    <div class="card-title-left">
                        <i class="fas fa-id-card"></i>
                        <span>
                            Account Information
                        </span>
                    </div>

                    <?php if (isset($adviser['_id'])): ?>
                        <button
                            type="button"
                            class="edit-profile-btn"
                            id="openProfileModal"
                            aria-label="Edit account information"
                            title="Edit account information"
                        >
                            <i class="fas fa-pen" aria-hidden="true"></i>
                        </button>
                    <?php endif; ?>

                </div>

                <div class="info-grid">

                    <div class="info-item">

                        <div class="info-label">
                            Full Name
                        </div>

                        <div class="info-value">
                            <?= e($fullName) ?>
                        </div>

                    </div>

                    <div class="info-item">

                        <div class="info-label">
                            Email
                        </div>

                        <div class="info-value">
                            <?= e($email ?: 'Not Set') ?>
                        </div>

                    </div>

                    <div class="info-item">

                        <div class="info-label">
                            Department
                        </div>

                        <div class="info-value">
                            <?= e($department ?: 'Not Set') ?>
                        </div>

                    </div>

                    <div class="info-item">

                        <div class="info-label">
                            Section
                        </div>

                        <div class="info-value">
                            <?= e($section ?: 'Not Set') ?>
                        </div>

                    </div>

                    <div class="info-item">

                        <div class="info-label">
                            Program
                        </div>

                        <div class="info-value">
                            <?= e($program ?: 'Not Set') ?>
                        </div>

                    </div>

                    <div class="info-item">

                        <div class="info-label">
                            Contact No
                        </div>

                        <div class="info-value">
                            <?= e($contactNumber ?: 'Not Set') ?>
                        </div>

                    </div>

                    <div class="info-item">

                        <div class="info-label">
                            Role
                        </div>

                        <div class="info-value">
                            <?= e($role) ?>
                        </div>

                    </div>

                    <div class="info-item">

                        <div class="info-label">
                            Status
                        </div>

                        <div class="info-value">
                            <?= e($status) ?>
                        </div>

                    </div>

                </div>

            </div>

            <div
                class="profile-overlay"
                id="profileEditOverlay"
                aria-hidden="true"
            >
                <div class="profile-modal" role="dialog" aria-modal="true" aria-labelledby="profileModalTitle">
                    <div class="profile-modal-header">
                        <h3 id="profileModalTitle">
                            Edit Profile
                        </h3>
                        <button type="button" class="modal-close" aria-label="Close" id="closeProfileModal">
                            ×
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
                                    Adviser Name
                                </label>

                                <input
                                    type="text"
                                    name="adviser_name"
                                    value="<?= e($fullName) ?>"
                                    required
                                >

                            </div>

                            <div class="form-group">

                                <label>
                                    Department
                                </label>

                                <input
                                    type="text"
                                    value="<?= e($department ?: 'Not Set') ?>"
                                    readonly
                                >

                            </div>

                            <div class="form-group">

                                <label>
                                    Email
                                </label>

                                <input
                                    type="email"
                                    name="email"
                                    value="<?= e($email) ?>"
                                >

                            </div>

                            <div class="form-group">

                                <label>
                                    Assigned Section(s)
                                </label>

                                <input
                                    type="text"
                                    value="<?= e($section) ?>"
                                    readonly
                                >

                            </div>

                            <div class="form-group">

                                <label>
                                    Assigned Program(s)
                                </label>

                                <input
                                    type="text"
                                    value="<?= e($program) ?>"
                                    readonly
                                >

                            </div>

                            <p class="form-help">
                                Department, program, and section assignments are managed by an administrator. Request changes from your SIPP Coordinator; request another section through Student Documents.
                            </p>

                            <div class="form-group">

                                <label>
                                    Contact No
                                </label>

                                <input
                                    type="tel"
                                    name="contact_number"
                                    value="<?= e($contactNumber) ?>"
                                >

                            </div>

                            <div class="form-group">

                                <label>
                                    Role
                                </label>

                                <input
                                    type="text"
                                    value="<?= e($role) ?>"
                                    disabled
                                >

                            </div>

                            <div class="form-group">

                                <label>
                                    Status
                                </label>

                                <input
                                    type="text"
                                    value="<?= e($status) ?>"
                                    disabled
                                >

                            </div>

                        </div>

                        <div class="form-actions">

                            <button
                                type="button"
                                class="btn btn-secondary"
                                id="cancelProfileModal"
                            >
                                <i class="fas fa-xmark"></i>
                                Cancel
                            </button>

                            <button
                                type="submit"
                                class="btn btn-green"
                            >
                                <i class="fas fa-save"></i>
                                Save Changes
                            </button>

                        </div>

                    </form>
                </div>
            </div>

            <!-- ================================================
                 CHANGE PASSWORD
            ================================================ -->

            <div class="info-card">

                <div class="card-title">

                    <i class="fas fa-lock"></i>

                    <span>
                        Change Password
                    </span>

                </div>

                <?php if (!empty($_SESSION['password_change_required'])): ?>
                    <div class="alert alert-error" role="alert">
                        Your account uses a temporary password. Change it now to continue using OJTRACK.
                    </div>
                <?php endif; ?>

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

                            <div class="password-input">

                                <input
                                    type="password"
                                    id="current_password"
                                    name="current_password"
                                    required
                                >

                                <i
                                    class="fas fa-eye password-toggle"
                                    onclick="togglePassword('current_password', this)"
                                ></i>

                            </div>

                        </div>

                        <div class="form-group">

                            <label>
                                New Password
                            </label>

                            <div class="password-input">

                                <input
                                    type="password"
                                    id="new_password"
                                    name="new_password"
                                    minlength="8"
                                    required
                                >

                                <i
                                    class="fas fa-eye password-toggle"
                                    onclick="togglePassword('new_password', this)"
                                ></i>

                            </div>

                        </div>

                        <div class="form-group">

                            <label>
                                Confirm New Password
                            </label>

                            <div class="password-input">

                                <input
                                    type="password"
                                    id="confirm_password"
                                    name="confirm_password"
                                    minlength="8"
                                    required
                                >

                                <i
                                    class="fas fa-eye password-toggle"
                                    onclick="togglePassword('confirm_password', this)"
                                ></i>

                            </div>

                        </div>

                    </div>

                    <div class="form-actions">

                        <button
                            type="submit"
                            class="btn btn-green"
                        >
                            <i class="fas fa-key"></i>
                            Change Password
                        </button>

                    </div>

                </form>

            </div>

        </div>

    </div>

</main>

<script>

/* ============================================================
   SIDEBAR
============================================================ */

function toggleSidebar() {

    const sidebar =
        document.getElementById("sidebar");

    sidebar.classList.toggle("open");
}

/* ============================================================
   PROFILE EDIT OVERLAY
============================================================ */

const profileOverlay = document.getElementById("profileEditOverlay");
const openProfileModalBtn = document.getElementById("openProfileModal");
const closeProfileModalBtn = document.getElementById("closeProfileModal");
const cancelProfileModalBtn = document.getElementById("cancelProfileModal");

function openProfileModal() {

    if (!profileOverlay) {
        return;
    }

    profileOverlay.classList.add("show");
    profileOverlay.setAttribute("aria-hidden", "false");
}

function closeProfileModal() {

    if (!profileOverlay) {
        return;
    }

    profileOverlay.classList.remove("show");
    profileOverlay.setAttribute("aria-hidden", "true");
}

if (openProfileModalBtn) {
    openProfileModalBtn.addEventListener("click", openProfileModal);
}

if (closeProfileModalBtn) {
    closeProfileModalBtn.addEventListener("click", closeProfileModal);
}

if (cancelProfileModalBtn) {
    cancelProfileModalBtn.addEventListener("click", closeProfileModal);
}

if (profileOverlay) {
    profileOverlay.addEventListener("click", function (event) {
        if (event.target === profileOverlay) {
            closeProfileModal();
        }
    });
}

window.addEventListener("keydown", function (event) {
    if (event.key === "Escape" && profileOverlay && profileOverlay.classList.contains("show")) {
        closeProfileModal();
    }
});

/* ============================================================
   PASSWORD VISIBILITY
============================================================ */

function togglePassword(id, icon) {

    const input =
        document.getElementById(id);

    if (input.type === "password") {

        input.type = "text";

        icon.classList.remove("fa-eye");

        icon.classList.add("fa-eye-slash");

    } else {

        input.type = "password";

        icon.classList.remove("fa-eye-slash");

        icon.classList.add("fa-eye");
    }
}

/* ============================================================
   AUTO HIDE ALERT
============================================================ */

setTimeout(function() {

    document
        .querySelectorAll(".alert")
        .forEach(function(alert) {

            alert.style.transition =
                "opacity .4s ease";

            alert.style.opacity = "0";

            setTimeout(function() {

                alert.remove();

            }, 400);

        });

}, 5000);

</script>

</body>
</html>