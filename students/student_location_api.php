<?php

session_start();

require_once __DIR__ . '/../db_connect.php';

header("Content-Type: application/json; charset=UTF-8");


/*
===========================================================
 OJTRACK - STUDENT REAL-TIME GEOLOCATION API
===========================================================

 PURPOSE:
    Receives live GPS coordinates from the student's browser.

 FLOW:

    Student Browser
          ↓
    navigator.geolocation.watchPosition()
          ↓
    student_location_api.php
          ↓
    MongoDB students collection
          ↓
    MongoDB ojt_tracking collection
          ↓
    Admin monitoring page

 OJT HOURS:
    8:00 AM - 5:00 PM

 GEOFENCE:
    500 meters
===========================================================
*/


/* =========================================================
   DATABASE
========================================================= */

try {

    $studentsColl =
        $conn->selectCollection("students");

    $deploymentsColl =
        $conn->selectCollection("deployments");

    $companiesColl =
        $conn->selectCollection("ojt_companies");

    $trackingColl =
        $conn->selectCollection("ojt_tracking");

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        "success" => false,
        "tracking" => false,
        "message" => "Database connection error."
    ]);

    exit();
}


/* =========================================================
   SETTINGS
========================================================= */

$OJT_START_TIME = "08:00:00";

$OJT_END_TIME = "17:00:00";

$GEOFENCE_RADIUS_METERS = 500;


/* =========================================================
   GET CURRENT TIME
========================================================= */

function isWithinOJTHours()
{
    global $OJT_START_TIME;
    global $OJT_END_TIME;

    $now = date("H:i:s");

    return (
        $now >= $OJT_START_TIME &&
        $now <= $OJT_END_TIME
    );
}


/* =========================================================
   HAVERSINE DISTANCE
========================================================= */

function computeDistanceKm(
    $lat1,
    $lon1,
    $lat2,
    $lon2
) {

    if (
        !is_numeric($lat1) ||
        !is_numeric($lon1) ||
        !is_numeric($lat2) ||
        !is_numeric($lon2)
    ) {

        return null;
    }


    $lat1 = (float)$lat1;
    $lon1 = (float)$lon1;

    $lat2 = (float)$lat2;
    $lon2 = (float)$lon2;


    $earthRadius = 6371;


    $dLat =
        deg2rad(
            $lat2 - $lat1
        );


    $dLon =
        deg2rad(
            $lon2 - $lon1
        );


    $a =
        sin($dLat / 2) *
        sin($dLat / 2)

        +

        cos(deg2rad($lat1)) *
        cos(deg2rad($lat2)) *

        sin($dLon / 2) *
        sin($dLon / 2);


    $c =
        2 *
        atan2(
            sqrt($a),
            sqrt(1 - $a)
        );


    return $earthRadius * $c;
}


/* =========================================================
   GET COMPANY COORDINATES
========================================================= */

function getCompanyCoordinates(
    $companiesColl,
    $companyName
) {

    $result = [
        "latitude" => null,
        "longitude" => null
    ];


    if (empty($companyName)) {

        return $result;
    }


    try {

        $companyDoc =
            $companiesColl->findOne([
                "company_name" => $companyName
            ]);


        if (!$companyDoc) {

            return $result;
        }


        /*
        -----------------------------------------------------
        LATITUDE
        -----------------------------------------------------
        */

        if (
            isset(
                $companyDoc["company_latitude"]
            )
        ) {

            $result["latitude"] =
                $companyDoc["company_latitude"];

        } elseif (
            isset(
                $companyDoc["company_lat"]
            )
        ) {

            $result["latitude"] =
                $companyDoc["company_lat"];

        } elseif (
            isset(
                $companyDoc["latitude"]
            )
        ) {

            $result["latitude"] =
                $companyDoc["latitude"];
        }


        /*
        -----------------------------------------------------
        LONGITUDE
        -----------------------------------------------------
        */

        if (
            isset(
                $companyDoc["company_longitude"]
            )
        ) {

            $result["longitude"] =
                $companyDoc["company_longitude"];

        } elseif (
            isset(
                $companyDoc["company_lng"]
            )
        ) {

            $result["longitude"] =
                $companyDoc["company_lng"];

        } elseif (
            isset(
                $companyDoc["longitude"]
            )
        ) {

            $result["longitude"] =
                $companyDoc["longitude"];
        }

    } catch (Throwable $e) {

        error_log(
            "Company coordinate error: " .
            $e->getMessage()
        );
    }


    return $result;
}


