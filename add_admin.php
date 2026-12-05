<?php
session_start();
include "db_connect.php";

if (!isset($_SESSION['superadmin'])) {
    header("Location: superadminlogin.php");
    exit();
}

$error = "";
$success = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fullname = trim($_POST['fullname'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = trim($_POST['password'] ?? '');
    $department = trim($_POST['department'] ?? '');

    if ($fullname === '' || $username === '' || $email === '' || $password === '' || $department === '') {
        $error = "Please fill in all fields.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Please enter a valid email address.";
    } elseif (strlen($password) < 4) {
        $error = "Password must be at least 4 characters long.";
    } else {
        try {
            $adminsColl = getAdminsCollection();

            $existingAdmin = $adminsColl->findOne([
                '$or' => [
                    ['username' => [
                        '$regex' => new MongoDB\BSON\Regex('^' . preg_quote($username, '/') . '$', 'i')
                    ]],
                    ['email' => $email],
                    ['email_address' => $email]
                ]
            ]);

            if ($existingAdmin) {
                $error = "That username or email is already in use.";
            } else {
                $insertResult = $adminsColl->insertOne([
                    'fullname' => $fullname,
                    'username' => $username,
                    'email' => $email,
                    'password' => $password,
                    'department' => $department,
                    'created_at' => date('Y-m-d H:i:s')
                ]);

                if ($insertResult->getInsertedCount() > 0) {
                    echo "
                    <script>
                        alert('Admin added successfully');
                        window.location='manage_admins.php';
                    </script>
                    
                    ";
                    exit();
                } else {
                    $error = "Failed to add admin. Please try again.";
                }
            }
        } catch (Throwable $e) {
            error_log('add_admin.php error: ' . $e->getMessage());
            $error = "Failed to add admin. Please try again.";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Add Admin</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
*{margin:0;padding:0;box-sizing:border-box;font-family:Arial, Helvetica, sans-serif;}
body{background:#eef2f7;display:flex;}
.sidebar{width:260px;height:100vh;background:linear-gradient(180deg,#145214,#1f7a1f);position:fixed;left:0;top:0;color:white;padding:20px;overflow:auto;box-shadow:5px 0 20px rgba(0,0,0,0.1);}
.sidebar h2{text-align:center;margin-bottom:35px;font-size:28px;letter-spacing:1px;font-weight:bold;}
.sidebar a{display:flex;align-items:center;gap:12px;color:white;text-decoration:none;padding:14px 16px;margin-bottom:12px;border-radius:12px;transition:0.3s;font-weight:bold;font-size:15px;}
.sidebar a:hover,.sidebar a.active{background:rgba(144, 238, 144, 0.22);box-shadow:0 0 0 1px rgba(255,255,255,0.15), 0 0 16px rgba(144,238,144,0.38);transform:translateX(6px);border-left:3px solid #d9fdd9;}
.sidebar::-webkit-scrollbar{width:7px;}
.sidebar::-webkit-scrollbar-thumb{background:rgba(255,255,255,0.3);border-radius:10px;}
.main{margin-left:260px;width:calc(100% - 260px);padding:25px;}
.header{background:white;padding:25px;border-radius:20px;display:flex;justify-content:space-between;align-items:center;margin-bottom:25px;box-shadow:0 10px 25px rgba(0,0,0,0.08);}
.header h1{color:#145214;font-size:32px;}
.header p{color:#666;margin-top:5px;}
.back-btn{background:#145214;color:white;padding:12px 18px;border-radius:12px;text-decoration:none;font-weight:bold;display:inline-flex;align-items:center;gap:8px;transition:0.3s;}
.back-btn:hover{background:#1f7a1f;transform:translateY(-2px);}
.form-card{background:white;padding:25px;border-radius:20px;box-shadow:0 10px 25px rgba(0,0,0,0.08);}
.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:20px;}
.form-group{display:flex;flex-direction:column;gap:8px;}
.form-group label{font-weight:bold;color:#145214;}
.form-group input,.form-group select{padding:13px 14px;border:1px solid #ccc;border-radius:12px;outline:none;transition:0.3s;font-size:14px;}
.form-group input:focus,.form-group select:focus{border-color:#145214;box-shadow:0 0 10px rgba(20,82,20,0.2);}
.form-actions{display:flex;gap:12px;margin-top:25px;}
.submit-btn,.cancel-btn{padding:13px 20px;border:none;border-radius:12px;text-decoration:none;font-weight:bold;cursor:pointer;transition:0.3s;display:inline-flex;align-items:center;gap:8px;}
.submit-btn{background:linear-gradient(45deg,#145214,#1f7a1f);color:white;}
.submit-btn:hover{transform:translateY(-2px);box-shadow:0 10px 20px rgba(0,0,0,0.15);}
.cancel-btn{background:#e5e7eb;color:#333;}
.cancel-btn:hover{background:#d1d5db;}
.alert{padding:14px 16px;border-radius:12px;margin-bottom:20px;font-weight:bold;}
.alert-error{background:#fee2e2;color:#b91c1c;}
.alert-success{background:#dcfce7;color:#166534;}
@media(max-width:900px){.header{flex-direction:column;align-items:flex-start;gap:15px;}.form-grid{grid-template-columns:1fr;}}
@media(max-width:768px){body{flex-direction:column;}.sidebar{position:relative;width:100%;height:auto;}.main{margin-left:0;width:100%;}}
</style>
</head>
<body>
<div class="sidebar">
    <h2>SUPERADMIN</h2>
    <a href="superadmin.php"><i class="fa-solid fa-chart-line"></i>Dashboard</a>
    <a href="manage_students.php"><i class="fa-solid fa-user-graduate"></i>Students</a>
    <a href="manage_admins.php" class="active"><i class="fa-solid fa-user-shield"></i>Admins</a>
    <a href="manage_advisers.php"><i class="fa-solid fa-user-tie"></i>Advisers</a>
    <a href="manage_departments.php"><i class="fa-solid fa-building-columns"></i>Departments</a>
    <a href="manage_companies.php"><i class="fa-solid fa-building"></i>Companies</a>
    <a href="reports.php"><i class="fa-solid fa-chart-pie"></i>Reports</a>
    <a href="logout.php"><i class="fa-solid fa-right-from-bracket"></i>Logout</a>
</div>

<div class="main">
    <div class="header">
        <div>
            <h1><i class="fa-solid fa-user-plus"></i> Add New Admin</h1>
            <p>Create a new admin account with unique credentials</p>
        </div>
        <a href="manage_admins.php" class="back-btn"><i class="fa-solid fa-arrow-left"></i> Back</a>
    </div>

    <div class="form-card">
        <?php if ($error !== ''): ?>
            <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="POST">
            <div class="form-grid">
                <div class="form-group">
                    <label for="fullname">Full Name</label>
                    <input type="text" id="fullname" name="fullname" placeholder="Enter full name" value="<?= htmlspecialchars($_POST['fullname'] ?? '') ?>" required>
                </div>

                <div class="form-group">
                    <label for="username">Username</label>
                    <input type="text" id="username" name="username" placeholder="Enter username" value="<?= htmlspecialchars($_POST['username'] ?? '') ?>" required>
                </div>

                <div class="form-group">
                    <label for="email">Email Address</label>
                    <input type="email" id="email" name="email" placeholder="Enter email address" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required>
                </div>

                <div class="form-group">
                    <label for="password">Password</label>
                    <input type="password" id="password" name="password" placeholder="Enter password" required>
                </div>

                <div class="form-group">
                    <label for="department">Department</label>
                    <select id="department" name="department" required>
                        <option value="">Select department</option>
                        <option value="COA" <?= (($_POST['department'] ?? '') === 'COA') ? 'selected' : '' ?>>COA</option>
                        <option value="CCST" <?= (($_POST['department'] ?? '') === 'CCST') ? 'selected' : '' ?>>CCST</option>
                        <option value="CCSE" <?= (($_POST['department'] ?? '') === 'CCSE') ? 'selected' : '' ?>>CCSE</option>
                        <option value="CAS" <?= (($_POST['department'] ?? '') === 'CAS') ? 'selected' : '' ?>>CAS</option>
                        <option value="CTED" <?= (($_POST['department'] ?? '') === 'CTED') ? 'selected' : '' ?>>CTED</option>
                        <option value="HM" <?= (($_POST['department'] ?? '') === 'HM') ? 'selected' : '' ?>>HM</option>
                        <option value="BA" <?= (($_POST['department'] ?? '') === 'BA') ? 'selected' : '' ?>>BA</option>
                    </select>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="submit-btn"><i class="fa-solid fa-floppy-disk"></i> Save Admin</button>
                <a href="manage_admins.php" class="cancel-btn"><i class="fa-solid fa-xmark"></i> Cancel</a>
            </div>
        </form>
    </div>
</div>
</body>
</html>
