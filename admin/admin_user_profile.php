<?php
/* ============================================================
   OJTRACK
   ADMIN PROFILE
   FILE: adminprofile.php

   DATABASE:
   MongoDB Atlas

   FEATURES:
   - Admin profile
   - Edit profile
   - Change password
   - MongoDB compatible
   - Same UI as adminpage.php
============================================================ */

session_start();

require_once __DIR__ . "/../db_connect.php";
require_once __DIR__ . "/../admin_access.php";

/* ============================================================
   SESSION SECURITY
============================================================ */

if (
    !isset($_SESSION['admin']) &&
    !isset($_SESSION['superadmin'])
) {
    header("Location: ../main_login.php");
    exit();
}
enforceSippCoordinatorPageAccess();


/* ============================================================
   DATABASE COLLECTIONS
============================================================ */

$adminsCollection =
    getAdminsCollection();

$superadminCollection =
    getSuperadminCollection();


/* ============================================================
   HELPERS
============================================================ */

function e($value)
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}


function getValue(
    $document,
    $fields,
    $default = ''
) {

    foreach ($fields as $field) {

        if (
            isset($document[$field]) &&
            $document[$field] !== ''
        ) {
            return $document[$field];
        }
    }

    return $default;
}


/* ============================================================
   DETERMINE CURRENT ROLE
============================================================ */

$isSuperadmin =
    isset($_SESSION['superadmin']);

$currentSession =
    $isSuperadmin
        ? $_SESSION['superadmin']
        : $_SESSION['admin'];
$isSippCoordinator =
    !$isSuperadmin && isCurrentSippCoordinator();
$activityActorRole =
    $isSuperadmin
        ? 'superadmin'
        : ($isSippCoordinator ? 'sipp_coordinator' : 'admin');
$profileRoleLabel =
    $isSuperadmin
        ? 'Superadmin'
        : ($isSippCoordinator ? 'SIPP Coordinator' : 'Admin');


/* ============================================================
   FIND CURRENT USER
============================================================ */

$currentUser = null;
$currentCollection = null;
$profileLoadError = '';


try {

    if ($isSuperadmin) {

        $currentCollection =
            $superadminCollection;

    } else {

        $currentCollection =
            $adminsCollection;
    }


    /*
     * Session may contain:
     *
     * username
     * email
     * admin ID
     * or an array
     */

    $sessionUsername = '';
    $sessionEmail = '';
    $sessionId = '';


    if (is_array($currentSession)) {

        $sessionUsername =
            (string)(
                $currentSession['username']
                ??
                $currentSession['user_name']
                ??
                ''
            );


        $sessionEmail =
            (string)(
                $currentSession['email']
                ??
                $currentSession['email_address']
                ??
                ''
            );


        $sessionId =
            (string)(
                $currentSession['_id']
                ??
                $currentSession['id']
                ??
                ''
            );

    } else {

        $sessionUsername =
            (string)$currentSession;
    }


    /* --------------------------------------------------------
       SEARCH BY OBJECT ID
    -------------------------------------------------------- */

    if (
        $sessionId !== '' &&
        preg_match(
            '/^[a-f0-9]{24}$/i',
            $sessionId
        )
    ) {

        try {

            $currentUser =
                $currentCollection->findOne([
                    '_id' =>
                        new MongoDB\BSON\ObjectId(
                            $sessionId
                        )
                ]);

        } catch (Throwable $e) {

            $currentUser = null;
        }
    }


    /* --------------------------------------------------------
       SEARCH BY USERNAME / EMAIL
    -------------------------------------------------------- */

    if (!$currentUser) {

        $or = [];


        if ($sessionUsername !== '') {

            $or[] = [
                'username' =>
                    $sessionUsername
            ];

            $or[] = [
                'user_name' =>
                    $sessionUsername
            ];

            $or[] = [
                'admin_id' =>
                    $sessionUsername
            ];
        }


        if ($sessionEmail !== '') {

            $or[] = [
                'email' =>
                    $sessionEmail
            ];

            $or[] = [
                'email_address' =>
                    $sessionEmail
            ];
        }


        if (count($or) > 0) {

            $currentUser =
                $currentCollection->findOne([
                    '$or' => $or
                ]);
        }
    }

    if (
        !$currentUser &&
        !$isSuperadmin &&
        $currentCollection->getCollectionName() !== 'admins'
    ) {
        $legacyAdminsCollection = $conn->selectCollection('admins');
        $legacyAdminQuery = [];

        if ($sessionUsername !== '') {
            $legacyAdminQuery[] = ['username' => $sessionUsername];
            $legacyAdminQuery[] = ['user_name' => $sessionUsername];
            $legacyAdminQuery[] = ['admin_id' => $sessionUsername];
        }

        if ($sessionEmail !== '') {
            $legacyAdminQuery[] = ['email' => $sessionEmail];
            $legacyAdminQuery[] = ['email_address' => $sessionEmail];
        }

        if ($legacyAdminQuery) {
            $currentUser = $legacyAdminsCollection->findOne([
                '$or' => $legacyAdminQuery
            ]);

            if ($currentUser) {
                $currentCollection = $legacyAdminsCollection;
            }
        }
    }


    /* --------------------------------------------------------
       SUPERADMIN FALLBACK
    -------------------------------------------------------- */

    if (
        !$currentUser &&
        $isSuperadmin
    ) {

        $currentUser =
            $superadminCollection->findOne([]);
    }

} catch (Throwable $e) {

    error_log('Admin profile lookup failed: ' . $e->getMessage());
    $profileLoadError = 'Unable to load the administrator account from the database.';
    $currentUser = null;
}

$profileRecordFound = $currentUser !== null;
if (!$profileRecordFound && $profileLoadError === '') {
    $profileLoadError = 'The signed-in administrator could not be found in the admin database.';
}

/* ============================================================
   DEFAULT USER
============================================================ */

