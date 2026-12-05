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
DELETE ADVISER
========================= */

if (isset($_GET['delete']) && trim((string)$_GET['delete']) !== '') {
    $deleteValue = trim((string)$_GET['delete']);

    try {
        $advisersColl = $conn->selectCollection('advisers');
        $advisersColl->deleteOne(['username' => $deleteValue]);

        echo "
        <script>
            alert('Adviser deleted successfully');
            window.location='manage_advisers.php';
        </script>
        ";
        exit();
    } catch (Throwable $e) {
        error_log('manage_advisers.php delete error: ' . $e->getMessage());
        echo "
        <script>
            alert('Failed to delete adviser');
            window.location='manage_advisers.php';
        </script>
        ";
        exit();
    }
}

/* =========================
SEARCH FUNCTION
========================= */

$search = "";
$advisersList = [];

try {
    $advisersColl = $conn->selectCollection('advisers');

    $filter = [];
    if (isset($_GET['search']) && trim((string)$_GET['search']) !== '') {
        $search = trim((string)$_GET['search']);
        $searchRegex = new MongoDB\BSON\Regex($search, 'i');
        $filter = [
            '$or' => [
                ['adviser_name' => $searchRegex],
                ['department' => $searchRegex],
                ['status' => $searchRegex]
            ]
        ];
    }

    $advisersCursor = $advisersColl->find($filter, ['sort' => ['_id' => -1]]);
    $advisersList = iterator_to_array($advisersCursor);
} catch (Throwable $e) {
    error_log('manage_advisers.php load error: ' . $e->getMessage());
    $advisersList = [];
}

/* =========================
TOTAL ADVISERS
========================= */

$totalAdvisers = 0;
try {
    $advisersColl = $conn->selectCollection('advisers');
    $totalAdvisers = (int)$advisersColl->countDocuments();
} catch (Throwable $e) {
    error_log('manage_advisers.php count error: ' . $e->getMessage());
}

?>

<!DOCTYPE html>
<html lang="en">
<head>

<meta charset="UTF-8">
<meta name="viewport"
content="width=device-width, initial-scale=1.0">

<title>Manage Advisers</title>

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
    box-shadow:0 10px 25px rgba(0,0,0,0.08);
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
SEARCH BOX
========================= */

.search-box{
    display:flex;
    gap:10px;
}

.search-box input{
    width:260px;
    padding:12px;
    border:1px solid #ccc;
    border-radius:12px;
    outline:none;
    transition:0.3s;
}

.search-box input:focus{
    border-color:#145214;
    box-shadow:0 0 10px rgba(20,82,20,0.2);
}

.search-box button{
    background:#145214;
    color:white;
    border:none;
    padding:12px 20px;
    border-radius:12px;
    cursor:pointer;
    transition:0.3s;
    font-weight:bold;
}

.search-box button:hover{
    background:#1f7a1f;
    transform:scale(1.05);
}

/* =========================
SUMMARY CARD
========================= */

.summary-card{
    background:white;
    padding:25px;
    border-radius:20px;
    margin-bottom:25px;
    box-shadow:0 10px 25px rgba(0,0,0,0.08);
    transition:0.3s;
}

.summary-card:hover{
    transform:translateY(-5px);
}

.summary-card h3{
    color:#145214;
    margin-bottom:10px;
}

.summary-card p{
    font-size:38px;
    font-weight:bold;
}

/* =========================
TABLE
========================= */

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
}

table tr{
    transition:0.3s;
}

table tr:hover{
    background:#f4fff4;
    transform:scale(1.003);
}

/* =========================
STATUS
========================= */

.status{
    padding:7px 14px;
    border-radius:20px;
    font-size:13px;
    font-weight:bold;
    color:white;
    display:inline-block;
}

.active{
    background:#16a34a;
}

/* =========================
BUTTONS
========================= */

.btn{
    padding:10px 15px;
    border:none;
    border-radius:10px;
    text-decoration:none;
    color:white;
    font-size:13px;
    font-weight:bold;
    transition:0.3s;
    display:inline-block;
}

.edit-btn{
    background:#145214;
}

.edit-btn:hover{
    background:#1f7a1f;
    transform:translateY(-3px);
    box-shadow:0 8px 15px rgba(0,0,0,0.15);
}

