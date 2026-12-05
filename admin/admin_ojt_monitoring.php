
<?php
/* ============================================================
   OJTRACK
   ADMIN OJT REAL-TIME GEOLOCATION MONITORING

   FILE:
   admin_ojt_monitoring.php

   DATABASE:
   MongoDB Atlas

   FEATURES:
   - Real-time student location monitoring
   - MongoDB compatible
   - OJT hours: 8:00 AM - 5:00 PM
   - Student location permission
   - Live tracking status
   - Company geofence
   - Haversine distance
   - Live Leaflet map
   - Student GPS from students collection
   - Student GPS fallback from ojt_tracking collection
   - Automatic refresh every 5 seconds
   - Search
   - Locate student
============================================================ */

session_start();

require_once __DIR__ . "/../db_connect.php";
require_once __DIR__ . "/../admin_access.php";


/* ============================================================
   ADMIN SECURITY
============================================================ */

if (
    !isset($_SESSION["admin"]) &&
    !isset($_SESSION["superadmin"])
) {
    header("Location: ../main_login.php");
    exit();
}

enforceSippCoordinatorPageAccess();


/* ============================================================
   SETTINGS
============================================================ */

const OJT_START_HOUR = 8;
const OJT_END_HOUR   = 17;

/*
   Company geofence radius.

   50 meters is used for the OJTRACK capstone.
*/
const GEOFENCE_RADIUS_METERS = 50;


/* ============================================================
   TIMEZONE
============================================================ */

date_default_timezone_set("Asia/Manila");


/* ============================================================
   HELPER FUNCTIONS
============================================================ */

/**
 * Safely get a field from a MongoDB document.
 */
function getField($document, string $field, $default = null)
{
    if ($document === null) {
        return $default;
    }

    if (is_array($document)) {
        return array_key_exists($field, $document)
            ? $document[$field]
            : $default;
    }

    if ($document instanceof ArrayAccess) {
        if (isset($document[$field])) {
            return $document[$field];
        }
    }

    return $default;
}


/**
 * Safely convert value to string.
 */
function safeString($value): string
{
    if ($value === null) {
        return "";
    }

    if (is_string($value)) {
        return trim($value);
    }

    if (is_scalar($value)) {
        return trim((string)$value);
    }

    return "";
}


/**
 * Safely convert value to float.
 */
function safeFloat($value): ?float
{
    if ($value === null || $value === "") {
        return null;
    }

    if (!is_numeric($value)) {
        return null;
    }

    return (float)$value;
}


/**
 * Convert boolean-like values.
 */
function safeBool($value): bool
{
    if (is_bool($value)) {
        return $value;
    }

    if (is_numeric($value)) {
        return ((int)$value === 1);
    }

    $value = strtolower(
        trim(
            safeString($value)
        )
    );

    return in_array(
        $value,
        [
            "1",
            "true",
            "yes",
            "on",
            "allowed",
            "enabled",
            "active",
            "granted"
        ],
        true
    );
}


/**
 * Convert MongoDB date / timestamp to readable string.
 */
function formatMongoDate($value): string
{
    if ($value === null || $value === "") {
        return "";
    }

    try {

        if ($value instanceof MongoDB\BSON\UTCDateTime) {
            return $value
                ->toDateTime()
                ->setTimezone(
                    new DateTimeZone("Asia/Manila")
                )
                ->format("Y-m-d H:i:s");
        }

        if ($value instanceof DateTimeInterface) {
            return (new DateTime(
                $value->format("Y-m-d H:i:s"),
                $value->getTimezone()
            ))
                ->setTimezone(
                    new DateTimeZone("Asia/Manila")
                )
                ->format("Y-m-d H:i:s");
        }

        if (is_numeric($value)) {

            $number = (int)$value;

            /*
                Detect milliseconds.
            */
            if ($number > 100000000000) {
                $number = (int)($number / 1000);
            }

            return date(
                "Y-m-d H:i:s",
                $number
            );
        }

        return safeString($value);

    } catch (Throwable $e) {
        return safeString($value);
    }
}


/**
 * Haversine distance.
 *
 * Returns meters.
 */
