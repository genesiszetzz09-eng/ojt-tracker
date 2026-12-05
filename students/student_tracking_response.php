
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


$action =
    strtolower(
        trim(
            (string)(
                $_POST["action"] ?? ""
            )
        )
    );


if (
    !in_array(
        $action,
        ["accept", "reject"],
        true
    )
) {

    http_response_code(400);

    echo json_encode([
        "success" => false,
        "message" => "Invalid action."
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


if (
    $action === "accept" &&
    (
        $hour < 8 ||
        $hour >= 17
    )
) {

    echo json_encode([

        "success" => false,

        "message" =>
            "Tracking can only start during OJT hours (8:00 AM - 5:00 PM)."

    ]);

    exit();
}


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
            "message" => "Student not found."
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


    if ($requestStatus !== "pending") {

        echo json_encode([

            "success" => false,

            "message" =>
                "There is no pending tracking request."

        ]);

        exit();
    }


    /* ========================================================
       REJECT
    ======================================================== */

    if ($action === "reject") {

        $studentsCollection->updateOne(

            [
                "student_id" =>
                    $studentId
            ],

            [
                '$set' => [

                    "tracking_request_status" =>
                        "rejected",

                    "location_permission" =>
                        false,

                    "location_tracking_active" =>
                        false,

                    "tracking_rejected_at" =>
                        new MongoDB\BSON\UTCDateTime()

                ]
            ]

        );


        echo json_encode([

            "success" => true,

            "status" => "rejected",

            "message" =>
                "Location tracking request rejected."

        ]);

        exit();
    }


    /* ========================================================
       ACCEPT
    ======================================================== */

    $studentsCollection->updateOne(

        [
            "student_id" =>
                $studentId
        ],

        [
            '$set' => [

                "tracking_request_status" =>
                    "accepted",

                /*
                   The browser will still ask for
                   actual GPS permission.
                */

                "location_permission" =>
                    true,

                "location_tracking_active" =>
                    true,

                "tracking_accepted_at" =>
                    new MongoDB\BSON\UTCDateTime(),

                "tracking_started_at" =>
                    new MongoDB\BSON\UTCDateTime()

            ]
        ]

    );


    echo json_encode([

        "success" => true,

        "status" => "accepted",

        "message" =>
            "Tracking accepted. GPS tracking can now start."

    ]);

} catch (Throwable $e) {

    error_log(
        "Tracking response error: " .
        $e->getMessage()
    );

    http_response_code(500);

    echo json_encode([

        "success" => false,

        "message" =>
            "Unable to process tracking response."

    ]);
}

