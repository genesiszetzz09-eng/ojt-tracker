
<?php

session_start();
include __DIR__ . "/../db_connect.php";
require_once __DIR__ . "/../admin_access.php";

if (!isset($_SESSION['admin'])) {
    header("Location: ../main_login.php");
    exit();
}
enforceSippCoordinatorPageAccess();

// Check if student ID was submitted
if (isset($_POST['student_id']) && !empty($_POST['student_id'])) {

    $student_id = trim($_POST['student_id']);

    try {

        // Select the students collection
        $studentsColl = $conn->selectCollection('students');

        // Update OJT status to Rejected
        $student = $studentsColl->findOne(['student_id' => $student_id]);
        if ($student === null) {
            error_log("OJT Rejection: Student not found - " . $student_id);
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
                    ['$set' => ['ojt_status' => 'Rejected']],
                    ['session' => $session]
                );
                if ($result->getMatchedCount() !== 1) {
                    throw new RuntimeException('Student OJT status was not updated.');
                }
                if (!logAccountActivity(
                    'admin',
                    (string)$admin,
                    'Decline',
                    'Rejected the student OJT status request.',
                    $affectedStudent,
                    ['session' => $session]
                )) {
                    throw new RuntimeException('Student OJT rejection activity could not be logged.');
                }
                $session->commitTransaction();
            } catch (Throwable $writeError) {
                try {
                    $session->abortTransaction();
                } catch (Throwable $abortError) {
                    error_log('Unable to abort OJT rejection transaction: ' . $abortError->getMessage());
                }
                throw $writeError;
            }
        }

    } catch (Throwable $e) {

        error_log(
            "OJT Rejection Error: " . $e->getMessage()
        );
    }
}

// Return to admin page
header("Location: adminpage.php");
exit();

?>
