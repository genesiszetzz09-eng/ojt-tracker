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

/* Get logged-in username */
$username = isset($_SESSION['admin'])
    ? (string)$_SESSION['admin']
    : (isset($_SESSION['superadmin']) ? (string)$_SESSION['superadmin'] : '');

if ($username === '') {
    die("No admin session found.");
}

/* =========================================================
   LOAD ADMIN INFORMATION FROM MONGODB
========================================================= */

try {
    $adminsColl = $conn->selectCollection('admins');

    $filter = [
        '$or' => [
            ['username' => $username],
            ['admin_id' => $username]
        ]
    ];

    $adminDoc = $adminsColl->findOne($filter);

} catch (Throwable $e) {
    error_log("adminprofile.php load error: " . $e->getMessage());
    $adminDoc = null;
}

if (!$adminDoc) {
    die("Admin not found.");
}

/* =========================================================
   EXTRACT ADMIN DATA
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
    : $username;

$profilePic = isset($adminDoc['profile_pic'])
    ? (string)$adminDoc['profile_pic']
    : '';

$fullName = trim($firstName . ' ' . $lastName);

$displayName = $fullName !== ''
    ? $fullName
    : $usernameDisplay;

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

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="utf-8">

<meta name="viewport"
      content="width=device-width, initial-scale=1">

<title>Admin Profile | OJTRACK</title>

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
    font-family: Inter, system-ui, -apple-system,
                 "Segoe UI", Roboto, Arial, sans-serif;
}

:root {
    --green-dark: #145214;
    --green: #1f7a1f;
    --green-light: #39b54a;

    --background: #f4f8f5;
    --white: #ffffff;

    --text-dark: #1f2937;
    --text-muted: #6b7280;

    --border: #e5e7eb;

    --shadow: 0 10px 30px rgba(20, 82, 20, 0.08);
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
   KEEPING SIDEBAR STYLE UNCHANGED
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
        5px 0 20px rgba(0, 0, 0, 0.08);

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
    background: rgba(144, 238, 144, 0.12);

    box-shadow:
        0 0 0 1px rgba(255,255,255,0.04),
        0 0 10px rgba(144,238,144,0.08);

    transform: translateX(6px);

    border-left: 3px solid #d9fdd9;
}

.sidebar::-webkit-scrollbar {
    width: 7px;
}

.sidebar::-webkit-scrollbar-thumb {
    background: rgba(255,255,255,0.25);

    border-radius: 10px;
}


/* =========================================================
   MAIN CONTENT
========================================================= */

.main {
    margin-left: 260px;

    width: calc(100% - 260px);

    min-height: 100vh;

    padding: 40px 45px;

    position: relative;
}


/* =========================================================
   TOP HEADER
========================================================= */

.topbar {
    display: flex;

    justify-content: space-between;

    align-items: center;

    margin-bottom: 32px;
}

.topbar h1 {
    color: var(--green-dark);

    font-size: 28px;

    font-weight: 800;

    margin-bottom: 5px;
}

.subtitle {
    color: var(--text-muted);

    font-size: 14px;
}


/* =========================================================
   PROFILE CONTAINER
========================================================= */

.profile-container {
    width: 100%;

    max-width: 1100px;

    margin: 0 auto;
}


/* =========================================================
   PROFILE CARD
========================================================= */

.profile-card {
    position: relative;

    overflow: hidden;

    background: var(--white);

    border-radius: 22px;

    box-shadow: var(--shadow);

    border: 1px solid rgba(20, 82, 20, 0.07);
}


/* =========================================================
   PROFILE HEADER
========================================================= */

.profile-header {
    height: 145px;

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f,
            #39b54a
        );

    position: relative;

    overflow: hidden;
}


/* Decorative circles */

.profile-header::before,
.profile-header::after {
    content: "";

    position: absolute;

    border-radius: 50%;

    background: rgba(255,255,255,0.08);
}

.profile-header::before {
    width: 230px;

    height: 230px;

    right: -80px;

    top: -120px;
}

.profile-header::after {
    width: 160px;

    height: 160px;

    left: -60px;

    bottom: -100px;
}


/* =========================================================
   PROFILE BODY
========================================================= */

.profile-body {
    padding: 0 42px 40px;

    display: grid;

    grid-template-columns: 220px 1fr;

    gap: 40px;

    align-items: start;
}


/* =========================================================
   AVATAR
========================================================= */

.avatar-section {
    margin-top: -78px;

    display: flex;

    flex-direction: column;

    align-items: center;

    position: relative;

    z-index: 2;
}

.avatar-wrap {
    width: 170px;

    height: 170px;

    border-radius: 50%;

    padding: 7px;

    background: white;

    box-shadow:
        0 12px 30px rgba(0,0,0,0.16);
}

.avatar-wrap img {
    width: 100%;

    height: 100%;

    border-radius: 50%;

    object-fit: cover;

    display: block;
}


