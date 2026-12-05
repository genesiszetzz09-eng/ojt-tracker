
<?php

session_start();
include __DIR__ . "/../db_connect.php";
require_once __DIR__ . "/../admin_access.php";

if (!isset($_SESSION['admin'])) {
    header("Location: ../main_login.php");
    exit();
}
enforceSippCoordinatorPageAccess();

use MongoDB\BSON\ObjectId;

// Get student ID
if (isset($_POST['student_id']) && !empty($_POST['student_id'])) {

    $student_id = trim($_POST['student_id']);

    try {

        // Select students collection
        $studentsColl = $conn->selectCollection('students');

        // Update student OJT status
        $student = $studentsColl->findOne(['student_id' => $student_id]);
        if ($student === null) {
            error_log("OJT Deployment: Student not found - " . $student_id);
        } else {
            $studentName = trim(
                (string)($student['first_name'] ?? $student['firstname'] ?? '') . ' ' .
                (string)($student['last_name'] ?? $student['lastname'] ?? '')
            );
            $studentName = $studentName !== '' ? $studentName : $student_id;
            $studentNumber = trim((string)($student['student_number'] ?? $student['student_id'] ?? $student_id));
            $affectedStudent = $studentName;
            if ($studentNumber !== '' && $studentNumber !== $studentName) {
                $affectedStudent .= ' (Student No. ' . $studentNumber . ')';
            }

            $admin = $_SESSION['admin'];
            if (is_array($admin)) {
                $admin = $admin['fullname']
                    ?? $admin['full_name']
                    ?? $admin['name']
                    ?? $admin['username']
                    ?? 'Admin';
            }

            $session = $client->startSession();
            $session->startTransaction();
            try {
                $result = $studentsColl->updateOne(
                    ['_id' => $student['_id']],
                    ['$set' => ['ojt_status' => 'Deployed']],
                    ['session' => $session]
                );
                if ($result->getMatchedCount() !== 1) {
                    throw new RuntimeException('Student deployment status was not updated.');
                }
                if (!logAccountActivity(
                    'admin',
                    (string)$admin,
                    'Edit',
                    'Set the student OJT status to Deployed.',
                    $affectedStudent,
                    ['session' => $session]
                )) {
                    throw new RuntimeException('Student deployment activity could not be logged.');
                }
                $session->commitTransaction();
            } catch (Throwable $writeError) {
                try {
                    $session->abortTransaction();
                } catch (Throwable $abortError) {
                    error_log('Unable to abort OJT deployment transaction: ' . $abortError->getMessage());
                }
                throw $writeError;
            }
        }

    } catch (Throwable $e) {

        error_log(
            "OJT Deployment Error: " . $e->getMessage()
        );
    }
}

// Return to admin page
header("Location: adminpage.php");
exit();

?>