if (!$currentUser) {

    $currentUser = [
        'username' =>
            is_array($currentSession)
                ? (
                    $currentSession['username']
                    ??
                    $currentSession['user_name']
                    ??
                    'admin'
                )
                : (string)$currentSession,

        'first_name' =>
            'Admin',

        'last_name' =>
            '',

        'email' =>
            '',

        'contact_number' =>
            '',

        'department' =>
            'Administration',

        'role' =>
            $isSuperadmin
                ? 'Superadmin'
                : 'Administrator',

        'status' =>
            'Active'
    ];
}


/* ============================================================
   CURRENT USER INFORMATION
============================================================ */

$firstName =
    getValue(
        $currentUser,
        [
            'first_name',
            'firstname',
            'firstName'
        ],
        ''
    );

$middleName =
    getValue(
        $currentUser,
        [
            'middle_name',
            'middlename',
            'middleName'
        ],
        ''
    );

$lastName =
    getValue(
        $currentUser,
        [
            'last_name',
            'lastname',
            'lastName'
        ],
        ''
    );

$storedFullName =
    getValue(
        $currentUser,
        [
            'full_name',
            'fullname',
            'name'
        ],
        ''
    );

if ($firstName === '' || $lastName === '') {
    $nameParts = preg_split('/\s+/', trim((string)$storedFullName), -1, PREG_SPLIT_NO_EMPTY);
    if (!empty($nameParts)) {
        if ($firstName === '') {
            $firstName = (string)array_shift($nameParts);
        } elseif (!empty($nameParts) && strcasecmp((string)$nameParts[0], $firstName) === 0) {
            array_shift($nameParts);
        }

        if ($lastName === '' && !empty($nameParts)) {
            $lastName = (string)array_pop($nameParts);
        } elseif ($lastName !== '' && !empty($nameParts) && strcasecmp((string)end($nameParts), $lastName) === 0) {
            array_pop($nameParts);
        }

        if ($middleName === '' && !empty($nameParts)) {
            $middleName = implode(' ', $nameParts);
        }
    }
}


$fullName =
    trim(
        $firstName .
        ' ' .
        $middleName .
        ' ' .
        $lastName
    );


if ($fullName === '') {

    $fullName =
        getValue(
            $currentUser,
            [
                'name',
                'full_name',
                'fullname'
            ],
            'Administrator'
        );
}


$username =
    getValue(
        $currentUser,
        [
            'username',
            'user_name',
            'admin_id'
        ],
        'admin'
    );


$email =
    getValue(
        $currentUser,
        [
            'email',
            'email_address',
            'admin_email'
        ],
        'Not provided'
    );


$contact =
    getValue(
        $currentUser,
        [
            'contact_number',
            'contact_no',
            'contact',
            'mobile_number',
            'mobile',
            'phone',
            'phone_number'
        ],
        'Not provided'
    );


$department =
    getValue(
        $currentUser,
        [
            'department',
            'dept'
        ],
        'Administration'
    );


$storedRole =
    getValue(
        $currentUser,
        [
            'role',
            'user_role'
        ],
        $isSuperadmin
            ? 'Superadmin'
            : 'Administrator'
    );
$role = $isSippCoordinator ? 'SIPP Coordinator' : $storedRole;


$status =
    getValue(
        $currentUser,
        [
            'status',
            'account_status'
        ],
        'Active'
    );


$avatar =
    getValue(
        $currentUser,
        [
            'avatar',
            'profile_picture',
            'profile_image'
        ],
        ''
    );


/* ============================================================
   INITIALS
============================================================ */

$initials = '';

$nameParts =
    preg_split(
        '/\s+/',
        trim($fullName)
    );


if (
    isset($nameParts[0]) &&
    $nameParts[0] !== ''
) {

    $initials .=
        strtoupper(
            substr(
                $nameParts[0],
                0,
                1
            )
        );
}


if (
    count($nameParts) > 1
) {

    $lastPart =
        $nameParts[
            count($nameParts) - 1
        ];


    $initials .=
        strtoupper(
            substr(
                $lastPart,
                0,
                1
            )
        );
}


if ($initials === '') {
    $initials = 'AD';
}


/* ============================================================
   ALERTS
============================================================ */

$successMessage = '';
$errorMessage = $profileRecordFound ? '' : $profileLoadError;


/* ============================================================
   UPDATE PROFILE
============================================================ */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'update_profile'
) {

    try {

        if (!$profileRecordFound) {
            throw new Exception($profileLoadError);
        }

        $newFirstName =
            trim(
                $_POST['first_name'] ?? ''
            );


        $newMiddleName =
            trim(
                $_POST['middle_name'] ?? ''
            );


        $newLastName =
            trim(
                $_POST['last_name'] ?? ''
            );


        $newDepartment =
            trim(
                $_POST['department'] ?? ''
            );

        if (
            $newFirstName === '' ||
            $newLastName === ''
        ) {

            throw new Exception(
                'First name and last name are required.'
            );
        }

        $newFullName = trim(
            $newFirstName . ' ' . $newMiddleName . ' ' . $newLastName
        );

        $updateData = [

            'first_name' =>
                $newFirstName,

            'middle_name' =>
                $newMiddleName,

            'last_name' =>
                $newLastName,

            'fullname' => $newFullName,

            'department' =>
                $newDepartment,

            'updated_at' =>
                new MongoDB\BSON\UTCDateTime()
        ];


        $filter = [];


        if (
            isset($currentUser['_id'])
        ) {

            $filter = [
                '_id' =>
                    $currentUser['_id']
            ];

        } else {

            $filter = [
                'username' =>
                    $username
            ];
        }


        $profileSession = $client->startSession();
        $profileSession->startTransaction();
        try {
            $updateResult = $currentCollection->updateOne(
                $filter,
                [
                    '$set' =>
                        $updateData
                ],
                ['session' => $profileSession]
            );

            if ($updateResult->getMatchedCount() !== 1) {
                throw new Exception(
                    'The administrator account was not found, so the profile was not updated.'
                );
            }

            if (!logAccountActivity(
                $isSuperadmin ? 'superadmin' : 'admin',
                (string)$username,
                'Edit',
                'Updated account profile information.',
                $newFullName,
                [
                    'session' => $profileSession,
                    'actor_role' => $activityActorRole,
                    'actor_id' => $currentUser['_id'] ?? null
                ]
            )) {
                throw new RuntimeException('The profile change could not be written to the activity log.');
            }

            $profileSession->commitTransaction();
        } catch (Throwable $profileError) {
            try {
                $profileSession->abortTransaction();
            } catch (Throwable $abortError) {
                error_log('Unable to abort profile update transaction: ' . $abortError->getMessage());
            }
            throw $profileError;
        }


        /* ----------------------------------------------------
           UPDATE SESSION
        ---------------------------------------------------- */

        if (
            is_array(
                $currentSession
            )
        ) {

            $sessionKey =
                $isSuperadmin
                    ? 'superadmin'
                    : 'admin';


            $_SESSION[$sessionKey] = array_merge(
                $_SESSION[$sessionKey],
                [
                    'first_name' =>
                        $newFirstName,

                    'middle_name' =>
                        $newMiddleName,

                    'last_name' =>
                        $newLastName,

                    'name' =>
                        $newFullName
                ]
            );
        }


        $successMessage =
            'Profile updated successfully.';


        /* ----------------------------------------------------
           UPDATE LOCAL VARIABLES
        ---------------------------------------------------- */

        $firstName =
            $newFirstName;

        $middleName =
            $newMiddleName;

        $lastName =
            $newLastName;

        $fullName =
            $newFullName;

        $department =
            $newDepartment;

    } catch (Throwable $e) {

        $errorMessage =
            $e->getMessage();
    }
}