function calculateDistanceMeters(
    float $lat1,
    float $lng1,
    float $lat2,
    float $lng2
): float {

    $earthRadius = 6371000;

    $lat1Rad = deg2rad($lat1);
    $lat2Rad = deg2rad($lat2);

    $deltaLat = deg2rad(
        $lat2 - $lat1
    );

    $deltaLng = deg2rad(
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

    $a = min(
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

    return $earthRadius * $c;
}


/**
 * Check OJT hours.
 */
function isOjtTime(): bool
{
    $now = new DateTime(
        "now",
        new DateTimeZone("Asia/Manila")
    );

    $hour = (int)$now->format("G");

    return (
        $hour >= OJT_START_HOUR &&
        $hour < OJT_END_HOUR
    );
}


/**
 * Current Manila time.
 */
function manilaNow(): DateTime
{
    return new DateTime(
        "now",
        new DateTimeZone("Asia/Manila")
    );
}


/* ============================================================
   FIND STUDENT DEPLOYMENT
============================================================ */

function findStudentDeployment(
    $deploymentsCollection,
    string $studentId
) {

    try {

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

        if ($deployment) {
            return $deployment;
        }


        /*
            Alternative field.
        */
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

        if ($deployment) {
            return $deployment;
        }


        /*
            Alternative uppercase field.
        */
        $deployment =
            $deploymentsCollection->findOne(
                [
                    "studentID" => $studentId
                ],
                [
                    "sort" => [
                        "_id" => -1
                    ]
                ]
            );

        if ($deployment) {
            return $deployment;
        }

    } catch (Throwable $e) {

        error_log(
            "Deployment lookup error: " .
            $e->getMessage()
        );
    }

    return null;
}


/* ============================================================
   FIND COMPANY INFORMATION
============================================================ */

function getCompanyInformation(
    $deployment,
    $companiesCollection
): array {

    $companyName = "";

    $companyLat = null;

    $companyLng = null;


    if ($deployment) {

        $companyName =
            safeString(
                getField(
                    $deployment,
                    "company_name",
                    ""
                )
            );


        /*
            IMPORTANT:
            Deployment coordinates are preferred.
        */

        $companyLat =
            safeFloat(
                getField(
                    $deployment,
                    "latitude",
                    null
                )
            );

        $companyLng =
            safeFloat(
                getField(
                    $deployment,
                    "longitude",
                    null
                )
            );


        /*
            Alternative deployment coordinate names.
        */

        if ($companyLat === null) {

            $companyLat =
                safeFloat(
                    getField(
                        $deployment,
                        "company_latitude",
                        null
                    )
                );
        }

        if ($companyLng === null) {

            $companyLng =
                safeFloat(
                    getField(
                        $deployment,
                        "company_longitude",
                        null
                    )
                );
        }
    }


    /*
        If deployment already contains coordinates,
        use them immediately.
    */

    if (
        $companyLat !== null &&
        $companyLng !== null
    ) {

        return [
            "company_name" => $companyName,
            "company_lat"  => $companyLat,
            "company_lng"  => $companyLng
        ];
    }


    /*
        Fallback to ojt_companies.
    */

    if ($companyName !== "") {

        try {

            $company =
                $companiesCollection->findOne(
                    [
                        "company_name" => $companyName
                    ]
                );


            if ($company) {

                $latFields = [
                    "latitude",
                    "company_latitude",
                    "company_lat",
                    "lat"
                ];

                $lngFields = [
                    "longitude",
                    "company_longitude",
                    "company_lng",
                    "lng"
                ];


                foreach ($latFields as $field) {

                    $value =
                        safeFloat(
                            getField(
                                $company,
                                $field,
                                null
                            )
                        );

                    if ($value !== null) {
                        $companyLat = $value;
                        break;
                    }
                }


                foreach ($lngFields as $field) {

                    $value =
                        safeFloat(
                            getField(
                                $company,
                                $field,
                                null
                            )
                        );

                    if ($value !== null) {
                        $companyLng = $value;
                        break;
                    }
                }
            }

        } catch (Throwable $e) {

            error_log(
                "Company lookup error: " .
                $e->getMessage()
            );
        }
    }


    return [
        "company_name" => $companyName,
        "company_lat"  => $companyLat,
        "company_lng"  => $companyLng
    ];
}


/* ============================================================
   GET LATEST STUDENT TRACKING LOCATION
============================================================ */

function getLatestTrackingLocation(
    $trackingCollection,
    string $studentId
): array {

    $result = [
        "latitude" => null,
        "longitude" => null,
        "last_update" => ""
    ];


    try {

        /*
            Try student_id first.
        */

        $tracking =
            $trackingCollection->findOne(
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

        if (!$tracking) {

            $tracking =
                $trackingCollection->findOne(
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


        if (!$tracking) {
            return $result;
        }


        /*
            Latitude.
        */

        $latitude =
            safeFloat(
                getField(
                    $tracking,
                    "latitude",
                    null
                )
            );


        if ($latitude === null) {

            $latitude =
                safeFloat(
                    getField(
                        $tracking,
                        "lat",
                        null
                    )
                );
        }


        /*
            Longitude.
        */

        $longitude =
            safeFloat(
                getField(
                    $tracking,
                    "longitude",
                    null
                )
            );


        if ($longitude === null) {

            $longitude =
                safeFloat(
                    getField(
                        $tracking,
                        "lng",
                        null
                    )
                );
        }


        /*
            Timestamp.
        */

        $timestamp =
            getField(
                $tracking,
                "timestamp",
                null
            );


        if ($timestamp === null) {

            $timestamp =
                getField(
                    $tracking,
                    "created_at",
                    null
                );
        }


        if ($timestamp === null) {

            $timestamp =
                getField(
                    $tracking,
                    "updated_at",
                    null
                );
        }


        $result = [
            "latitude" =>
                $latitude,

            "longitude" =>
                $longitude,

            "last_update" =>
                formatMongoDate(
                    $timestamp
                )
        ];

    } catch (Throwable $e) {

        error_log(
            "Tracking lookup error: " .
            $e->getMessage()
        );
    }


    return $result;
}


/* ============================================================
   BUILD MONITORING DATA
============================================================ */

function buildMonitoringRows(
    $studentsCollection,
    $deploymentsCollection,
    $companiesCollection,
    $trackingCollection,
    array $studentFilter
): array {

    $rows = [];


    try {

        $studentsCursor =
            $studentsCollection->find(
                $studentFilter,
                [
                    "sort" => [
                        "_id" => -1
                    ]
                ]
            );


        foreach ($studentsCursor as $student) {

            /* =================================================
               STUDENT ID
            ================================================= */

            $studentId =
                safeString(
                    getField(
                        $student,
                        "student_id",
                        ""
                    )
                );


            if ($studentId === "") {
                continue;
            }


            /* =================================================
               DEPLOYMENT
            ================================================= */

            $deployment =
                findStudentDeployment(
                    $deploymentsCollection,
                    $studentId
                );


            /*
                Include deployed students.

                If there is no deployment,
                check ojt_status.
            */

            $ojtStatus =
                safeString(
                    getField(
                        $student,
                        "ojt_status",
                        ""
                    )
                );


            if (
                !$deployment &&
                strcasecmp(
                    $ojtStatus,
                    "Deployed"
                ) !== 0
            ) {
                continue;
            }


            /* =================================================
               STUDENT NAME
            ================================================= */

            $firstName =
                safeString(
                    getField(
                        $student,
                        "first_name",
                        ""
                    )
                );


            $middleName =
                safeString(
                    getField(
                        $student,
                        "middle_name",
                        ""
                    )
                );


            $lastName =
                safeString(
                    getField(
                        $student,
                        "last_name",
                        ""
                    )
                );


            $fullName =
                trim(
                    $firstName .
                    " " .
                    $middleName .
                    " " .
                    $lastName
                );


            if ($fullName === "") {
                $fullName = "Unknown Student";
            }


            /* =================================================
               DEPARTMENT
            ================================================= */

            $department = safeString(getField($student, "department", ""));
            if ($department === "") {
                $department = safeString(getField($student, "dept", ""));
            }


            /* =================================================
               STUDENT GPS FROM STUDENTS COLLECTION
            ================================================= */

            $studentLat =
                safeFloat(
                    getField(
                        $student,
                        "latitude",
                        null
                    )
                );


            $studentLng =
                safeFloat(
                    getField(
                        $student,
                        "longitude",
                        null
                    )
                );


            /*
                Alternative fields.
            */

            if ($studentLat === null) {

                $studentLat =
                    safeFloat(
                        getField(
                            $student,
                            "lat",
                            null
                        )
                    );
            }


            if ($studentLng === null) {

                $studentLng =
                    safeFloat(
                        getField(
                            $student,
                            "lng",
                            null
                        )
                    );
            }


            /* =================================================
               LAST LOCATION UPDATE FROM STUDENT
            ================================================= */

            $lastUpdate =
                formatMongoDate(
                    getField(
                        $student,
                        "last_location_update",
                        null
                    )
                );


            /*
                If no latest student update exists,
                use updated_at.
            */

            if ($lastUpdate === "") {

                $lastUpdate =
                    formatMongoDate(
                        getField(
                            $student,
                            "updated_at",
                            null
                        )
                    );
            }


            /* =================================================
               FALLBACK TO OJT_TRACKING
            ================================================= */

            $latestTracking =
                getLatestTrackingLocation(
                    $trackingCollection,
                    $studentId
                );


            /*
                IMPORTANT:
                If ojt_tracking has newer GPS,
                use it.
            */

            if (
                $latestTracking["latitude"] !== null &&
                $latestTracking["longitude"] !== null
            ) {

                $studentLat =
                    $latestTracking["latitude"];

                $studentLng =
                    $latestTracking["longitude"];


                if (
                    $latestTracking["last_update"] !== ""
                ) {

                    $lastUpdate =
                        $latestTracking["last_update"];
                }
            }


            /* =================================================
               PERMISSION
            ================================================= */

            $locationPermission =
                safeBool(
                    getField(
                        $student,
                        "location_permission",
                        false
                    )
                );


            /*
                Alternative permission field.
            */

            if (!$locationPermission) {

                $locationPermission =
                    safeBool(
                        getField(
                            $student,
                            "tracking_permission",
                            false
                        )
                    );
            }


            /* =================================================
               TRACKING STATUS
            ================================================= */

            $trackingActive =
                safeBool(
                    getField(
                        $student,
                        "location_tracking_active",
                        false
                    )
                );


            /*
                Alternative tracking field.
            */

            if (!$trackingActive) {

                $trackingActive =
                    safeBool(
                        getField(
                            $student,
                            "tracking_active",
                            false
                        )
                    );
            }


            /*
                If the student has permission and
                has a recent tracking record, it can
                still be displayed as location available.

                We do NOT automatically change the
                database tracking status here.
            */


            /* =================================================
               COMPANY
            ================================================= */

            $companyInfo =
                getCompanyInformation(
                    $deployment,
                    $companiesCollection
                );


            $companyName =
                $companyInfo["company_name"];


            $companyLat =
                $companyInfo["company_lat"];


            $companyLng =
                $companyInfo["company_lng"];


            /* =================================================
               DISTANCE
            ================================================= */

            $distanceMeters = null;

            $inside = false;


            if (
                $studentLat !== null &&
                $studentLng !== null &&
                $companyLat !== null &&
                $companyLng !== null
            ) {

                $distanceMeters =
                    calculateDistanceMeters(
                        $studentLat,
                        $studentLng,
                        $companyLat,
                        $companyLng
                    );


                $inside =
                    $distanceMeters <=
                    GEOFENCE_RADIUS_METERS;
            }


            /* =================================================
               ROW
            ================================================= */

            $rows[] = [

                "student_id" =>
                    $studentId,

                "first_name" =>
                    $firstName,

                "middle_name" =>
                    $middleName,

                "last_name" =>
                    $lastName,

                "full_name" =>
                    $fullName,

                "department" =>
                    $department,

                "academic_program" =>
                    safeString(getField($student, "academic_program", getField($student, "program", getField($student, "course", "")))),

                "major" =>
                    safeString(getField($student, "major", getField($student, "specialization", getField($student, "concentration", "")))),

                "section" =>
                    safeString(getField($student, "section", "")),

                "company_name" =>
                    $companyName,

                "student_lat" =>
                    $studentLat,

                "student_lng" =>
                    $studentLng,

                "company_lat" =>
                    $companyLat,

                "company_lng" =>
                    $companyLng,

                "distance_meters" =>
                    $distanceMeters,

                "inside" =>
                    $inside,

                "location_permission" =>
                    $locationPermission,

                "tracking_active" =>
                    $trackingActive,

                "last_location_update" =>
                    $lastUpdate
            ];
        }

    } catch (Throwable $e) {

        error_log(
            "Monitoring build error: " .
            $e->getMessage()
        );
    }


    return $rows;
}


/* ============================================================
   DATABASE COLLECTIONS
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


    /*
        IMPORTANT:
        This collection contains the GPS history.
    */

    $trackingCollection =
        $conn->selectCollection(
            "ojt_tracking"
        );

} catch (Throwable $e) {

    http_response_code(500);

    die(
        "Database connection error: " .
        htmlspecialchars(
            $e->getMessage(),
            ENT_QUOTES,
            "UTF-8"
        )
    );
}


/* ============================================================
   JSON API
============================================================ */

if (
    isset($_GET["api"]) &&
    $_GET["api"] === "1"
) {

    header(
        "Content-Type: application/json; charset=UTF-8"
    );

    header(
        "Cache-Control: no-store, no-cache, must-revalidate, max-age=0"
    );

    header(
        "Pragma: no-cache"
    );


    try {

        $rows =
            buildMonitoringRows(
                $studentsCollection,
                $deploymentsCollection,
                $companiesCollection,
                $trackingCollection,
                currentAdminStudentScopeFilter()
            );


        $trackingCount = 0;

        $insideCount = 0;

        $permissionCount = 0;


        foreach ($rows as $row) {

            if ($row["tracking_active"]) {
                $trackingCount++;
            }

            if ($row["inside"]) {
                $insideCount++;
            }

            if ($row["location_permission"]) {
                $permissionCount++;
            }
        }


        echo json_encode(
            [
                "success" => true,

                "ojt_hours" => [
                    "start" => "08:00",
                    "end" => "17:00",
                    "active" => isOjtTime()
                ],

                "geofence_radius" =>
                    GEOFENCE_RADIUS_METERS,

                "stats" => [
                    "total" =>
                        count($rows),

                    "tracking" =>
                        $trackingCount,

                    "inside" =>
                        $insideCount,

                    "permission" =>
                        $permissionCount
                ],

                "students" =>
                    $rows,

                "server_time" =>
                    manilaNow()->format(
                        "Y-m-d H:i:s"
                    )
            ],
            JSON_UNESCAPED_SLASHES
        );

    } catch (Throwable $e) {

        http_response_code(500);

        echo json_encode(
            [
                "success" => false,
                "message" => $e->getMessage()
            ]
        );
    }

    exit();
}


/* ============================================================
   INITIAL DATA
============================================================ */

$rows =
    buildMonitoringRows(
        $studentsCollection,
        $deploymentsCollection,
        $companiesCollection,
        $trackingCollection,
        currentAdminStudentScopeFilter()
    );


$total =
    count($rows);


$trackingCount = 0;

$insideCount = 0;

$permissionCount = 0;


foreach ($rows as $row) {

    if ($row["tracking_active"]) {
        $trackingCount++;
    }

    if ($row["inside"]) {
        $insideCount++;
    }

    if ($row["location_permission"]) {
        $permissionCount++;
    }
}


?>
<!DOCTYPE html>

<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <meta
        http-equiv="Cache-Control"
        content="no-cache, no-store, must-revalidate"
    >

    <meta
        http-equiv="Pragma"
        content="no-cache"
    >

    <meta
        http-equiv="Expires"
        content="0"
    >

    <title>
        OJTRACK - OJT Monitoring
    </title>


    <!-- ========================================================
         FONT AWESOME
    ========================================================= -->

    <link
        rel="stylesheet"
        href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"
    >


    <!-- ========================================================
         LEAFLET CSS

         IMPORTANT:
         NO integrity attribute.
         This prevents the map from breaking if the
         integrity hash does not match.
    ========================================================= -->

    <link
        rel="stylesheet"
        href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
    >


    <!-- ========================================================
         CSS
    ========================================================= -->

    <style>

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }


        body {
            font-family:
                Arial,
                Helvetica,
                sans-serif;

            background:
                #f1f8f1;

            color:
                #1d1d1d;

            min-height:
                100vh;
        }


        /* =====================================================
           SIDEBAR
        ===================================================== */

        .sidebar {
            position: fixed;

            left: 0;
            top: 0;

            width: 245px;

            height: 100vh;

            background: #145214;

            color: white;

            z-index: 1000;

            box-shadow:
                2px 0 12px
                rgba(0,0,0,.15);

            overflow-y: auto;
        }


        .sidebar-header {
            padding: 25px 20px;

            text-align: center;

            border-bottom:
                1px solid
                rgba(255,255,255,.15);
        }


        .sidebar-header h2 {
            font-size: 20px;

            letter-spacing: 1px;
        }


        .sidebar-menu {
            padding: 15px 10px;
        }


        .sidebar-menu a {
            display: flex;

            align-items: center;

            gap: 13px;

            padding: 13px 15px;

            margin-bottom: 6px;

            border-radius: 8px;

            color: white;

            text-decoration: none;

            font-size: 14px;

            transition:
                .2s ease;
        }


        .sidebar-menu a:hover {
            background:
                rgba(255,255,255,.12);
        }


        .sidebar-menu a.active {
            background: #1f7a1f;

            box-shadow:
                inset 3px 0 0 white;
        }


        .sidebar-menu a i {
            width: 20px;

            text-align: center;
        }


        /* =====================================================
           MAIN
        ===================================================== */

        .main-content {
            margin-left: 245px;

            padding: 25px;

            min-height: 100vh;
        }


        /* =====================================================
           HEADER
        ===================================================== */

        .header {
            background: white;

            border-radius: 14px;

            padding: 24px;

            margin-bottom: 20px;

            display: flex;

            justify-content:
                space-between;

            align-items: center;

            gap: 20px;

            box-shadow:
                0 3px 12px
                rgba(0,0,0,.06);
        }


        .header h1 {
            color: #145214;

            font-size: 27px;

            margin-bottom: 8px;
        }


        .header p {
            color: #666;

            font-size: 14px;
        }


        .header-right {
            text-align: right;
        }


        .live-clock {
            font-weight: bold;

            font-size: 18px;

            color: #145214;

            margin-bottom: 8px;
        }


        .ojt-status-box {
            display: inline-flex;

            align-items: center;

            gap: 8px;

            padding: 8px 12px;

            border-radius: 20px;

            background: #edf7ed;

            color: #145214;

            font-size: 13px;

            font-weight: bold;
        }


        .status-dot {
            width: 9px;

            height: 9px;

            border-radius: 50%;

            background: #999;
        }


        .ojt-status-box.active
        .status-dot {
            background: #20a020;

            box-shadow:
                0 0 7px
                rgba(32,160,32,.7);
        }


        .ojt-status-box.inactive
        .status-dot {
            background: #d9534f;
        }


        /* =====================================================
           CARDS
        ===================================================== */

        .cards {
            display: grid;

            grid-template-columns:
                repeat(4,1fr);

            gap: 15px;

            margin-bottom: 20px;
        }


        .card {
            background: white;

            border-radius: 14px;

            padding: 20px;

            border-left:
                4px solid #1f7a1f;

            box-shadow:
                0 3px 12px
                rgba(0,0,0,.06);
        }


        .card h3 {
            color: #666;

            font-size: 13px;

            margin-bottom: 10px;
        }


        .card p {
            color: #145214;

            font-size: 30px;

            font-weight: bold;
        }


        /* =====================================================
           MAP
        ===================================================== */

        .map-container {
            background: white;

            border-radius: 14px;

            padding: 15px;

            margin-bottom: 20px;

            box-shadow:
                0 3px 12px
                rgba(0,0,0,.06);
        }


        .map-header {
            display: flex;

            justify-content:
                space-between;

            align-items: center;

            gap: 15px;

            padding:
                5px 5px 12px 5px;
        }


        .map-title {
            color: #145214;

            font-size: 16px;

            font-weight: bold;
        }


        .map-subtitle {
            color: #777;

            font-size: 12px;

            margin-top: 3px;
        }


        .refresh-label {
            color: #145214;

            font-size: 12px;

            font-weight: bold;
        }


        /*
           IMPORTANT MAP FIX:
           Explicit width + height.
        */

        #map {
            width: 100%;

            height: 550px;

            min-height: 400px;

            border-radius: 10px;

            overflow: hidden;

            background: #ddd;
        }


        /*
           Make Leaflet tiles render correctly.
        */

        .leaflet-container {
            width: 100%;

            height: 100%;

            font-family:
                Arial,
                Helvetica,
                sans-serif;
        }


        .leaflet-tile {
            max-width: none !important;
        }


        .leaflet-control {
            z-index: 500;
        }


        /* =====================================================
           SEARCH
        ===================================================== */

        .search-box {
            background: white;

            border-radius: 12px;

            padding: 12px 15px;

            margin-bottom: 20px;

            display: flex;

            align-items: center;

            gap: 10px;

            box-shadow:
                0 3px 12px
                rgba(0,0,0,.06);
        }


        .search-box i {
            color: #145214;
        }


        .search-box input {
            width: 100%;

            border: none;

            outline: none;

            font-size: 14px;
        }


        /* =====================================================
           TABLE
        ===================================================== */

        .table-container {
            background: white;

            border-radius: 14px;

            padding: 15px;

            box-shadow:
                0 3px 12px
                rgba(0,0,0,.06);

            overflow: hidden;
        }


        .table-wrapper {
            width: 100%;

            overflow-x: auto;
        }


        table {
            width: 100%;

            min-width: 1250px;

            border-collapse:
                collapse;
        }


        th {
            background: #145214;

            color: white;

            padding: 13px 10px;

            text-align: left;

            font-size: 12px;

            white-space: nowrap;
        }


        td {
            padding: 12px 10px;

            border-bottom:
                1px solid #e7e7e7;

            font-size: 12px;

            vertical-align: middle;
        }


        tbody tr:hover {
            background: #f7fbf7;
        }


        td strong {
            display: block;

            color: #222;

            margin-bottom: 4px;
        }


        .small-muted {
            display: block;

            color: #777;

            font-size: 11px;
        }


        /* =====================================================
           BADGES
        ===================================================== */

        .badge {
            display: inline-block;

            padding: 5px 8px;

            border-radius: 20px;

            font-size: 10px;

            font-weight: bold;

            white-space: nowrap;
        }


        .badge.inside,
        .badge.allowed,
        .badge.tracking {
            background: #dff5df;

            color: #147014;
        }


        .badge.outside {
            background: #fde3e3;

            color: #b32626;
        }


        .badge.disabled,
        .badge.stopped {
            background: #eeeeee;

            color: #666;
        }


        /* =====================================================
           LOCATE BUTTON
        ===================================================== */

        .locate-btn {
            border: none;

            background: #145214;

            color: white;

            padding: 7px 10px;

            border-radius: 7px;

            cursor: pointer;

            font-size: 11px;

            transition: .2s;
        }


        .locate-btn:hover {
            background: #1f7a1f;

            transform:
                translateY(-1px);
        }


        /* =====================================================
           CONNECTION
        ===================================================== */

        .connection-status {
            position: fixed;

            right: 20px;

            bottom: 20px;

            padding: 9px 14px;

            border-radius: 20px;

            background: #145214;

            color: white;

            font-size: 12px;

            font-weight: bold;

            box-shadow:
                0 3px 10px
                rgba(0,0,0,.2);

            z-index: 2000;
        }


        .connection-status.offline {
            background: #b32626;
        }


        /* =====================================================
           POPUP
        ===================================================== */

        .popup-title {
            font-weight: bold;

            color: #145214;

            font-size: 15px;

            margin-bottom: 6px;
        }


        .popup-line {
            font-size: 12px;

            margin: 4px 0;
        }


        /* =====================================================
           MOBILE
        ===================================================== */

        @media (max-width:1100px) {

            .cards {
                grid-template-columns:
                    repeat(2,1fr);
            }
        }


        @media (max-width:768px) {

            .sidebar {
                width: 70px;
            }


            .sidebar-header h2 {
                display: none;
            }


            .sidebar-menu a span {
                display: none;
            }


            .sidebar-menu a {
                justify-content: center;
            }


            .main-content {
                margin-left: 70px;

                padding: 15px;
            }


            .header {
                flex-direction: column;

                align-items:
                    flex-start;
            }


            .header-right {
                text-align: left;
            }


            .cards {
                grid-template-columns: 1fr;
            }


            .map-header {
                flex-direction: column;

                align-items:
                    flex-start;
            }


            #map {
                height: 420px;
            }
        }

    </style>

</head>


<body>


<!-- ============================================================
     SIDEBAR
============================================================ -->

<aside class="sidebar">

    <div class="sidebar-header">

        <h2>
            OJTRACK ADMIN
        </h2>

    </div>


    <nav class="sidebar-menu">

        <a href="adminpage.php">
            <i class="fa-solid fa-chart-line"></i>
            <span>Dashboard</span>
        </a>


        <a href="studentlistpage.php">
            <i class="fa-solid fa-user-graduate"></i>
            <span>Students</span>
        </a>


        <a href="adminprofile.php">
            <i class="fa-solid fa-user"></i>
            <span>Profile</span>
        </a>


        <a href="departmentpage.php">
            <i class="fa-solid fa-building-columns"></i>
            <span>Departments</span>
        </a>


        <a
            href="admin_ojt_monitoring.php"
            class="active"
        >
            <i class="fa-solid fa-location-crosshairs"></i>
            <span>OJT Monitoring</span>
        </a>


        <a href="admin_documents.php">
            <i class="fa-solid fa-file-lines"></i>
            <span>Documents</span>
        </a>


        <a href="admin_deployments.php">
            <i class="fa-solid fa-building-circle-check"></i>
            <span>Company Approval</span>
        </a>


        <a href="adminlogout.php">
            <i class="fa-solid fa-right-from-bracket"></i>
            <span>Logout</span>
        </a>

    </nav>

</aside>


<!-- ============================================================
     MAIN CONTENT
============================================================ -->

<main class="main-content">


    <!-- ========================================================
         HEADER
    ========================================================= -->

    <section class="header">

        <div>

            <h1>
                OJT Real-Time Geo Location Monitoring
            </h1>

            <p>
                Students are monitored using their latest
                GPS location during OJT hours.
            </p>

        </div>


        <div class="header-right">

            <div
                id="clock"
                class="live-clock"
            >
                --:--:--
            </div>


            <div
                id="ojtStatus"
                class="ojt-status-box"
            >

                <span class="status-dot"></span>

                <span id="ojtStatusText">
                    Checking OJT hours...
                </span>

            </div>

        </div>

    </section>


    <!-- ========================================================
         SUMMARY CARDS
    ========================================================= -->

    <section class="cards">

        <div class="card">

            <h3>
                Total Active OJT
            </h3>

            <p id="totalStudents">
                <?= (int)$total ?>
            </p>

        </div>


        <div class="card">

            <h3>
                Currently Tracking
            </h3>

            <p id="trackingStudents">
                <?= (int)$trackingCount ?>
            </p>

        </div>


        <div class="card">

            <h3>
                Inside Company Radius
            </h3>

            <p id="insideCompany">
                <?= (int)$insideCount ?>
            </p>

        </div>


        <div class="card">

            <h3>
                Location Permission ON
            </h3>

            <p id="permissionOn">
                <?= (int)$permissionCount ?>
            </p>

        </div>

    </section>


    <!-- ========================================================
         MAP
    ========================================================= -->

    <section class="map-container">

        <div class="map-header">

            <div>

                <div class="map-title">
                    <i class="fa-solid fa-map-location-dot"></i>
                    Live Student Locations
                </div>

                <div class="map-subtitle">
                    Green circle = company geofence
                </div>

            </div>


            <div class="refresh-label">

                <i class="fa-solid fa-rotate"></i>

                Auto refresh: 5 seconds

            </div>

        </div>


        <div id="map"></div>

    </section>


    <!-- ========================================================
         SEARCH
    ========================================================= -->

    <div class="search-box">

        <i class="fa-solid fa-magnifying-glass"></i>

        <input
            type="text"
            id="searchInput"
            placeholder="Search student, ID, department or company..."
            autocomplete="off"
        >

    </div>

    <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin:12px 0 18px;">
        <label style="display:grid;gap:5px;font-weight:700;color:#526252;">
            Program
            <select id="programFilter" style="min-width:0;padding:10px;border:1px solid #dce8dd;border-radius:8px;">
                <option value="">All programs</option>
            </select>
        </label>
        <label style="display:grid;gap:5px;font-weight:700;color:#526252;">
            Major
            <select id="majorFilter" style="min-width:0;padding:10px;border:1px solid #dce8dd;border-radius:8px;">
                <option value="">All majors</option>
            </select>
        </label>
        <label style="display:grid;gap:5px;font-weight:700;color:#526252;">
            Section
            <select id="sectionFilter" style="min-width:0;padding:10px;border:1px solid #dce8dd;border-radius:8px;">
                <option value="">All sections</option>
            </select>
        </label>
    </div>


    <!-- ========================================================
         TABLE
    ========================================================= -->

    <section class="table-container">

        <div
            style="
                padding:5px 5px 15px 5px;
            "
        >

            <strong
                style="
                    color:#145214;
                    font-size:16px;
                "
            >
                OJT Students
            </strong>


            <div
                style="
                    color:#777;
                    font-size:12px;
                    margin-top:3px;
                "
            >
                Real-time student monitoring information.
            </div>

        </div>


        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>

                        <th>
                            Student / ID
                        </th>

                        <th>
                            Department
                        </th>

                        <th>
                            Company
                        </th>

                        <th>
                            Student Location
                        </th>

                        <th>
                            Company Location
                        </th>

                        <th>
                            Distance
                        </th>

                        <th>
                            Status
                        </th>

                        <th>
                            Permission
                        </th>

                        <th>
                            Tracking
                        </th>

                        <th>
                            Last Update
                        </th>

                        <th>
                            Action
                        </th>

                    </tr>

                </thead>


                <tbody id="studentTableBody">

                    <?php foreach ($rows as $row): ?>

                        <?php

                        $sid =
                            htmlspecialchars(
                                $row["student_id"],
                                ENT_QUOTES,
                                "UTF-8"
                            );


                        $fullName =
                            htmlspecialchars(
                                $row["full_name"],
                                ENT_QUOTES,
                                "UTF-8"
                            );


                        $department =
                            htmlspecialchars(
                                $row["department"],
                                ENT_QUOTES,
                                "UTF-8"
                            );

                        $academicProgram = htmlspecialchars(
                            $row["academic_program"],
                            ENT_QUOTES,
                            "UTF-8"
                        );

                        $major = htmlspecialchars(
                            $row["major"],
                            ENT_QUOTES,
                            "UTF-8"
                        );

                        $section = htmlspecialchars(
                            $row["section"],
                            ENT_QUOTES,
                            "UTF-8"
                        );


                        $companyName =
                            htmlspecialchars(
                                $row["company_name"],
                                ENT_QUOTES,
                                "UTF-8"
                            );

                        ?>


                        <tr
                            data-student-id="<?= $sid ?>"
                        >

                            <td>

                                <strong>
                                    <?= $fullName ?>
                                </strong>

                                <span class="small-muted">
                                    <?= $sid ?>
                                </span>
                                <span class="small-muted">
                                    <?= $academicProgram !== '' ? $academicProgram : 'Program not recorded' ?>
                                    <?= $major !== '' ? ' • ' . $major : '' ?>
                                    <?= $section !== '' ? ' • Section ' . $section : '' ?>
                                </span>

                            </td>


                            <td>

                                <?= $department !== ""
                                    ? $department
                                    : "N/A"
                                ?>

                            </td>


                            <td>

                                <?php if ($companyName !== ""): ?>

                                    <?= $companyName ?>

                                <?php else: ?>

                                    <span class="small-muted">
                                        No company assigned
                                    </span>

                                <?php endif; ?>

                            </td>


                            <td>

                                <?php if (
                                    $row["student_lat"] !== null &&
                                    $row["student_lng"] !== null
                                ): ?>

                                    <?= number_format(
                                        $row["student_lat"],
                                        6
                                    ) ?>,

                                    <?= number_format(
                                        $row["student_lng"],
                                        6
                                    ) ?>

                                <?php else: ?>

                                    <span class="small-muted">
                                        No GPS data
                                    </span>

                                <?php endif; ?>

                            </td>


                            <td>

                                <?php if (
                                    $row["company_lat"] !== null &&
                                    $row["company_lng"] !== null
                                ): ?>

                                    <?= number_format(
                                        $row["company_lat"],
                                        6
                                    ) ?>,

                                    <?= number_format(
                                        $row["company_lng"],
                                        6
                                    ) ?>

                                <?php else: ?>

                                    <span class="small-muted">
                                        No company coordinates
                                    </span>

                                <?php endif; ?>

                            </td>


                            <td>

                                <?php if (
                                    $row["distance_meters"] !== null
                                ): ?>

                                    <?= number_format(
                                        $row["distance_meters"],
                                        1
                                    ) ?>
                                    m

                                <?php else: ?>

                                    N/A

                                <?php endif; ?>

                            </td>


                            <td>

                                <?php if ($row["inside"]): ?>

                                    <span class="badge inside">
                                        INSIDE
                                    </span>

                                <?php else: ?>

                                    <span class="badge outside">
                                        OUTSIDE
                                    </span>

                                <?php endif; ?>

                            </td>


                            <td>

                                <?php if (
                                    $row["location_permission"]
                                ): ?>

                                    <span class="badge allowed">
                                        ALLOWED
                                    </span>

                                <?php else: ?>

                                    <span class="badge disabled">
                                        DISABLED
                                    </span>

                                <?php endif; ?>

                            </td>


                            <td>

                                <?php if (
                                    $row["tracking_active"]
                                ): ?>

                                    <span class="badge tracking">
                                        LIVE
                                    </span>

                                <?php else: ?>

                                    <span class="badge stopped">
                                        STOPPED
                                    </span>

                                <?php endif; ?>

                            </td>


                            <td>

                                <?= $row["last_location_update"] !== ""
                                    ? htmlspecialchars(
                                        $row["last_location_update"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    )
                                    : "No update"
                                ?>

                            </td>


                          
<td>

    <button
        type="button"
        class="locate-btn"
        onclick='requestLocationTracking(${JSON.stringify(
            String(student.student_id)
        )})'
    >

        <i class="fa-solid fa-location-dot"></i>

        Locate

    </button>

