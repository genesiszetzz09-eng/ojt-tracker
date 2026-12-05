<?php
session_start();
require_once __DIR__ . "/../admin_access.php";

if (!isset($_SESSION['admin']) && !isset($_SESSION['superadmin'])) {
    http_response_code(403);
    exit("Unauthorized access.");
}
enforceSippCoordinatorPageAccess();

include __DIR__ . "/../db_connect.php";

$id = $_POST['id'] ?? null;

if(!$id){
    die("Invalid request");
}

/*
GET DEPLOYMENT DATA
*/
$get = mysqli_query($conn, "
SELECT * FROM deployments WHERE id='$id'
");

$row = mysqli_fetch_assoc($get);

if(!$row){
    die("Deployment not found");
}

$student_id = $row['student_id'];
$company = $row['company_name'];

/*
1. UPDATE DEPLOYMENT STATUS
*/
mysqli_query($conn, "
UPDATE deployments
SET status='Approved'
WHERE id='$id'
");

/*
2. UPDATE STUDENT STATUS (IMPORTANT FIX)
*/
mysqli_query($conn, "
UPDATE students
SET 
ojt_status='Deployed',
ojt_company='$company',
deployment_date=NOW()
WHERE student_id='$student_id'
");

/*
3. SEND EMAIL
*/
$getStudent = mysqli_query($conn, "
SELECT email_address FROM students
WHERE student_id='$student_id'
");

$student = mysqli_fetch_assoc($getStudent);

$email = $student['email_address'];

if($email){

    $subject = "OJT Deployment Approved";

    $message = "
Congratulations!

Your OJT deployment at $company has been APPROVED.

You are now officially deployed.
";

    $headers = "From: ojtracksystem@gmail.com";

    mail($email, $subject, $message, $headers);
}

header("Location: admin_deployments.php");
exit();
?>