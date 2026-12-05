<?php
session_start();
include __DIR__ . "/../db_connect.php";
require_once __DIR__ . "/../admin_access.php";

/* =========================================================
   CHECK ADMIN / SUPERADMIN SESSION
========================================================= */

if (!isset($_SESSION['admin']) && !isset($_SESSION['superadmin'])) {
    header("Location: ../main_login.php");
    exit();
}
enforceSippCoordinatorPageAccess();

/* =========================================================
   GET CURRENT USERNAME
========================================================= */

$currentUsername = isset($_SESSION['admin'])
    ? (string)$_SESSION['admin']
    : (isset($_SESSION['superadmin'])
        ? (string)$_SESSION['superadmin']
        : '');

if ($currentUsername === '') {
    die("No admin session found.");
}

/* =========================================================
   GET USERNAME FROM URL
========================================================= */

$editUsername = isset($_GET['username'])
    ? trim((string)$_GET['username'])
    : $currentUsername;

if ($editUsername === '') {
    $editUsername = $currentUsername;
}

/* =========================================================
   LOAD ADMIN
========================================================= */

try {

    $adminsColl = $conn->selectCollection('admins');

    $filter = [
        '$or' => [
            ['username' => $editUsername],
            ['admin_id' => $editUsername]
        ]
    ];

    $adminDoc = $adminsColl->findOne($filter);

} catch (Throwable $e) {

    error_log(
        "edit_admin.php load error: " .
        $e->getMessage()
    );

    $adminDoc = null;
}

if (!$adminDoc) {
    die("Admin account not found.");
}


/* =========================================================
   GET ADMIN DATA
========================================================= */

$firstName = isset($adminDoc['first_name'])
    ? (string)$adminDoc['first_name']
    : '';

$lastName = isset($adminDoc['last_name'])
    ? (string)$adminDoc['last_name']
    : '';

$department = isset($adminDoc['department'])
    ? (string)$adminDoc['department']
    : '';

$usernameDisplay = isset($adminDoc['username'])
    ? (string)$adminDoc['username']
    : $editUsername;

$profilePic = isset($adminDoc['profile_pic'])
    ? (string)$adminDoc['profile_pic']
    : '';


/* =========================================================
   DEFAULT AVATAR
========================================================= */

$defaultAvatar = 'data:image/svg+xml;utf8,' . rawurlencode(

    '<svg xmlns="http://www.w3.org/2000/svg"
        width="240"
        height="240"
        viewBox="0 0 24 24"
        fill="none"
        stroke="#145214"
        stroke-width="1.5"
        stroke-linecap="round"
        stroke-linejoin="round">

        <rect
            width="24"
            height="24"
            rx="6"
            fill="#f0f8f1"
        />

        <circle
            cx="12"
            cy="8"
            r="3"
            fill="#ffffff"
        />

        <path
            d="M6 20c0-3 4-5 6-5s6 2 6 5"
            fill="#ffffff"
        />

    </svg>'
);

$avatarSrc = $profilePic !== ''
    ? $profilePic
    : $defaultAvatar;


/* =========================================================
   MESSAGE VARIABLES
========================================================= */

$successMessage = '';
$errorMessage = '';