/* =========================================================
   CHECK REQUEST METHOD
========================================================= */

if ($_SERVER["REQUEST_METHOD"] !== "POST") {

    echo json_encode([
        "success" => false,
        "tracking" => false,
        "message" => "POST request required."
    ]);

    exit();
}


/* =========================================================
   CHECK STUDENT LOGIN
========================================================= */

if (!isset($_SESSION["student_id"])) {

    http_response_code(401);

    echo json_encode([
        "success" => false,
        "tracking" => false,
        "message" => "Student session not found."
    ]);

    exit();
}


$studentId =
    (string)$_SESSION["student_id"];


/* =========================================================
   GET POST DATA
========================================================= */

$latitude =
    $_POST["latitude"] ?? null;

$longitude =
    $_POST["longitude"] ?? null;

$permission =
    $_POST["location_permission"] ?? "0";


/* =========================================================
   CHECK LOCATION PERMISSION
========================================================= */

$permissionGranted =
    $permission === "1" ||
    $permission === 1 ||
    $permission === true ||
    $permission === "true";


if (!$permissionGranted) {

    try {

        $studentsColl->updateOne(
            [
                "student_id" =>
                    $studentId
            ],
            [
                '$set' => [

                    "location_permission" =>
                        false,

                    "location_tracking_active" =>
                        false,

                    "last_tracking_status" =>
                        "Permission denied",

                    "last_tracking_message" =>
                        "Location permission is required."

                ]
            ]
        );

    } catch (Throwable $e) {

        error_log(
            "Permission update error: " .
            $e->getMessage()
        );
    }


    echo json_encode([
        "success" => false,
        "tracking" => false,
        "message" =>
            "Location permission is required."
    ]);

    exit();
}


/* =========================================================
   CHECK OJT HOURS
========================================================= */

if (!isWithinOJTHours()) {

    try {

        $studentsColl->updateOne(
            [
                "student_id" =>
                    $studentId
            ],
            [
                '$set' => [

                    "location_tracking_active" =>
                        false,

                    "last_tracking_status" =>
                        "OJT hours ended",

                    "last_tracking_message" =>
                        "Tracking is available only from 8:00 AM to 5:00 PM."

                ]
            ]
        );

    } catch (Throwable $e) {

        error_log(
            "OJT status update error: " .
            $e->getMessage()
        );
    }


    echo json_encode([
        "success" => true,
        "tracking" => false,
        "message" =>
            "OJT tracking is closed. Tracking is available only from 8:00 AM to 5:00 PM."
    ]);

    exit();
}


/* =========================================================
   VALIDATE GPS
========================================================= */

if (
    !is_numeric($latitude) ||
    !is_numeric($longitude)
) {

    echo json_encode([
        "success" => false,
        "tracking" => false,
        "message" =>
            "Invalid latitude or longitude."
    ]);

    exit();
}


$latitude =
    (float)$latitude;

$longitude =
    (float)$longitude;


/* =========================================================
   FIND STUDENT
========================================================= */

try {

    $student =
        $studentsColl->findOne([
            "student_id" =>
                $studentId
        ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        "success" => false,
        "tracking" => false,
        "message" =>
            "Unable to retrieve student."
    ]);

    exit();
}


if (!$student) {

    echo json_encode([
        "success" => false,
        "tracking" => false,
        "message" =>
            "Student record not found."
    ]);

    exit();
}


/* =========================================================
   CHECK DEPLOYMENT
========================================================= */

$ojtStatus =
    isset($student["ojt_status"])
    ? strtolower(
        trim(
            (string)$student["ojt_status"]
        )
    )
    : "";


if ($ojtStatus !== "deployed") {

    echo json_encode([
        "success" => false,
        "tracking" => false,
        "message" =>
            "Student is not currently deployed."
    ]);

    exit();
}


/* =========================================================
   FIND COMPANY
========================================================= */

$companyName = "";


/*
-------------------------------------------------------------
FROM STUDENT
-------------------------------------------------------------
*/

if (
    isset($student["ojt_company"]) &&
    !empty($student["ojt_company"])
) {

    $companyName =
        (string)$student["ojt_company"];
}


/*
-------------------------------------------------------------
FROM DEPLOYMENT
-------------------------------------------------------------
*/