/* =========================================================
   ADMIN BADGE
========================================================= */

.admin-badge {
    margin-top: -15px;

    background:
        linear-gradient(
            90deg,
            #145214,
            #39b54a
        );

    color: white;

    padding: 7px 18px;

    border-radius: 30px;

    font-size: 12px;

    font-weight: 700;

    border: 3px solid white;

    box-shadow:
        0 5px 15px rgba(20,82,20,0.18);
}

.admin-badge i {
    margin-right: 5px;
}


/* =========================================================
   PROFILE INFORMATION
========================================================= */

.profile-info {
    padding-top: 32px;

    min-width: 0;
}

.profile-info h2 {
    color: var(--green-dark);

    font-size: 28px;

    font-weight: 800;

    margin-bottom: 5px;

    word-break: break-word;
}

.profile-role {
    color: var(--text-muted);

    font-size: 14px;

    margin-bottom: 28px;
}

.profile-role i {
    color: var(--green);

    margin-right: 5px;
}


/* =========================================================
   INFORMATION GRID
========================================================= */

.info-grid {
    display: grid;

    grid-template-columns:
        repeat(2, minmax(200px, 1fr));

    gap: 15px;
}

.info-box {
    display: flex;

    align-items: center;

    gap: 15px;

    padding: 17px;

    background: #f8fbf8;

    border: 1px solid #e7efe8;

    border-radius: 14px;

    transition:
        transform 0.2s ease,
        box-shadow 0.2s ease;
}

.info-box:hover {
    transform: translateY(-2px);

    box-shadow:
        0 7px 20px rgba(20,82,20,0.07);
}


/* =========================================================
   INFORMATION ICON
========================================================= */

.info-icon {
    width: 44px;

    height: 44px;

    display: flex;

    align-items: center;

    justify-content: center;

    border-radius: 12px;

    background:
        linear-gradient(
            135deg,
            #e6f6e8,
            #d5f0d8
        );

    color: var(--green-dark);

    font-size: 17px;

    flex-shrink: 0;
}

.info-content {
    min-width: 0;
}

.info-label {
    display: block;

    color: var(--text-muted);

    font-size: 11px;

    text-transform: uppercase;

    letter-spacing: 0.7px;

    font-weight: 700;

    margin-bottom: 4px;
}

.info-value {
    display: block;

    color: #1f2937;

    font-size: 14px;

    font-weight: 700;

    word-break: break-word;
}


/* =========================================================
   ACTION AREA
========================================================= */

.actions {
    margin-top: 28px;

    display: flex;

    justify-content: flex-start;
}


/* Edit Profile */

.edit-btn {
    display: inline-flex;

    align-items: center;

    justify-content: center;

    gap: 10px;

    padding: 12px 22px;

    border-radius: 12px;

    background:
        linear-gradient(
            90deg,
            #145214,
            #39b54a
        );

    color: white;

    text-decoration: none;

    font-size: 14px;

    font-weight: 700;

    box-shadow:
        0 8px 20px rgba(20,82,20,0.18);

    transition:
        transform 0.2s ease,
        box-shadow 0.2s ease;
}

.edit-btn:hover {
    transform: translateY(-2px);

    box-shadow:
        0 12px 25px rgba(20,82,20,0.25);
}


/* =========================================================
   PROFILE FOOTER
========================================================= */

.profile-footer {
    margin-top: 25px;

    padding: 18px 22px;

    background: #f7faf7;

    border-top: 1px solid #edf1ed;

    color: var(--text-muted);

    font-size: 13px;

    display: flex;

    align-items: center;

    gap: 10px;
}

.profile-footer i {
    color: var(--green);

    font-size: 15px;
}


/* =========================================================
   RESPONSIVE - TABLET
========================================================= */

@media (max-width: 900px) {

    .main {
        padding: 30px 25px;
    }

    .profile-body {
        grid-template-columns: 180px 1fr;

        gap: 25px;

        padding-left: 30px;

        padding-right: 30px;
    }

    .avatar-wrap {
        width: 145px;

        height: 145px;
    }

    .profile-info h2 {
        font-size: 24px;
    }

}


/* =========================================================
   RESPONSIVE - MOBILE
========================================================= */

@media (max-width: 700px) {

    /*
       Sidebar remains visually the same.
       Only its position changes for mobile.
    */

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

        padding: 25px 18px;
    }

    .topbar {
        margin-bottom: 22px;
    }

    .topbar h1 {
        font-size: 23px;
    }

    .profile-body {
        display: block;

        padding: 0 22px 30px;
    }

    .avatar-section {
        margin-top: -65px;
    }

    .avatar-wrap {
        width: 135px;

        height: 135px;
    }

    .profile-info {
        padding-top: 25px;

        text-align: center;
    }

    .profile-info h2 {
        font-size: 23px;
    }

    .info-grid {
        grid-template-columns: 1fr;

        text-align: left;
    }

    .actions {
        justify-content: center;
    }

    .profile-footer {
        text-align: center;

        justify-content: center;
    }

}