/* =========================================================
   UPDATE ADMIN PROFILE
========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $newFirstName = trim(
        (string)($_POST['first_name'] ?? '')
    );

    $newLastName = trim(
        (string)($_POST['last_name'] ?? '')
    );

    $newUsername = trim(
        (string)($_POST['username'] ?? '')
    );

    $newDepartment = trim(
        (string)($_POST['department'] ?? '')
    );


    /* ---------------------------------------------
       BASIC VALIDATION
    --------------------------------------------- */

    if (
        $newFirstName === '' ||
        $newLastName === '' ||
        $newUsername === ''
    ) {

        $errorMessage =
            "Please complete all required fields.";

    } else {

        try {

            /* -----------------------------------------
               CHECK IF NEW USERNAME IS ALREADY USED
            ----------------------------------------- */

            $existingAdmin = $adminsColl->findOne([
                'username' => $newUsername
            ]);

            $existingId = isset($existingAdmin['_id'])
                ? (string)$existingAdmin['_id']
                : '';

            $currentId = isset($adminDoc['_id'])
                ? (string)$adminDoc['_id']
                : '';

            if (
                $existingAdmin &&
                $existingId !== $currentId
            ) {

                $errorMessage =
                    "The username is already being used by another admin.";

            } else {

                /* -----------------------------------------
                   PROFILE PICTURE
                ----------------------------------------- */

                $newProfilePic = $profilePic;

                if (
                    isset($_FILES['profile_pic']) &&
                    $_FILES['profile_pic']['error']
                    === UPLOAD_ERR_OK
                ) {

                    $uploadDir = __DIR__ . '/uploads/admin_profiles/';

                    if (!is_dir($uploadDir)) {
                        mkdir(
                            $uploadDir,
                            0777,
                            true
                        );
                    }

                    $originalName =
                        $_FILES['profile_pic']['name'];

                    $extension = strtolower(
                        pathinfo(
                            $originalName,
                            PATHINFO_EXTENSION
                        )
                    );

                    $allowedExtensions = [
                        'jpg',
                        'jpeg',
                        'png',
                        'gif',
                        'webp'
                    ];

                    if (
                        !in_array(
                            $extension,
                            $allowedExtensions,
                            true
                        )
                    ) {

                        $errorMessage =
                            "Invalid profile picture format. "
                            . "Use JPG, JPEG, PNG, GIF, or WEBP.";

                    } else {

                        $newFileName =
                            'admin_' .
                            time() .
                            '_' .
                            uniqid() .
                            '.' .
                            $extension;

                        $destination =
                            $uploadDir .
                            $newFileName;

                        if (
                            move_uploaded_file(
                                $_FILES['profile_pic']['tmp_name'],
                                $destination
                            )
                        ) {

                            $newProfilePic =
                                'uploads/admin_profiles/' .
                                $newFileName;

                        } else {

                            $errorMessage =
                                "Failed to upload profile picture.";
                        }
                    }
                }


                /* -----------------------------------------
                   UPDATE DATABASE
                ----------------------------------------- */

                if ($errorMessage === '') {

                    $updateData = [
                        '$set' => [
                            'first_name' =>
                                $newFirstName,

                            'last_name' =>
                                $newLastName,

                            'username' =>
                                $newUsername,

                            'department' =>
                                $newDepartment,

                            'profile_pic' =>
                                $newProfilePic
                        ]
                    ];

                    $result =
                        $adminsColl->updateOne(
                            ['_id' => $adminDoc['_id']],
                            $updateData
                        );


                    /* -------------------------------------
                       UPDATE SESSION USERNAME
                    ------------------------------------- */

                    if (
                        isset($_SESSION['admin']) &&
                        $_SESSION['admin'] === $currentUsername
                    ) {

                        $_SESSION['admin'] =
                            $newUsername;
                    }

                    if (
                        isset($_SESSION['superadmin']) &&
                        $_SESSION['superadmin'] === $currentUsername
                    ) {

                        $_SESSION['superadmin'] =
                            $newUsername;
                    }


                    /* -------------------------------------
                       SUCCESS
                    ------------------------------------- */

                    $successMessage =
                        "Your profile has been updated successfully.";

                    /* Refresh displayed data */

                    $firstName =
                        $newFirstName;

                    $lastName =
                        $newLastName;

                    $department =
                        $newDepartment;

                    $usernameDisplay =
                        $newUsername;

                    $profilePic =
                        $newProfilePic;

                    if ($profilePic !== '') {
                        $avatarSrc = $profilePic;
                    }

                }
            }

        } catch (Throwable $e) {

            error_log(
                "edit_admin.php update error: " .
                $e->getMessage()
            );

            $errorMessage =
                "Something went wrong while updating your profile.";
        }
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="utf-8">

<meta name="viewport"
      content="width=device-width, initial-scale=1">

<title>Edit Admin Profile | OJTRACK</title>

<link rel="stylesheet"
      href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">


<style>

/* =========================================================
   GLOBAL
========================================================= */

* {
    margin: 0;
    padding: 0;

    box-sizing: border-box;

    font-family:
        Inter,
        system-ui,
        -apple-system,
        "Segoe UI",
        Roboto,
        Arial,
        sans-serif;
}

:root {

    --green-dark: #145214;
    --green: #1f7a1f;
    --green-light: #39b54a;

    --white: #ffffff;

    --background: #f4f8f5;

    --text-dark: #1f2937;
    --text-muted: #6b7280;

    --border: #e5e7eb;

    --shadow:
        0 10px 30px rgba(20,82,20,0.08);
}

body {

    min-height: 100vh;

    background:
        linear-gradient(
            135deg,
            #edf8ef 0%,
            #f7fbf8 50%,
            #eef7f0 100%
        );

    color: var(--text-dark);
}


/* =========================================================
   SIDEBAR
   SAME AS ADMIN PROFILE
========================================================= */

.sidebar {

    width: 260px;

    height: 100vh;

    background:
        linear-gradient(
            180deg,
            #145214,
            #1f7a1f
        );

    position: fixed;

    left: 0;
    top: 0;

    color: white;

    padding: 20px;

    overflow: auto;

    box-shadow:
        5px 0 20px rgba(0,0,0,0.08);

    z-index: 1000;
}

.sidebar h2 {

    text-align: center;

    margin-bottom: 24px;

    font-size: 20px;

    letter-spacing: 1px;

    font-weight: 700;
}

.sidebar a {

    display: flex;

    align-items: center;

    gap: 12px;

    color: white;

    text-decoration: none;

    padding: 12px 14px;

    margin-bottom: 10px;

    border-radius: 10px;

    transition: 0.25s;

    font-weight: 700;

    font-size: 15px;
}

.sidebar a:hover,
.sidebar a.active {

    background:
        rgba(144,238,144,0.12);

    box-shadow:
        0 0 0 1px rgba(255,255,255,0.04),
        0 0 10px rgba(144,238,144,0.08);

    transform:
        translateX(6px);

    border-left:
        3px solid #d9fdd9;
}

.sidebar::-webkit-scrollbar {

    width: 7px;
}

.sidebar::-webkit-scrollbar-thumb {

    background:
        rgba(255,255,255,0.25);

    border-radius: 10px;
}


/* =========================================================
   MAIN CONTENT
========================================================= */

.main {

    margin-left: 260px;

    width:
        calc(100% - 260px);

    min-height: 100vh;

    padding:
        40px 45px;

    position: relative;
}


/* =========================================================
   TOPBAR
========================================================= */

.topbar {

    display: flex;

    justify-content: space-between;

    align-items: center;

    margin-bottom: 32px;
}

.topbar h1 {

    color:
        var(--green-dark);

    font-size: 28px;

    font-weight: 800;

    margin-bottom: 5px;
}

.subtitle {

    color:
        var(--text-muted);

    font-size: 14px;
}


/* =========================================================
   EDIT CONTAINER
========================================================= */

.edit-container {

    width: 100%;

    max-width: 1050px;

    margin: 0 auto;
}


/* =========================================================
   EDIT CARD
========================================================= */

.edit-card {

    background:
        var(--white);

    border-radius: 22px;

    box-shadow:
        var(--shadow);

    border:
        1px solid rgba(20,82,20,0.07);

    overflow: hidden;
}


/* =========================================================
   CARD HEADER
========================================================= */

.card-header {

    padding:
        28px 35px;

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f,
            #39b54a
        );

    color: white;
}

