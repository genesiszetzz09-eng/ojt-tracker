<?php

session_start();
include "db_connect.php";

use MongoDB\BSON\ObjectId;

/* =========================
   CHECK SUPERADMIN SESSION
========================= */

if (!isset($_SESSION['superadmin'])) {
    header("Location: superadminlogin.php");
    exit();
}

/* =========================
   GET ADVISER ID
========================= */

$id = $_GET['id'] ?? $_POST['id'] ?? '';

if (trim((string)$id) === '') {
    die("Invalid adviser ID.");
}

/* =========================
   CONVERT TO OBJECT ID
========================= */

try {
    $objectId = new ObjectId($id);
} catch (Throwable $e) {
    die("Invalid adviser ID.");
}

/* =========================
   SELECT COLLECTION
========================= */

try {
    $advisersColl = $conn->selectCollection('advisers');
} catch (Throwable $e) {
    error_log("Adviser collection error: " . $e->getMessage());
    die("Database connection error.");
}

$message = '';
$messageType = '';

/* =========================
   UPDATE ADVISER
========================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $adviserName = trim($_POST['adviser_name'] ?? '');
    $username    = trim($_POST['username'] ?? '');
    $department  = trim($_POST['department'] ?? '');
    $status      = trim($_POST['status'] ?? '');

    /* =========================
       VALIDATION
    ========================= */

    if ($adviserName === '' || $username === '' || $department === '') {

        $message = "Please fill in all required fields.";
        $messageType = "error";

    } elseif (!in_array($status, ['Online', 'Offline'])) {

        $message = "Invalid adviser status.";
        $messageType = "error";

    } else {

        try {

            /* =========================
               CHECK DUPLICATE USERNAME
            ========================= */

            $existingUsername = $advisersColl->findOne([
                'username' => $username,
                '_id' => [
                    '$ne' => $objectId
                ]
            ]);

            if ($existingUsername) {

                $message = "Username is already being used by another adviser.";
                $messageType = "error";

            } else {

                /* =========================
                   UPDATE ADVISER
                ========================= */

                $result = $advisersColl->updateOne(
                    [
                        '_id' => $objectId
                    ],
                    [
                        '$set' => [
                            'adviser_name' => $adviserName,
                            'username' => $username,
                            'department' => $department,
                            'status' => $status
                        ]
                    ]
                );

                if ($result->getMatchedCount() === 0) {

                    $message = "Adviser record was not found.";
                    $messageType = "error";

                } else {

                    header("Location: manage_advisers.php?updated=1");
                    exit();
                }
            }

        } catch (Throwable $e) {

            error_log(
                "edit_adviser.php update error: " .
                $e->getMessage()
            );

            $message = "Failed to update adviser information.";
            $messageType = "error";
        }
    }
}

/* =========================
   GET ADVISER INFORMATION
========================= */

try {

    $adviser = $advisersColl->findOne([
        '_id' => $objectId
    ]);

    if (!$adviser) {
        die("Adviser record not found.");
    }

} catch (Throwable $e) {

    error_log(
        "edit_adviser.php load error: " .
        $e->getMessage()
    );

    die("Unable to retrieve adviser information.");
}

/* =========================
   ADVISER DATA
========================= */

$adviserName = (string)($adviser['adviser_name'] ?? '');
$username    = (string)($adviser['username'] ?? '');
$department  = (string)($adviser['department'] ?? '');
$status      = (string)($adviser['status'] ?? 'Offline');

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport"
content="width=device-width, initial-scale=1.0">

<title>Edit Adviser</title>

<link rel="stylesheet"
href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<style>

/* =========================
   GENERAL
========================= */

*{
    margin:0;
    padding:0;
    box-sizing:border-box;
    font-family:Arial, Helvetica, sans-serif;
}

body{
    background:#eef2f7;
    display:flex;
}

/* =========================
   SIDEBAR
========================= */

.sidebar{
    width:260px;
    height:100vh;

    background:linear-gradient(
        180deg,
        #145214,
        #1f7a1f
    );

    position:fixed;
    left:0;
    top:0;

    color:white;

    padding:20px;

    overflow:auto;

    box-shadow:
        5px 0 20px rgba(0,0,0,0.1);
}

.sidebar h2{
    text-align:center;

    margin-bottom:35px;

    font-size:28px;

    letter-spacing:1px;

    font-weight:bold;
}

