<?php
session_start();
require_once __DIR__ . '/../db_connect.php';

// CHECK SESSION
if(!isset($_SESSION['student_id'])){
    die("No student session found");
}

$student_id = $_SESSION['student_id'];

// GET DATA
$company_name = $_POST['company_name'];
$program = $_POST['program'];
$latitude = $_POST['latitude'];
$longitude = $_POST['longitude'];

// OPTIONAL: validate program match (important)
$student_program = $_SESSION['program'] ?? null;

if($student_program && $student_program !== $program){
    die("Invalid company for your program");
}

// PREPARED STATEMENT (SECURE)
$stmt = $conn->prepare("
    INSERT INTO deployments  
    (student_id, company_name, program, latitude, longitude, status)
    VALUES (?, ?, ?, ?, ?, 'Pending')
");

$stmt->bind_param(
    "issdd",
    $student_id,
    $company_name,
    $program,
    $latitude,
    $longitude
);

if($stmt->execute()){
    echo "success";
} else {
    echo "error: " . $stmt->error;
}

$stmt->close();
$conn->close();
?>