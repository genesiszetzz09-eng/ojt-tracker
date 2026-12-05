<?php
session_start();
require_once __DIR__ . "/../admin_access.php";

if (!isset($_SESSION['admin']) && !isset($_SESSION['superadmin'])) {
    http_response_code(403);
    exit("Unauthorized access.");
}
enforceSippCoordinatorPageAccess();

include __DIR__ . "/../db_connect.php";

$id = $_POST['student_id'];

mysqli_query($conn,
"UPDATE students SET ojt_status='Rejected' WHERE student_id='$id'");

header("Location: adminpage.php");
exit();
?>