</td>



                        </tr>

                    <?php endforeach; ?>


                    <?php if (empty($rows)): ?>

                        <tr>

                            <td
                                colspan="11"
                                style="
                                    text-align:center;
                                    padding:30px;
                                    color:#777;
                                "
                            >

                                No deployed OJT students found.

                            </td>

                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</main>


<!-- ============================================================
     CONNECTION STATUS
============================================================ -->

<div
    id="connectionStatus"
    class="connection-status"
>
    ● Connecting...
</div>


<!-- ============================================================
     LEAFLET JS

     IMPORTANT:
     NO integrity attribute.
============================================================ -->

<script
    src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"
></script>


<script>

/* ============================================================
   GLOBAL VARIABLES
============================================================ */

let map = null;

let studentMarkers = {};

let companyMarkers = {};

let companyCircles = {};

let studentData = [];

let refreshInProgress = false;

let firstMapLoad = true;
let selectedProgram = '';
let selectedMajor = '';
let selectedSection = '';


/* ============================================================
   CONSTANTS
============================================================ */

const GEOFENCE_RADIUS =
    <?= (int)GEOFENCE_RADIUS_METERS ?>;


/*
   San Pablo, Laguna approximate center.
*/
const DEFAULT_LAT = 14.0648;

const DEFAULT_LNG = 121.3251;


