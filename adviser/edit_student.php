<<?php
session_start();
include __DIR__ . "/../db_connect.php";

/* =========================
CHECK LOGIN
========================= */

if(
    !isset($_SESSION['adviser']) &&
    !isset($_SESSION['superadmin'])
){
    header("Location: adviserlogin.php");
    exit();
}

/* =========================
CHECK student_id
========================= */

if(!isset($_GET['student_id'])){

    die("No student selected.");

}

$student_id = mysqli_real_escape_string(
    $conn,
    $_GET['student_id']
);

/* =========================
GET STUDENT
========================= */

if(isset($_SESSION['adviser'])){

    // ADVISER CAN ONLY EDIT
    // STUDENTS IN THEIR DEPARTMENT

    $department = $_SESSION['department'];

    $query = mysqli_query($conn,

    "SELECT * FROM students

    WHERE student_id='$student_id'
    AND department='$department'");

} else {

    // SUPERADMIN CAN EDIT ALL

    $query = mysqli_query($conn,

    "SELECT * FROM students

    WHERE student_id='$student_id'");

}

$row = mysqli_fetch_assoc($query);

/* =========================
CHECK IF FOUND
========================= */

if(!$row){

    die("Student not found.");

}

/* =========================
UPDATE STUDENT
========================= */

if(isset($_POST['update'])){

    $first_name = mysqli_real_escape_string(
        $conn,
        $_POST['first_name']
    );

    $last_name = mysqli_real_escape_string(
        $conn,
        $_POST['last_name']
    );

    $academic_program = mysqli_real_escape_string(
        $conn,
        $_POST['academic_program']
    );

    $ojt_company = mysqli_real_escape_string(
        $conn,
        $_POST['ojt_company']
    );

    $ojt_status = mysqli_real_escape_string(
        $conn,
        $_POST['ojt_status']
    );

    $documents_complete = mysqli_real_escape_string(
        $conn,
        $_POST['documents_complete']
    );

    mysqli_query($conn,

    "UPDATE students SET

    first_name='$first_name',
    last_name='$last_name',
    academic_program='$academic_program',
    ojt_company='$ojt_company',
    ojt_status='$ojt_status',
    documents_complete='$documents_complete'

    WHERE student_id='$student_id'");

    echo "
    <script>

        alert('Student updated successfully');

    </script>
    ";

    // REDIRECT BASED ON USER

    if(isset($_SESSION['superadmin'])){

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

        <!-- FIRST NAME -->

        <div class="form-group">

            <label>First Name</label>

            <input type="text"
            name="first_name"
            value="<?= $row['first_name'] ?>"
            required>

        </div>

        <!-- LAST NAME -->

        <div class="form-group">

            <label>Last Name</label>

            <input type="text"
            name="last_name"
            value="<?= $row['last_name'] ?>"
            required>

        </div>

        <!-- PROGRAM -->

        <div class="form-group">

            <label>Academic Program</label>

            <input type="text"
            name="academic_program"
            value="<?= $row['academic_program'] ?>"
            required>

        </div>

        <!-- COMPANY -->

        <div class="form-group">

            <label>OJT Company</label>

            <input type="text"
            name="ojt_company"
            value="<?= $row['ojt_company'] ?>">

        </div>

        <!-- STATUS -->

        <div class="form-group">

            <label>OJT Status</label>

            <select name="ojt_status">

                <option value="Pending"
                <?= $row['ojt_status']=="Pending" ? "selected" : "" ?>>
                Pending
                </option>

                <option value="Deployed"
                <?= $row['ojt_status']=="Deployed" ? "selected" : "" ?>>
                Deployed
                </option>

            </select>

        </div>

        <!-- DOCUMENTS -->

        <div class="form-group">

            <label>Documents Complete</label>

            <select name="documents_complete">

                <option value="1"
                <?= $row['documents_complete']==1 ? "selected" : "" ?>>
                Complete
                </option>

                <option value="0"
                <?= $row['documents_complete']==0 ? "selected" : "" ?>>
                Incomplete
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

            <a href="adviserpage.php"
            class="back-btn">

            <i class="fa-solid fa-arrow-left"></i>
            Back

            </a>

        </div>

    </form>

</div>

</body>
</html>