.sidebar a{
    display:flex;

    align-items:center;

    gap:12px;

    color:white;

    text-decoration:none;

    padding:14px 16px;

    margin-bottom:12px;

    border-radius:12px;

    transition:0.3s;

    font-weight:bold;

    font-size:15px;
}

.sidebar a:hover,
.sidebar a.active{
    background:rgba(
        144,
        238,
        144,
        0.22
    );

    box-shadow:
        0 0 0 1px rgba(255,255,255,0.15),
        0 0 16px rgba(144,238,144,0.38);

    transform:translateX(6px);

    border-left:3px solid #d9fdd9;
}

/* =========================
   MAIN
========================= */

.main{
    margin-left:260px;

    width:calc(100% - 260px);

    padding:25px;
}

/* =========================
   TOPBAR
========================= */

.topbar{
    background:white;

    padding:22px;

    border-radius:20px;

    display:flex;

    justify-content:space-between;

    align-items:center;

    margin-bottom:25px;

    box-shadow:
        0 10px 25px rgba(0,0,0,0.08);
}

.topbar h1{
    color:#145214;

    font-size:32px;
}

.topbar p{
    color:#666;

    margin-top:5px;
}

/* =========================
   EDIT CARD
========================= */

.form-container{

    background:white;

    padding:30px;

    border-radius:20px;

    box-shadow:
        0 10px 25px rgba(0,0,0,0.08);

    max-width:900px;

    margin:0 auto;
}

.form-title{

    color:#145214;

    font-size:24px;

    font-weight:bold;

    margin-bottom:25px;

    display:flex;

    align-items:center;

    gap:10px;
}

/* =========================
   FORM
========================= */

.form-grid{

    display:grid;

    grid-template-columns:
        repeat(2, 1fr);

    gap:20px;
}

.form-group{

    display:flex;

    flex-direction:column;
}

.form-group.full{

    grid-column:
        1 / -1;
}

.form-group label{

    font-weight:bold;

    color:#333;

    margin-bottom:8px;

    font-size:14px;
}

.form-group input,
.form-group select{

    width:100%;

    padding:13px 14px;

    border:1px solid #ccc;

    border-radius:10px;

    outline:none;

    font-size:15px;

    background:white;

    transition:0.3s;
}

.form-group input:focus,
.form-group select:focus{

    border-color:#145214;

    box-shadow:
        0 0 10px rgba(
            20,
            82,
            20,
            0.15
        );
}

/* =========================
   MESSAGE
========================= */

.message{

    padding:14px;

    border-radius:10px;

    margin-bottom:20px;

    font-weight:bold;
}

.message.error{

    background:#fee2e2;

    color:#b91c1c;

    border-left:
        5px solid #dc2626;
}

/* =========================
   BUTTONS
========================= */

.button-container{

    margin-top:30px;

    display:flex;

    gap:10px;

    flex-wrap:wrap;
}

.btn{

    padding:12px 20px;

    border:none;

    border-radius:10px;

    text-decoration:none;

    color:white;

    font-size:14px;

    font-weight:bold;

    transition:0.3s;

    display:inline-flex;

    align-items:center;

    justify-content:center;

    gap:8px;

    cursor:pointer;
}

.save-btn{

    background:#145214;
}

.save-btn:hover{

    background:#1f7a1f;

    transform:translateY(-3px);

    box-shadow:
        0 8px 15px rgba(0,0,0,0.15);
}

.cancel-btn{

    background:#555;
}

.cancel-btn:hover{

    background:#333;

    transform:translateY(-3px);

    box-shadow:
        0 8px 15px rgba(0,0,0,0.15);
}

/* =========================
   INFO CARD
========================= */

.info-card{

    margin-top:25px;

    padding:20px;

    background:#f4fff4;

    border-left:
        5px solid #145214;

    border-radius:10px;
}

.info-card h3{

    color:#145214;

    margin-bottom:8px;

    font-size:16px;
}

.info-card p{

    color:#666;

    font-size:13px;

    line-height:1.6;
}

/* =========================
   RESPONSIVE
========================= */

@media(max-width:900px){

    .topbar{

        flex-direction:column;

        align-items:flex-start;

        gap:15px;
    }

    .form-grid{

        grid-template-columns:1fr;
    }

    .form-group.full{

        grid-column:auto;
    }
}