/* ============================================================
   INITIALIZE MAP
============================================================ */

function initializeMap() {

    if (map !== null) {
        return;
    }


    map = L.map(
        "map",
        {
            zoomControl: true,
            preferCanvas: false
        }
    );


    /*
       OpenStreetMap tiles.

       No integrity attribute is used.
    */

    L.tileLayer(
        "https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png",
        {
            maxZoom: 19,

            attribution:
                "&copy; OpenStreetMap contributors"
        }
    ).addTo(map);


    /*
       Initial view.
    */

    map.setView(
        [
            DEFAULT_LAT,
            DEFAULT_LNG
        ],
        13
    );


    /*
       VERY IMPORTANT:
       Fix Leaflet map size.
    */

    setTimeout(
        function () {

            if (map) {
                map.invalidateSize(true);
            }

        },
        300
    );


    setTimeout(
        function () {

            if (map) {
                map.invalidateSize(true);
            }

        },
        1000
    );
}


/* ============================================================
   ESCAPE HTML
============================================================ */

function escapeHtml(value) {

    if (
        value === null ||
        value === undefined
    ) {
        return "";
    }


    return String(value)
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#039;");
}


/* ============================================================
   FORMAT NUMBER
============================================================ */

function formatNumber(
    value,
    decimals = 6
) {

    if (
        value === null ||
        value === undefined ||
        value === "" ||
        isNaN(Number(value))
    ) {
        return "N/A";
    }


    return Number(value)
        .toFixed(decimals);
}
/* ============================================================
   SEND LOCATION TRACKING REQUEST
============================================================ */

