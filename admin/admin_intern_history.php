<?php

/* ============================================================
   OJTRACK
   ADMIN INTERN LOCATION HISTORY API

   FILE:
   admin_intern_history.php
============================================================ */

session_start();

require_once __DIR__ . "/../db_connect.php";
require_once __DIR__ . "/../admin_access.php";


/* ============================================================
   SECURITY
============================================================ */

if (
    !isset($_SESSION['admin']) &&
    !isset($_SESSION['superadmin'])
) {

    http_response_code(403);

    header(
        'Content-Type: application/json'
    );

    echo json_encode([
        'success' => false,
        'message' => 'Unauthorized.'
    ]);

    exit();
}

enforceSippCoordinatorPageAccess();


/* ============================================================
   DATABASE
============================================================ */

$trackingCollection =
    $conn->selectCollection(
        "ojt_tracking"
    );


/* ============================================================
   STUDENT ID
============================================================ */

$studentId =
    trim(
        $_GET['student_id'] ?? ''
    );


header(
    'Content-Type: application/json'
);


if ($studentId === '') {

    echo json_encode([
        'success' => false,
        'history' => []
    ]);

    exit();
}

$studentFilter = combineAdminStudentFilter([
    '$or' => [
        ['student_id' => $studentId],
        ['studentId' => $studentId],
        ['studentID' => $studentId],
        ['student_number' => $studentId],
        ['id_number' => $studentId],
        ['school_id' => $studentId]
    ]
]);
$student = getStudentsCollection()->findOne($studentFilter);
if (!$student) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'message' => 'Student not found.',
        'history' => []
    ]);
    exit();
}


/* ============================================================
   FIND TRACKING RECORDS
============================================================ */

$history = [];


try {

    $cursor =
        $trackingCollection->find(
            [
                '$or' => [
                    [
                        'student_id' =>
                            $studentId
                    ],
                    [
                        'studentId' =>
                            $studentId
                    ]
                ]
            ],
            [
                'sort' => [
                    'timestamp' => -1,
                    'created_at' => -1,
                    '_id' => -1
                ],

                'limit' => 100
            ]
        );


    foreach ($cursor as $record) {

        $latitude =
            $record['latitude']
            ?? $record['lat']
            ?? null;


        $longitude =
            $record['longitude']
            ?? $record['lng']
            ?? null;


        $timestamp =
            $record['timestamp']
            ?? $record['created_at']
            ?? null;


        $status =
            $record['status']
            ?? $record['location_status']
            ?? 'Location Recorded';


        /* ----------------------------------------------------
           FORMAT DATE
        ---------------------------------------------------- */

        $time = 'Unknown time';


        try {

            if (
                $timestamp
                instanceof MongoDB\BSON\UTCDateTime
            ) {

                $date =
                    $timestamp->toDateTime();

            } else {

                $date =
                    new DateTime(
                        (string)$timestamp
                    );
            }


            $date->setTimezone(
                new DateTimeZone(
                    'Asia/Manila'
                )
            );


            $time =
                $date->format(
                    'M d, Y h:i A'
                );

        } catch (Throwable $e) {

            $time =
                (string)$timestamp;
        }


        $history[] = [

            'time' =>
                $time,

            'latitude' =>
                $latitude !== null
                    ? (string)$latitude
                    : '',

            'longitude' =>
                $longitude !== null
                    ? (string)$longitude
                    : '',

            'status' =>
                (string)$status
        ];
    }


} catch (Throwable $e) {

    echo json_encode([

        'success' =>
            false,

        'history' =>
            [],

        'message' =>
            $e->getMessage()

    ]);

    exit();
}


/* ============================================================
   RESPONSE
============================================================ */

echo json_encode([

    'success' =>
        true,

    'history' =>
        $history

]);

exit();

?>