@media(max-width:768px){

    body{

        flex-direction:column;
    }

    .sidebar{

        position:relative;

        width:100%;

        height:auto;
    }

    .main{

        margin-left:0;

        width:100%;
    }

    .button-container{

        flex-direction:column;
    }

    .btn{

        width:100%;
    }
}

</style>

</head>

<body>


<!-- =========================
     SIDEBAR
========================= -->

<div class="sidebar">

    <h2>SUPERADMIN</h2>

    <a href="superadmin.php">

        <i class="fa-solid fa-chart-line"></i>

        Dashboard

    </a>


    <a href="manage_students.php">

        <i class="fa-solid fa-user-graduate"></i>

        Students

    </a>


    <a href="manage_admins.php">

        <i class="fa-solid fa-user-shield"></i>

        Admins

    </a>


    <a href="manage_advisers.php"
       class="active">

        <i class="fa-solid fa-user-tie"></i>

        Advisers

    </a>


    <a href="manage_departments.php">

        <i class="fa-solid fa-building-columns"></i>

        Departments

    </a>


    <a href="manage_companies.php">

        <i class="fa-solid fa-building"></i>

        Companies

    </a>


    <a href="reports.php">

        <i class="fa-solid fa-chart-pie"></i>

        Reports

    </a>


    <a href="logout.php">

        <i class="fa-solid fa-right-from-bracket"></i>

        Logout

    </a>

</div>


<!-- =========================
     MAIN
========================= -->

<div class="main">


    <!-- TOPBAR -->

    <div class="topbar">

        <div>

            <h1>
                Edit Adviser
            </h1>

            <p>
                Update adviser account information
            </p>

        </div>

    </div>


    <!-- =========================
         FORM
    ========================= -->

    <div class="form-container">


        <div class="form-title">

            <i class="fa-solid fa-user-pen"></i>

            Adviser Information

        </div>


        <?php if ($message !== ''): ?>

            <div class="message <?= htmlspecialchars($messageType) ?>">

                <?= htmlspecialchars($message) ?>

            </div>

        <?php endif; ?>


        <form method="POST">

            <input
                type="hidden"
                name="id"
                value="<?= htmlspecialchars($id) ?>"
            >


            <div class="form-grid">


                <!-- ADVISER NAME -->

                <div class="form-group">

                    <label>
                        Adviser Name *
                    </label>

                    <input
                        type="text"
                        name="adviser_name"
                        value="<?= htmlspecialchars($adviserName) ?>"
                        placeholder="Enter adviser name"
                        required
                    >

                </div>


                <!-- USERNAME -->

                <div class="form-group">

                    <label>
                        Username *
                    </label>

                    <input
                        type="text"
                        name="username"
                        value="<?= htmlspecialchars($username) ?>"
                        placeholder="Enter username"
                        required
                    >

                </div>


                <!-- DEPARTMENT -->

                <div class="form-group">

                    <label>
                        Department *
                    </label>

                    <input
                        type="text"
                        name="department"
                        value="<?= htmlspecialchars($department) ?>"
                        placeholder="Enter department"
                        required
                    >

                </div>


                <!-- STATUS -->

                <div class="form-group">

                    <label>
                        Status *
                    </label>

                    <select name="status" required>

                        <option
                            value="Online"
                            <?= strtolower($status) === 'online' ? 'selected' : '' ?>
                        >
                            Online
                        </option>

                        <option
                            value="Offline"
                            <?= strtolower($status) === 'offline' ? 'selected' : '' ?>
                        >
                            Offline
                        </option>

                    </select>

                </div>


            </div>


            <!-- BUTTONS -->

            <div class="button-container">

                <button
                    type="submit"
                    class="btn save-btn"
                >

                    <i class="fa-solid fa-floppy-disk"></i>

                    Save Changes

                </button>


                <a
                    href="manage_advisers.php"
                    class="btn cancel-btn"
                >

                    <i class="fa-solid fa-xmark"></i>

                    Cancel

                </a>

            </div>


        </form>


        <!-- INFO -->

        <div class="info-card">

            <h3>
                <i class="fa-solid fa-circle-info"></i>
                Adviser Account
            </h3>

            <p>
                You can update the adviser name, username,
                department, and account status. The adviser's
                login and logout records will not be changed.
            </p>

        </div>


    </div>

</div>


</body>

</html>