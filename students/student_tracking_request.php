
<?php

session_start();

require_once __DIR__ . "/../db_connect.php";

header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

date_default_timezone_set("Asia/Manila");


/* ============================================================
   STUDENT SECURITY
============================================================ */

if (!isset($_SESSION["student_id"])) {

    http_response_code(401);

    echo json_encode([
        "success" => false,
        "message" => "Student is not logged in."
    ]);

    exit();
}


$studentId =
    trim(
        (string)$_SESSION["student_id"]
    );


/* ============================================================
   DATABASE
============================================================ */

try {

    $studentsCollection =
        $conn->selectCollection("students");


    $student =
        $studentsCollection->findOne([
            "student_id" => $studentId
        ]);


    if (!$student) {

        echo json_encode([
            "success" => false,
            "message" => "Student record not found."
        ]);

        exit();
    }


    $requestStatus =
        strtolower(
            trim(
                (string)(
                    $student->tracking_request_status
                    ?? ""
                )
            )
        );


    echo json_encode([

        "success" => true,

        "request_status" =>
            $requestStatus,

        "tracking_active" =>
            !empty(
                $student->location_tracking_active
            ),

        "location_permission" =>
            !empty(
                $student->location_permission
            )

    ]);

} catch (Throwable $e) {

    error_log(
        "Student tracking request error: " .
        $e->getMessage()
    );

    http_response_code(500);

    echo json_encode([

        "success" => false,

        "message" =>
            "Unable to check tracking request."

    ]);
}