.card-header-content {

    display: flex;

    align-items: center;

    gap: 15px;
}

.card-header-icon {

    width: 48px;

    height: 48px;

    display: flex;

    align-items: center;

    justify-content: center;

    background:
        rgba(255,255,255,0.16);

    border-radius: 14px;

    font-size: 20px;
}

.card-header h2 {

    font-size: 21px;

    margin-bottom: 4px;
}

.card-header p {

    font-size: 13px;

    opacity: 0.85;
}


/* =========================================================
   FORM BODY
========================================================= */

.form-body {

    padding:
        35px;
}


/* =========================================================
   PROFILE PICTURE
========================================================= */

.picture-section {

    display: flex;

    align-items: center;

    gap: 25px;

    padding-bottom: 30px;

    margin-bottom: 30px;

    border-bottom:
        1px solid #edf0ed;
}

.current-avatar {

    width: 125px;

    height: 125px;

    border-radius: 50%;

    padding: 6px;

    background: white;

    box-shadow:
        0 8px 25px rgba(20,82,20,0.14);

    flex-shrink: 0;
}

.current-avatar img {

    width: 100%;

    height: 100%;

    border-radius: 50%;

    object-fit: cover;
}

.picture-info h3 {

    color:
        var(--green-dark);

    font-size: 17px;

    margin-bottom: 5px;
}

.picture-info p {

    color:
        var(--text-muted);

    font-size: 13px;

    margin-bottom: 14px;
}


/* =========================================================
   FILE INPUT
========================================================= */

.file-input-wrapper {

    position: relative;

    display: inline-block;
}

.file-input {

    width: 100%;

    padding: 10px;

    border:
        1px solid var(--border);

    border-radius: 10px;

    background: #f9fbf9;

    font-size: 13px;

    cursor: pointer;
}

