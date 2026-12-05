<?php

session_start();

header(
    'Content-Type: application/json; charset=utf-8'
);

require_once __DIR__ . '/../db_connect.php';


/* =========================================================
   STUDENT LOGIN
========================================================= */

if (!isset($_SESSION['student_id'])) {

    echo json_encode([
        'success' => false,
        'message' => 'Student session not found.'
    ]);

    exit;
}


/* =========================================================
   INPUT
========================================================= */

$latitude =
    $_POST['latitude'] ?? null;

$longitude =
    $_POST['longitude'] ?? null;


if (
    !is_numeric($latitude) ||
    !is_numeric($longitude)
) {

    echo json_encode([
        'success' => false,
        'message' => 'Invalid coordinates.'
    ]);

    exit;
}


$latitude =
    (float)$latitude;

$longitude =
    (float)$longitude;


if (
    $latitude < -90 ||
    $latitude > 90 ||
    $longitude < -180 ||
    $longitude > 180
) {

    echo json_encode([
        'success' => false,
        'message' => 'Coordinates are outside valid range.'
    ]);

    exit;
}


/* =========================================================
   STUDENT ID
========================================================= */

$studentId =
    trim(
        (string)$_SESSION['student_id']
    );


/* =========================================================
   DATABASE
========================================================= */

try {

    $students =
        $conn->selectCollection(
            'students'
        );

    $tracking =
        $conn->selectCollection(
            'ojt_tracking'
        );


    /* =====================================================
       FIND STUDENT
    ===================================================== */

    $student =
        $students->findOne([

            '$or' => [

                [
                    'student_id' =>
                        $studentId
                ],

                [
                    'studentId' =>
                        $studentId
                ],

                [
                    'id_number' =>
                        $studentId
                ],

                [
                    'school_id' =>
                        $studentId
                ]

            ]

        ]);


    if (!$student) {

        echo json_encode([
            'success' => false,
            'message' => 'Student record not found.'
        ]);

        exit;
    }


    /* =====================================================
       CHECK PERMISSION
    ===================================================== */

    $permission =
        strtolower(
            trim(
                (string)(
                    $student[
                        'location_permission'
                    ] ?? ''
                )
            )
        );


    if (
        $permission !== 'granted'
    ) {

        echo json_encode([
            'success' => false,
            'message' =>
                'Location permission has not been granted.'
        ]);

        exit;
    }


    /* =====================================================
       TIME
    ===================================================== */

    date_default_timezone_set(
        'Asia/Manila'
    );


    $now =
        new MongoDB\BSON\UTCDateTime(
            (int)(microtime(true) * 1000)
        );


    /* =====================================================
       INSERT TRACKING POINT
    ===================================================== */

    $tracking->insertOne([

        'student_id' =>
            $studentId,

        'student_mongo_id' =>
            $student['_id'],

        'latitude' =>
            $latitude,

        'longitude' =>
            $longitude,

        'timestamp' =>
            $now,

        'created_at' =>
            $now,

        'status' =>
            'tracking'

    ]);


    /* =====================================================
       UPDATE STUDENT CURRENT LOCATION
    ===================================================== */

    $students->updateOne(

        [
            '_id' =>
                $student['_id']
        ],

        [
            '$set' => [

                'latitude' =>
                    $latitude,

                'longitude' =>
                    $longitude,

                'current_latitude' =>
                    $latitude,

                'current_longitude' =>
                    $longitude,

                'location_updated_at' =>
                    $now,

                'tracking_active' =>
                    true,

                'location_tracking_active' =>
                    true

            ]
        ]

    );


    echo json_encode([

        'success' => true,

        'message' =>
            'Location saved successfully.',

        'latitude' =>
            $latitude,

        'longitude' =>
            $longitude

    ]);


} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([

        'success' => false,

        'message' =>
            'Unable to save location: ' .
            $e->getMessage()

    ]);

}