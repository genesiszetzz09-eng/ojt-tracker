<?php
session_start();
include __DIR__ . "/../db_connect.php";
require_once __DIR__ . "/../admin_access.php";

if (!isset($_SESSION['admin'])) {
    header("Location: ../main_login.php");
    exit();
}
enforceSippCoordinatorPageAccess();

// GET SELECTED DEPARTMENT
$department = $_GET['department'] ?? '';

try {
    $studentsColl = $conn->selectCollection('students');
} catch (Throwable $e) {
    error_log('Department page DB error: ' . $e->getMessage());
    $studentsColl = null;
}

/**
 * Format deployment_date for display. Accepts MongoDB\BSON\UTCDateTime or string.
 */
function formatDeploymentDate($val) {
    if ($val instanceof MongoDB\BSON\UTCDateTime) {
        return $val->toDateTime()->format('F d, Y');
    } elseif (is_string($val) && strtotime($val) !== false) {
        return date('F d, Y', strtotime($val));
    }
    return null;
}

$totalStudents = 0;
$deployedStudents = 0;
$studentCursor = [];

if ($studentsColl && $department !== '') {
    try {
        // Counts
        $filter = ['department' => $department];
        $totalStudents = (int)$studentsColl->countDocuments($filter);

        $deployedStudents = (int)$studentsColl->countDocuments(array_merge($filter, ['ojt_status' => 'Deployed']));

        // Fetch students in department sorted by last_name
        $studentCursor = $studentsColl->find($filter, ['sort' => ['last_name' => 1]]);
    } catch (Throwable $e) {
        error_log('Department page query error: ' . $e->getMessage());
        $studentCursor = [];
    }
} else {
    // if no department selected, we don't fetch students
    $studentCursor = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Department Monitoring</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<style>
/* Use the same base and sidebar styles as adminpage.php so sidebar size/spacing match exactly */
*{margin:0;padding:0;box-sizing:border-box;font-family:Inter, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial}
body{background:linear-gradient(180deg,#ecf8f0,#f7fbfb);min-height:100vh;display:flex}

/* SIDEBAR - copied from adminpage.php for exact match */
:root{
  --accent-1:#145214;
  --accent-2:#39b54a;
  --muted:#6b7280;
}

.sidebar{
    width:260px;
    height:100vh;
    background:linear-gradient(180deg,var(--accent-1),#1f7a1f);
    position:fixed;
    left:0;
    top:0;
    color:white;
    padding:20px;
    overflow:auto;
    box-shadow:5px 0 20px rgba(0,0,0,0.08);
}
.sidebar h2{
    text-align:center;
    margin-bottom:24px;
    font-size:20px;
    letter-spacing:1px;
    font-weight:700;
}
.sidebar a{
    display:flex;
    align-items:center;
    gap:12px;
    color:white;
    text-decoration:none;
    padding:12px 14px;
    margin-bottom:10px;
    border-radius:10px;
    transition:0.25s;
    font-weight:700;
    font-size:15px;
}
.sidebar a:hover,
.sidebar a.active{
    background:rgba(144,238,144,0.12);
    box-shadow:0 0 0 1px rgba(255,255,255,0.04), 0 0 10px rgba(144,238,144,0.08);
    transform:translateX(6px);
    border-left:3px solid #d9fdd9;
}
.sidebar::-webkit-scrollbar{width:7px}
.sidebar::-webkit-scrollbar-thumb{background:rgba(255,255,255,0.25);border-radius:10px}

/* MAIN - keep same offset as adminpage */
.main{margin-left:260px;padding:24px;width:calc(100% - 260px)}

/* Header */
.header{
    background:white;padding:18px;border-radius:12px;display:flex;justify-content:space-between;align-items:center;margin-bottom:18px;box-shadow:0 6px 18px rgba(16,24,40,0.04);
}
.header h1{color:var(--accent-1);font-size:20px;margin:0}
.header p{color:var(--muted);font-size:13px;margin:6px 0 0 0}

/* Department buttons (cards) */
.department-buttons{
  display:grid;
  grid-template-columns:repeat(auto-fit,minmax(180px,1fr));
  gap:16px;
  margin-bottom:20px;
}
.department-buttons a{
  background:linear-gradient(135deg,var(--accent-1),#1f7a1f);
  color:white;
  text-decoration:none;
  padding:20px;
  border-radius:14px;
  transition:transform .2s ease, box-shadow .2s ease;
  font-weight:700;
  text-align:center;
  display:flex;
  flex-direction:column;
  align-items:center;
  justify-content:center;
  gap:10px;
  box-shadow:0 8px 22px rgba(16,24,40,0.06);
}
.department-buttons a i{ font-size:28px; opacity:0.95; }
.department-buttons a:hover{ transform:translateY(-6px) scale(1.02); box-shadow:0 14px 30px rgba(16,24,40,0.12); }

/* Cards */
.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px;margin-bottom:18px}
.card{background:white;padding:16px;border-radius:12px;box-shadow:0 8px 24px rgba(16,24,40,0.04)}
.card h3{color:var(--accent-1);margin:0 0 8px 0;font-size:14px}
.card p{margin:0;font-size:28px;font-weight:800;color:#0f172a}

/* Table */
.table-container{background:white;padding:14px;border-radius:12px;box-shadow:0 8px 24px rgba(16,24,40,0.04);overflow:auto}
table{width:100%;border-collapse:collapse}
table th{background:var(--accent-1);color:white;padding:12px;font-weight:700;text-align:center}
table td{padding:10px;border-bottom:1px solid #f1f5f9;text-align:center;color:#0f172a;font-size:14px}
.status{padding:6px 12px;border-radius:20px;color:white;font-size:13px;font-weight:700}
.deployed{background:#10b981}
.pending{background:#f97316}

/* Empty state */
.empty-note{text-align:center;color:var(--muted);padding:20px}

/* Responsive */
@media(max-width:900px){
  .main{padding:16px}
  .department-buttons{grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px}
}
</style>
</head>
<body>

<!-- Sidebar (identical layout/size/spacing to adminpage.php sidebar) -->
<div class="sidebar">
    <h2>ADMIN</h2>

    <a href="adminpage.php" class="<?= basename($_SERVER['PHP_SELF']) === 'adminpage.php' ? 'active' : '' ?>">
        <i class="fa-solid fa-chart-line"></i>&nbsp; Dashboard
    </a>

    <a href="studentlistpage.php" class="<?= basename($_SERVER['PHP_SELF']) === 'studentlistpage.php' ? 'active' : '' ?>">
        <i class="fa-solid fa-user-graduate"></i>&nbsp; Students
    </a>

    <a href="adminprofile.php" class="<?= basename($_SERVER['PHP_SELF']) === 'adminprofile.php' ? 'active' : '' ?>">
        <i class="fa-solid fa-user"></i>&nbsp; Profile
    </a>

    <a href="departmentpage.php" class="<?= basename($_SERVER['PHP_SELF']) === 'departmentpage.php' ? 'active' : '' ?>">
        <i class="fa-solid fa-building-columns"></i>&nbsp; Departments
    </a>

    <a href="admin_ojt_monitoring.php" class="<?= basename($_SERVER['PHP_SELF']) === 'admin_ojt_monitoring.php' ? 'active' : '' ?>">
        <i class="fa-solid fa-location-crosshairs"></i>&nbsp; OJT Monitoring
    </a>

    <a href="admin_documents.php" class="<?= basename($_SERVER['PHP_SELF']) === 'admin_documents.php' ? 'active' : '' ?>">
        <i class="fa-solid fa-file-lines"></i>&nbsp; Documents
    </a>

    <a href="admin_deployments.php" class="<?= basename($_SERVER['PHP_SELF']) === 'admin_deployments.php' ? 'active' : '' ?>">
        <i class="fa-solid fa-building-circle-check"></i>&nbsp; Company Approval
    </a>

    <a href="adminlogout.php">
        <i class="fa-solid fa-right-from-bracket"></i>&nbsp; Logout
    </a>
</div>

<!-- MAIN -->
<div class="main">
    <div class="header">
        <div>
            <h1>Department Monitoring</h1>
            <p>Select a department to view students</p>
        </div>
        <button class="back-btn" onclick="window.location.href='adminpage.php'" style="background:var(--accent-1);color:white;border:none;padding:10px 14px;border-radius:8px;cursor:pointer;font-weight:700;">Back</button>
    </div>

    <!-- DEPARTMENT BUTTONS -->
    <div class="department-buttons">
        <a href="?department=COA"><i class="fa-solid fa-calculator"></i><span>COA</span></a>
        <a href="?department=CCST"><i class="fa-solid fa-microchip"></i><span>CCST</span></a>
        <a href="?department=CCSE"><i class="fa-solid fa-laptop-code"></i><span>CCSE</span></a>
        <a href="?department=CAS"><i class="fa-solid fa-flask"></i><span>CAS</span></a>
        <a href="?department=CTED"><i class="fa-solid fa-book-open-reader"></i><span>CTED</span></a>
        <a href="?department=HM"><i class="fa-solid fa-hotel"></i><span>HM</span></a>
        <a href="?department=BA"><i class="fa-solid fa-briefcase"></i><span>BA</span></a>
    </div>

    <?php if ($department !== ''): ?>
        <!-- DASHBOARD CARDS -->
        <div class="cards">
            <div class="card">
                <h3>Total Students</h3>
                <p><?= htmlspecialchars($totalStudents) ?></p>
            </div>
            <div class="card">
                <h3>Deployed Students</h3>
                <p><?= htmlspecialchars($deployedStudents) ?></p>
            </div>
        </div>

        <!-- TABLE -->
        <div class="table-container">
            <table>
                <tr>
                    <th>Student ID</th>
                    <th>Name</th>
                    <th>Department</th>
                    <th>OJT Company</th>
                    <th>Status</th>
                    <th>Deployment Date</th>
                </tr>

                <?php
                if (!empty($studentCursor)) {
                    foreach ($studentCursor as $row) {
                        $student_id = htmlspecialchars((string)($row['student_id'] ?? ''));
                        $first_name = htmlspecialchars($row['first_name'] ?? '');
                        $last_name  = htmlspecialchars($row['last_name'] ?? '');
                        $dept       = htmlspecialchars($row['department'] ?? '');
                        $company    = htmlspecialchars($row['ojt_company'] ?? '');
                        $status     = (string)($row['ojt_status'] ?? '');
                        $deployment_date_raw = $row['deployment_date'] ?? null;
                        $deployment_date_formatted = formatDeploymentDate($deployment_date_raw);
                        ?>
                        <tr>
                            <td><?= $student_id ?></td>
                            <td><?= $first_name ?> <?= $last_name ?></td>
                            <td><?= $dept ?></td>
                            <td><?= $company !== '' ? $company : 'No Company' ?></td>
                            <td>
                                <?php if ($status === 'Deployed'): ?>
                                    <span class="status deployed">Deployed</span>
                                <?php else: ?>
                                    <span class="status pending">Pending</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= $deployment_date_formatted ?? 'Not Yet Deployed' ?>
                            </td>
                        </tr>
                    <?php
                    } // end foreach
                } else {
                    echo '<tr><td colspan="6" class="empty-note">No students found for this department.</td></tr>';
                }
                ?>
            </table>
        </div>
    <?php endif; ?>

</div>

</body>
</html>