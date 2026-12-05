<?php
session_start();
include __DIR__ . "/../db_connect.php";

/* =========================
CHECK LOGIN
========================= */

if (
    !isset($_SESSION['adviser']) &&
    !isset($_SESSION['superadmin'])
) {
    header("Location: adviserlogin.php");
    exit();
}

/* =========================
CHECK student_id
========================= */

if (!isset($_GET['student_id']) || trim((string)$_GET['student_id']) === '') {
    die("No student selected.");
}

$student_id = trim((string)$_GET['student_id']);

/* =========================
GET STUDENT
========================= */

$studentsColl = $conn->selectCollection('students');

if (isset($_SESSION['adviser'])) {
    $department = trim((string)($_SESSION['department'] ?? ''));
    $filter = ['student_id' => $student_id];

    if ($department !== '') {
        $filter['department'] = $department;
    }
} else {
    $filter = ['student_id' => $student_id];
}

try {
    $row = $studentsColl->findOne($filter);
} catch (Throwable $e) {
    error_log('edit_superstudent.php load error: ' . $e->getMessage());
    $row = null;
}

/* =========================
CHECK IF FOUND
========================= */

if (!$row) {
    die("Student not found.");
}

$firstName = isset($row['first_name']) ? (string)$row['first_name'] : '';
$lastName = isset($row['last_name']) ? (string)$row['last_name'] : '';
$academicProgram = isset($row['academic_program']) ? (string)$row['academic_program'] : '';
$emailAddress = isset($row['email_address']) ? (string)$row['email_address'] : '';
$departmentValue = isset($row['department']) ? (string)$row['department'] : '';
$ojtStatus = isset($row['ojt_status']) ? (string)$row['ojt_status'] : 'Pending';

/* =========================
UPDATE STUDENT (only allowed fields)
========================= */

if (isset($_POST['update'])) {
    $first_name = trim((string)($_POST['first_name'] ?? ''));
    $last_name = trim((string)($_POST['last_name'] ?? ''));
    $academic_program = trim((string)($_POST['academic_program'] ?? ''));
    $email_address = trim((string)($_POST['email_address'] ?? ''));
    $department = trim((string)($_POST['department'] ?? ''));
    $ojt_status = trim((string)($_POST['ojt_status'] ?? 'Pending'));

    try {
        // Only update the allowed fields that are shown in the students table
        $studentsColl->updateOne(
            ['student_id' => $student_id],
            ['$set' => [
                'first_name' => $first_name,
                'last_name' => $last_name,
                'email_address' => $email_address,
                'academic_program' => $academic_program,
                'department' => $department,
                'ojt_status' => $ojt_status
            ]]
        );

        echo "
        <script>
            alert('Student updated successfully');
        </script>
        ";

        if (isset($_SESSION['superadmin'])) {
            echo "
            <script>
                window.location='manage_students.php';
            </script>
            ";
        } else {
            echo "
            <script>
                window.location='adviserpage.php';
            </script>
            ";
        }

        exit();
    } catch (Throwable $e) {
        error_log('edit_superstudent.php update error: ' . $e->getMessage());
        echo "
        <script>
            alert('Failed to update student');
        </script>
        ";
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Edit Student</title>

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
    padding:40px;
}

/* CONTAINER */

.container{
    max-width:700px;
    margin:auto;
    background:white;
    padding:35px;
    border-radius:20px;
    box-shadow:0 10px 25px rgba(0,0,0,0.08);
}

.container h1{
    color:#145214;
    margin-bottom:25px;
    text-align:center;
}

/* FORM */

.form-group{
    margin-bottom:20px;
}

.form-group label{
    display:block;
    margin-bottom:8px;
    font-weight:bold;
    color:#145214;
}

.form-group input,
.form-group select{
    width:100%;
    padding:13px;
    border:1px solid #ccc;
    border-radius:10px;
    outline:none;
    transition:0.3s;
}

.form-group input:focus,
.form-group select:focus{
    border-color:#145214;
    box-shadow:0 0 8px rgba(20,82,20,0.2);
}

/* BUTTONS */

.button-group{
    display:flex;
    gap:15px;
    margin-top:25px;
}

.save-btn{
    flex:1;
    background:#145214;
    color:white;
    border:none;
    padding:14px;
    border-radius:12px;
    cursor:pointer;
    font-size:15px;
    transition:0.3s;
}

.save-btn:hover{
    background:#1f7a1f;
}

.back-btn{
    flex:1;
    background:#999;
    color:white;
    text-decoration:none;
    text-align:center;
    padding:14px;
    border-radius:12px;
    transition:0.3s;
}

.back-btn:hover{
    background:#777;
}

</style>
</head>
<body>

<div class="container">

    <h1>
        <i class="fa-solid fa-pen-to-square"></i>
        Edit Student
    </h1>

    <form method="POST">

        <!-- STUDENT ID (readonly) -->

        <div class="form-group">
            <label>Student ID</label>
            <input type="text"
                   name="student_id_display"
                   value="<?= htmlspecialchars($student_id, ENT_QUOTES) ?>"
                   readonly>
        </div>

        <!-- FIRST NAME -->

        <div class="form-group">

            <label>First Name</label>

            <input type="text"
            name="first_name"
            value="<?= htmlspecialchars($firstName, ENT_QUOTES) ?>"
            required>

        </div>

        <!-- LAST NAME -->

        <div class="form-group">

            <label>Last Name</label>

            <input type="text"
            name="last_name"
            value="<?= htmlspecialchars($lastName, ENT_QUOTES) ?>"
            required>

        </div>

        <!-- EMAIL -->

        <div class="form-group">

            <label>Email Address</label>

            <input type="email"
            name="email_address"
            value="<?= htmlspecialchars($emailAddress, ENT_QUOTES) ?>"
            required>

        </div>

        <!-- PROGRAM -->

        <div class="form-group">

            <label>Academic Program</label>

            <input type="text"
            name="academic_program"
            value="<?= htmlspecialchars($academicProgram, ENT_QUOTES) ?>"
            required>

        </div>

        <!-- DEPARTMENT -->

        <div class="form-group">

            <label>Department</label>

            <input type="text"
            name="department"
            value="<?= htmlspecialchars($departmentValue, ENT_QUOTES) ?>"
            required>

        </div>

        <!-- STATUS -->

        <div class="form-group">

            <label>OJT Status</label>

            <select name="ojt_status">

                <option value="Pending"
                <?= $ojtStatus === "Pending" ? "selected" : "" ?>>
                Pending
                </option>

                <option value="Deployed"
                <?= $ojtStatus === "Deployed" ? "selected" : "" ?>>
                Deployed
                </option>

            </select>

        </div>

        <!-- BUTTONS -->

        <div class="button-group">

            <button type="submit"
            name="update"
            class="save-btn">

            <i class="fa-solid fa-floppy-disk"></i>
            Save Changes

            </button>

            <a href="manage_students.php"
            class="back-btn">

            <i class="fa-solid fa-arrow-left"></i>
            Back

            </a>

        </div>

    </form>

</div>

</body>
</html>