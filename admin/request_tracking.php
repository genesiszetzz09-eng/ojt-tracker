<?php

session_start();
require_once __DIR__ . "/../admin_access.php";

if (!isset($_SESSION['admin']) && !isset($_SESSION['superadmin'])) {
    http_response_code(403);
    exit("Unauthorized access.");
}
enforceSippCoordinatorPageAccess();

include __DIR__ . "/../db_connect.php";

if(isset($_POST['student_id'])){

    $student_id = $_POST['student_id'];

    mysqli_query($conn,
    "UPDATE students SET
    tracking_request='1'
    WHERE student_id='$student_id'");

}

header("Location: admin_ojt_monitoring.php");

?>