<?php

session_start();

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../admin_access.php';


/* =========================================================
   JSON RESPONSE
========================================================= */

function jsonResponse(
    bool $success,
    string $message,
    array $extra = [],
    int $code = 200
): void {

    http_response_code($code);

    echo json_encode(
        array_merge(
            [
                'success' => $success,
                'message' => $message
            ],
            $extra
        ),
        JSON_UNESCAPED_UNICODE
    );

    exit;
}


/* =========================================================
   ADMIN SECURITY
========================================================= */

if (
    !isset($_SESSION['admin']) &&
    !isset($_SESSION['superadmin'])
) {

    jsonResponse(
        false,
        'Unauthorized. Please login again.',
        [],
        403
    );
}

enforceSippCoordinatorPageAccess();


/* =========================================================
   ONLY POST
========================================================= */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    jsonResponse(
        false,
        'Invalid request method.',
        [],
        405
    );
}


/* =========================================================
   GET DATABASE
========================================================= */

try {

    $studentsCollection =
        $conn->selectCollection('students');

} catch (Throwable $e) {

    jsonResponse(
        false,
        'MongoDB error: ' . $e->getMessage(),
        [],
        500
    );
}


/* =========================================================
   RECEIVE IDENTIFIERS
========================================================= */

$studentId = trim(
    (string)($_POST['student_id'] ?? '')
);

$studentId2 = trim(
    (string)($_POST['studentId'] ?? '')
);

$idNumber = trim(
    (string)($_POST['id_number'] ?? '')
);

$schoolId = trim(
    (string)($_POST['school_id'] ?? '')
);

$mongoId = trim(
    (string)($_POST['mongo_id'] ?? '')
);


/* =========================================================
   BUILD QUERY
========================================================= */

$or = [];


/* student_id */

if ($studentId !== '') {

    $or[] = [
        'student_id' => $studentId
    ];

    $or[] = [
        'studentId' => $studentId
    ];

    $or[] = [
        'id_number' => $studentId
    ];

    $or[] = [
        'school_id' => $studentId
    ];
}


/* studentId */

if ($studentId2 !== '') {

    $or[] = [
        'student_id' => $studentId2
    ];

    $or[] = [
        'studentId' => $studentId2
    ];
}


/* id_number */

if ($idNumber !== '') {

    $or[] = [
        'id_number' => $idNumber
    ];
}


/* school_id */

if ($schoolId !== '') {

    $or[] = [
        'school_id' => $schoolId
    ];
}


/* =========================================================
   MONGODB OBJECT ID
========================================================= */

if (
    $mongoId !== '' &&
    preg_match('/^[a-fA-F0-9]{24}$/', $mongoId)
) {

    try {

        $or[] = [
            '_id' =>
                new MongoDB\BSON\ObjectId($mongoId)
        ];

    } catch (Throwable $e) {

        // Ignore invalid ObjectId
    }
}


/* =========================================================
   NO IDENTIFIER
========================================================= */

if (empty($or)) {

    jsonResponse(
        false,
        'No valid student identifier was supplied.',
        [
            'received' => [
                'student_id' => $studentId,
                'studentId' => $studentId2,
                'id_number' => $idNumber,
                'school_id' => $schoolId,
                'mongo_id' => $mongoId
            ]
        ],
        400
    );
}


/* =========================================================
   FIND STUDENT
========================================================= */

try {

    $student =
        $studentsCollection->findOne([
            '$or' => $or
        ]);

} catch (Throwable $e) {

    jsonResponse(
        false,
        'Unable to find student: ' .
        $e->getMessage(),
        [],
        500
    );
}


if (!$student) {

    jsonResponse(
        false,
        'Student was not found in the students collection.',
        [
            'received' => [
                'student_id' => $studentId,
                'studentId' => $studentId2,
                'id_number' => $idNumber,
                'school_id' => $schoolId,
                'mongo_id' => $mongoId
            ]
        ],
        404
    );
}

if (!currentAdminCanAccessStudent($student)) {
    jsonResponse(false, 'Student not found.', [], 404);
}


/* =========================================================
   CHECK OJT STATUS
========================================================= */

$ojtStatus = '';

foreach (
    [
        'ojt_status',
        'deployment_status'
    ] as $field
) {

    if (
        isset($student[$field]) &&
        $student[$field] !== ''
    ) {

        $ojtStatus =
            strtolower(
                trim(
                    (string)$student[$field]
                )
            );

        break;
    }
}


$allowedStatuses = [
    '',
    'deployed',
    'ready',
    'ready to ojt',
    'active'
];


if (
    !in_array(
        $ojtStatus,
        $allowedStatuses,
        true
    )
) {

    jsonResponse(
        false,
        'This student is not currently deployed.',
        [
            'ojt_status' => $ojtStatus
        ],
        400
    );
}


/* =========================================================
   TIME
========================================================= */

date_default_timezone_set('Asia/Manila');

$now = new MongoDB\BSON\UTCDateTime(
    (int)(microtime(true) * 1000)
);


/* =========================================================
   REQUESTED BY
========================================================= */

$requester = '';

if (isset($_SESSION['admin'])) {

    $requester =
        (string)$_SESSION['admin'];

}

if (isset($_SESSION['superadmin'])) {

    $requester =
        (string)$_SESSION['superadmin'];

}


/* =========================================================
   UPDATE STUDENT
========================================================= */

$update = [

    '$set' => [

        /*
         * IMPORTANT:
         * Admin does NOT grant permission.
         * Admin only creates the request.
         */

        'tracking_request' =>
            'Requested',

        'location_request_status' =>
            'Requested',

        'location_request_at' =>
            $now,

        'location_requested_by' =>
            $requester

    ]

];


try {

    $result =
        $studentsCollection->updateOne(
            [
                '_id' =>
                    $student['_id']
            ],
            $update
        );

} catch (Throwable $e) {

    jsonResponse(
        false,
        'Unable to save location request: ' .
        $e->getMessage(),
        [],
        500
    );
}


/* =========================================================
   CHECK UPDATE
========================================================= */

if ($result->getMatchedCount() < 1) {

    jsonResponse(
        false,
        'Student was found but the location request was not saved.',
        [],
        500
    );
}


/* =========================================================
   SUCCESS
========================================================= */

jsonResponse(
    true,
    'Location request sent successfully. The student will receive a notification.',
    [
        'student_mongo_id' =>
            (string)$student['_id'],

        'tracking_request' =>
            'Requested',

        'location_permission' =>
            $student['location_permission']
            ?? 'Not Granted'
    ]
);