<?php
session_start();
include "db_connect.php";

/* =========================
CHECK SUPERADMIN SESSION
========================= */

if (!isset($_SESSION['superadmin'])) {
    header("Location: superadminlogin.php");
    exit();
}

/* =========================
DELETE ADMIN
========================= */

if (isset($_GET['delete']) && trim((string)$_GET['delete']) !== '') {
    $deleteValue = trim((string)$_GET['delete']);

    try {
        $adminsColl = $conn->selectCollection('admins');
        $adminsColl->deleteOne(['username' => $deleteValue]);

        echo "
        <script>
            alert('Admin deleted successfully');
            window.location='manage_admins.php';
        </script>
        ";
        exit();
    } catch (Throwable $e) {
        error_log('manage_admins.php delete error: ' . $e->getMessage());
        echo "
        <script>
            alert('Failed to delete admin');
            window.location='manage_admins.php';
        </script>
        ";
        exit();
    }
}

/* =========================
SEARCH FUNCTION
========================= */

$search = "";
$adminsList = [];

try {
    $adminsColl = $conn->selectCollection('admins');

    $filter = [];
    if (isset($_GET['search']) && trim((string)$_GET['search']) !== '') {
        $search = trim((string)$_GET['search']);
        $searchRegex = new MongoDB\BSON\Regex($search, 'i');
        $filter = [
            '$or' => [
                ['fullname' => $searchRegex],
                ['username' => $searchRegex],
                ['department' => $searchRegex]
            ]
        ];
    }

    $adminsCursor = $adminsColl->find($filter, ['sort' => ['_id' => -1]]);
    $adminsList = iterator_to_array($adminsCursor);
} catch (Throwable $e) {
    error_log('manage_admins.php load error: ' . $e->getMessage());
    $adminsList = [];
}

/* =========================
TOTAL ADMINS
========================= */

$totalAdmins = 0;
try {
    $adminsColl = $conn->selectCollection('admins');
    $totalAdmins = (int)$adminsColl->countDocuments();
} catch (Throwable $e) {
    error_log('manage_admins.php count error: ' . $e->getMessage());
}
?>

<!DOCTYPE html>
<html lang="en">
<head>

<meta charset="UTF-8">
<meta name="viewport"
content="width=device-width, initial-scale=1.0">

<title>Manage Admins</title>

<link rel="stylesheet"
href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<style>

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
    #1f7a1f);

    position:fixed;
    left:0;
    top:0;
    color:white;
    padding:20px;
    overflow:auto;
    box-shadow:5px 0 20px rgba(0,0,0,0.1);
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
    background:rgba(144, 238, 144, 0.22);
    box-shadow:0 0 0 1px rgba(255,255,255,0.15), 0 0 16px rgba(144,238,144,0.38);
    transform:translateX(6px);
    border-left:3px solid #d9fdd9;
}

/* SCROLLBAR */

.sidebar::-webkit-scrollbar{
    width:7px;
}

.sidebar::-webkit-scrollbar-thumb{
    background:rgba(255,255,255,0.3);
    border-radius:10px;
}
/* MAIN */

.main{
    margin-left:260px;
    width:calc(100% - 260px);
    padding:25px;
}

/* HEADER */

.header{
    background:white;
    padding:25px;
    border-radius:20px;
    display:flex;
    justify-content:space-between;
    align-items:center;
    margin-bottom:25px;
    box-shadow:0 10px 25px rgba(0,0,0,0.08);
}

.header h1{
    color:#145214;
    font-size:32px;
}

.header p{
    color:#666;
    margin-top:5px;
}

/* ADD BUTTON */