async function requestLocationTracking(studentId) {

    const id = String(studentId);

    const student =
        studentData.find(function(item) {

            return String(
                item.student_id
            ) === id;

        });


    if (!student) {

        alert(
            "Student is not available in the current monitoring data."
        );

        return;
    }


    /*
       Prevent duplicate requests.
    */

    if (
        student.tracking_request_status ===
        "pending"
    ) {

        alert(
            "A location tracking request is already waiting for the student."
        );

        return;
    }


    if (
        student.tracking_active
    ) {

        alert(
            "This student is already being tracked."
        );

        return;
    }


    const confirmed =
        confirm(
            "Send a location tracking request to " +
            student.full_name +
            "?\n\n" +
            "The student must accept the request before " +
            "their location can be tracked."
        );


    if (!confirmed) {
        return;
    }


    try {

        const formData =
            new FormData();

        formData.append(
            "student_id",
            id
        );


        const response =
            await fetch(
                "request_location_tracking.php",
                {
                    method: "POST",

                    body: formData,

                    cache: "no-store"
                }
            );


        const data =
            await response.json();


        if (!data.success) {

            alert(
                data.message ||
                "Unable to send tracking request."
            );

            return;
        }


        alert(
            "Location tracking request sent successfully.\n\n" +
            "The student must accept the request on their device."
        );


        /*
           Refresh monitoring data.
        */

        await refreshStudentLocations();


    } catch (error) {

        console.error(
            "Tracking request error:",
            error
        );


        alert(
            "Unable to contact the server."
        );
    }
}