/* ============================================================
   CHANGE PASSWORD
============================================================ */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'change_password'
) {

    try {

        if (!$profileRecordFound) {
            throw new Exception($profileLoadError);
        }

        $currentPassword =
            $_POST['current_password']
            ?? '';

        $newPassword =
            $_POST['new_password']
            ?? '';

        $confirmPassword =
            $_POST['confirm_password']
            ?? '';


        if (
            $currentPassword === '' ||
            $newPassword === '' ||
            $confirmPassword === ''
        ) {

            throw new Exception(
                'Please complete all password fields.'
            );
        }


        if (
            $newPassword !==
            $confirmPassword
        ) {

            throw new Exception(
                'New passwords do not match.'
            );
        }


        if (
            strlen($newPassword) < 8
        ) {

            throw new Exception(
                'Password must contain at least 8 characters.'
            );
        }


        $storedPassword =
            getValue(
                $currentUser,
                [
                    'password',
                    'password_hash'
                ],
                ''
            );


        if (
            $storedPassword === ''
        ) {

            throw new Exception(
                'Current password is not available.'
            );
        }


        if (
            !password_verify(
                $currentPassword,
                $storedPassword
            )
        ) {

            throw new Exception(
                'Current password is incorrect.'
            );
        }

        if (
            !empty($_SESSION['password_change_required']) &&
            password_verify($newPassword, $storedPassword)
        ) {
            throw new Exception('Choose a new password instead of reusing the temporary password.');
        }


        $filter = [];


        if (
            isset($currentUser['_id'])
        ) {

            $filter = [
                '_id' =>
                    $currentUser['_id']
            ];

        } else {

            $filter = [
                'username' =>
                    $username
            ];
        }


        $passwordSession = $client->startSession();
        $passwordSession->startTransaction();
        try {
            $passwordUpdatedAt = new MongoDB\BSON\UTCDateTime();
            $passwordFields = [
                'password' => password_hash(
                    $newPassword,
                    PASSWORD_DEFAULT
                ),
                'updated_at' => $passwordUpdatedAt
            ];
            if (!$isSuperadmin) {
                $passwordFields['password_change_required'] = false;
                $passwordFields['password_updated_at'] = $passwordUpdatedAt;
            }

            $passwordUpdate = $currentCollection->updateOne(
                $filter,
                ['$set' => $passwordFields],
                ['session' => $passwordSession]
            );
            if ($passwordUpdate->getMatchedCount() !== 1) {
                throw new RuntimeException('The administrator account was not found during password update.');
            }

            if (!logAccountActivity(
                $isSuperadmin ? 'superadmin' : 'admin',
                (string)$username,
                'Edit',
                'Changed account password.',
                'Account: ' . $username,
                [
                    'session' => $passwordSession,
                    'actor_role' => $activityActorRole,
                    'actor_id' => $currentUser['_id'] ?? null
                ]
            )) {
                throw new RuntimeException('The password change could not be written to the activity log.');
            }

            $passwordSession->commitTransaction();
            if (!$isSuperadmin) {
                unset(
                    $_SESSION['password_change_required'],
                    $_SESSION['password_change_role']
                );
            }
        } catch (Throwable $passwordError) {
            try {
                $passwordSession->abortTransaction();
            } catch (Throwable $abortError) {
                error_log('Unable to abort password update transaction: ' . $abortError->getMessage());
            }
            throw $passwordError;
        }


        $_SESSION['admin_password_changed_notification'] = [
            'id' => 'password-changed:' . $username . ':' .
                $passwordUpdatedAt->toDateTime()->format('U.u'),
            'created_at' => $passwordUpdatedAt->toDateTime()->format(DateTimeInterface::ATOM)
        ];

        $successMessage =
            'Password changed successfully.';


    } catch (Throwable $e) {

        $errorMessage =
            $e->getMessage();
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

<title>
    OJTRACK - <?= e($profileRoleLabel) ?> Profile
</title>


<!-- ============================================================
     FONT AWESOME
============================================================ -->

<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"
>


<!-- ============================================================
     GOOGLE FONT
============================================================ -->

<link
    rel="preconnect"
    href="https://fonts.googleapis.com"
>

<link
    rel="preconnect"
    href="https://fonts.gstatic.com"
    crossorigin
>

<link
    href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
    rel="stylesheet"
>


<style>

/* ============================================================
   ROOT
============================================================ */

:root {

    --green-dark: #145214;

    --green: #1f7a1f;

    --green-light: #eaf7ea;

    --green-soft: #f4fbf4;

    --white: #ffffff;

    --text: #1d2a1d;

    --muted: #6b756b;

    --border: #e0e8e0;

    --danger: #dc3545;

    --shadow:
        0 8px 25px
        rgba(20,82,20,0.08);

    --radius: 16px;
}


/* ============================================================
   RESET
============================================================ */

* {

    box-sizing:
        border-box;

    margin:
        0;

    padding:
        0;
}


body {

    font-family:
        'Inter',
        Arial,
        sans-serif;

    background:
        #f4f8f4;

    color:
        var(--text);

    min-height:
        100vh;
}


/* ============================================================
   SIDEBAR
============================================================ */

.sidebar {

    position:
        fixed;

    top:
        0;

    left:
        0;

    width:
        250px;

    height:
        100vh;

    background:
        linear-gradient(
            180deg,
            #145214 0%,
            #1f7a1f 100%
        );

    color:
        white;

    z-index:
        1000;

    padding:
        24px 15px;

    box-shadow:
        5px 0 25px
        rgba(0,0,0,0.08);

    transition:
        0.3s ease;
}


.logo {

    display:
        flex;

    align-items:
        center;

    gap:
        12px;

    padding:
        0 10px 25px;

    border-bottom:
        1px solid
        rgba(255,255,255,0.15);

    margin-bottom:
        20px;
}


.logo-icon {

    width:
        43px;

    height:
        43px;

    border-radius:
        12px;

    background:
        white;

    color:
        var(--green-dark);

    display:
        flex;

    align-items:
        center;

    justify-content:
        center;

    font-size:
        20px;
}


.logo-text {

    font-size:
        20px;

    font-weight:
        800;

    letter-spacing:
        .5px;
}


.logo-sub {

    font-size:
        10px;

    opacity:
        .75;

    margin-top:
        2px;

    letter-spacing:
        1px;
}


.nav {

    display:
        flex;

    flex-direction:
        column;

    gap:
        7px;
}


.nav a {

    display:
        flex;

    align-items:
        center;

    gap:
        13px;

    padding:
        13px 14px;

    border-radius:
        11px;

    color:
        rgba(255,255,255,.85);

    text-decoration:
        none;

    font-size:
        14px;

    font-weight:
        600;

    transition:
        .2s ease;
}


.nav a i {

    width:
        20px;

    text-align:
        center;
}


.nav a:hover,
.nav a.active {

    background:
        rgba(255,255,255,.16);

    color:
        white;

    transform:
        translateX(3px);
}


.logout {

    position:
        absolute;

    bottom:
        20px;

    left:
        15px;

    right:
        15px;
}


.logout a {

    color:
        white !important;

    background:
        rgba(255,255,255,.10);
}


/* ============================================================
   MAIN
============================================================ */

.main {

    margin-left:
        250px;

    min-height:
        100vh;

    padding:
        28px 30px;
}


/* ============================================================
   HEADER
============================================================ */

.top-header {

    display:
        flex;

    align-items:
        center;

    justify-content:
        flex-start;

    gap:
        15px;

    margin-bottom:
        25px;
}

.page-title-wrap {
    display: flex;
    align-items: center;
    gap: 15px;
    flex: 1;
    min-width: 0;
}

.page-title {
    position: relative;
    flex: 1;
    min-width: 0;
    padding: 17px 22px;
    overflow: hidden;
    border: 1px solid rgba(31,122,31,.14);
    border-radius: 18px;
    background: linear-gradient(135deg, #ffffff, #f2faf2);
    box-shadow: 0 10px 24px rgba(20,82,20,.08);
    transition: transform .24s ease, border-color .24s ease, box-shadow .24s ease, background .24s ease;
}

.page-title::before {
    content: "";
    position: absolute;
    inset: 0 auto 0 0;
    width: 4px;
    background: linear-gradient(180deg, var(--green), var(--green-dark));
    transition: width .24s ease;
}

.page-title:hover {
    transform: translateY(-2px);
    border-color: rgba(31,122,31,.32);
    background: linear-gradient(135deg, #ffffff, #eaf7ea);
    box-shadow: 0 15px 32px rgba(20,82,20,.13);
}

.page-title:hover::before {
    width: 6px;
}

.page-title h1 {

    margin: 0;
    font-size:
        28px;

    font-weight:
        800;

    color:
        var(--green-dark);
}


.page-title p {

    color:
        var(--muted);

    font-size:
        13px;

    margin-top:
        5px;
}

/* ============================================================
   ALERT
============================================================ */

.alert {

    padding:
        13px 16px;

    border-radius:
        11px;

    margin-bottom:
        20px;

    font-size:
        13px;

    display:
        flex;

    align-items:
        center;

    gap:
        9px;

    animation:
        alertIn .25s ease;
}


@keyframes alertIn {

    from {
        opacity: 0;
        transform:
            translateY(-6px);
    }

    to {
        opacity: 1;
        transform:
            translateY(0);
    }
}


.alert-success {

    background:
        #e8f7eb;

    color:
        #176b2c;

    border:
        1px solid #cdebd3;
}


.alert-error {

    background:
        #fcebed;

    color:
        #a5222d;

    border:
        1px solid #f3cdd1;
}


/* ============================================================
   PROFILE GRID
============================================================ */

.profile-layout {

    display:
        grid;

    grid-template-columns:
        320px minmax(0,1fr);

    gap:
        22px;

    align-items:
        start;
}


/* ============================================================
   CARDS
============================================================ */

.card {

    background:
        white;

    border:
        1px solid var(--border);

    border-radius:
        var(--radius);

    box-shadow:
        var(--shadow);

    overflow:
        hidden;
}


/* ============================================================
   PROFILE SUMMARY
============================================================ */

.profile-summary {

    text-align:
        center;

    padding:
        30px 24px;
}


.profile-avatar {

    width:
        105px;

    height:
        105px;

    margin:
        0 auto 17px;

    border-radius:
        50%;

    background:
        linear-gradient(
            135deg,
            #145214,
            #48a848
        );

    color:
        white;

    display:
        flex;

    align-items:
        center;

    justify-content:
        center;

    font-size:
        34px;

    font-weight:
        800;

    border:
        5px solid
        #e7f4e7;

    box-shadow:
        0 5px 18px
        rgba(20,82,20,.15);
}


.profile-summary h2 {

    color:
        var(--green-dark);

    font-size:
        21px;

    font-weight:
        800;
}


.username {

    color:
        var(--muted);

    font-size:
        13px;

    margin-top:
        5px;
}


.role-badge {

    display:
        inline-flex;

    align-items:
        center;

    gap:
        6px;

    margin-top:
        13px;

    padding:
        7px 13px;

    border-radius:
        30px;

    background:
        var(--green-light);

    color:
        var(--green-dark);

    font-size:
        11px;

    font-weight:
        700;
}


.profile-divider {

    height:
        1px;

    background:
        var(--border);

    margin:
        22px 0;
}


/* ============================================================
   ACCOUNT STATUS
============================================================ */

.account-status {

    display:
        flex;

    align-items:
        center;

    justify-content:
        space-between;

    font-size:
        12px;
}


.account-status span:first-child {

    color:
        var(--muted);
}


.status-active {

    color:
        #188038;

    background:
        #e7f7ea;

    padding:
        5px 10px;

    border-radius:
        30px;

    font-weight:
        700;
}


/* ============================================================
   QUICK INFO
============================================================ */

.quick-info {

    text-align:
        left;

    margin-top:
        20px;
}


.quick-item {

    display:
        flex;

    align-items:
        flex-start;

    gap:
        11px;

    padding:
        10px 0;

    border-bottom:
        1px solid #edf1ed;
}


.quick-item:last-child {

    border-bottom:
        none;
}


.quick-icon {

    width:
        33px;

    height:
        33px;

    min-width:
        33px;

    border-radius:
        9px;

    background:
        var(--green-light);

    color:
        var(--green);

    display:
        flex;

    align-items:
        center;

    justify-content:
        center;

    font-size:
        13px;
}


.quick-item label {

    display:
        block;

    font-size:
        10px;

    color:
        #7b857b;

    margin-bottom:
        2px;
}


.quick-item strong {

    font-size:
        12px;

    color:
        #303830;

    word-break:
        break-word;
}


/* ============================================================
   RIGHT CONTENT
============================================================ */

.content-card {

    padding:
        24px;
}


.section-title {

    display:
        flex;

    align-items:
        center;

    gap:
        9px;

    color:
        var(--green-dark);

    font-size:
        16px;

    font-weight:
        800;

    padding-bottom:
        16px;

    border-bottom:
        1px solid var(--border);

    margin-bottom:
        20px;
}


.section-title-text {

    display: inline-flex;

    align-items: center;

    gap: 9px;
}


.section-title #openPersonalInfoEdit {

    margin-left: auto;

    display: inline-flex;

    align-items: center;

    justify-content: center;

    gap: 7px;

    padding: 9px 13px;

    border: 0;

    border-radius: 9px;

    color: #ffffff;

    background: var(--green);

    font: inherit;

    font-size: 12px;

    font-weight: 700;

    cursor: pointer;

    transition: background .2s ease, transform .2s ease;
}


.section-title #openPersonalInfoEdit:hover {

    background: var(--green-dark);

    transform: translateY(-1px);
}


.section-title #openPersonalInfoEdit:focus-visible,
.personal-info-close:focus-visible {

    outline: 3px solid var(--green-light);

    outline-offset: 3px;
}


.personal-info-grid {

    display: grid;

    grid-template-columns: repeat(2, minmax(0, 1fr));

    gap: 14px;
}


.personal-info-item {

    padding: 14px;

    border: 1px solid var(--border);

    border-radius: 10px;

    background: #fbfdfb;
}


.personal-info-item label {

    display: block;

    margin-bottom: 6px;

    color: var(--muted);

    font-size: 11px;

    font-weight: 700;
}


.personal-info-item strong {

    color: var(--text);

    font-size: 13px;

    overflow-wrap: anywhere;
}


.personal-info-overlay {

    position: fixed;

    inset: 0;

    z-index: 4000;

    display: flex;

    align-items: center;

    justify-content: center;

    padding: 20px;

    background: rgba(16, 35, 16, .65);

    backdrop-filter: blur(3px);
}


.personal-info-overlay[hidden] {

    display: none;
}


.personal-info-dialog {

    width: min(720px, 100%);

    max-height: 92vh;

    overflow-y: auto;

    padding: 24px;

    border-radius: 16px;

    background: #ffffff;

    box-shadow: 0 24px 70px rgba(0, 0, 0, .3);
}


.personal-info-dialog-header {

    display: flex;

    align-items: center;

    justify-content: space-between;

    gap: 16px;

    margin-bottom: 20px;

    padding-bottom: 15px;

    border-bottom: 1px solid var(--border);
}


.personal-info-dialog-header h2 {

    color: var(--green-dark);

    font-size: 18px;
}


.personal-info-close {

    width: 36px;

    height: 36px;

    border: 0;

    border-radius: 50%;

    color: var(--text);

    background: #f2f6f2;

    font-size: 20px;

    cursor: pointer;
}


.personal-info-close:hover {

    color: var(--green-dark);

    background: #e7f4e7;
}


/* ============================================================
   FORM
============================================================ */

.form-grid {

    display:
        grid;

    grid-template-columns:
        repeat(2,1fr);

    gap:
        17px;
}


.form-group {

    display:
        flex;

    flex-direction:
        column;

    gap:
        7px;
}


.form-group.full {

    grid-column:
        1 / -1;
}


.form-group label {

    font-size:
        11px;

    font-weight:
        700;

    color:
        #5d675d;
}


.form-group input,
.form-group select {

    width:
        100%;

    padding:
        12px 13px;

    border:
        1px solid var(--border);

    border-radius:
        10px;

    outline:
        none;

    font-family:
        inherit;

    font-size:
        13px;

    color:
        var(--text);

    background:
        #fff;

    transition:
        .2s;
}


.form-group input:focus,
.form-group select:focus {

    border-color:
        var(--green);

    box-shadow:
        0 0 0 3px
        rgba(31,122,31,.08);
}


.input-icon {

    position:
        relative;
}


.input-icon i {

    position:
        absolute;

    left:
        13px;

    top:
        50%;

    transform:
        translateY(-50%);

    color:
        #8a958a;

    font-size:
        13px;
}


.input-icon input {

    padding-left:
        38px;
}


.readonly {

    background:
        #f7faf7 !important;

    color:
        #707970 !important;

    cursor:
        not-allowed;
}


/* ============================================================
   BUTTONS
============================================================ */

.form-actions {

    display:
        flex;

    justify-content:
        flex-end;

    gap:
        10px;

    margin-top:
        22px;

    padding-top:
        20px;

    border-top:
        1px solid var(--border);
}


.btn {

    border:
        none;

    border-radius:
        10px;

    padding:
        11px 16px;

    font-family:
        inherit;

    font-size:
        12px;

    font-weight:
        700;

    cursor:
        pointer;

    display:
        inline-flex;

    align-items:
        center;

    justify-content:
        center;

    gap:
        7px;

    transition:
        .2s;
}


.btn-primary {

    background:
        var(--green);

    color:
        white;
}


.btn-primary:hover {

    background:
        var(--green-dark);

    transform:
        translateY(-1px);
}


.btn-secondary {

    background:
        #eef3ee;

    color:
        #465146;
}


.btn-secondary:hover {

    background:
        #e2eae2;
}


/* ============================================================
   PASSWORD SECTION
============================================================ */

.password-section {

    margin-top:
        25px;
}


.password-header {

    display:
        flex;

    align-items:
        center;

    justify-content:
        space-between;

    padding:
        17px 18px;

    background:
        #f7faf7;

    border:
        1px solid var(--border);

    border-radius:
        11px;

    transition:
        .2s;
}


.password-header-left {

    display:
        flex;

    align-items:
        center;

    gap:
        10px;
}


.password-header-left i {

    color:
        var(--green);

    font-size:
        16px;
}


.password-header-left strong {

    font-size:
        13px;

    color:
        var(--green-dark);
}


.password-header-left span {

    display:
        block;

    font-size:
        10px;

    color:
        var(--muted);

    margin-top:
        2px;
}


.password-form {

    display:
        block;

    padding:
        20px;

    border:
        1px solid var(--border);

    border-top:
        none;

    border-radius:
        0 0 11px 11px;
}


.password-grid {

    display:
        grid;

    grid-template-columns:
        repeat(3,1fr);

    gap:
        15px;
}


.password-wrapper {

    position:
        relative;
}


.password-wrapper input {

    padding-right:
        40px;
}


.toggle-password {

    position:
        absolute;

    right:
        11px;

    top:
        50%;

    transform:
        translateY(-50%);

    border:
        none;

    background:
        transparent;

    color:
        #7c877c;

    cursor:
        pointer;
}


/* ============================================================
   MENU TOGGLE
============================================================ */

.menu-toggle {

    display:
        none;

    border:
        none;

    background:
        var(--green);

    color:
        white;

    width:
        42px;

    height:
        42px;

    border-radius:
        10px;

    cursor:
        pointer;

    font-size:
        18px;
}


/* ============================================================
   RESPONSIVE
============================================================ */

@media (max-width: 1050px) {

    .profile-layout {

        grid-template-columns:
            1fr;
    }

    .profile-summary {

        text-align:
            center;
    }

    .quick-info {

        display:
            grid;

        grid-template-columns:
            repeat(2,1fr);

        gap:
            0 20px;
    }

    .password-grid {

        grid-template-columns:
            1fr;
    }
}


@media (max-width: 850px) {

    .sidebar {

        transform:
            translateX(-100%);
    }

    .sidebar.open {

        transform:
            translateX(0);
    }

    .main {

        margin-left:
            0;

        padding:
            20px;
    }

    .menu-toggle {

        display:
            flex;

        align-items:
            center;

        justify-content:
            center;
    }
}


@media (max-width: 650px) {

    .main {

        padding:
            15px;
    }

    .page-title h1 {

        font-size:
            22px;
    }

    .form-grid {

        grid-template-columns:
            1fr;
    }

    .personal-info-grid {

        grid-template-columns:
            1fr;
    }

    .form-group.full {

        grid-column:
            auto;
    }

    .quick-info {

        grid-template-columns:
            1fr;
    }

    .form-actions {

        flex-direction:
            column;
    }

    .btn {

        width:
            100%;
    }
}

</style>

</head>


<body>


<?php include __DIR__ . '/admin_sidebar.php'; ?>


<!-- ============================================================
     MAIN
============================================================ -->

<main class="main">


    <!-- ========================================================
         HEADER
    ========================================================= -->

    <div class="top-header">

        <div class="page-title-wrap">

            <button
                class="menu-toggle"
                onclick="toggleSidebar()"
            >

                <i class="fa-solid fa-bars"></i>

            </button>


            <div class="page-title">

                <h1>
                    <?= e($profileRoleLabel) ?> Profile
                </h1>

                <p>
                    Manage your OJTRACK <?= e($profileRoleLabel) ?> account.
                </p>

            </div>

        </div>


    </div>


    <!-- ========================================================
         ALERTS
    ========================================================= -->

    <?php if ($successMessage !== ''): ?>

        <div class="alert alert-success">

            <i class="fa-solid fa-circle-check"></i>

            <?= e($successMessage) ?>

        </div>

    <?php endif; ?>


    <?php if ($errorMessage !== ''): ?>

        <div class="alert alert-error">

            <i class="fa-solid fa-circle-exclamation"></i>

            <?= e($errorMessage) ?>

        </div>

    <?php endif; ?>


    <!-- ========================================================
         PROFILE CONTENT
    ========================================================= -->

    <div class="profile-layout">


        <!-- ====================================================
             PROFILE SUMMARY
        ===================================================== -->

        <section class="card profile-summary">


            <?php if ($avatar !== ''): ?>

                <img
                    src="<?= e($avatar) ?>"
                    class="profile-avatar"
                    alt="<?= e($profileRoleLabel) ?> Profile"
                    style="
                        object-fit:cover;
                    "
                >

            <?php else: ?>

                <div class="profile-avatar">

                    <?= e($initials) ?>

                </div>

            <?php endif; ?>


            <h2>
                <?= e($fullName) ?>
            </h2>


            <div class="username">

                @<?= e($username) ?>

            </div>


            <div class="role-badge">

                <i class="fa-solid fa-shield-halved"></i>

                <?= e($role) ?>

            </div>


            <div class="profile-divider"></div>


            <div class="account-status">

                <span>
                    Account Status
                </span>


                <span class="status-active">

                    <i class="fa-solid fa-circle"></i>

                    <?= e($status) ?>

                </span>

            </div>


            <div class="quick-info">


                <div class="quick-item">

                    <div class="quick-icon">

                        <i class="fa-solid fa-building"></i>

                    </div>

                    <div>

                        <label>
                            Department
                        </label>

                        <strong>
                            <?= e($department) ?>
                        </strong>

                    </div>

                </div>


                <div class="quick-item">

                    <div class="quick-icon">

                        <i class="fa-solid fa-user-shield"></i>

                    </div>

                    <div>

                        <label>
                            Account Role
                        </label>

                        <strong>
                            <?= e($role) ?>
                        </strong>

                    </div>

                </div>


            </div>

        </section>


        <!-- ====================================================
             RIGHT CONTENT
        ===================================================== -->

        <section class="card content-card">


            <div class="section-title">

                <span class="section-title-text">
                    <i class="fa-solid fa-user-pen"></i>
                    Personal Information
                </span>

                <?php if ($profileRecordFound): ?>
                    <button
                        type="button"
                        id="openPersonalInfoEdit"
                        aria-haspopup="dialog"
                        aria-controls="personalInfoEditOverlay"
                    >
                        <i class="fa-solid fa-pen"></i>
                        Edit
                    </button>
                <?php endif; ?>

            </div>

            <div class="personal-info-grid">

                <div class="personal-info-item">
                    <label>First Name</label>
                    <strong><?= e($firstName ?: 'Not provided') ?></strong>
                </div>

                <div class="personal-info-item">
                    <label>Middle Name</label>
                    <strong><?= e($middleName ?: 'Not provided') ?></strong>
                </div>

                <div class="personal-info-item">
                    <label>Last Name</label>
                    <strong><?= e($lastName ?: 'Not provided') ?></strong>
                </div>

                <div class="personal-info-item">
                    <label>Username</label>
                    <strong><?= e($username ?: 'Not provided') ?></strong>
                </div>

                <div class="personal-info-item">
                    <label>Department</label>
                    <strong><?= e($department ?: 'Not provided') ?></strong>
                </div>

                <div class="personal-info-item">
                    <label>Role</label>
                    <strong><?= e($role ?: 'Not provided') ?></strong>
                </div>

            </div>

            <?php if ($profileRecordFound): ?>
                <div
                    class="personal-info-overlay"
                    id="personalInfoEditOverlay"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="personalInfoEditTitle"
                    <?= (
                        $_SERVER['REQUEST_METHOD'] === 'POST' &&
                        ($_POST['action'] ?? '') === 'update_profile' &&
                        $errorMessage !== ''
                    ) ? '' : 'hidden' ?>
                >
                    <div class="personal-info-dialog">
                        <div class="personal-info-dialog-header">
                            <h2 id="personalInfoEditTitle">Edit Personal Information</h2>
                            <button
                                type="button"
                                class="personal-info-close"
                                id="closePersonalInfoEdit"
                                aria-label="Close edit personal information"
                            >&times;</button>
                        </div>

                        <form method="POST" autocomplete="off">
                            <input
                                type="hidden"
                                name="action"
                                value="update_profile"
                            >

                            <div class="form-grid">
                                <div class="form-group">
                                    <label for="profileFirstName">First Name</label>
                                    <input
                                        type="text"
                                        id="profileFirstName"
                                        name="first_name"
                                        value="<?= e($_POST['first_name'] ?? $firstName) ?>"
                                        required
                                    >
                                </div>

                                <div class="form-group">
                                    <label for="profileMiddleName">Middle Name</label>
                                    <input
                                        type="text"
                                        id="profileMiddleName"
                                        name="middle_name"
                                        value="<?= e($_POST['middle_name'] ?? $middleName) ?>"
                                    >
                                </div>

                                <div class="form-group">
                                    <label for="profileLastName">Last Name</label>
                                    <input
                                        type="text"
                                        id="profileLastName"
                                        name="last_name"
                                        value="<?= e($_POST['last_name'] ?? $lastName) ?>"
                                        required
                                    >
                                </div>

                                <div class="form-group">
                                    <label for="profileUsername">Username</label>
                                    <input
                                        type="text"
                                        id="profileUsername"
                                        value="<?= e($username) ?>"
                                        class="readonly"
                                        readonly
                                    >
                                </div>

                                <div class="form-group">
                                    <label for="profileDepartment">Department</label>
                                    <select id="profileDepartment" name="department">
                                        <?php
                                        $selectedDepartment =
                                            $_POST['department'] ?? $department;
                                        ?>
                                        <?php foreach ([
                                            'COA',
                                            'COE',
                                            'CCST',
                                            'CAS',
                                            'CTED',
                                            'CTHM',
                                            'CBAM'
                                        ] as $departmentOption): ?>
                                            <option
                                                value="<?= e($departmentOption) ?>"
                                                <?= $selectedDepartment === $departmentOption ? 'selected' : '' ?>
                                            >
                                                <?= e($departmentOption) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="form-group">
                                    <label for="profileRole">Role</label>
                                    <input
                                        type="text"
                                        id="profileRole"
                                        value="<?= e($role) ?>"
                                        class="readonly"
                                        readonly
                                    >
                                </div>
                            </div>

                            <div class="form-actions">
                                <button
                                    type="button"
                                    class="btn btn-secondary"
                                    id="cancelPersonalInfoEdit"
                                >
                                    <i class="fa-solid fa-xmark"></i>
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
            <?php endif; ?>


            <!-- =================================================
                 PASSWORD
            ================================================== -->

            <div class="password-section">

                <?php if (!empty($_SESSION['password_change_required'])): ?>
                    <div class="alert alert-error" role="alert">
                        Your account uses a temporary password. Change it now to continue using OJTRACK.
                    </div>
                <?php endif; ?>

                <div
                    class="password-header"
                    id="passwordHeader"
                >

                    <div class="password-header-left">

                        <i class="fa-solid fa-key"></i>

                        <div>

                            <strong>
                                Change Password
                            </strong>

                            <span>
                                Update your administrator password.
                            </span>

                        </div>

                    </div>


                </div>


                <div
                    class="password-form"
                    id="passwordForm"
                >

                    <form
                        method="POST"
                        autocomplete="off"
                    >

                        <input
                            type="hidden"
                            name="action"
                            value="change_password"
                        >


                        <div class="password-grid">


                            <div class="form-group">

                                <label>
                                    Current Password
                                </label>

                                <div class="password-wrapper">

                                    <input
                                        type="password"
                                        name="current_password"
                                        id="currentPassword"
                                        required
                                    >

                                    <button
                                        type="button"
                                        class="toggle-password"
                                        onclick="togglePassword(
                                            'currentPassword',
                                            this
                                        )"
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
                                        minlength="8"
                                        required
                                    >

                                    <button
                                        type="button"
                                        class="toggle-password"
                                        onclick="togglePassword(
                                            'newPassword',
                                            this
                                        )"
                                    >

                                        <i class="fa-solid fa-eye"></i>

                                    </button>

                                </div>

                            </div>


                            <div class="form-group">

                                <label>
                                    Confirm Password
                                </label>

                                <div class="password-wrapper">

                                    <input
                                        type="password"
                                        name="confirm_password"
                                        id="confirmPassword"
                                        minlength="8"
                                        required
                                    >

                                    <button
                                        type="button"
                                        class="toggle-password"
                                        onclick="togglePassword(
                                            'confirmPassword',
                                            this
                                        )"
                                    >

                                        <i class="fa-solid fa-eye"></i>

                                    </button>

                                </div>

                            </div>

                        </div>


                        <div class="form-actions">

                            <button
                                type="submit"
                                class="btn btn-primary"
                            >

                                <i class="fa-solid fa-lock"></i>

                                Update Password

                            </button>

                        </div>

                    </form>

                </div>

            </div>


        </section>

    </div>

