<?php
session_start();
include "db_connect.php";

// CHECK SUPERADMIN SESSION
if (!isset($_SESSION['superadmin'])) {
    header("Location: superadminlogin.php");
    exit();
}

/* =========================
DELETE STUDENT
========================= */

if (isset($_GET['delete']) && trim((string)$_GET['delete']) !== '') {
    $deleteValue = trim((string)$_GET['delete']);

    try {
        $studentsColl = getStudentsCollection();
        $studentsColl->deleteOne([
            '$or' => [
                ['student_number' => $deleteValue],
                ['student_id' => $deleteValue]
            ]
        ]);

        echo "
        <script>
            alert('Student deleted successfully');
            window.location='manage_students.php';
        </script>
        ";
        exit();
    } catch (Throwable $e) {
        error_log('manage_students.php delete error: ' . $e->getMessage());
        echo "
        <script>
            alert('Failed to delete student');
            window.location='manage_students.php';
        </script>
        ";
        exit();
    }
}

/* =========================
SEARCH FUNCTION
========================= */

$search = "";
$studentsList = [];
$ajaxMode = isset($_GET['ajax']) && $_GET['ajax'] == '1';

try {
    $studentsColl = getStudentsCollection();

    $filter = [];
    if (isset($_GET['search']) && trim((string)$_GET['search']) !== '') {
        $search = trim((string)$_GET['search']);
        // Build regex-based search for multiple fields
        $searchRegex = new MongoDB\BSON\Regex($search, 'i');

        $or = [
            ['first_name' => $searchRegex],
            ['last_name' => $searchRegex],
            ['email' => $searchRegex],
            ['email_address' => $searchRegex],
            ['student_number' => $searchRegex],
            ['student_id' => $searchRegex],
            ['program' => $searchRegex],
            ['academic_program' => $searchRegex],
            ['section' => $searchRegex],
            ['company' => $searchRegex]
        ];

        // If the search contains spaces, attempt to match as full name (both parts present)
        if (strpos($search, ' ') !== false) {
            $parts = preg_split('/\s+/', $search);
            $and = [];
            foreach ($parts as $p) {
                $p = trim($p);
                if ($p === '') continue;
                $partRegex = new MongoDB\BSON\Regex($p, 'i');
                // each part must match either first_name or last_name
                $and[] = ['$or' => [['first_name' => $partRegex], ['last_name' => $partRegex]]];
            }
            if (!empty($and)) {
                // Add the full-name AND condition into the main OR so records that match both parts are included
                $or[] = ['$and' => $and];
            }
        }

        $filter = ['$or' => $or];
    }

    $studentsCursor = $studentsColl->find($filter, ['sort' => ['_id' => -1]]);
    $studentsList = iterator_to_array($studentsCursor);
} catch (Throwable $e) {
    error_log('manage_students.php load error: ' . $e->getMessage());
    $studentsList = [];
}

// If this is an AJAX partial request, return only the table rows and exit.
if ($ajaxMode) {
    header('Content-Type: text/html; charset=utf-8');

    if (!empty($studentsList)) {
        foreach ($studentsList as $row) {
            $studentId = (string)($row['student_number'] ?? $row['student_id'] ?? '');
            $fullName = trim(((isset($row['first_name']) ? (string)$row['first_name'] : '') . ' ' . (isset($row['last_name']) ? (string)$row['last_name'] : '')));
            $email = (string)($row['email'] ?? $row['email_address'] ?? '');
            $program = (string)($row['program'] ?? $row['academic_program'] ?? '');
            $department = isset($row['department']) ? (string)$row['department'] : '';
            $status = (string)($row['status'] ?? $row['ojt_status'] ?? 'Pending');
            $statusClass = in_array(strtolower($status), ['active', 'deployed'], true)
                ? 'active-status'
                : 'inactive-status';
            $idDisplay = htmlspecialchars((string)($row['_id'] ?? ''), ENT_QUOTES);
            $studentIdEsc = htmlspecialchars($studentId, ENT_QUOTES);
            $fullNameEsc = htmlspecialchars($fullName, ENT_QUOTES);
            $emailEsc = htmlspecialchars($email, ENT_QUOTES);
            $programEsc = htmlspecialchars($program, ENT_QUOTES);
            $departmentEsc = htmlspecialchars($department, ENT_QUOTES);
            $statusEsc = htmlspecialchars($status, ENT_QUOTES);
            ?>
            <tr>
                <td><?= $idDisplay ?></td>
                <td><?= $studentIdEsc ?></td>
                <td><?= $fullNameEsc ?></td>
                <td><?= $emailEsc ?></td>
                <td><?= $programEsc ?></td>
                <td><?= $departmentEsc ?></td>
                <td>
                    <span class="status <?= $statusClass ?>"><?= $statusEsc ?></span>
                </td>
                <td>
                   <div class="action-buttons">
                       <a href="edit_superstudent.php?student_id=<?= urlencode($studentId) ?>"
                        class="btn edit-btn">
                        Edit
                        </a>

                        <a href="manage_students.php?delete=<?= urlencode($studentId) ?>"
                        class="btn delete-btn"
                        onclick="return confirm('Are you sure you want to delete this student?')">
                        Delete
                        </a>
                   </div>
                </td>
            </tr>
            <?php
        }
    } else {
        // no rows
        ?>
        <tr>
            <td colspan="8" style="text-align:center; color:red; padding:20px;">
                No students found.
            </td>
        </tr>
        <?php
    }

    exit();
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Manage Students</title>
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
    padding:25px;
    width:calc(100% - 260px);
}

