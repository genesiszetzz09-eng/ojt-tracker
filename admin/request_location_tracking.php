
<?php

session_start();

require_once __DIR__ . "/../db_connect.php";
require_once __DIR__ . "/../admin_access.php";

header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

date_default_timezone_set("Asia/Manila");


/* ============================================================
   ADMIN SECURITY
============================================================ */

if (
    !isset($_SESSION["admin"]) &&
    !isset($_SESSION["superadmin"])
) {
    http_response_code(401);

    echo json_encode([
        "success" => false,
        "message" => "Unauthorized."
    ]);

    exit();
}

enforceSippCoordinatorPageAccess();


/* ============================================================
   GET STUDENT ID
============================================================ */

$studentId = trim(
    (string)($_POST["student_id"] ?? "")
);

if ($studentId === "") {

    http_response_code(400);

    echo json_encode([
        "success" => false,
        "message" => "Student ID is required."
    ]);

    exit();
}


/* ============================================================
   OJT HOURS
============================================================ */

$now = new DateTime(
    "now",
    new DateTimeZone("Asia/Manila")
);

$hour = (int)$now->format("G");

if ($hour < 8 || $hour >= 17) {

    echo json_encode([
        "success" => false,
        "message" =>
            "Location tracking requests can only be sent during OJT hours (8:00 AM - 5:00 PM)."
    ]);

    exit();
}


/* ============================================================
   DATABASE
============================================================ */

try {

    $studentsCollection =
        $conn->selectCollection("students");


    /* ========================================================
       FIND STUDENT
    ======================================================== */

    $student =
        $studentsCollection->findOne([
            "student_id" => $studentId
        ]);


    if (!$student) {

        echo json_encode([
            "success" => false,
            "message" => "Student not found."
        ]);

        exit();
    }

    if (!currentAdminCanAccessStudent($student)) {
        http_response_code(404);
        echo json_encode([
            "success" => false,
            "message" => "Student not found."
        ]);
        exit();
    }


    /* ========================================================
       CHECK CURRENT REQUEST
    ======================================================== */

    $currentStatus =
        strtolower(
            trim(
                (string)(
                    $student->tracking_request_status
                    ?? ""
                )
            )
        );


    if ($currentStatus === "pending") {

        echo json_encode([
            "success" => true,
            "message" =>
                "A location tracking request is already pending."
        ]);

        exit();
    }


    if (
        $currentStatus === "accepted" &&
        !empty($student->location_tracking_active)
    ) {

        echo json_encode([
            "success" => true,
            "message" =>
                "This student is already being tracked."
        ]);

        exit();
    }


    /* ========================================================
       CREATE TRACKING REQUEST
    ======================================================== */

    $studentsCollection->updateOne(

        [
            "student_id" => $studentId
        ],

        [
            '$set' => [

                "tracking_request_status" =>
                    "pending",

                "location_permission" =>
                    false,

                "location_tracking_active" =>
                    false,

                "tracking_requested_at" =>
                    new MongoDB\BSON\UTCDateTime(),

                "tracking_accepted_at" =>
                    null,

                "tracking_started_at" =>
                    null,

                "tracking_stopped_at" =>
                    null

            ]
        ]

    );


    echo json_encode([

        "success" => true,

        "message" =>
            "Location tracking request sent to the student.",

        "student_id" =>
            $studentId,

        "status" =>
            "pending"

    ]);

} catch (Throwable $e) {

    error_log(
        "Location request error: " .
        $e->getMessage()
    );

    http_response_code(500);

    echo json_encode([

        "success" => false,

        "message" =>
            "Unable to send tracking request."

    ]);
}