.add-btn{
    background:linear-gradient(
    45deg,
    #145214,
    #1f7a1f);

    color:white;
    padding:14px 22px;
    border-radius:12px;
    text-decoration:none;
    font-weight:bold;
    transition:0.3s;
    display:flex;
    align-items:center;
    gap:10px;
}

.add-btn:hover{
    transform:translateY(-3px);
    box-shadow:0 10px 20px rgba(0,0,0,0.15);
}

/* CARDS */

.cards{
    display:grid;
    grid-template-columns:
    repeat(auto-fit,minmax(250px,1fr));

    gap:20px;
    margin-bottom:25px;
}

.card{
    background:white;
    padding:25px;
    border-radius:20px;
    position:relative;
    overflow:hidden;
    box-shadow:0 10px 25px rgba(0,0,0,0.08);
    transition:0.3s;
}

.card::before{
    content:'';
    position:absolute;
    top:0;
    left:0;
    width:100%;
    height:6px;
    background:linear-gradient(
    to right,
    #145214,
    #39b54a);
}

.card:hover{
    transform:translateY(-8px);
    box-shadow:0 15px 30px rgba(0,0,0,0.15);
}

.card h3{
    color:#145214;
    margin-bottom:12px;
}

.card p{
    font-size:38px;
    font-weight:bold;
}

/* SEARCH */

.search-box{
    display:flex;
    gap:10px;
    margin-bottom:20px;
}

.search-box input{
    flex:1;
    padding:14px;
    border:1px solid #ccc;
    border-radius:12px;
    outline:none;
    transition:0.3s;
    font-size:14px;
}

.search-box input:focus{
    border-color:#145214;
    box-shadow:0 0 10px rgba(20,82,20,0.2);
}

.search-box button{
    background:#145214;
    color:white;
    border:none;
    padding:14px 20px;
    border-radius:12px;
    cursor:pointer;
    font-weight:bold;
    transition:0.3s;
}

.search-box button:hover{
    background:#1f7a1f;
    transform:scale(1.05);
}

/* TABLE */

.table-container{
    background:white;
    padding:20px;
    border-radius:20px;
    box-shadow:0 10px 25px rgba(0,0,0,0.08);
    overflow-x:auto;
}

table{
    width:100%;
    border-collapse:collapse;
}

table th{
    background:#145214;
    color:white;
    padding:16px;
    text-align:left;
}

table td{
    padding:15px;
    border-bottom:1px solid #ddd;
    transition:0.3s;
}

table tr{
    transition:0.3s;
}

table tr:hover{
    background:#f4fff4;
    transform:scale(1.003);
}

/* STATUS */

.status{
    padding:7px 15px;
    border-radius:20px;
    color:white;
    font-size:13px;
    font-weight:bold;
}

.active{
    background:#16a34a;
}

/* BUTTONS */

.action-cell{
    display:inline-flex;
    gap:8px;
    align-items:center;
    flex-wrap:nowrap;
}

.btn{
    padding:10px 14px;
    border:none;
    border-radius:10px;
    text-decoration:none;
    color:white;
    font-size:13px;
    font-weight:bold;
    transition:0.3s;
    display:inline-flex;
    align-items:center;
    gap:8px;
    white-space:nowrap;
}

.edit-btn{
    background:#145214;
}

.edit-btn:hover{
    background:#1f7a1f;
    transform:translateY(-2px);
}

.delete-btn{
    background:#dc2626;
}

.delete-btn:hover{
    background:#b91c1c;
    transform:translateY(-2px);
}

/* RESPONSIVE */

@media(max-width:900px){

    .header{
        flex-direction:column;
        align-items:flex-start;
        gap:20px;
    }

    .search-box{
        flex-direction:column;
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

    .search-box button{
        width:100%;
    }
}

</style>

</head>
<body>

<!-- SIDEBAR -->

<!-- SIDEBAR -->
<div class="sidebar">

    <h2>SUPERADMIN</h2>

    <a href="superadmin.php" class="<?= basename($_SERVER['PHP_SELF']) === 'superadmin.php' ? 'active' : '' ?>">
        <i class="fa-solid fa-chart-line"></i>
        Dashboard
    </a>

    <a href="manage_students.php">
        <i class="fa-solid fa-user-graduate"></i>
        Students
    </a>

    <a href="manage_admins.php" class="<?= basename($_SERVER['PHP_SELF']) === 'manage_admins.php' ? 'active' : '' ?>">
        <i class="fa-solid fa-user-shield"></i>
        Admins
    </a>

    <a href="manage_advisers.php">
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

<!-- MAIN -->

<div class="main">

    <!-- HEADER -->

    <div class="header">

        <div>

            <h1>
                <i class="fa-solid fa-user-shield"></i>
                Manage Admins
            </h1>

            <p>
                Control and manage administrator accounts
            </p>

        </div>

        <a href="add_admin.php"
        class="add-btn">

            <i class="fa-solid fa-plus"></i>

            Add Admin

        </a>

    </div>

    <!-- CARDS -->

    <div class="cards">

        <div class="card">

            <h3>Total Admins</h3>

            <p><?= $totalAdmins ?></p>

        </div>

    </div>

    <!-- SEARCH -->

    <form method="GET"
    class="search-box">

        <input type="text"
        name="search"
        placeholder="Search admin..."
        value="<?= htmlspecialchars($search) ?>">

        <button type="submit">

            <i class="fa-solid fa-magnifying-glass"></i>

            Search

        </button>

    </form>

    <!-- TABLE -->

    <div class="table-container">

        <table>

            <tr>

                <th>ID</th>
                <th>Full Name</th>
                <th>Username</th>
                <th>Department</th>
                <th>Status</th>
                <th>Actions</th>

            </tr>

            <?php

            if (!empty($adminsList)) {

                foreach ($adminsList as $row) {
                    $adminId = isset($row['_id']) ? (string)$row['_id'] : '';
                    $fullName = isset($row['fullname']) ? (string)$row['fullname'] : '';
                    $username = isset($row['username']) ? (string)$row['username'] : '';
                    $department = isset($row['department']) ? (string)$row['department'] : '';
            ?>

            <tr>

                <td><?= htmlspecialchars($adminId) ?></td>

                <td>
                    <?= htmlspecialchars($fullName) ?>
                </td>

                <td>
                    <?= htmlspecialchars($username) ?>
                </td>

                <td>
                    <?= htmlspecialchars($department) ?>
                </td>

                <td>

                    <span class="status active">
                        Active
                    </span>

                </td>

                <td>

                    <div class="action-cell">

                        <a href="edit_admin.php?id=<?= urlencode($adminId) ?>"
                        class="btn edit-btn">

                        <i class="fa-solid fa-pen"></i>

                        Edit

                        </a>

                        <a href="manage_admins.php?delete=<?= urlencode($username) ?>"
                        class="btn delete-btn"
                        onclick="return confirm('Delete this admin?')">

                        <i class="fa-solid fa-trash"></i>

                        Delete

                        </a>

                    </div>

                </td>

            </tr>

            <?php

                }

            } else {

            ?>

            <tr>

                <td colspan="6"
                style="text-align:center;
                color:red;
                padding:20px;">

                    No admins found.

                </td>

            </tr>

            <?php } ?>

        </table>

    </div>

</div>

</body>
</html>