</main>


<script>

/* ============================================================
   PERSONAL INFORMATION EDIT DIALOG
============================================================ */

const personalInfoOverlay =
    document.getElementById('personalInfoEditOverlay');

const openPersonalInfoEditButton =
    document.getElementById('openPersonalInfoEdit');

const closePersonalInfoEditButton =
    document.getElementById('closePersonalInfoEdit');

const cancelPersonalInfoEditButton =
    document.getElementById('cancelPersonalInfoEdit');

function closePersonalInfoDialog() {

    if (!personalInfoOverlay) {
        return;
    }

    personalInfoOverlay.hidden = true;
    document.body.style.overflow = '';

    if (openPersonalInfoEditButton) {
        openPersonalInfoEditButton.focus();
    }
}

if (openPersonalInfoEditButton && personalInfoOverlay) {
    openPersonalInfoEditButton.addEventListener('click', function () {
        personalInfoOverlay.hidden = false;
        document.body.style.overflow = 'hidden';
        document.getElementById('profileFirstName')?.focus();
    });
}

if (closePersonalInfoEditButton) {
    closePersonalInfoEditButton.addEventListener(
        'click',
        closePersonalInfoDialog
    );
}

if (cancelPersonalInfoEditButton) {
    cancelPersonalInfoEditButton.addEventListener(
        'click',
        closePersonalInfoDialog
    );
}