.file-input:hover {

    border-color:
        var(--green-light);
}


/* =========================================================
   FORM GRID
========================================================= */

.form-grid {

    display: grid;

    grid-template-columns:
        repeat(2, minmax(0, 1fr));

    gap: 22px;
}


/* =========================================================
   FORM GROUP
========================================================= */

.form-group {

    display: flex;

    flex-direction: column;
}

.form-group.full-width {

    grid-column:
        1 / -1;
}

.form-label {

    color:
        #374151;

    font-size: 13px;

    font-weight: 700;

    margin-bottom: 8px;
}

.required {

    color: #dc2626;
}


/* =========================================================
   INPUT
========================================================= */

.form-input {

    width: 100%;

    padding:
        13px 15px;

    border:
        1px solid #dfe5df;

    border-radius: 11px;

    background:
        #fbfdfb;

    color:
        #1f2937;

    font-size: 14px;

    outline: none;

    transition:
        border-color .2s,
        box-shadow .2s,
        background .2s;
}

.form-input:focus {

    border-color:
        var(--green-light);

    background:
        white;

    box-shadow:
        0 0 0 3px rgba(57,181,74,0.10);
}

.form-input::placeholder {

    color:
        #9ca3af;
}


/* =========================================================
   INPUT WITH ICON
========================================================= */

.input-wrapper {

    position: relative;
}

.input-wrapper i {

    position: absolute;

    left: 15px;

    top: 50%;

    transform:
        translateY(-50%);

    color:
        var(--green);

    font-size: 14px;
}

.input-wrapper .form-input {

    padding-left: 43px;
}


/* =========================================================
   DEPARTMENT
========================================================= */

select.form-input {

    cursor: pointer;

    appearance: auto;
}


/* =========================================================
   HELP TEXT
========================================================= */

.help-text {

    color:
        var(--text-muted);

    font-size: 11px;

    margin-top: 6px;
}


/* =========================================================
   MESSAGES
========================================================= */

.alert {

    padding:
        13px 16px;

    border-radius: 11px;

    margin-bottom: 25px;

    display: flex;

    align-items: center;

    gap: 10px;

    font-size: 13px;

    font-weight: 600;
}

.alert-success {

    background:
        #ecfdf3;

    color:
        #166534;

    border:
        1px solid #bbf7d0;
}

.alert-error {

    background:
        #fef2f2;

    color:
        #991b1b;

    border:
        1px solid #fecaca;
}


/* =========================================================
   BUTTONS
========================================================= */

.form-actions {

    display: flex;

    justify-content: flex-end;

    gap: 12px;

    margin-top: 30px;

    padding-top: 25px;

    border-top:
        1px solid #edf0ed;
}

.btn {

    display: inline-flex;

    align-items: center;

    justify-content: center;

    gap: 9px;

    padding:
        12px 20px;

    border-radius: 11px;

    font-size: 14px;

    font-weight: 700;

    text-decoration: none;

    border: none;

    cursor: pointer;

    transition:
        transform .2s,
        box-shadow .2s;
}


/* Save */

.save-btn {

    background:
        linear-gradient(
            90deg,
            #145214,
            #39b54a
        );

    color: white;

    box-shadow:
        0 7px 18px rgba(20,82,20,0.18);
}

.save-btn:hover {

    transform:
        translateY(-2px);

    box-shadow:
        0 11px 25px rgba(20,82,20,0.25);
}


/* Cancel */

.cancel-btn {

    background:
        #f1f5f2;

    color:
        #475569;

    border:
        1px solid #dfe5df;
}

.cancel-btn:hover {

    background:
        #e8eee9;

    transform:
        translateY(-2px);
}


/* =========================================================
   SECURITY NOTE
========================================================= */

.security-note {

    margin-top: 25px;

    padding:
        16px 18px;

    background:
        #f4faf5;

    border:
        1px solid #dceede;

    border-radius: 12px;

    display: flex;

    gap: 12px;

    color:
        #536158;

    font-size: 12px;

    line-height: 1.6;
}

.security-note i {

    color:
        var(--green);

    font-size: 16px;

    margin-top: 2px;
}


/* =========================================================
   RESPONSIVE - TABLET
========================================================= */

@media (max-width: 900px) {

    .main {

        padding:
            30px 25px;
    }

    .form-body {

        padding:
            28px;
    }

}


/* =========================================================
   RESPONSIVE - MOBILE
========================================================= */

