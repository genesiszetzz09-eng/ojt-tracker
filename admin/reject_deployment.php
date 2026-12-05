<?php
session_start();
require_once __DIR__ . "/../admin_access.php";

if (!isset($_SESSION['admin']) && !isset($_SESSION['superadmin'])) {
    http_response_code(403);
    exit("Unauthorized access.");
}
enforceSippCoordinatorPageAccess();

include __DIR__ . "/../db_connect.php";

$id = $_POST['id'];

mysqli_query($conn, "
UPDATE deployments
SET status='Rejected'
WHERE id='$id'
");

header("Location: admin_deployments.php");
exit();
?>