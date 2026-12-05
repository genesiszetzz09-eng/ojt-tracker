<?php

/* ============================================================
   OJTRACK
   ADMIN LOCATION STATUS

   Returns:
   - location request status
   - permission status
   - latest student GPS
============================================================ */

session_start();

ob_start();

ini_set('display_errors', '0');
ini_set('log_errors', '1');

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../admin_access.php';


function jsonResponse(
    bool $success,
    string $message = '',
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
   ADMIN AUTH
============================================================ */

if (
    !isset($_SESSION['admin']) &&
    !isset($_SESSION['superadmin'])
) {

    jsonResponse(
        false,
        'Unauthorized access.',
        [],
        403
    );
}

enforceSippCoordinatorPageAccess();


/* ============================================================
   STUDENT ID
============================================================ */

$studentId =
    trim(
        (string)(
            $_GET['student_id'] ?? ''
        )
    );


if ($studentId === '') {

    jsonResponse(
        false,
        'Student ID is required.',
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

    $trackingCollection =
        $conn->selectCollection('ojt_tracking');


    /* ========================================================
       STUDENT
    ======================================================== */

    $student =
        $studentsCollection->findOne([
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
            'Student not found.',
            [],
            404
        );
    }

    if (!currentAdminCanAccessStudent($student)) {
        jsonResponse(false, 'Student not found.', [], 404);
    }


    /* ========================================================
       REQUEST
    ======================================================== */

    $request =
        (string)(
            $student['tracking_request']
            ??
            $student['location_request_status']
            ??
            'None'
        );


    /* ========================================================
       PERMISSION
    ======================================================== */

    $permission =
        $student['location_permission']
        ?? false;


    $permissionGranted =
        $permission === true ||
        $permission === 1 ||
        $permission === '1' ||
        strtolower((string)$permission) === 'true' ||
        strtolower((string)$permission) === 'granted' ||
        strtolower((string)$permission) === 'accepted';


    /* ========================================================
       LATEST TRACKING
    ======================================================== */

    $latestTracking =
        $trackingCollection->findOne(

            [
                '$or' => [
                    ['student_id' => $studentId],
                    ['studentId' => $studentId]
                ]
            ],

            [
                'sort' => [
                    'timestamp' => -1,
                    'created_at' => -1,
                    '_id' => -1
                ]
            ]
        );


    $latitude = null;
    $longitude = null;
    $timestamp = null;


    if ($latestTracking) {

        if (
            isset($latestTracking['latitude']) &&
            is_numeric(
                (string)$latestTracking['latitude']
            )
        ) {

            $latitude =
                (float)$latestTracking['latitude'];
        }


        if (
            isset($latestTracking['longitude']) &&
            is_numeric(
                (string)$latestTracking['longitude']
            )
        ) {

            $longitude =
                (float)$latestTracking['longitude'];
        }


        $timeValue =
            $latestTracking['timestamp']
            ??
            $latestTracking['created_at']
            ??
            null;


        if (
            $timeValue instanceof
            MongoDB\BSON\UTCDateTime
        ) {

            $timestamp =
                $timeValue
                    ->toDateTime()
                    ->format('c');

        } elseif ($timeValue !== null) {

            $timestamp =
                (string)$timeValue;
        }
    }


    /* ========================================================
       FALLBACK TO STUDENT CURRENT LOCATION
    ======================================================== */

    if (
        $latitude === null &&
        isset($student['current_latitude']) &&
        is_numeric(
            (string)$student['current_latitude']
        )
    ) {

        $latitude =
            (float)$student['current_latitude'];
    }


    if (
        $longitude === null &&
        isset($student['current_longitude']) &&
        is_numeric(
            (string)$student['current_longitude']
        )
    ) {

        $longitude =
            (float)$student['current_longitude'];
    }


    /* ========================================================
       RETURN
    ======================================================== */

    jsonResponse(
        true,
        'Location status retrieved.',
        [
            'student_id' =>
                $studentId,

            'request' =>
                $request,

            'location_permission' =>
                $permissionGranted,

            'latitude' =>
                $latitude,

            'longitude' =>
                $longitude,

            'timestamp' =>
                $timestamp
        ]
    );


} catch (Throwable $e) {

    error_log(
        'OJTRACK admin_location_status.php: ' .
        $e->getMessage()
    );

    jsonResponse(
        false,
        'Unable to retrieve student location.',
        [],
        500
    );
}