.delete-btn{
    background:#dc2626;
}

.delete-btn:hover{
    background:#b91c1c;
    transform:translateY(-3px);
    box-shadow:0 8px 15px rgba(0,0,0,0.15);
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

    .search-box{
        width:100%;
    }

    .search-box input{
        width:100%;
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

    .search-box{
        flex-direction:column;
        width:100%;
    }

    .search-box button{
        width:100%;
    }

    table th,
    table td{
        font-size:13px;
        padding:10px;
    }
}
.active-status{
    background:#16a34a;
}

.inactive-status{
    background:#dc2626;
}
</style>

</head>
<body>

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

    <a href="manage_admins.php">
        <i class="fa-solid fa-user-shield"></i>
        Admins
    </a>

    <a href="manage_advisers.php"
    class="<?= basename($_SERVER['PHP_SELF']) === 'manage_advisers.php' ? 'active' : '' ?>">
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

    <!-- TOPBAR -->

    <div class="topbar">

        <div>

            <h1>Manage Advisers</h1>

            <p>
                Manage all registered advisers
            </p>

        </div>

        <form method="GET"
        class="search-box">

            <input type="text"
            name="search"
            placeholder="Search advisers..."
            value="<?= htmlspecialchars($search) ?>">

            <button type="submit">
                Search
            </button>

        </form>

    </div>

    <!-- SUMMARY -->

    <div class="summary-card">

        <h3>Total Advisers</h3>

        <p><?= $totalAdvisers ?></p>

    </div>

    <!-- TABLE -->

    <!-- TABLE -->

<div class="table-container">

<table>

    <thead>

        <tr>

            <th>ID</th>
            <th>Adviser Name</th>
            <th>Department</th>
            <th>Status</th>
            <th>Last Login</th>
            <th>Last Logout</th>
            <th>Actions</th>

        </tr>

    </thead>

    <tbody>

<?php

if (!empty($advisersList)) {

    foreach ($advisersList as $row) {
        $adviserName = isset($row['adviser_name']) ? (string)$row['adviser_name'] : '';
        $department = isset($row['department']) ? (string)$row['department'] : '';
        $status = isset($row['status']) ? (string)$row['status'] : '';
        $lastLogin = isset($row['last_login']) ? $row['last_login'] : null;
        $lastLogout = isset($row['last_logout']) ? $row['last_logout'] : null;
        $username = isset($row['username']) ? (string)$row['username'] : '';
?>

<tr>

    <!-- ID -->
    <td>
        <?= htmlspecialchars((string)($row['_id'] ?? '')) ?>
    </td>

    <!-- ADVISER NAME -->
    <td>
        <?= htmlspecialchars($adviserName) ?>
    </td>

    <!-- DEPARTMENT -->
    <td>
        <?= htmlspecialchars($department) ?>
    </td>

    <!-- STATUS -->
    <td>

        <?php if (strtolower($status) === 'online') { ?>

            <span class="status active-status">
                Online
            </span>

        <?php } else { ?>

            <span class="status inactive-status">
                Offline
            </span>

        <?php } ?>

    </td>

    <!-- LAST LOGIN -->
    <td>

        <?php

        if (!empty($lastLogin)) {
            echo htmlspecialchars(date("M d, Y h:i A", strtotime((string)$lastLogin)));
        } else {
            echo "No Login";
        }

        ?>

    </td>

    <!-- LAST LOGOUT -->
    <td>

        <?php

        if (!empty($lastLogout)) {
            echo htmlspecialchars(date("M d, Y h:i A", strtotime((string)$lastLogout)));
        } else {
            echo "No Logout";
        }

        ?>

    </td>

    <!-- ACTIONS -->
    <td>

        <a href="edit_adviser.php?id=<?= urlencode((string)($row['_id'] ?? '')) ?>"
        class="btn edit-btn">
            Edit
        </a>

        <a href="manage_advisers.php?delete=<?= urlencode($username) ?>"
        class="btn delete-btn"
        onclick="return confirm('Delete this adviser?')">
            Delete
        </a>

    </td>

</tr>

<?php

    }

} else {

?>

<tr>

    <td colspan="7"
    style="text-align:center;
    color:red;
    padding:20px;">

        No advisers found.

    </td>

</tr>

<?php } ?>

</tbody>

</table>

</div>

</body>
</html>