/* ============================================================
   CLOCK
============================================================ */

function updateClock() {

    const now =
        new Date();


    const clock =
        document.getElementById(
            "clock"
        );


    if (!clock) {
        return;
    }


    clock.textContent =
        new Intl.DateTimeFormat(
            "en-PH",
            {
                timeZone:
                    "Asia/Manila",

                year:
                    "numeric",

                month:
                    "short",

                day:
                    "2-digit",

                hour:
                    "2-digit",

                minute:
                    "2-digit",

                second:
                    "2-digit",

                hour12:
                    true
            }
        ).format(now);


    /*
       Determine OJT hours.
    */

    const parts =
        new Intl.DateTimeFormat(
            "en-US",
            {
                timeZone:
                    "Asia/Manila",

                hour:
                    "2-digit",

                minute:
                    "2-digit",

                hour12:
                    false
            }
        ).formatToParts(now);


    let hour = 0;


    parts.forEach(
        function(part) {

            if (
                part.type === "hour"
            ) {

                hour =
                    parseInt(
                        part.value,
                        10
                    );
            }

        }
    );


    const active =
        hour >= 8 &&
        hour < 17;


    updateOjtStatus(active);
}


/* ============================================================
   OJT STATUS
============================================================ */

function updateOjtStatus(active) {

    const box =
        document.getElementById(
            "ojtStatus"
        );


    const text =
        document.getElementById(
            "ojtStatusText"
        );


    if (!box || !text) {
        return;
    }


    if (active) {

        box.classList.add(
            "active"
        );

        box.classList.remove(
            "inactive"
        );

        text.textContent =
            "OJT tracking hours are ACTIVE (8:00 AM - 5:00 PM)";

    } else {

        box.classList.remove(
            "active"
        );

        box.classList.add(
            "inactive"
        );

        text.textContent =
            "Outside OJT tracking hours";
    }
}


/* ============================================================
   CREATE STUDENT MARKER
============================================================ */

function createStudentMarker(student) {

    const id =
        String(
            student.student_id
        );


    const lat =
        Number(
            student.student_lat
        );


    const lng =
        Number(
            student.student_lng
        );


    /*
       No GPS.
    */

    if (
        student.student_lat === null ||
        student.student_lng === null ||
        isNaN(lat) ||
        isNaN(lng)
    ) {

        if (
            studentMarkers[id]
        ) {

            map.removeLayer(
                studentMarkers[id]
            );

            delete studentMarkers[id];
        }

        return;
    }


    /*
       Different icon when tracking is active.
    */

    const background =
        student.tracking_active
            ? "#145214"
            : "#777";


    const markerHtml =
        `
        <div
            style="
                width:38px;
                height:38px;
                border-radius:50%;
                background:${background};
                border:3px solid white;
                box-shadow:
                    0 2px 10px
                    rgba(0,0,0,.4);
                display:flex;
                align-items:center;
                justify-content:center;
                color:white;
                font-size:17px;
            "
        >
            <i class="fa-solid fa-user-graduate"></i>
        </div>
        `;


    const icon =
        L.divIcon(
            {
                html:
                    markerHtml,

                className:
                    "",

                iconSize:
                    [38,38],

                iconAnchor:
                    [19,19],

                popupAnchor:
                    [0,-19]
            }
        );


    const popup =
        `
        <div>

            <div class="popup-title">
                ${escapeHtml(student.full_name)}
            </div>

            <div class="popup-line">
                <strong>ID:</strong>
                ${escapeHtml(student.student_id)}
            </div>

            <div class="popup-line">
                <strong>Department:</strong>
                ${escapeHtml(student.department || "N/A")}
            </div>

            <div class="popup-line">
                <strong>Company:</strong>
                ${escapeHtml(student.company_name || "No company")}
            </div>

            <div class="popup-line">
                <strong>Latitude:</strong>
                ${formatNumber(student.student_lat,6)}
            </div>

            <div class="popup-line">
                <strong>Longitude:</strong>
                ${formatNumber(student.student_lng,6)}
            </div>

            <div class="popup-line">
                <strong>Distance:</strong>
                ${
                    student.distance_meters !== null
                    ? formatNumber(
                        student.distance_meters,
                        1
                    ) + " m"
                    : "N/A"
                }
            </div>

            <div class="popup-line">
                <strong>Geofence:</strong>
                ${
                    student.inside
                    ? "INSIDE"
                    : "OUTSIDE"
                }
            </div>

            <div class="popup-line">
                <strong>Permission:</strong>
                ${
                    student.location_permission
                    ? "ALLOWED"
                    : "DISABLED"
                }
            </div>

            <div class="popup-line">
                <strong>Tracking:</strong>
                ${
                    student.tracking_active
                    ? "LIVE"
                    : "STOPPED"
                }
            </div>

            <div class="popup-line">
                <strong>Last Update:</strong>
                ${escapeHtml(
                    student.last_location_update ||
                    "No update"
                )}
            </div>

        </div>
        `;


    /*
       Update existing marker.
    */

    if (
        studentMarkers[id]
    ) {

        studentMarkers[id]
            .setLatLng(
                [
                    lat,
                    lng
                ]
            )
            .setIcon(
                icon
            )
            .bindPopup(
                popup
            );

    } else {

        studentMarkers[id] =
            L.marker(
                [
                    lat,
                    lng
                ],
                {
                    icon:
                        icon
                }
            )
            .addTo(map)
            .bindPopup(
                popup
            );
    }
}


/* ============================================================
   COMPANY MARKER
============================================================ */