/* TOPBAR */

.topbar{
    background:white;
    padding:20px;
    border-radius:18px;
    display:flex;
    justify-content:space-between;
    align-items:center;
    margin-bottom:25px;
    box-shadow:0 5px 15px rgba(0,0,0,0.08);
}

.topbar h1{
    color:#145214;
    font-size:30px;
}

/* SEARCH */

.search-box{
    display:flex;
    gap:10px;
    align-items:center;
}

.search-box input{
    padding:12px;
    width:260px;
    border:1px solid #ccc;
    border-radius:10px;
    outline:none;
    transition:0.3s;
}

.search-box input:focus{
    border-color:#145214;
    box-shadow:0 0 8px rgba(20,82,20,0.2);
}

.search-box button{
    background:#145214;
    color:white;
    border:none;
    padding:12px 20px;
    border-radius:10px;
    cursor:pointer;
    transition:0.3s;
    font-weight:bold;
}

.search-box button:hover{
    background:#1f7a1f;
    transform:scale(1.05);
}

/* TABLE CONTAINER */

.table-container{
    background:white;
    padding:20px;
    border-radius:18px;
    box-shadow:0 8px 20px rgba(0,0,0,0.08);
    overflow-x:auto;
}

/* TABLE */

table{
    width:100%;
    border-collapse:collapse;
}

table th{
    background:#145214;
    color:white;
    padding:15px;
    text-align:left;
    font-size:15px;
}

table td{
    padding:14px;
    border-bottom:1px solid #ddd;
    transition:0.3s;
}

table tr{
    transition:0.3s;
}

table tr:hover{
    background:#f0fff0;
    transform:scale(1.01);
}

/* STATUS */

.status{
    padding:7px 14px;
    border-radius:20px;
    color:white;
    font-size:13px;
    font-weight:bold;
    display:inline-block;
}

.active-status{
    background:green;
}

.inactive-status{
    background:red;
}

/* BUTTONS */

.btn{
    padding:10px 15px;
    border:none;
    border-radius:8px;
    text-decoration:none;
    color:white;
    font-size:13px;
    font-weight:bold;
    transition:0.3s;
    display:inline-flex; /* ensures vertical alignment and consistent sizing */
    align-items:center;
    justify-content:center;
    gap:8px;
    white-space:nowrap;
    min-width:70px;
}

.edit-btn{
    background:#1f7a1f;
}

.edit-btn:hover{
    background:#145214;
    transform:translateY(-2px);
    box-shadow:0 5px 12px rgba(0,0,0,0.15);
}

.delete-btn{
    background:#dc2626;
}

.delete-btn:hover{
    background:#b91c1c;
    transform:translateY(-2px);
    box-shadow:0 5px 12px rgba(0,0,0,0.15);
}

/* Action buttons container: place buttons side-by-side with gap */
.action-buttons{
    display:flex;
    gap:10px;
    align-items:center;
    /* allow wrapping on very narrow screens so layout doesn't break */
    flex-wrap:wrap;
}

/* SCROLLBAR */

::-webkit-scrollbar{
    width:8px;
    height:8px;
}

::-webkit-scrollbar-thumb{
    background:#145214;
    border-radius:10px;
}