/* =========================================================
   VERY SMALL SCREENS
========================================================= */

@media (max-width: 450px) {

    .main {
        padding: 20px 12px;
    }

    .profile-card {
        border-radius: 16px;
    }

    .profile-header {
        height: 120px;
    }

    .profile-body {
        padding-left: 15px;

        padding-right: 15px;
    }

    .info-box {
        padding: 13px;
    }

    .edit-btn {
        width: 100%;
    }

}

</style>

</head>


<body>


<!-- =========================================================
     SIDEBAR
========================================================= -->

<?php include __DIR__ . '/admin_sidebar.php'; ?>



<!-- =========================================================
     MAIN CONTENT
========================================================= -->

<div class="main">


    <!-- PAGE HEADER -->

    <div class="topbar">

        <div>

            <h1>
                Admin Profile
            </h1>

            <div class="subtitle">
                View and manage your account information
            </div>

        </div>

    </div>



    <!-- PROFILE CONTAINER -->

    <div class="profile-container">


        <!-- PROFILE CARD -->

        <div class="profile-card">


            <!-- GREEN PROFILE HEADER -->

            <div class="profile-header"></div>



            <!-- PROFILE BODY -->

            <div class="profile-body">


                <!-- =================================================
                     AVATAR
                ================================================== -->

                <div class="avatar-section">

                    <div class="avatar-wrap">

                        <img
                            src="<?= htmlspecialchars(
                                $avatarSrc,
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>"
                            alt="Admin Profile Picture"
                        >

                    </div>


                    <div class="admin-badge">

                        <i class="fa-solid fa-shield-halved"></i>

                        Administrator

                    </div>

                </div>



                <!-- =================================================
                     ADMIN INFORMATION
                ================================================== -->

                <div class="profile-info">


                    <!-- NAME -->

                    <h2>
                        <?= htmlspecialchars(
                            $displayName,
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>
                    </h2>


                    <!-- ROLE -->

                    <div class="profile-role">

                        <i class="fa-solid fa-user-shield"></i>

                        System Administrator

                    </div>



                    <!-- =================================================
                         INFORMATION CARDS
                    ================================================== -->

                    <div class="info-grid">


                        <!-- USERNAME -->

                        <div class="info-box">

                            <div class="info-icon">

                                <i class="fa-solid fa-user"></i>

                            </div>


                            <div class="info-content">

                                <span class="info-label">
                                    Username
                                </span>

                                <span class="info-value">

                                    <?= htmlspecialchars(
                                        $usernameDisplay,
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>

                                </span>

                            </div>

                        </div>



                        <!-- DEPARTMENT -->

                        <div class="info-box">

                            <div class="info-icon">

                                <i class="fa-solid fa-building"></i>

                            </div>


                            <div class="info-content">

                                <span class="info-label">
                                    Department
                                </span>

                                <span class="info-value">

                                    <?= htmlspecialchars(
                                        $department !== ''
                                            ? $department
                                            : 'Not specified',
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>

                                </span>

                            </div>

                        </div>



                        <!-- FIRST NAME -->

                        <div class="info-box">

                            <div class="info-icon">

                                <i class="fa-solid fa-id-card"></i>

                            </div>


                            <div class="info-content">

                                <span class="info-label">
                                    First Name
                                </span>

                                <span class="info-value">

                                    <?= htmlspecialchars(
                                        $firstName !== ''
                                            ? $firstName
                                            : 'Not specified',
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>

                                </span>

                            </div>

                        </div>



                        <!-- LAST NAME -->

                        <div class="info-box">

                            <div class="info-icon">

                                <i class="fa-solid fa-address-card"></i>

                            </div>


                            <div class="info-content">

                                <span class="info-label">
                                    Last Name
                                </span>

                                <span class="info-value">

                                    <?= htmlspecialchars(
                                        $lastName !== ''
                                            ? $lastName
                                            : 'Not specified',
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>

                                </span>

                            </div>

                        </div>


                    </div>



                    <!-- =================================================
                         EDIT PROFILE BUTTON
                    ================================================== -->

                    <div class="actions">

                        <a
                            class="edit-btn"
                            href="edit_admin.php?username=<?= urlencode(
                                $usernameDisplay
                            ) ?>"
                        >

                            <i class="fa-solid fa-pen-to-square"></i>

                            Edit Profile

                        </a>

                    </div>


                </div>

            </div>



            <!-- =================================================
                 PROFILE FOOTER
            ================================================== -->

            <div class="profile-footer">

                <i class="fa-solid fa-circle-info"></i>

                <span>

                    Keep your account information updated to ensure
                    your administrator profile remains accurate.

                </span>

            </div>


        </div>

    </div>

</div>


</body>

</html>