function createCompanyMarker(student) {

    if (
        student.company_lat === null ||
        student.company_lng === null
    ) {
        return;
    }


    const lat =
        Number(
            student.company_lat
        );


    const lng =
        Number(
            student.company_lng
        );


    if (
        isNaN(lat) ||
        isNaN(lng)
    ) {
        return;
    }


    const companyName =
        student.company_name ||
        "OJT Company";


    /*
       Normalize company key.
    */

    const key =
        companyName
            .toLowerCase()
            .replace(
                /[^a-z0-9]/g,
                "_"
            );


    const icon =
        L.divIcon(
            {
                html:
                    `
                    <div
                        style="
                            width:32px;
                            height:32px;
                            border-radius:50%;
                            background:white;
                            border:3px solid #145214;
                            display:flex;
                            align-items:center;
                            justify-content:center;
                            color:#145214;
                            box-shadow:
                                0 2px 7px
                                rgba(0,0,0,.35);
                        "
                    >
                        <i class="fa-solid fa-building"></i>
                    </div>
                    `,

                className:
                    "",

                iconSize:
                    [32,32],

                iconAnchor:
                    [16,16]
            }
        );


    /*
       Company marker.
    */

    if (
        companyMarkers[key]
    ) {

        companyMarkers[key]
            .setLatLng(
                [
                    lat,
                    lng
                ]
            );

    } else {

        companyMarkers[key] =
            L.marker(
                [
                    lat,
                    lng
                ],
                {
                    icon:
                        icon
                }
            )
            .addTo(map)
            .bindPopup(
                `
                <div>

                    <div class="popup-title">
                        ${escapeHtml(companyName)}
                    </div>

                    <div class="popup-line">
                        OJT Company
                    </div>

                    <div class="popup-line">
                        Geofence:
                        ${GEOFENCE_RADIUS} meters
                    </div>

                </div>
                `
            );
    }


    /*
       Company geofence.
    */

    if (
        companyCircles[key]
    ) {

        companyCircles[key]
            .setLatLng(
                [
                    lat,
                    lng
                ]
            )
            .setRadius(
                GEOFENCE_RADIUS
            );

    } else {

        companyCircles[key] =
            L.circle(
                [
                    lat,
                    lng
                ],
                {
                    radius:
                        GEOFENCE_RADIUS,

                    color:
                        "#145214",

                    fillColor:
                        "#1f7a1f",

                    fillOpacity:
                        0.12,

                    weight:
                        2
                }
            )
            .addTo(map);
    }
}


/* ============================================================
   CLEANUP STUDENT MARKERS
============================================================ */

function cleanupStudentMarkers(students) {

    const ids =
        new Set(
            students.map(
                function(student) {

                    return String(
                        student.student_id
                    );

                }
            )
        );


    Object.keys(
        studentMarkers
    ).forEach(
        function(id) {

            if (
                !ids.has(id)
            ) {

                if (
                    map.hasLayer(
                        studentMarkers[id]
                    )
                ) {

                    map.removeLayer(
                        studentMarkers[id]
                    );
                }


                delete studentMarkers[id];
            }

        }
    );
}


/* ============================================================
   CLEANUP COMPANY MARKERS
============================================================ */

function cleanupCompanyMarkers(students) {

    const keys =
        new Set();


    students.forEach(
        function(student) {

            if (
                student.company_name &&
                student.company_lat !== null &&
                student.company_lng !== null
            ) {

                const key =
                    student.company_name
                        .toLowerCase()
                        .replace(
                            /[^a-z0-9]/g,
                            "_"
                        );

                keys.add(key);
            }

        }
    );


    Object.keys(
        companyMarkers
    ).forEach(
        function(key) {

            if (
                !keys.has(key)
            ) {

                if (
                    map.hasLayer(
                        companyMarkers[key]
                    )
                ) {

                    map.removeLayer(
                        companyMarkers[key]
                    );
                }


                delete companyMarkers[key];
            }

        }
    );


    Object.keys(
        companyCircles
    ).forEach(
        function(key) {

            if (
                !keys.has(key)
            ) {

                if (
                    map.hasLayer(
                        companyCircles[key]
                    )
                ) {

                    map.removeLayer(
                        companyCircles[key]
                    );
                }


                delete companyCircles[key];
            }

        }
    );
}


/* ============================================================
   UPDATE MAP
============================================================ */

function updateMap(students) {

    if (!map) {
        return;
    }


    cleanupStudentMarkers(
        students
    );


    cleanupCompanyMarkers(
        students
    );


    students.forEach(
        function(student) {

            createStudentMarker(
                student
            );


            createCompanyMarker(
                student
            );

        }
    );


    /*
       First load:
       fit map to student + company coordinates.
    */

    if (
        firstMapLoad
    ) {

        const points = [];


        students.forEach(
            function(student) {

                const studentLat =
                    Number(
                        student.student_lat
                    );

                const studentLng =
                    Number(
                        student.student_lng
                    );


                if (
                    !isNaN(studentLat) &&
                    !isNaN(studentLng)
                ) {

                    points.push(
                        [
                            studentLat,
                            studentLng
                        ]
                    );
                }


                const companyLat =
                    Number(
                        student.company_lat
                    );

                const companyLng =
                    Number(
                        student.company_lng
                    );


                if (
                    !isNaN(companyLat) &&
                    !isNaN(companyLng)
                ) {

                    points.push(
                        [
                            companyLat,
                            companyLng
                        ]
                    );
                }

            }
        );


        if (
            points.length > 0
        ) {

            const bounds =
                L.latLngBounds(
                    points
                );


            map.fitBounds(
                bounds,
                {
                    padding:
                        [50,50],

                    maxZoom:
                        17
                }
            );

        }


        firstMapLoad = false;
    }


    /*
       Fix torn / incorrectly sized map.
    */

    setTimeout(
        function() {

            if (map) {
                map.invalidateSize(true);
            }

        },
        100
    );
}


/* ============================================================
   UPDATE COUNTERS
============================================================ */

function populateMonitoringFilter(select, values, placeholder, selected) {
    const options = [...new Set(values.map(value => String(value || '').trim()).filter(Boolean))]
        .sort((left, right) => left.localeCompare(right));
    select.replaceChildren(new Option(placeholder, ''));
    options.forEach(value => select.add(new Option(value, value)));
    if (options.includes(selected)) {
        select.value = selected;
    }
}

function refreshMonitoringFilterOptions() {
    const programFilter = document.getElementById('programFilter');
    const majorFilter = document.getElementById('majorFilter');
    const sectionFilter = document.getElementById('sectionFilter');

    const programs = [...new Set(studentData.map(student => student.academic_program).filter(Boolean))];
    if (!programs.includes(selectedProgram)) {
        selectedProgram = '';
    }
    populateMonitoringFilter(programFilter, programs, 'All programs', selectedProgram);

    const programRows = studentData.filter(student =>
        !selectedProgram || student.academic_program === selectedProgram
    );
    const majors = [...new Set(programRows.map(student => student.major).filter(Boolean))];
    if (!majors.includes(selectedMajor)) {
        selectedMajor = '';
    }
    populateMonitoringFilter(majorFilter, majors, 'All majors', selectedMajor);

    const majorRows = programRows.filter(student =>
        !selectedMajor || student.major === selectedMajor
    );
    const sections = [...new Set(majorRows.map(student => student.section).filter(Boolean))];
    if (!sections.includes(selectedSection)) {
        selectedSection = '';
    }
    populateMonitoringFilter(sectionFilter, sections, 'All sections', selectedSection);
}

function getFilteredMonitoringStudents() {
    const search = document.getElementById('searchInput').value.toLowerCase().trim();

    return studentData.filter(student => {
        const searchable = [
            student.full_name,
            student.student_id,
            student.department,
            student.academic_program,
            student.major,
            student.section,
            student.company_name
        ].join(' ').toLowerCase();

        return (!search || searchable.includes(search))
            && (!selectedProgram || student.academic_program === selectedProgram)
            && (!selectedMajor || student.major === selectedMajor)
            && (!selectedSection || student.section === selectedSection);
    });
}

function renderFilteredMonitoringStudents() {
    refreshMonitoringFilterOptions();
    const filteredStudents = getFilteredMonitoringStudents();
    updateTable(filteredStudents);
    updateMap(filteredStudents);
}

function updateCounters(students) {

    let total =
        students.length;

    let tracking =
        0;

    let inside =
        0;

    let permission =
        0;


    students.forEach(
        function(student) {

            if (
                student.tracking_active
            ) {
                tracking++;
            }

            if (
                student.inside
            ) {
                inside++;
            }


            if (
                student.location_permission
            ) {
                permission++;
            }

        }
    );


    document.getElementById(
        "totalStudents"
    ).textContent =
        total;


    document.getElementById(
        "trackingStudents"
    ).textContent =
        tracking;


    document.getElementById(
        "insideCompany"
    ).textContent =
        inside;


    document.getElementById(
        "permissionOn"
    ).textContent =
        permission;
}