@media (max-width: 700px) {

    .sidebar {

        position: relative;

        width: 100%;

        height: auto;

        padding: 15px;
    }

    .sidebar h2 {

        margin-bottom: 15px;
    }

    .sidebar a {

        display: inline-flex;

        margin-right: 5px;

        margin-bottom: 5px;
    }

    .main {

        margin-left: 0;

        width: 100%;

        padding:
            25px 18px;
    }

    .topbar h1 {

        font-size: 23px;
    }

    .edit-card {

        border-radius: 17px;
    }

    .card-header {

        padding:
            23px;
    }

    .form-body {

        padding:
            23px;
    }

    .form-grid {

        grid-template-columns:
            1fr;
    }

    .form-group.full-width {

        grid-column:
            auto;
    }

    .picture-section {

        flex-direction: column;

        text-align: center;
    }

    .picture-info {

        width: 100%;
    }

    .file-input {

        width: 100%;
    }

    .form-actions {

        flex-direction: column-reverse;
    }

    .btn {

        width: 100%;
    }

}


/* =========================================================
   SMALL MOBILE
========================================================= */

@media (max-width: 450px) {

    .main {

        padding:
            20px 12px;
    }

    .form-body {

        padding:
            18px;
    }

    .card-header {

        padding:
            20px;
    }

}

</style>

</head>


<body>


<!-- =========================================================
     SIDEBAR
========================================================= -->

<div class="sidebar">

    <h2>ADMIN</h2>


    <a href="adminpage.php"
       class="<?= basename($_SERVER['PHP_SELF']) === 'adminpage.php'
           ? 'active'
           : '' ?>">

        <i class="fa-solid fa-chart-line"></i>

        Dashboard

    </a>


    <a href="studentlistpage.php"
       class="<?= basename($_SERVER['PHP_SELF']) === 'studentlistpage.php'
           ? 'active'
           : '' ?>">

        <i class="fa-solid fa-user-graduate"></i>

        Students

    </a>


    <a href="adminprofile.php"
       class="<?= basename($_SERVER['PHP_SELF']) === 'adminprofile.php'
           ? 'active'
           : '' ?>">

        <i class="fa-solid fa-user"></i>

        Profile

    </a>


    <a href="departmentpage.php"
       class="<?= basename($_SERVER['PHP_SELF']) === 'departmentpage.php'
           ? 'active'
           : '' ?>">

        <i class="fa-solid fa-building-columns"></i>

        Departments

    </a>


    <a href="admin_ojt_monitoring.php"
       class="<?= basename($_SERVER['PHP_SELF']) === 'admin_ojt_monitoring.php'
           ? 'active'
           : '' ?>">

        <i class="fa-solid fa-location-crosshairs"></i>

        OJT Monitoring

    </a>


    <a href="admin_documents.php"
       class="<?= basename($_SERVER['PHP_SELF']) === 'admin_documents.php'
           ? 'active'
           : '' ?>">

        <i class="fa-solid fa-file-lines"></i>

        Documents

    </a>


    <a href="admin_deployments.php"
       class="<?= basename($_SERVER['PHP_SELF']) === 'admin_deployments.php'
           ? 'active'
           : '' ?>">

        <i class="fa-solid fa-building-circle-check"></i>

        Company Approval

    </a>


    <a href="adminlogout.php">

        <i class="fa-solid fa-right-from-bracket"></i>

        Logout

    </a>

</div>



<!-- =========================================================
     MAIN
========================================================= -->

