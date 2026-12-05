<?php
session_start();
include __DIR__ . "/../db_connect.php";
require_once __DIR__ . "/../admin_access.php";

// ADMIN SESSION CHECK
if (!isset($_SESSION['admin'])) {
    header("Location: ../main_login.php");
    exit();
}
enforceSippCoordinatorPageAccess();

try {
    $deployColl = $conn->selectCollection('deployments');
    $studentsColl = $conn->selectCollection('students');

    // Fetch deployments ordered by newest first
    $cursor = $deployColl->find([], ['sort' => ['_id' => -1]]);
} catch (Throwable $e) {
    error_log('admin_deployments.php DB error: ' . $e->getMessage());
    $cursor = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Admin Deployment Management</title>
<style>
*{margin:0;padding:0;box-sizing:border-box;font-family:Arial, Helvetica, sans-serif;}
body{background:#f4f6f9;min-height:100vh;}
.header{width:100%;background:#1f7a1f;color:white;padding:20px 40px;display:flex;justify-content:space-between;align-items:center;box-shadow:0 4px 10px rgba(0,0,0,0.1);}
.header h1{font-size:28px;}
.back-btn{padding:10px 18px;background:#111;color:white;border:none;border-radius:8px;cursor:pointer;transition:0.3s;}
.back-btn:hover{background:#333;}
.container{padding:30px;}
.table-card{background:white;border-radius:18px;padding:25px;box-shadow:0 8px 25px rgba(0,0,0,0.08);overflow:auto;}
.title{margin-bottom:20px;color:#1f7a1f;font-size:24px;font-weight:bold;}
table{width:100%;border-collapse:collapse;}
th{background:#1f7a1f;color:white;padding:15px;font-size:15px;}
td{padding:14px;border-bottom:1px solid #eee;text-align:center;font-size:14px;}
tr:hover{background:#f9f9f9;}
.pending{color:orange;font-weight:bold;}
.approved{color:green;font-weight:bold;}
.rejected{color:red;font-weight:bold;}
.action-buttons{display:flex;justify-content:center;gap:8px;}
.approve-btn{background:#1f7a1f;color:white;border:none;padding:8px 14px;border-radius:8px;cursor:pointer;transition:0.3s;}
.approve-btn:hover{background:#145214;}
.reject-btn{background:#d11a2a;color:white;border:none;padding:8px 14px;border-radius:8px;cursor:pointer;transition:0.3s;}
.reject-btn:hover{background:#a10f1c;}
@media(max-width:768px){
    .header{flex-direction:column;gap:10px;text-align:center;}
    .table-card{padding:15px;}
    table{min-width:900px;}
}
</style>
</head>
<body>

<!-- HEADER -->
<div class="header">
    <h1>OJT Deployment Admin Panel</h1>
    <button class="back-btn" onclick="window.location.href='adminpage.php'">Back</button>
</div>

<!-- CONTENT -->
<div class="container">
    <div class="table-card">
        <div class="title">Student Deployment Requests</div>

        <table>
            <tr>
                <th>Student ID</th>
                <th>Name</th>
                <th>Company</th>
                <th>Program</th>
                <th>Latitude</th>
                <th>Longitude</th>
                <th>Status</th>
                <th>Actions</th>
            </tr>

            <?php foreach ($cursor as $row):
                // deployment document fields
                $depId = isset($row['_id']) ? (string)$row['_id'] : '';
                $student_id = $row['student_id'] ?? '';
                $company_name = $row['company_name'] ?? '';
                $program = $row['program'] ?? '';
                $latitude = $row['latitude'] ?? '';
                $longitude = $row['longitude'] ?? '';
                $status = $row['status'] ?? '';

                // lookup student name
                $studentName = '';
                if (!empty($student_id)) {
                    try {
                        $stu = $studentsColl->findOne(['student_id' => $student_id], ['projection' => ['first_name' => 1, 'last_name' => 1]]);
                        if ($stu) {
                            $studentName = trim(($stu['first_name'] ?? '') . ' ' . ($stu['last_name'] ?? ''));
                        }
                    } catch (Throwable $e) {
                        // ignore lookup error
                    }
                }
            ?>
            <tr>
                <td><?= htmlspecialchars($student_id) ?></td>
                <td><?= htmlspecialchars($studentName) ?></td>
                <td><?= htmlspecialchars($company_name) ?></td>
                <td><?= htmlspecialchars($program) ?></td>
                <td><?= htmlspecialchars($latitude) ?></td>
                <td><?= htmlspecialchars($longitude) ?></td>
                <td class="<?= htmlspecialchars(strtolower($status)) ?>"><?= htmlspecialchars($status) ?></td>
                <td>
                    <?php if (strtolower(trim($status)) === 'pending'): ?>
                        <div class="action-buttons">
                            <!-- APPROVE -->
                            <form action="approve_ojt.php" method="POST" style="margin:0;">
                                <input type="hidden" name="id" value="<?= htmlspecialchars($depId) ?>">
                                <button type="submit" class="approve-btn">Approve</button>
                            </form>

                            <!-- REJECT -->
                            <form action="reject_deployment.php" method="POST" style="margin:0;">
                                <input type="hidden" name="id" value="<?= htmlspecialchars($depId) ?>">
                                <button type="submit" class="reject-btn">Reject</button>
                            </form>
                        </div>
                    <?php else: ?>
                        No Actions
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>

        </table>
    </div>
</div>

</body>
</html>