
<?php

/* ============================================================
   OJTRACK
   STUDENT GPS LOCATION UPDATE

   FILE:
   update_student_location.php

   PURPOSE:
   - Receive student's GPS coordinates
   - Verify student session
   - Verify OJT hours
   - Find student's assigned company
   - Get company coordinates
   - Calculate distance
   - Determine INSIDE / OUTSIDE
   - Save latest location to ojt_tracking
   - Update student's latest GPS information
============================================================ */

session_start();

require_once __DIR__ . "/../db_connect.php";

header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");


/* ============================================================
   RESPONSE HELPER
============================================================ */

function responseJson(
    bool $success,
    string $message = "",
    array $extra = []
): void {

    echo json_encode(
        array_merge(
            [
                "success" => $success,
                "message" => $message
            ],
            $extra
        ),
        JSON_UNESCAPED_SLASHES
    );

    exit();
}


/* ============================================================
   STUDENT SESSION
============================================================ */

if (!isset($_SESSION["student_id"])) {

    responseJson(
        false,
        "Student session not found."
    );
}


$studentId =
    trim(
        (string)$_SESSION["student_id"]
    );


if ($studentId === "") {

    responseJson(
        false,
        "Invalid student ID."
    );
}


/* ============================================================
   OJT HOURS
============================================================ */

date_default_timezone_set("Asia/Manila");

$currentHour =
    (int)date("G");


if (
    $currentHour < 8 ||
    $currentHour >= 17
) {

    responseJson(
        false,
        "OJT tracking is only available from 8:00 AM to 5:00 PM."
    );
}


/* ============================================================
   GET GPS DATA
============================================================ */

$latitude =
    isset($_POST["latitude"])
        ? (float)$_POST["latitude"]
        : null;


$longitude =
    isset($_POST["longitude"])
        ? (float)$_POST["longitude"]
        : null;


$accuracy =
    isset($_POST["accuracy"])
        ? (float)$_POST["accuracy"]
        : null;


/* ============================================================
   VALIDATE GPS
============================================================ */

if (
    $latitude === null ||
    $longitude === null
) {

    responseJson(
        false,
        "Latitude and longitude are required."
    );
}


if (
    !is_finite($latitude) ||
    !is_finite($longitude)
) {

    responseJson(
        false,
        "Invalid GPS coordinates."
    );
}


/*
   Valid latitude:
   -90 to 90

   Valid longitude:
   -180 to 180
*/

if (
    $latitude < -90 ||
    $latitude > 90 ||
    $longitude < -180 ||
    $longitude > 180
) {

    responseJson(
        false,
        "GPS coordinates are outside the valid range."
    );
}


/* ============================================================
   DATABASE
============================================================ */

try {

    $studentsCollection =
        $conn->selectCollection(
            "students"
        );

    $deploymentsCollection =
        $conn->selectCollection(
            "deployments"
        );

    $companiesCollection =
        $conn->selectCollection(
            "ojt_companies"
        );

    $trackingCollection =
        $conn->selectCollection(
            "ojt_tracking"
        );

} catch (Throwable $e) {

    responseJson(
        false,
        "Database connection error."
    );
}


/* ============================================================
   FIND STUDENT
============================================================ */

$student =
    $studentsCollection->findOne(
        [
            "student_id" => $studentId
        ]
    );


if (!$student) {

    responseJson(
        false,
        "Student account was not found."
    );
}


/* ============================================================
   CHECK LOCATION PERMISSION
============================================================ */

$locationPermission =
    $student["location_permission"]
    ?? false;


if (
    $locationPermission !== true &&
    $locationPermission !== 1 &&
    $locationPermission !== "1" &&
    strtolower((string)$locationPermission) !== "true" &&
    strtolower((string)$locationPermission) !== "allowed"
) {

    responseJson(
        false,
        "Student location permission has not been granted."
    );
}


/* ============================================================
   FIND DEPLOYMENT
============================================================ */

$deployment = null;


/*
   Primary field.
*/

$deployment =
    $deploymentsCollection->findOne(
        [
            "student_id" => $studentId
        ],
        [
            "sort" => [
                "_id" => -1
            ]
        ]
    );


/*
   Alternative studentId.
*/

if (!$deployment) {

    $deployment =
        $deploymentsCollection->findOne(
            [
                "studentId" => $studentId
            ],
            [
                "sort" => [
                    "_id" => -1
                ]
            ]
        );
}


if (!$deployment) {

    responseJson(
        false,
        "No OJT deployment was found for this student."
    );
}


/* ============================================================
   COMPANY NAME
============================================================ */

$companyName =
    trim(
        (string)(
            $deployment["company_name"]
            ?? ""
        )
    );


if ($companyName === "") {

    responseJson(
        false,
        "No OJT company is assigned to this student."
    );
}


/* ============================================================
   GET COMPANY COORDINATES
============================================================ */

$companyLatitude = null;
$companyLongitude = null;


/*
   FIRST:
   Use deployment coordinates.
*/

if (
    isset($deployment["latitude"]) &&
    is_numeric($deployment["latitude"])
) {

    $companyLatitude =
        (float)$deployment["latitude"];
}


if (
    isset($deployment["longitude"]) &&
    is_numeric($deployment["longitude"])
) {

    $companyLongitude =
        (float)$deployment["longitude"];
}


/*
   Alternative deployment fields.
*/