try {

    $deployment =
        $deploymentsColl->findOne([
            "student_id" =>
                $studentId
        ]);


    if (
        $deployment &&
        isset(
            $deployment["company_name"]
        ) &&
        !empty(
            $deployment["company_name"]
        )
    ) {

        $companyName =
            (string)
            $deployment["company_name"];
    }

} catch (Throwable $e) {

    error_log(
        "Deployment lookup error: " .
        $e->getMessage()
    );
}


if (empty($companyName)) {

    echo json_encode([
        "success" => false,
        "tracking" => false,
        "message" =>
            "No OJT company has been assigned."
    ]);

    exit();
}


/* =========================================================
   COMPANY LOCATION
========================================================= */

$companyCoordinates =
    getCompanyCoordinates(
        $companiesColl,
        $companyName
    );


$companyLat =
    $companyCoordinates["latitude"];

$companyLng =
    $companyCoordinates["longitude"];


if (
    !is_numeric($companyLat) ||
    !is_numeric($companyLng)
) {

    echo json_encode([
        "success" => false,
        "tracking" => false,
        "message" =>
            "Company latitude and longitude are not configured."
    ]);

    exit();
}


$companyLat =
    (float)$companyLat;

$companyLng =
    (float)$companyLng;


/* =========================================================
   CALCULATE DISTANCE
========================================================= */

$distanceKm =
    computeDistanceKm(
        $latitude,
        $longitude,
        $companyLat,
        $companyLng
    );


$distanceMeters =
    $distanceKm !== null
    ? $distanceKm * 1000
    : null;


/* =========================================================
   GEOFENCE
========================================================= */

$insideCompany =
    $distanceMeters !== null &&
    $distanceMeters <=
    $GEOFENCE_RADIUS_METERS;


/* =========================================================
   CURRENT TIME
========================================================= */

$now =
    new MongoDB\BSON\UTCDateTime();


/* =========================================================
   UPDATE STUDENT CURRENT LOCATION
========================================================= */

try {

    $studentsColl->updateOne(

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

                "location_permission" =>
                    true,

                "location_tracking_active" =>
                    true,

                "last_location_update" =>
                    $now,

                "last_tracking_status" =>
                    $insideCompany
                    ? "Inside company area"
                    : "Outside company area",

                "last_tracking_message" =>
                    $insideCompany
                    ? "Student is within the company geofence."
                    : "Student is outside the company geofence.",

                "distance_from_company_meters" =>
                    $distanceMeters,

                "inside_company_radius" =>
                    $insideCompany,

                "tracking_date" =>
                    date("Y-m-d")

            ]

        ]

    );


} catch (Throwable $e) {

    error_log(
        "Student location update error: " .
        $e->getMessage()
    );


    http_response_code(500);

    echo json_encode([
        "success" => false,
        "tracking" => false,
        "message" =>
            "Unable to save current location."
    ]);

    exit();
}


/* =========================================================
   SAVE LOCATION HISTORY
========================================================= */

try {

    $trackingColl->insertOne([

        "student_id" =>
            $studentId,

        "latitude" =>
            $latitude,

        "longitude" =>
            $longitude,

        "company_name" =>
            $companyName,

        "company_latitude" =>
            $companyLat,

        "company_longitude" =>
            $companyLng,

        "distance_meters" =>
            $distanceMeters,

        "inside_company_radius" =>
            $insideCompany,

        "timestamp" =>
            $now,

        "date" =>
            date("Y-m-d")

    ]);

} catch (Throwable $e) {

    /*
    ---------------------------------------------------------
    HISTORY FAILURE DOES NOT STOP LIVE LOCATION
    ---------------------------------------------------------
    */

    error_log(
        "Tracking history error: " .
        $e->getMessage()
    );
}


/* =========================================================
   RESPONSE
========================================================= */

echo json_encode([

    "success" =>
        true,

    "tracking" =>
        true,

    "message" =>
        "Location updated successfully.",

    "student_id" =>
        $studentId,

    "company_name" =>
        $companyName,

    "latitude" =>
        $latitude,

    "longitude" =>
        $longitude,

    "company_latitude" =>
        $companyLat,

    "company_longitude" =>
        $companyLng,

    "distance_meters" =>
        $distanceMeters,

    "inside_company_radius" =>
        $insideCompany,

    "geofence_radius_meters" =>
        $GEOFENCE_RADIUS_METERS,

    "ojt_start" =>
        $OJT_START_TIME,

    "ojt_end" =>
        $OJT_END_TIME,

    "server_time" =>
        date("Y-m-d H:i:s")

]);

exit();

?>