<?php
/* ============================================================
   OJTRACK
   ADVISER TRACKING API

   FILE:
   adviser_tracking_api.php
============================================================ */

session_start();

header("Content-Type: application/json");

require_once __DIR__ . "/../db_connect.php";


/* ============================================================
   CHECK ADVISER
============================================================ */

if (
    !isset($_SESSION["adviser"]) ||
    !isset($_SESSION["department"])
) {

    http_response_code(403);

    echo json_encode([
        "success" => false,
        "message" => "Unauthorized."
    ]);

    exit();
}


$department =
    trim(
        (string)(
            $_SESSION["department"]
            ?? ""
        )
    );


$studentId =
    trim(
        (string)(
            $_GET["student_id"]
            ?? ""
        )
    );


$action =
    trim(
        (string)(
            $_GET["action"]
            ?? "latest"
        )
    );


/* ============================================================
   COLLECTIONS
============================================================ */

$studentsCollection =
    getStudentsCollection();


$trackingCollection =
    $conn->selectCollection(
        "ojt_tracking"
    );

if ($action === "sharing_status") {
    $departmentPattern =
        '^' . preg_quote($department, '/') . '$';

    $cursor =
        $studentsCollection->find(
            [
                "department" => new MongoDB\BSON\Regex(
                    $departmentPattern,
                    "i"
                )
            ],
            [
                "projection" => [
                    "student_number" => 1,
                    "student_id" => 1,
                    "studentId" => 1,
                    "studentID" => 1,
                    "id_number" => 1,
                    "school_id" => 1,
                    "id" => 1,
                    "location_shared_with_adviser" => 1,
                    "location_shared_department" => 1
                ]
            ]
        );

    $sharingStatuses = [];
    $identifierFields = [
        "student_number",
        "student_id",
        "studentId",
        "studentID",
        "id_number",
        "school_id",
        "id"
    ];

    foreach ($cursor as $record) {
        $recordDepartment =
            trim((string)($record["location_shared_department"] ?? ""));

        $isShared =
            filter_var(
                $record["location_shared_with_adviser"] ?? false,
                FILTER_VALIDATE_BOOLEAN
            ) &&
            $recordDepartment !== "" &&
            strcasecmp($recordDepartment, $department) === 0;

        foreach ($identifierFields as $field) {
            if (!isset($record[$field]) || trim((string)$record[$field]) === "") {
                continue;
            }

            $sharingStatuses[(string)$record[$field]] = $isShared;
            break;
        }
    }

    echo json_encode([
        "success" => true,
        "statuses" => $sharingStatuses
    ]);
    exit();
}

if ($studentId === "") {
    http_response_code(400);
    echo json_encode([
        "success" => false,
        "message" => "Student ID is required."
    ]);
    exit();
}


/* ============================================================
   VERIFY STUDENT BELONGS TO ADVISER DEPARTMENT
============================================================ */

$studentIdentifierFields = [
    "student_number",
    "student_id",
    "studentId",
    "studentID",
    "id_number",
    "school_id",
    "id"
];
$studentIdentifierQueries = [];
foreach ($studentIdentifierFields as $field) {
    $studentIdentifierQueries[] = [$field => $studentId];
    if (ctype_digit($studentId)) {
        $studentIdentifierQueries[] = [$field => (int) $studentId];
    }
}

$student = $studentsCollection->findOne([
    '$and' => [
        ['$or' => $studentIdentifierQueries],
        [
            "department" => new MongoDB\BSON\Regex(
                '^' . preg_quote($department, '/') . '$',
                'i'
            )
        ]
    ]
]);


if (!$student) {

    http_response_code(403);

    echo json_encode([
        "success" => false,
        "message" =>
            "Student does not belong to your department."
    ]);

    exit();
}

$sharedDepartment =
    trim((string)($student["location_shared_department"] ?? ""));