if (personalInfoOverlay) {
    personalInfoOverlay.addEventListener('click', function (event) {
        if (event.target === personalInfoOverlay) {
            closePersonalInfoDialog();
        }
    });
}

document.addEventListener('keydown', function (event) {
    if (
        event.key === 'Escape' &&
        personalInfoOverlay &&
        !personalInfoOverlay.hidden
    ) {
        closePersonalInfoDialog();
    }
});

if (personalInfoOverlay && !personalInfoOverlay.hidden) {
    document.body.style.overflow = 'hidden';
}


/* ============================================================
   SIDEBAR
============================================================ */

function toggleSidebar()
{

    document
        .getElementById('sidebar')
        .classList
        .toggle('open');
}


/* ============================================================
   SHOW / HIDE PASSWORD
============================================================ */

function togglePassword(
    inputId,
    button
) {

    const input =
        document.getElementById(
            inputId
        );


    const icon =
        button.querySelector(
            'i'
        );


    if (
        input.type === 'password'
    ) {

        input.type =
            'text';

        icon.classList.remove(
            'fa-eye'
        );

        icon.classList.add(
            'fa-eye-slash'
        );

    } else {

        input.type =
            'password';

        icon.classList.remove(
            'fa-eye-slash'
        );

        icon.classList.add(
            'fa-eye'
        );
    }
}


/* ============================================================
   AUTO HIDE ALERT
============================================================ */

setTimeout(
    () => {

        document
            .querySelectorAll('.alert')
            .forEach(
                alert => {

                    alert.style.transition =
                        'opacity .4s ease';

                    alert.style.opacity =
                        '0';

                    setTimeout(
                        () => {

                            alert.remove();

                        },
                        400
                    );

                }
            );

    },
    5000
);


/* ============================================================
   PASSWORD CONFIRMATION
============================================================ */

document
    .querySelector(
        'form[action=""]'
    );


document
    .getElementById(
        'passwordForm'
    )
    ?.querySelector(
        'form'
    )
    ?.addEventListener(
        'submit',
        function(event) {

            const newPassword =
                document.getElementById(
                    'newPassword'
                ).value;


            const confirmPassword =
                document.getElementById(
                    'confirmPassword'
                ).value;


            if (
                newPassword !==
                confirmPassword
            ) {

                event.preventDefault();

                alert(
                    'New passwords do not match.'
                );

            }

        }
    );

</script>


</body>
</html>