if ($companyLatitude === null) {

    if (
        isset($deployment["company_latitude"]) &&
        is_numeric($deployment["company_latitude"])
    ) {

        $companyLatitude =
            (float)$deployment["company_latitude"];
    }
}


if ($companyLongitude === null) {

    if (
        isset($deployment["company_longitude"]) &&
        is_numeric($deployment["company_longitude"])
    ) {

        $companyLongitude =
            (float)$deployment["company_longitude"];
    }
}


/* ============================================================
   FALLBACK TO OJT COMPANIES
============================================================ */

if (
    $companyLatitude === null ||
    $companyLongitude === null
) {

    $company =
        $companiesCollection->findOne(
            [
                "company_name" => $companyName
            ]
        );


    if ($company) {

        if (
            $companyLatitude === null &&
            isset($company["latitude"]) &&
            is_numeric($company["latitude"])
        ) {

            $companyLatitude =
                (float)$company["latitude"];
        }


        if (
            $companyLongitude === null &&
            isset($company["longitude"]) &&
            is_numeric($company["longitude"])
        ) {

            $companyLongitude =
                (float)$company["longitude"];
        }
    }
}


/* ============================================================
   VALIDATE COMPANY GPS
============================================================ */

if (
    $companyLatitude === null ||
    $companyLongitude === null
) {

    responseJson(
        false,
        "The assigned OJT company does not have GPS coordinates."
    );
}


/* ============================================================
   HAVERSINE DISTANCE
============================================================ */

function calculateDistanceMeters(
    float $lat1,
    float $lng1,
    float $lat2,
    float $lng2
): float {

    $earthRadius = 6371000;

    $lat1Rad =
        deg2rad($lat1);

    $lat2Rad =
        deg2rad($lat2);

    $deltaLat =
        deg2rad(
            $lat2 - $lat1
        );

    $deltaLng =
        deg2rad(
            $lng2 - $lng1
        );

    $a =
        sin($deltaLat / 2) *
        sin($deltaLat / 2)
        +
        cos($lat1Rad) *
        cos($lat2Rad) *
        sin($deltaLng / 2) *
        sin($deltaLng / 2);

    $a =
        min(
            1,
            max(
                0,
                $a
            )
        );

    $c =
        2 *
        atan2(
            sqrt($a),
            sqrt(1 - $a)
        );

    return
        $earthRadius * $c;
}


/* ============================================================
   GEOFENCE
============================================================ */

$geofenceRadius =
    50;


/*
   Calculate distance between:

   STUDENT GPS
       and
   COMPANY GPS
*/

$distanceMeters =
    calculateDistanceMeters(
        $latitude,
        $longitude,
        $companyLatitude,
        $companyLongitude
    );


$insideCompany =
    $distanceMeters <=
    $geofenceRadius;


/* ============================================================
   CURRENT TIME
============================================================ */

$now =
    new DateTime(
        "now",
        new DateTimeZone(
            "Asia/Manila"
        )
    );


$mongoDate =
    new MongoDB\BSON\UTCDateTime(
        $now->getTimestamp() * 1000
    );


/* ============================================================
   SAVE GPS HISTORY
============================================================ */

try {

    $trackingCollection->insertOne(
        [
            "student_id" =>
                $studentId,

            "latitude" =>
                $latitude,

            "longitude" =>
                $longitude,

            "accuracy" =>
                $accuracy,

            "company_name" =>
                $companyName,

            "company_latitude" =>
                $companyLatitude,

            "company_longitude" =>
                $companyLongitude,

            "distance_meters" =>
                $distanceMeters,

            "inside_company" =>
                $insideCompany,

            "geofence_radius_meters" =>
                $geofenceRadius,

            "timestamp" =>
                $mongoDate,

            "created_at" =>
                $mongoDate
        ]
    );


    /* ========================================================
       UPDATE STUDENT'S LATEST GPS
    ======================================================== */

    $studentsCollection->updateOne(
        [
            "student_id" =>
                $studentId
        ],
        [
            '$set' => [

                "latitude" =>
                    $latitude,

                "longitude" =>
                    $longitude,

                "last_location_update" =>
                    $mongoDate,

                "location_tracking_active" =>
                    true,

                "location_permission" =>
                    true,

                "tracking_active" =>
                    true,

                "tracking_company" =>
                    $companyName,

                "tracking_company_latitude" =>
                    $companyLatitude,

                "tracking_company_longitude" =>
                    $companyLongitude
            ]
        ]
    );


} catch (Throwable $e) {

    error_log(
        "GPS save error: " .
        $e->getMessage()
    );

    responseJson(
        false,
        "Unable to save student GPS location."
    );
}


/* ============================================================
   SUCCESS
============================================================ */

responseJson(
    true,
    "Student location saved.",
    [

        "student_id" =>
            $studentId,

        "student_latitude" =>
            $latitude,

        "student_longitude" =>
            $longitude,

        "accuracy" =>
            $accuracy,

        "company_name" =>
            $companyName,

        "company_latitude" =>
            $companyLatitude,

        "company_longitude" =>
            $companyLongitude,

        "distance_meters" =>
            round(
                $distanceMeters,
                2
            ),

        "inside_company" =>
            $insideCompany,

        "geofence_radius" =>
            $geofenceRadius,

        "timestamp" =>
            $now->format(
                "Y-m-d H:i:s"
            )
    ]
);