<div class="main">


    <!-- TOPBAR -->

    <div class="topbar">

        <div>

            <h1>
                Edit Admin Profile
            </h1>

            <div class="subtitle">
                Update your administrator account information
            </div>

        </div>

    </div>



    <!-- EDIT CONTAINER -->

    <div class="edit-container">


        <!-- EDIT CARD -->

        <div class="edit-card">


            <!-- HEADER -->

            <div class="card-header">

                <div class="card-header-content">

                    <div class="card-header-icon">

                        <i class="fa-solid fa-user-pen"></i>

                    </div>

                    <div>

                        <h2>
                            Profile Information
                        </h2>

                        <p>
                            Update your personal and account details below.
                        </p>

                    </div>

                </div>

            </div>



            <!-- FORM BODY -->

            <div class="form-body">


                <!-- SUCCESS -->

                <?php if ($successMessage !== ''): ?>

                    <div class="alert alert-success">

                        <i class="fa-solid fa-circle-check"></i>

                        <?= htmlspecialchars(
                            $successMessage,
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>

                    </div>

                <?php endif; ?>


                <!-- ERROR -->

                <?php if ($errorMessage !== ''): ?>

                    <div class="alert alert-error">

                        <i class="fa-solid fa-circle-exclamation"></i>

                        <?= htmlspecialchars(
                            $errorMessage,
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>

                    </div>

                <?php endif; ?>



                <!-- FORM -->

                <form
                    method="POST"
                    enctype="multipart/form-data"
                >


                    <!-- =========================================
                         PROFILE PICTURE
                    ========================================== -->

                    <div class="picture-section">

                        <div class="current-avatar">

                            <img
                                src="<?= htmlspecialchars(
                                    $avatarSrc,
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>"
                                alt="Admin Profile Picture"
                            >

                        </div>


                        <div class="picture-info">

                            <h3>
                                Profile Picture
                            </h3>

                            <p>
                                Choose a clear image for your administrator profile.
                            </p>

                            <input
                                type="file"
                                name="profile_pic"
                                class="file-input"
                                accept=".jpg,.jpeg,.png,.gif,.webp"
                            >

                            <div class="help-text">

                                JPG, JPEG, PNG, GIF or WEBP.
                                Recommended: square image.

                            </div>

                        </div>

                    </div>



                    <!-- =========================================
                         FORM GRID
                    ========================================== -->

                    <div class="form-grid">


                        <!-- FIRST NAME -->

                        <div class="form-group">

                            <label
                                class="form-label"
                                for="first_name"
                            >

                                First Name
                                <span class="required">*</span>

                            </label>


                            <div class="input-wrapper">

                                <i class="fa-solid fa-user"></i>

                                <input
                                    type="text"
                                    id="first_name"
                                    name="first_name"
                                    class="form-input"
                                    value="<?= htmlspecialchars(
                                        $firstName,
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>"
                                    placeholder="Enter first name"
                                    required
                                >

                            </div>

                        </div>



                        <!-- LAST NAME -->

                        <div class="form-group">

                            <label
                                class="form-label"
                                for="last_name"
                            >

                                Last Name
                                <span class="required">*</span>

                            </label>


                            <div class="input-wrapper">

                                <i class="fa-solid fa-user"></i>

                                <input
                                    type="text"
                                    id="last_name"
                                    name="last_name"
                                    class="form-input"
                                    value="<?= htmlspecialchars(
                                        $lastName,
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>"
                                    placeholder="Enter last name"
                                    required
                                >

                            </div>

                        </div>



                        <!-- USERNAME -->

                        <div class="form-group">

                            <label
                                class="form-label"
                                for="username"
                            >

                                Username
                                <span class="required">*</span>

                            </label>


                            <div class="input-wrapper">

                                <i class="fa-solid fa-at"></i>

                                <input
                                    type="text"
                                    id="username"
                                    name="username"
                                    class="form-input"
                                    value="<?= htmlspecialchars(
                                        $usernameDisplay,
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>"
                                    placeholder="Enter username"
                                    required
                                >

                            </div>

                        </div>



                        <!-- DEPARTMENT -->

                        <div class="form-group">

                            <label
                                class="form-label"
                                for="department"
                            >

                                Department

                            </label>


                            <div class="input-wrapper">

                                <i class="fa-solid fa-building"></i>

                                <input
                                    type="text"
                                    id="department"
                                    name="department"
                                    class="form-input"
                                    value="<?= htmlspecialchars(
                                        $department,
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>"
                                    placeholder="Enter department"
                                >

                            </div>

                        </div>


                    </div>



                    <!-- SECURITY NOTE -->

                    <div class="security-note">

                        <i class="fa-solid fa-shield-halved"></i>

                        <div>

                            <strong>Account Security</strong><br>

                            Make sure your username and personal information
                            are accurate. Your profile information is used
                            throughout the OJTRACK administrator dashboard.

                        </div>

                    </div>



                    <!-- BUTTONS -->

                    <div class="form-actions">


                        <a
                            href="adminprofile.php"
                            class="btn cancel-btn"
                        >

                            <i class="fa-solid fa-xmark"></i>

                            Cancel

                        </a>


                        <button
                            type="submit"
                            class="btn save-btn"
                        >

                            <i class="fa-solid fa-floppy-disk"></i>

                            Save Changes

                        </button>


                    </div>


                </form>

            </div>

        </div>

    </div>

</div>


</body>

</html>