$isSharedWithDepartment =
    filter_var(
        $student["location_shared_with_adviser"] ?? false,
        FILTER_VALIDATE_BOOLEAN
    ) &&
    $sharedDepartment !== "" &&
    strcasecmp($sharedDepartment, $department) === 0;

if ($action === "status") {
    echo json_encode([
        "success" => true,
        "shared" => $isSharedWithDepartment
    ]);
    exit();
}

if (!$isSharedWithDepartment) {
    echo json_encode([
        "success" => false,
        "shared" => false,
        "message" => "This student's live location has not been shared by an Admin."
    ]);
    exit();
}


/* ============================================================
   LATEST LOCATION
============================================================ */

if ($action === "latest") {

    $latest =
        $trackingCollection->findOne(
            [
                "student_id" =>
                    $studentId
            ],
            [
                "sort" => [
                    "timestamp" => -1,
                    "created_at" => -1,
                    "_id" => -1
                ]
            ]
        );


    /*
       Some systems may use studentId.
    */

    if (!$latest) {

        $latest =
            $trackingCollection->findOne(
                [
                    "studentId" =>
                        $studentId
                ],
                [
                    "sort" => [
                        "timestamp" => -1,
                        "created_at" => -1,
                        "_id" => -1
                    ]
                ]
            );
    }


    if (!$latest) {

        echo json_encode([
            "success" =>
                false,

            "shared" =>
                true,

            "message" =>
                "No location found."
        ]);

        exit();
    }


    $latitude =
        $latest["latitude"]
        ?? $latest["lat"]
        ?? null;


    $longitude =
        $latest["longitude"]
        ?? $latest["lng"]
        ?? null;


    $timestamp =
        $latest["timestamp"]
        ?? $latest["created_at"]
        ?? null;


    if (
        $timestamp instanceof
        MongoDB\BSON\UTCDateTime
    ) {

        $timestamp =
            $timestamp
                ->toDateTime()
                ->format(
                    DateTime::ATOM
                );
    }


    if (
        $latitude === null ||
        $longitude === null
    ) {

        echo json_encode([
            "success" =>
                false,

            "shared" =>
                true,

            "message" =>
                "Invalid location data."
        ]);

        exit();
    }


    echo json_encode([

        "success" =>
            true,

        "shared" =>
            true,

        "latitude" =>
            (float)$latitude,

        "longitude" =>
            (float)$longitude,

        "timestamp" =>
            $timestamp

    ]);

    exit();
}


/* ============================================================
   LOCATION HISTORY
============================================================ */

if ($action === "history") {

    $historyStudentQuery = [
        '$or' => [
            ["student_id" => $studentId],
            ["studentId" => $studentId]
        ]
    ];

    $cursor =
        $trackingCollection->find(
            $historyStudentQuery,
            [
                "sort" => [
                    "timestamp" => -1,
                    "created_at" => -1,
                    "_id" => -1
                ],

                "limit" =>
                    100
            ]
        );


    $history = [];


    foreach ($cursor as $record) {

        $latitude =
            $record["latitude"]
            ?? $record["lat"]
            ?? null;


        $longitude =
            $record["longitude"]
            ?? $record["lng"]
            ?? null;


        $timestamp =
            $record["timestamp"]
            ?? $record["created_at"]
            ?? null;


        if (
            $timestamp instanceof
            MongoDB\BSON\UTCDateTime
        ) {

            $timestamp =
                $timestamp
                    ->toDateTime()
                    ->format(
                        DateTime::ATOM
                    );
        }


        if (
            $latitude === null ||
            $longitude === null
        ) {
            continue;
        }


        $history[] = [

            "latitude" =>
                (float)$latitude,

            "longitude" =>
                (float)$longitude,

            "timestamp" =>
                $timestamp,

            "status" =>
                $record["status"]
                ?? ""

        ];
    }


    echo json_encode([

        "success" =>
            true,

        "history" =>
            $history

    ]);

    exit();
}


/* ============================================================
   INVALID ACTION
============================================================ */

echo json_encode([

    "success" =>
        false,

    "message" =>
        "Invalid action."

]);