/* RESPONSIVE */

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

    /* Make action buttons a little larger on mobile for easier tapping */
    .btn{
        padding:12px 14px;
        font-size:14px;
        min-width:90px;
    }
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

    <a href="manage_students.php" class="<?= basename($_SERVER['PHP_SELF']) === 'manage_students.php' ? 'active' : '' ?>">
        <i class="fa-solid fa-user-graduate"></i>
        Students
    </a>

    <a href="manage_admins.php">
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

    <!-- TOPBAR -->
    <div class="topbar">

        <h1>Manage Students</h1>

        <form method="GET" class="search-box" id="search-form">

            <input type="text"
            id="search-input"
            name="search"
            placeholder="Search students by name, ID, email, program..."
            value="<?= htmlspecialchars($search) ?>">

            <button type="submit" id="search-button">
                Search
            </button>

        </form>

    </div>

    <!-- TABLE -->
    <div class="table-container">

        <table>

            <thead>

                <tr>
                    <th>ID</th>
                    <th>Student Number</th>
                    <th>Full Name</th>
                    <th>Email</th>
                    <th>Program</th>
                    <th>Department</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>

            </thead>

            <tbody id="students-tbody">

            <?php

            if (!empty($studentsList)) {

                foreach ($studentsList as $row) {
                    $studentId = (string)($row['student_number'] ?? $row['student_id'] ?? '');
                    $fullName = trim(((isset($row['first_name']) ? (string)$row['first_name'] : '') . ' ' . (isset($row['last_name']) ? (string)$row['last_name'] : '')));
                    $email = (string)($row['email'] ?? $row['email_address'] ?? '');
                    $program = (string)($row['program'] ?? $row['academic_program'] ?? '');
                    $department = isset($row['department']) ? (string)$row['department'] : '';
                    $status = (string)($row['status'] ?? $row['ojt_status'] ?? 'Pending');
                    $statusClass = in_array(strtolower($status), ['active', 'deployed'], true)
                        ? 'active-status'
                        : 'inactive-status';
            ?>

                <tr>

                    <td>
                        <?= htmlspecialchars((string)($row['_id'] ?? '')) ?>
                    </td>

                    <td>
                        <?= htmlspecialchars($studentId) ?>
                    </td>

                    <td>
                        <?= htmlspecialchars($fullName) ?>
                    </td>

                    <td>
                        <?= htmlspecialchars($email) ?>
                    </td>

                    <td>
                        <?= htmlspecialchars($program) ?>
                    </td>

                    <td>
                        <?= htmlspecialchars($department) ?>
                    </td>

                    <td>

                    <span class="status <?= $statusClass ?>">
                        <?= htmlspecialchars($status) ?>
                    </span>

                    </td>

                    <td>

                       <div class="action-buttons">
                           <a href="edit_superstudent.php?student_id=<?= urlencode($studentId) ?>"
                            class="btn edit-btn">
                            Edit
                            </a>

                            <a href="manage_students.php?delete=<?= urlencode($studentId) ?>"
                            class="btn delete-btn"
                            onclick="return confirm('Are you sure you want to delete this student?')">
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

                    <td colspan="8"
                    style="text-align:center; color:red; padding:20px;">

                        No students found.

                    </td>

                </tr>

            <?php } ?>

            </tbody>

        </table>

    </div>

</div>

<script>
(function(){
    const input = document.getElementById('search-input');
    const tbody = document.getElementById('students-tbody');
    const form = document.getElementById('search-form');

    let controller = null;
    let timeout = null;

    // Debounce delay in ms
    const delay = 350;

    async function doSearch(query) {
        // Cancel previous request
        if (controller) {
            controller.abort();
        }
        controller = new AbortController();

        try {
            const resp = await fetch('manage_students.php?ajax=1&search=' + encodeURIComponent(query), {
                method: 'GET',
                signal: controller.signal,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            if (!resp.ok) throw new Error('Network response was not ok');
            const html = await resp.text();
            tbody.innerHTML = html;
        } catch (err) {
            if (err.name === 'AbortError') {
                // aborted - ignore
                return;
            }
            console.error('Search error', err);
        }
    }

    input.addEventListener('input', function(e){
        const q = input.value || '';
        clearTimeout(timeout);
        timeout = setTimeout(function(){
            doSearch(q);
        }, delay);
    });

    // Allow pressing Enter / clicking Search to perform a normal (non-AJAX) GET
    form.addEventListener('submit', function(e){
        // let the form submit normally to allow bookmarking/sharing the search URL
    });

    // Optional: perform an initial AJAX search if there's a pre-filled value
    if (input.value && input.value.trim() !== '') {
        doSearch(input.value.trim());
    }
})();
</script>

</body>
</html>