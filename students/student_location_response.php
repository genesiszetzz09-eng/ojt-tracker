<?php

/* ============================================================
   OJTRACK
   STUDENT LOCATION REQUEST RESPONSE

   FILE:
   student_location_response.php

   PURPOSE:
   Student accepts or declines an administrator's request.
============================================================ */

session_start();

ob_start();

ini_set('display_errors', '0');
ini_set('log_errors', '1');

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../db_connect.php';


/* ============================================================
   JSON RESPONSE
============================================================ */

function jsonResponse(
    bool $success,
    string $message,
    array $extra = [],
    int $statusCode = 200
): void {

    http_response_code($statusCode);

    if (ob_get_length()) {
        ob_clean();
    }

    echo json_encode(
        array_merge(
            [
                'success' => $success,
                'message' => $message
            ],
            $extra
        ),
        JSON_UNESCAPED_SLASHES
    );

    exit;
}


/* ============================================================
   STUDENT SESSION
============================================================ */

$studentId = $_SESSION['student_id'] ?? null;

if (!$studentId) {

    jsonResponse(
        false,
        'Student session not found.',
        [],
        401
    );
}

$studentId = trim((string)$studentId);


/* ============================================================
   POST ONLY
============================================================ */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    jsonResponse(
        false,
        'Invalid request method.',
        [],
        405
    );
}


/* ============================================================
   RESPONSE
============================================================ */

$response = trim(
    (string)($_POST['response'] ?? '')
);

$allowed = [
    'Accepted',
    'Declined',
    'Denied'
];

if (!in_array($response, $allowed, true)) {

    jsonResponse(
        false,
        'Invalid location response.',
        [],
        400
    );
}


/* ============================================================
   DATABASE
============================================================ */

try {

    $studentsCollection =
        $conn->selectCollection('students');


    /* ========================================================
       FIND STUDENT
    ======================================================== */

    $student = $studentsCollection->findOne([
        '$or' => [
            ['student_id' => $studentId],
            ['studentId'  => $studentId],
            ['id_number'  => $studentId],
            ['school_id'  => $studentId]
        ]
    ]);


    if (!$student) {

        jsonResponse(
            false,
            'Student record not found.',
            [],
            404
        );
    }


    /* ========================================================
       ACCEPT
    ======================================================== */

    if ($response === 'Accepted') {

        $studentsCollection->updateOne(

            [
                '_id' => $student['_id']
            ],

            [
                '$set' => [

                    /*
                     * Student accepted admin request.
                     */
                    'tracking_request' =>
                        'Accepted',

                    'location_request_status' =>
                        'Accepted',

                    /*
                     * This means the student accepted
                     * the request. Browser permission is
                     * still handled by navigator.geolocation.
                     */
                    'location_permission' =>
                        true,

                    'location_permission_at' =>
                        new MongoDB\BSON\UTCDateTime()
                ]
            ]
        );


        jsonResponse(
            true,
            'Location request accepted.',
            [
                'request' => 'Accepted',
                'location_permission' => true
            ]
        );
    }


    /* ========================================================
       DECLINED / DENIED
    ======================================================== */

    $studentsCollection->updateOne(

        [
            '_id' => $student['_id']
        ],

        [
            '$set' => [

                'tracking_request' =>
                    $response === 'Denied'
                        ? 'Denied'
                        : 'Declined',

                'location_request_status' =>
                    $response === 'Denied'
                        ? 'Denied'
                        : 'Declined',

                'location_permission' =>
                    false,

                'location_declined_at' =>
                    new MongoDB\BSON\UTCDateTime()
            ]
        ]
    );


    jsonResponse(
        true,
        'Location request declined.',
        [
            'request' =>
                $response === 'Denied'
                    ? 'Denied'
                    : 'Declined',

            'location_permission' => false
        ]
    );


} catch (Throwable $e) {

    error_log(
        'OJTRACK student_location_response.php: ' .
        $e->getMessage()
    );

    jsonResponse(
        false,
        'Unable to save your location response.',
        [],
        500
    );
}