/* ============================================================
   UPDATE TABLE
============================================================ */

function updateTable(students) {

    const tbody =
        document.getElementById(
            "studentTableBody"
        );


    if (
        !students ||
        students.length === 0
    ) {

        tbody.innerHTML =
            `
            <tr>

                <td
                    colspan="11"
                    style="
                        text-align:center;
                        padding:30px;
                        color:#777;
                    "
                >
                    No deployed OJT students found.
                </td>

            </tr>
            `;

        return;
    }


    tbody.innerHTML =
        students.map(
            function(student) {

                const id =
                    escapeHtml(
                        student.student_id
                    );


                const name =
                    escapeHtml(
                        student.full_name ||
                        "Unknown Student"
                    );


                const department =
                    escapeHtml(
                        student.department ||
                        "N/A"
                    );

                const academicProgram = escapeHtml(student.academic_program || "Program not recorded");
                const major = escapeHtml(student.major || "Major not recorded");
                const section = escapeHtml(student.section || "Section not recorded");


                const company =
                    escapeHtml(
                        student.company_name ||
                        ""
                    );


                const studentLocation =
                    student.student_lat !== null &&
                    student.student_lng !== null

                    ?

                    formatNumber(
                        student.student_lat,
                        6
                    )
                    +
                    ", "
                    +
                    formatNumber(
                        student.student_lng,
                        6
                    )

                    :

                    "No GPS data";


                const companyLocation =
                    student.company_lat !== null &&
                    student.company_lng !== null

                    ?

                    formatNumber(
                        student.company_lat,
                        6
                    )
                    +
                    ", "
                    +
                    formatNumber(
                        student.company_lng,
                        6
                    )

                    :

                    "No company coordinates";


                const distance =
                    student.distance_meters !== null

                    ?

                    formatNumber(
                        student.distance_meters,
                        1
                    )
                    + " m"

                    :

                    "N/A";


                const status =
                    student.inside

                    ?

                    `
                    <span class="badge inside">
                        INSIDE
                    </span>
                    `

                    :

                    `
                    <span class="badge outside">
                        OUTSIDE
                    </span>
                    `;


                const permission =
                    student.location_permission

                    ?

                    `
                    <span class="badge allowed">
                        ALLOWED
                    </span>
                    `

                    :

                    `
                    <span class="badge disabled">
                        DISABLED
                    </span>
                    `;


                const tracking =
                    student.tracking_active

                    ?

                    `
                    <span class="badge tracking">
                        LIVE
                    </span>
                    `

                    :

                    `
                    <span class="badge stopped">
                        STOPPED
                    </span>
                    `;


                const lastUpdate =
                    escapeHtml(
                        student.last_location_update ||
                        "No update"
                    );


                return `
                    <tr
                        data-student-id="${id}"
                    >

                        <td>

                            <strong>
                                ${name}
                            </strong>

                            <span class="small-muted">
                                ${id}
                            </span>
                            <span class="small-muted">
                                ${academicProgram} • ${major} • ${section}
                            </span>

                        </td>


                        <td>
                            ${department}
                        </td>


                        <td>

                            ${
                                company !== ""

                                ?

                                company

                                :

                                `
                                <span class="small-muted">
                                    No company assigned
                                </span>
                                `
                            }

                        </td>


                        <td>
                            ${studentLocation}
                        </td>


                        <td>
                            ${companyLocation}
                        </td>


                        <td>
                            ${distance}
                        </td>


                        <td>
                            ${status}
                        </td>


                        <td>
                            ${permission}
                        </td>


                        <td>
                            ${tracking}
                        </td>


                        <td>
                            ${lastUpdate}
                        </td>


                        <td>

                            <button
                                type="button"
                                class="locate-btn"
                                onclick='focusOnStudent(${JSON.stringify(
                                    String(
                                        student.student_id
                                    )
                                )})'
                            >

                                <i
                                    class="fa-solid fa-location-dot"
                                ></i>

                                Locate

                            </button>

                        </td>

                    </tr>
                `;
            }
        )
        .join("");
}


/* ============================================================
   REFRESH DATA
============================================================ */

async function refreshStudentLocations() {

    if (
        refreshInProgress
    ) {
        return;
    }


    refreshInProgress = true;


    try {

        const response =
            await fetch(
                "admin_ojt_monitoring.php?api=1&_=" +
                Date.now(),
                {
                    method:
                        "GET",

                    cache:
                        "no-store",

                    headers:
                        {
                            "Accept":
                                "application/json"
                        }
                }
            );


        if (
            !response.ok
        ) {

            throw new Error(
                "HTTP " +
                response.status
            );
        }


        const data =
            await response.json();


        if (
            !data.success
        ) {

            throw new Error(
                data.message ||
                "Monitoring API failed."
            );
        }


        studentData =
            data.students || [];


        updateCounters(
            studentData
        );


        renderFilteredMonitoringStudents();


        updateConnectionStatus(
            true
        );


        if (
            data.ojt_hours
        ) {

            updateOjtStatus(
                Boolean(
                    data.ojt_hours.active
                )
            );
        }


        console.log(
            "OJTRACK updated:",
            studentData
        );

    } catch (error) {

        console.error(
            "OJTRACK refresh error:",
            error
        );


        updateConnectionStatus(
            false
        );

    } finally {

        refreshInProgress =
            false;
    }
}


/* ============================================================
   CONNECTION STATUS
============================================================ */

function updateConnectionStatus(
    online
) {

    const element =
        document.getElementById(
            "connectionStatus"
        );


    if (!element) {
        return;
    }


    if (online) {

        element.classList.remove(
            "offline"
        );

        element.textContent =
            "● Live connection";

    } else {

        element.classList.add(
            "offline"
        );

        element.textContent =
            "● Connection error";
    }
}


/* ============================================================
   LOCATE STUDENT
============================================================ */

function focusOnStudent(
    studentId
) {

    const id =
        String(
            studentId
        );


    const student =
        studentData.find(
            function(item) {

                return String(
                    item.student_id
                ) === id;

            }
        );


    if (!student) {

        alert(
            "Student is not available in the current monitoring data."
        );

        return;
    }


    if (
        student.student_lat === null ||
        student.student_lng === null
    ) {

        alert(
            "This student has no GPS location yet."
        );

        return;
    }


    const lat =
        Number(
            student.student_lat
        );


    const lng =
        Number(
            student.student_lng
        );


    if (
        isNaN(lat) ||
        isNaN(lng)
    ) {

        alert(
            "Invalid GPS coordinates."
        );

        return;
    }


    map.setView(
        [
            lat,
            lng
        ],
        18,
        {
            animate:
                true
        }
    );


    const marker =
        studentMarkers[id];


    if (
        marker
    ) {

        setTimeout(
            function() {

                marker.openPopup();

            },
            300
        );
    }
}


/* ============================================================
   SEARCH
============================================================ */

document
    .getElementById(
        "searchInput"
    )
    .addEventListener(
        "input",
        renderFilteredMonitoringStudents
    );

document.getElementById('programFilter').addEventListener('change', function() {
    selectedProgram = this.value;
    selectedMajor = '';
    selectedSection = '';
    renderFilteredMonitoringStudents();
});
document.getElementById('majorFilter').addEventListener('change', function() {
    selectedMajor = this.value;
    selectedSection = '';
    renderFilteredMonitoringStudents();
});
document.getElementById('sectionFilter').addEventListener('change', function() {
    selectedSection = this.value;
    renderFilteredMonitoringStudents();
});


/* ============================================================
   START
============================================================ */

document.addEventListener(
    "DOMContentLoaded",
    function() {

        /*
           Initialize map first.
        */

        initializeMap();


        /*
           Start clock.
        */

        updateClock();


        setInterval(
            updateClock,
            1000
        );


        /*
           Initial data load.
        */

        setTimeout(
            function() {

                refreshStudentLocations();

            },
            500
        );


        /*
           Real-time refresh every 5 seconds.
        */

        setInterval(
            function() {

                refreshStudentLocations();

            },
            5000
        );

    }
);


/* ============================================================
   WINDOW RESIZE
============================================================ */

window.addEventListener(
    "resize",
    function() {

        if (map) {

            setTimeout(
                function() {

                    map.invalidateSize(
                        true
                    );

                },
                100
            );
        }

    }
);

</script>

</body>

</html>
