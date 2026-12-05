<?php
session_start();
include __DIR__ . "/../db_connect.php";
require_once __DIR__ . '/adviser_assignment.php';

const ADVISER_COMPANY_GEOFENCE_METERS = 50;
const ADVISER_COMPANY_NEAR_METERS = 500;
const ADVISER_TRACKING_STALE_SECONDS = 120;

/* =========================================================
   CHECK ADVISER SESSION
========================================================= */

if (!isset($_SESSION['adviser']) || !isset($_SESSION['department'])) {
    header("Location: adviserlogin.php");
    exit();
}

$department = (string)($_SESSION['department'] ?? '');
$adviserName = (string)($_SESSION['adviser'] ?? '');

/* =========================================================
   HELPER FUNCTION
========================================================= */

function clean($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function adviserTrackingFlag($value): bool
{
    return filter_var($value, FILTER_VALIDATE_BOOLEAN);
}

function adviserWithinOjtHours(?DateTimeInterface $currentTime = null): bool
{
    $manilaTimezone = new DateTimeZone('Asia/Manila');
    $now = $currentTime === null
        ? new DateTimeImmutable('now', $manilaTimezone)
        : DateTimeImmutable::createFromInterface($currentTime)->setTimezone($manilaTimezone);
    $minutes = ((int)$now->format('G') * 60) + (int)$now->format('i');

    return $minutes >= 8 * 60 && $minutes < 17 * 60;
}

function adviserTrackingTimestamp($value): string
{
    if ($value instanceof MongoDB\BSON\UTCDateTime) {
        return $value->toDateTime()->format(DateTime::ATOM);
    }

    if ($value instanceof DateTimeInterface) {
        return $value->format(DateTime::ATOM);
    }

    return is_scalar($value) ? trim((string)$value) : '';
}

function adviserTrackingUnixTimestamp($value): ?int
{
    if ($value instanceof MongoDB\BSON\UTCDateTime) {
        return $value->toDateTime()->getTimestamp();
    }
    if ($value instanceof DateTimeInterface) {
        return $value->getTimestamp();
    }
    if (!is_scalar($value) || trim((string)$value) === '') {
        return null;
    }

    $timestamp = strtotime((string)$value);
    return $timestamp === false ? null : $timestamp;
}

function adviserDashboardIdentifier($value): string
{
    if ($value instanceof MongoDB\BSON\ObjectId) {
        return (string)$value;
    }
    if (is_array($value)) {
        return trim((string)($value['$oid'] ?? ''));
    }
    return is_scalar($value) ? trim((string)$value) : '';
}

function adviserDashboardCompanyCoordinates($source): array
{
    if (is_object($source)) {
        $source = json_decode(json_encode($source), true) ?: [];
    }
    if (!is_array($source)) {
        return [null, null];
    }

    $latitude = null;
    $longitude = null;
    foreach (['company_latitude', 'companyLatitude', 'company_lat', 'companyLat', 'latitude', 'lat'] as $field) {
        if (isset($source[$field]) && is_numeric($source[$field])) {
            $latitude = (float)$source[$field];
            break;
        }
    }
    foreach (['company_longitude', 'companyLongitude', 'company_lng', 'companyLng', 'longitude', 'lng', 'lon'] as $field) {
        if (isset($source[$field]) && is_numeric($source[$field])) {
            $longitude = (float)$source[$field];
            break;
        }
    }
    if (
        $latitude !== null && $longitude !== null &&
        $latitude >= -90 && $latitude <= 90 &&
        $longitude >= -180 && $longitude <= 180
    ) {
        return [$latitude, $longitude];
    }

    foreach (['coordinates', 'company_location', 'location', 'geolocation', 'geo', 'gps'] as $field) {
        $nested = $source[$field] ?? null;
        if (is_object($nested)) {
            $nested = json_decode(json_encode($nested), true) ?: [];
        }
        if (!is_array($nested)) {
            continue;
        }
        if (
            isset($nested[0], $nested[1]) &&
            is_numeric($nested[0]) && is_numeric($nested[1])
        ) {
            $geoLongitude = (float)$nested[0];
            $geoLatitude = (float)$nested[1];
            if (
                $geoLatitude >= -90 && $geoLatitude <= 90 &&
                $geoLongitude >= -180 && $geoLongitude <= 180
            ) {
                return [$geoLatitude, $geoLongitude];
            }
        }
        [$nestedLatitude, $nestedLongitude] = adviserDashboardCompanyCoordinates($nested);
        if ($nestedLatitude !== null && $nestedLongitude !== null) {
            return [$nestedLatitude, $nestedLongitude];
        }
    }

    return [null, null];
}

$assignedProgramSections = [];
$assignmentLoadError = '';
try {
    $adviserAssignmentAccount = adviserFindCurrentAssignmentAccount($conn);
    if ($adviserAssignmentAccount === null) {
        $assignmentLoadError = 'Your adviser assignments could not be verified. Student tracking is hidden until your account is available.';
    } else {
        $assignedProgramSections = adviserAssignedProgramSections(
            $adviserAssignmentAccount['document']
        );
    }
} catch (Throwable $e) {
    error_log('Adviser tracking assignment load failed: ' . $e->getMessage());
    $assignmentLoadError = 'Your program and section assignments could not be loaded. Student tracking is hidden until they can be verified.';
}

/* =========================================================
   GET ASSIGNED STUDENTS FROM MONGODB
========================================================= */

$students = [];

try {

    $studentsCollection = getStudentsCollection();

    if (
        $assignmentLoadError === '' &&
        $assignedProgramSections !== [] &&
        trim($department) !== ''
    ) {
        $departmentPattern = new MongoDB\BSON\Regex(
            '^' . preg_quote(trim($department), '/') . '$',
            'i'
        );
        $studentQuery = [
            '$and' => [
                ['$or' => [
                    ['department' => $departmentPattern],
                    ['dept' => $departmentPattern]
                ]],
                adviserStudentProgramSectionQuery($assignedProgramSections)
            ]
        ];
        $studentCursor = $studentsCollection->find(
            $studentQuery,
            [
                'sort' => [
                    'last_name' => 1,
                    'first_name' => 1
                ]
            ]
        );

        foreach ($studentCursor as $studentDoc) {

            $student = json_decode(
                json_encode($studentDoc),
                true
            );

            if (
                is_array($student) &&
                adviserStudentMatchesProgramSection($student, $assignedProgramSections)
            ) {
                $student['_mongo_id'] = adviserDashboardIdentifier($studentDoc['_id'] ?? null);
                $students[] = $student;
            }
        }
    }

} catch (Throwable $e) {

    error_log(
        "Adviser student list error: " .
        $e->getMessage()
    );

    $students = [];
}

/* =========================================================
   DEPLOYMENTS AND LATEST TRACKING LOCATIONS
========================================================= */

$studentIdentifierFields = [
    'student_number',
    'student_id',
    'studentId',
    'studentID',
    'id_number',
    'school_id',
    'id'
];
$deploymentsByStudent = [];
$companyLocationsByName = [];
$latestTrackingByStudent = [];
$trackingLoadError = false;

try {
    $deploymentsCollection = $conn->selectCollection('deployments');
    foreach ($deploymentsCollection->find([], ['sort' => ['_id' => -1]]) as $deploymentDoc) {
        $deployment = json_decode(json_encode($deploymentDoc), true);
        if (!is_array($deployment)) {
            continue;
        }

        foreach ($studentIdentifierFields as $field) {
            $identifier = adviserDashboardIdentifier($deployment[$field] ?? null);
            if ($identifier !== '' && !isset($deploymentsByStudent[strtolower($identifier)])) {
                $deploymentsByStudent[strtolower($identifier)] = $deployment;
            }
        }
    }
} catch (Throwable $e) {
    error_log('Adviser dashboard deployment load error: ' . $e->getMessage());
}

try {
    $companiesCollection = $conn->selectCollection('ojt_companies');
    foreach ($companiesCollection->find([]) as $companyDoc) {
        $company = json_decode(json_encode($companyDoc), true);
        if (!is_array($company)) {
            continue;
        }

        $companyName = trim((string)(
            $company['company_name']
            ?? $company['company']
            ?? $company['name']
            ?? ''
        ));
        if ($companyName === '') {
            continue;
        }

        [$companyLatitude, $companyLongitude] = adviserDashboardCompanyCoordinates($company);
        if ($companyLatitude !== null && $companyLongitude !== null) {
            $companyLocationsByName[strtolower($companyName)] = [
                'latitude' => $companyLatitude,
                'longitude' => $companyLongitude
            ];
        }
    }
} catch (Throwable $e) {
    error_log('Adviser dashboard company location load error: ' . $e->getMessage());
}

try {
    $trackingCollection = $conn->selectCollection('ojt_tracking');
    $trackingCursor = $trackingCollection->find(
        [],
        ['sort' => ['timestamp' => -1, 'created_at' => -1, '_id' => -1]]
    );

    foreach ($trackingCursor as $trackingDoc) {
        $tracking = json_decode(json_encode($trackingDoc), true);
        if (!is_array($tracking)) {
            continue;
        }

        $tracking['_timestamp_iso'] = adviserTrackingTimestamp(
            $trackingDoc['timestamp'] ?? $trackingDoc['created_at'] ?? null
        );

        foreach (['student_id', 'studentId', 'student_mongo_id'] as $field) {
            $identifier = adviserDashboardIdentifier(
                $trackingDoc[$field] ?? $tracking[$field] ?? null
            );
            $key = strtolower($identifier);
            if ($key !== '' && !isset($latestTrackingByStudent[$key])) {
                $latestTrackingByStudent[$key] = $tracking;
            }
        }
    }
} catch (Throwable $e) {
    error_log('Adviser dashboard tracking load error: ' . $e->getMessage());
    $trackingLoadError = true;
}

/* =========================================================
   BUILD GELOCATION DASHBOARD DATA
========================================================= */

$trackingStudents = [];
$totalStudents = count($students);
$activeTrackingCount = 0;
$withinOjtHours = adviserWithinOjtHours();

foreach ($students as $student) {
    $identifiers = [];
    foreach ($studentIdentifierFields as $field) {
        $identifier = adviserDashboardIdentifier($student[$field] ?? null);
        if ($identifier !== '') {
            $identifiers[] = $identifier;
        }
    }
    if (($student['_mongo_id'] ?? '') !== '') {
        $identifiers[] = $student['_mongo_id'];
    }

    $studentId = $identifiers[0] ?? '';
    $latestTracking = [];
    $deployment = [];
    foreach ($identifiers as $identifier) {
        $key = strtolower($identifier);
        if ($latestTracking === [] && isset($latestTrackingByStudent[$key])) {
            $latestTracking = $latestTrackingByStudent[$key];
        }
        if ($deployment === [] && isset($deploymentsByStudent[$key])) {
            $deployment = $deploymentsByStudent[$key];
        }
    }

    $studentName = trim((string)(
        ($student['first_name'] ?? $student['firstname'] ?? $student['firstName'] ?? '') . ' ' .
        ($student['last_name'] ?? $student['lastname'] ?? $student['lastName'] ?? '')
    ));
    if ($studentName === '') {
        $studentName = trim((string)($student['full_name'] ?? $student['fullname'] ?? $student['name'] ?? 'Student'));
    }

    $companyName = trim((string)(
        $deployment['company_name']
        ?? $deployment['company']
        ?? $deployment['ojt_company']
        ?? ''
    ));
    if ($companyName === '') {
        $companyName = trim((string)($student['ojt_company'] ?? $student['company_name'] ?? ''));
    }
    $companyReviewStatus = strtolower(trim((string)(
        $deployment['status']
        ?? $deployment['approval_status']
        ?? $student['ojt_approval_status']
        ?? ''
    )));
    $companyRejected = in_array($companyReviewStatus, ['rejected', 'disapproved'], true);
    $companyPending = $companyReviewStatus === 'pending';

    $studentTrackingValue = $student['location_tracking_active']
        ?? $student['tracking_active']
        ?? null;
    $locationTrackingValue = $latestTracking['tracking_active'] ?? null;
    $latestStatus = strtolower(trim((string)($latestTracking['status'] ?? '')));
    $latestTrackingStatus = strtolower(trim((string)($latestTracking['tracking_status'] ?? '')));

    if ($studentTrackingValue !== null) {
        $trackingIsEnabled = adviserTrackingFlag($studentTrackingValue);
    } elseif ($locationTrackingValue !== null) {
        $trackingIsEnabled = adviserTrackingFlag($locationTrackingValue);
    } else {
        $trackingIsEnabled = in_array($latestStatus, ['tracking', 'active'], true) ||
            in_array($latestTrackingStatus, ['tracking', 'tracking active', 'inside company area', 'outside company area'], true);
    }

    $lastTracking = trim((string)($latestTracking['_timestamp_iso'] ?? ''));
    if ($lastTracking === '') {
        $lastTracking = adviserTrackingTimestamp(
            $student['last_location_update']
            ?? $student['location_updated_at']
            ?? null
        );
    }
    $lastTrackingEpoch = adviserTrackingUnixTimestamp($lastTracking);
    $locationIsFresh = $lastTrackingEpoch !== null &&
        $lastTrackingEpoch <= time() + 30 &&
        time() - $lastTrackingEpoch <= ADVISER_TRACKING_STALE_SECONDS;
    $isTrackingActive = $withinOjtHours && $trackingIsEnabled && $locationIsFresh;
    if ($isTrackingActive) {
        $activeTrackingCount++;
    }

    $sharedDepartment = trim((string)($student['location_shared_department'] ?? ''));
    $locationIsShared = adviserTrackingFlag($student['location_shared_with_adviser'] ?? false) &&
        $sharedDepartment !== '' &&
        strcasecmp($sharedDepartment, $department) === 0;

    $latitude = $latestTracking['latitude'] ?? $latestTracking['lat'] ?? null;
    $longitude = $latestTracking['longitude'] ?? $latestTracking['lng'] ?? null;
    if (!is_numeric($latitude)) {
        $latitude = $student['current_latitude']
            ?? $student['currentLat']
            ?? $student['latitude']
            ?? $student['lat']
            ?? null;
    }
    if (!is_numeric($longitude)) {
        $longitude = $student['current_longitude']
            ?? $student['currentLng']
            ?? $student['longitude']
            ?? $student['lng']
            ?? $student['lon']
            ?? null;
    }
    $hasSharedLocation = $locationIsShared &&
        is_numeric($latitude) &&
        is_numeric($longitude) &&
        (float)$latitude >= -90 &&
        (float)$latitude <= 90 &&
        (float)$longitude >= -180 &&
        (float)$longitude <= 180;

    [$companyLatitude, $companyLongitude] = adviserDashboardCompanyCoordinates($deployment);
    if ($companyLatitude === null || $companyLongitude === null) {
        $companyLocation = $companyLocationsByName[strtolower($companyName)] ?? null;
        if (is_array($companyLocation)) {
            $companyLatitude = $companyLocation['latitude'];
            $companyLongitude = $companyLocation['longitude'];
        }
    }
    if ($companyLatitude === null || $companyLongitude === null) {
        [$companyLatitude, $companyLongitude] = adviserDashboardCompanyCoordinates($student);
    }
    $hasCompanyLocation = is_numeric($companyLatitude) &&
        is_numeric($companyLongitude) &&
        (float)$companyLatitude >= -90 &&
        (float)$companyLatitude <= 90 &&
        (float)$companyLongitude >= -180 &&
        (float)$companyLongitude <= 180;

    $studentStatuses = [
        strtolower(trim((string)($student['status'] ?? ''))),
        strtolower(trim((string)($student['ojt_status'] ?? ''))),
        strtolower(trim((string)($student['deployment_status'] ?? '')))
    ];
    $studentIsEligibleDuringOjtHours = $trackingIsEnabled || count(array_intersect(
        $studentStatuses,
        ['active', 'deployed', 'ready', 'ready to ojt']
    )) > 0;
    $isStudentActive = $withinOjtHours && $studentIsEligibleDuringOjtHours;

    $trackingStudents[] = [
        'student_id' => $studentId,
        'mongo_id' => (string)($student['_mongo_id'] ?? ''),
        'student_number' => $studentId,
        'name' => $studentName,
        'company' => $companyName,
        'company_rejected' => $companyRejected,
        'company_pending' => $companyPending,
        'status' => $isStudentActive ? 'Active' : 'Inactive',
        'tracking_status' => $isTrackingActive ? 'Active' : 'Inactive',
        'student_is_active' => $isStudentActive,
        'ojt_status_eligible' => $studentIsEligibleDuringOjtHours,
        'tracking_active_eligible' => $trackingIsEnabled && $locationIsFresh,
        'location_fresh' => $locationIsFresh,
        'location_shared' => $locationIsShared,
        'has_location' => $hasSharedLocation,
        'latitude' => $hasSharedLocation ? (float)$latitude : null,
        'longitude' => $hasSharedLocation ? (float)$longitude : null,
        'has_company_location' => $hasCompanyLocation,
        'company_latitude' => $hasCompanyLocation ? (float)$companyLatitude : null,
        'company_longitude' => $hasCompanyLocation ? (float)$companyLongitude : null,
        'last_tracking' => $lastTracking
    ];
}

$inactiveTrackingCount = max(0, $totalStudents - $activeTrackingCount);

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport"
      content="width=device-width, initial-scale=1.0">

<title>Adviser Dashboard | OJTRACK</title>

<link rel="stylesheet"
href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<link
    rel="stylesheet"
    href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
    integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY="
    crossorigin=""
>

<style>

/* =========================================================
   GLOBAL
========================================================= */

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;

    font-family:
        Inter,
        system-ui,
        -apple-system,
        "Segoe UI",
        Roboto,
        Arial,
        sans-serif;
}

:root {

    --green-dark: #145214;
    --green: #1f7a1f;
    --green-light: #39b54a;

    --background: #f4f8f5;
    --white: #ffffff;

    --text-dark: #1f2937;
    --text-muted: #6b7280;

    --border: #e5e7eb;

    --shadow:
        0 8px 25px rgba(20,82,20,0.08);
}

body {

    min-height: 100vh;

    background:
        linear-gradient(
            135deg,
            #edf8ef 0%,
            #f7fbf8 50%,
            #eef7f0 100%
        );

    color: var(--text-dark);
}


/* =========================================================
   SIDEBAR
========================================================= */

.sidebar {

    width: 260px;
    height: 100vh;

    background:
        linear-gradient(
            180deg,
            #145214,
            #1f7a1f
        );

    position: fixed;

    left: 0;
    top: 0;

    padding: 20px;

    color: white;

    overflow-y: auto;

    box-shadow:
        5px 0 20px rgba(0,0,0,0.08);

    z-index: 1000;
}

.sidebar h2 {

    text-align: center;

    margin-bottom: 28px;

    font-size: 20px;

    letter-spacing: 1px;

    font-weight: 800;
}

.sidebar a {

    display: flex;

    align-items: center;

    gap: 12px;

    color: white;

    text-decoration: none;

    padding: 13px 14px;

    margin-bottom: 10px;

    border-radius: 10px;

    transition: 0.25s;

    font-weight: 700;

    font-size: 14px;
}

.sidebar a:hover,
.sidebar a.active {

    background:
        rgba(255,255,255,0.12);

    transform:
        translateX(5px);

    border-left:
        3px solid #d9fdd9;
}

.sidebar i {

    width: 20px;

    text-align: center;
}


/* =========================================================
   MAIN
========================================================= */

.main {

    margin-left: 260px;

    min-height: 100vh;

    padding: 35px 40px;

    width: calc(100% - 260px);
}


/* =========================================================
   HEADER
========================================================= */

.header {

    background: white;

    padding: 22px 25px;

    border-radius: 18px;

    display: flex;

    justify-content: space-between;

    align-items: center;

    margin-bottom: 25px;

    box-shadow: var(--shadow);

    border:
        1px solid rgba(20,82,20,0.06);
}

.header h1 {

    color: var(--green-dark);

    font-size: 26px;

    font-weight: 800;

    margin-bottom: 5px;
}

.header p {

    color: var(--text-muted);

    font-size: 13px;
}


/* =========================================================
   DASHBOARD CARDS
========================================================= */

.cards {

    display: grid;

    grid-template-columns:
        repeat(3, minmax(200px, 1fr));

    gap: 20px;

    margin-bottom: 25px;
}

.card {

    background: white;

    padding: 22px;

    border-radius: 18px;

    box-shadow: var(--shadow);

    border:
        1px solid rgba(20,82,20,0.05);

    position: relative;

    overflow: hidden;
}

.card::after {

    content: "";

    position: absolute;

    width: 80px;

    height: 80px;

    right: -25px;

    top: -25px;

    border-radius: 50%;

    background:
        rgba(57,181,74,0.08);
}

.card h3 {

    color: var(--text-muted);

    font-size: 13px;

    margin-bottom: 8px;
}

.card p {

    color: var(--green-dark);

    font-size: 30px;

    font-weight: 800;
}

.card-label-row {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 12px;
}

.card-icon {
    display: grid;
    place-items: center;
    flex: 0 0 42px;
    width: 42px;
    height: 42px;
    border-radius: 12px;
    background: #eaf6ea;
    color: var(--green-dark);
    font-size: 17px;
}

.card.active-card .card-icon {
    background: #e7f7ea;
    color: #176b24;
}

.card.inactive-card .card-icon {
    background: #fff3e5;
    color: #b45309;
}

.card-label-row h3 {
    margin-bottom: 0;
}

/* =========================================================
   GEOLOCATION MAP
========================================================= */

.map-section {
    background: white;
    padding: 25px;
    border-radius: 18px;
    box-shadow: var(--shadow);
    border: 1px solid rgba(20,82,20,0.05);
    margin-bottom: 25px;
}

.map-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    margin-bottom: 15px;
}

.map-header h2 {
    color: var(--green-dark);
    font-size: 20px;
    font-weight: 800;
}

.map-header p {
    margin-top: 4px;
    color: var(--text-muted);
    font-size: 13px;
    line-height: 1.5;
}

.refresh-map-button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-height: 42px;
    padding: 10px 14px;
    border: 0;
    border-radius: 10px;
    background: linear-gradient(135deg, #145214, #39b54a);
    color: #fff;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
    transition: 0.2s;
    white-space: nowrap;
}

.refresh-map-button:hover,
.refresh-map-button:focus-visible {
    transform: translateY(-1px);
    box-shadow: 0 7px 15px rgba(20,82,20,0.2);
    outline: none;
}

.refresh-map-button:disabled {
    cursor: wait;
    opacity: 0.7;
}

#trackingMap {
    width: 100%;
    height: 440px;
    overflow: hidden;
    border: 1px solid #e5ece6;
    border-radius: 15px;
    background: #edf4ed;
}

.map-legend {
    display: flex;
    flex-wrap: wrap;
    gap: 14px;
    margin-top: 12px;
    color: var(--text-muted);
    font-size: 12px;
}

.map-legend-item {
    display: inline-flex;
    align-items: center;
    gap: 7px;
}

.map-legend-dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
}

.map-legend-dot.on-site {
    background: #1f7a1f;
}

.map-legend-dot.nearby {
    background: #eab308;
}

.map-legend-dot.far {
    background: #dc2626;
}

.map-legend-dot.unavailable {
    background: #8b98a5;
}

.map-refresh-status {
    margin: 8px 0 0;
    color: var(--text-muted);
    font-size: 11px;
}

.tracking-data-notice {
    margin-top: 10px;
    color: var(--text-muted);
    font-size: 12px;
}

.tracking-data-notice.error {
    color: #b42318;
}

/* =========================================================
   STUDENT SECTION
========================================================= */

.student-section {
    margin-bottom: 22px;
    padding: 22px;
    border: 1px solid #e3eee3;
    border-radius: 16px;
    background: #fff;
    box-shadow: 0 8px 25px rgba(20,82,20,.08);
}

.student-directory-header {
    display: flex;
    flex-direction: column;
    align-items: stretch;
    gap: 14px;
    margin-bottom: 18px;
}

.student-directory-title h2 {
    margin: 0 0 5px;
    color: #145214;
    font-size: 18px;
}

.student-directory-title p {
    color: #64748b;
    font-size: 12px;
}

.map-toolbar {
    display: grid;
    grid-template-columns: minmax(190px, 1.5fr) minmax(130px, 1fr) minmax(220px, 1.35fr);
    align-items: end;
    gap: 10px;
}

.map-search,
.map-filter {
    min-width: 0;
}

.map-search-label,
.map-filter label {
    display: block;
    margin-bottom: 6px;
    color: #64748b;
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
}

.map-search-box {
    display: flex;
    align-items: center;
    min-height: 42px;
    overflow: hidden;
    border: 1px solid #cbd9cb;
    border-radius: 8px;
    background: #fff;
}

.map-search-box:focus-within {
    outline: 2px solid rgba(31,122,31,.28);
    border-color: #1f7a1f;
}

.map-search-box input {
    width: 100%;
    min-width: 0;
    height: 40px;
    border: 0;
    outline: 0;
    padding: 0 0 0 10px;
    color: #173117;
    background: transparent;
    font: inherit;
    font-size: 13px;
}

.map-search-button {
    display: grid;
    place-items: center;
    width: 42px;
    height: 40px;
    flex: 0 0 42px;
    border: 0;
    color: #17631c;
    background: transparent;
    cursor: pointer;
    transition: color .2s ease, background .2s ease;
}

.map-search-button:hover {
    color: #fff;
    background: #1f7a1f;
}

.map-filter select {
    width: 100%;
    min-height: 42px;
    padding: 0 30px 0 10px;
    border: 1px solid #cbd9cb;
    border-radius: 8px;
    color: #173117;
    background: #fff;
    font: inherit;
    font-size: 12px;
    transition: color .2s ease, border-color .2s ease, background .2s ease;
}

.map-filter select:hover {
    border-color: #1f7a1f;
    color: #145214;
    background: #eaf7ea;
}

.map-filter select:focus-visible {
    outline: 2px solid rgba(31,122,31,.35);
    outline-offset: 2px;
}

.directory-view-controls {
    display: flex;
    align-items: flex-end;
    gap: 8px;
}

.directory-view-controls .map-filter {
    flex: 1;
}

.directory-view-controls .map-filter select {
    min-width: 0;
}

.directory-view-toggle {
    flex: 0 0 auto;
    min-height: 42px;
    padding: 0 12px;
    border: 1px solid #1f7a1f;
    border-radius: 8px;
    color: #145214;
    background: #eaf7ea;
    font: inherit;
    font-size: 11px;
    font-weight: 800;
    white-space: nowrap;
    cursor: pointer;
    transition: color .2s ease, background .2s ease;
}

.directory-view-toggle:hover,
.directory-view-toggle:focus-visible {
    color: #fff;
    background: #1f7a1f;
    outline: none;
}

.student-directory-summary {
    margin: 0 0 10px;
    color: #64748b;
    font-size: 12px;
}

.company-student-list {
    margin: 0;
    padding: 8px 0 0 20px;
    color: #334155;
    font-size: 12px;
}

.company-student-list li + li {
    margin-top: 5px;
}

.company-assigned-details summary {
    color: #145214;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
}

.company-assigned-details summary:focus-visible {
    outline: 2px solid rgba(31,122,31,.35);
    outline-offset: 3px;
}


/* =========================================================
   TABLE
========================================================= */

.table-wrapper {

    overflow-x: auto;

    border:
        1px solid #e7eee8;

    border-radius: 14px;
}

table {

    width: 100%;

    border-collapse: collapse;

    min-width: 750px;
}

thead th {

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );

    color: white;

    padding: 15px 14px;

    font-size: 12px;

    text-transform: uppercase;

    letter-spacing: 0.5px;

    text-align: left;

    white-space: nowrap;
}

tbody td {

    padding: 15px 14px;

    border-bottom:
        1px solid #edf1ed;

    font-size: 13px;

    color: #374151;

    vertical-align: middle;
}

tbody tr {

    transition: 0.2s;
}

tbody tr:hover {

    background:
        #f7fbf7;
}

tbody tr:last-child td {

    border-bottom: none;
}


.student-directory-table-wrap {
    overflow-x: auto;
    border: 1px solid #e3eee3;
    border-radius: 10px;
}

.student-directory-table {
    width: 100%;
    min-width: 720px;
    border-collapse: collapse;
    text-align: left;
}

.student-directory-table th,
.student-directory-table td {
    padding: 13px 15px;
    border-bottom: 1px solid #edf2ed;
    vertical-align: middle;
}

.student-directory-table th {
    color: #64748b;
    background: #f6faf6;
    font-size: 10px;
    letter-spacing: .04em;
    text-transform: uppercase;
}

.student-directory-table td {
    color: #334155;
    font-size: 13px;
}

.student-directory-table tbody tr:last-child td {
    border-bottom: 0;
}

.student-directory-table tbody tr:hover {
    background: #f8fcf8;
}

.directory-student-name {
    color: #173117;
    font-weight: 800;
}

.directory-student-meta {
    display: block;
    margin-top: 4px;
    color: #64748b;
    font-size: 11px;
}

.directory-status-cell,
.directory-actions-cell {
    text-align: right;
    white-space: nowrap;
}

.directory-status {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 6px 9px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 800;
}

.directory-status::before {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    content: "";
}

.directory-status.active {
    color: #166534;
    background: #e9f8ee;
}

.directory-status.active::before {
    background: #16a34a;
}

.directory-status.inactive {
    color: #687168;
    background: #f0f2f0;
}

.directory-status.inactive::before {
    background: #9aa39a;
}

.directory-actions {
    display: inline-flex;
    justify-content: flex-end;
    gap: 7px;
}

.directory-action {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    min-height: 34px;
    padding: 0 10px;
    border: 0;
    border-radius: 8px;
    font: inherit;
    font-size: 11px;
    font-weight: 800;
    cursor: pointer;
    transition: background .2s ease, transform .2s ease;
}

.directory-action:hover:not(:disabled) {
    transform: translateY(-1px);
}

.directory-action.track {
    color: #145214;
    background: #eaf7ea;
}

.directory-action.track:hover:not(:disabled) {
    color: #fff;
    background: #1f7a1f;
}

.directory-action.history {
    color: #315275;
    background: #edf4fb;
}

.directory-action.history:hover:not(:disabled) {
    color: #fff;
    background: #1f7a1f;
}

.directory-action:disabled {
    cursor: not-allowed;
    opacity: .5;
}

.student-directory-empty {
    padding: 28px !important;
    color: #64748b !important;
    text-align: center;
}

.history-overlay {
    position: fixed;
    inset: 0;
    z-index: 3000;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px;
    background: rgba(12,28,12,0.68);
    backdrop-filter: blur(4px);
}

.history-overlay[hidden] {
    display: none;
}

.history-dialog {
    position: relative;
    width: min(940px, 100%);
    max-height: 92vh;
    overflow: auto;
    padding: 26px;
    border-radius: 18px;
    background: #fff;
    box-shadow: 0 24px 80px rgba(0,0,0,0.35);
}

.history-dialog h2 {
    margin: 0 48px 6px 0;
    color: var(--green-dark);
    font-size: 21px;
}

.history-dialog > p {
    margin-bottom: 16px;
    color: var(--text-muted);
    font-size: 13px;
}

.history-close-button {
    position: absolute;
    top: 14px;
    right: 14px;
    display: grid;
    place-items: center;
    width: 40px;
    height: 40px;
    border: 0;
    border-radius: 50%;
    background: #edf4ed;
    color: var(--green-dark);
    font-size: 18px;
    cursor: pointer;
}

.history-close-button:focus-visible {
    outline: 3px solid rgba(57,181,74,0.3);
}

.history-table {
    min-width: 620px;
}

.history-state {
    padding: 24px !important;
    text-align: center;
    color: var(--text-muted);
}


/* =========================================================
   EMAIL
========================================================= */

.student-email {

    color: #4b5563;

    word-break: break-word;
}


/* =========================================================
   EDIT BUTTON
========================================================= */

.edit-btn {

    display: inline-flex;

    align-items: center;

    justify-content: center;

    gap: 7px;

    background:
        linear-gradient(
            135deg,
            #145214,
            #39b54a
        );

    color: white;

    text-decoration: none;

    border: none;

    padding: 9px 15px;

    border-radius: 9px;

    font-size: 12px;

    font-weight: 700;

    transition: 0.2s;

    white-space: nowrap;
}

.edit-btn:hover {

    transform:
        translateY(-2px);

    box-shadow:
        0 7px 15px rgba(20,82,20,0.2);
}


/* =========================================================
   EMPTY STATE
========================================================= */

.empty-state {

    text-align: center;

    padding: 50px 20px;

    color: var(--text-muted);
}

.empty-state i {

    font-size: 40px;

    color: #b7cdb9;

    margin-bottom: 12px;
}

.empty-state h3 {

    color: #4b5563;

    margin-bottom: 5px;
}


/* =========================================================
   RESPONSIVE
========================================================= */

@media (max-width: 1000px) {

    .cards {

        grid-template-columns:
            repeat(2, 1fr);
    }

    .student-directory-toolbar {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }

    #trackingMap {
        height: 390px;
    }
}

@media (max-width: 750px) {

    .sidebar {

        position: relative;

        width: 100%;

        height: auto;
    }

    .main {

        margin-left: 0;

        width: 100%;

        padding: 20px;
    }

    .header {

        flex-direction: column;

        align-items: flex-start;

        gap: 15px;
    }

    .cards {

        grid-template-columns: 1fr;
    }

    .student-section {
        padding: 17px;
    }

    .student-directory-toolbar {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .map-search {
        grid-column: 1 / -1;
    }

    .directory-actions {
        align-items: flex-end;
        flex-direction: column;
    }

    .map-section {
        padding: 17px;
    }

    .map-header {
        align-items: stretch;
        flex-direction: column;
    }

    .refresh-map-button {
        align-self: flex-start;
    }

    #trackingMap {
        height: 320px;
    }

    .history-overlay {
        padding: 8px;
    }

    .history-dialog {
        max-height: 96vh;
        padding: 22px 14px;
        border-radius: 12px;
    }
}

</style>

</head>

<body>


<!-- =======================================================
     SIDEBAR
======================================================= -->

<?php include __DIR__ . '/adviser_sidebar.php'; ?>
<div class="sidebar">

    <h2>
        <?= clean($department) ?> ADVISER
    </h2>

    <a href="adviserpage.php" class="active">
        <i class="fa-solid fa-chart-line"></i>
        <span>Dashboard</span>
    </a>

    <a href="adviser_documents.php">
        <i class="fa-solid fa-file-lines"></i>
        <span>Student Documents</span>
    </a>

    <a href="adviser_monitoring.php">
        <i class="fa-solid fa-location-crosshairs"></i>
        <span>OJT Monitoring</span>
    </a>

    <a href="adviser_evaluation.php">
        <i class="fa-solid fa-clipboard-check"></i>
        <span>Student Evaluation</span>
    </a>

    <a href="adviserlogout.php">
        <i class="fa-solid fa-right-from-bracket"></i>
        <span>Logout</span>
    </a>

</div>


<!-- =======================================================
     MAIN
======================================================= -->

<div class="main">


    <!-- HEADER -->

    <div class="header">

        <div>

            <h1>
                <?= clean($department) ?> Department
            </h1>

            <p>
                Welcome, <?= clean($adviserName) ?>.
                Monitor OJT activity for students in your assigned program and section.
            </p>

        </div>

    </div>


    <!-- ===================================================
         DASHBOARD CARDS
    =================================================== -->

    <div class="cards">
        <div class="card">
            <div class="card-label-row">
                <span class="card-icon" aria-hidden="true"><i class="fa-solid fa-users"></i></span>
                <h3>Total Students</h3>
            </div>
            <p><?= $totalStudents ?></p>
        </div>

        <div class="card active-card">
            <div class="card-label-row">
                <span class="card-icon" aria-hidden="true"><i class="fa-solid fa-location-dot"></i></span>
                <h3>Active</h3>
            </div>
            <p id="activeTrackingCount"><?= $activeTrackingCount ?></p>
        </div>

        <div class="card inactive-card">
            <div class="card-label-row">
                <span class="card-icon" aria-hidden="true"><i class="fa-solid fa-location-crosshairs"></i></span>
                <h3>Inactive</h3>
            </div>
            <p id="inactiveTrackingCount"><?= $inactiveTrackingCount ?></p>
        </div>
    </div>

    <section class="map-section" aria-labelledby="geolocationTrackingTitle">
        <div class="map-header">
            <div>
                <h2 id="geolocationTrackingTitle">Geolocation Tracking</h2>
                <p>Live student positions refresh every 5 seconds and are colored by distance to their assigned OJT company.</p>
            </div>
            <button type="button" class="refresh-map-button" id="refreshTrackingMap">
                <i class="fa-solid fa-rotate" aria-hidden="true"></i>
                Refresh
            </button>
        </div>

        <div id="trackingMap" role="application" aria-label="Map of shared student tracking locations"></div>
        <div class="map-legend" aria-label="Student distance from OJT company">
            <span class="map-legend-item"><span class="map-legend-dot on-site" aria-hidden="true"></span>At company (within 50 m)</span>
            <span class="map-legend-item"><span class="map-legend-dot nearby" aria-hidden="true"></span>Near company (over 50 m, up to 500 m)</span>
            <span class="map-legend-item"><span class="map-legend-dot far" aria-hidden="true"></span>Far from company (over 500 m)</span>
            <span class="map-legend-item"><span class="map-legend-dot unavailable" aria-hidden="true"></span>Distance unavailable</span>
        </div>
        <p class="map-refresh-status" id="trackingRefreshStatus" role="status" aria-live="polite">
            Live map refreshes every 5 seconds while this page is open. Locations older than 2 minutes are marked inactive.
        </p>
        <?php if ($trackingLoadError): ?>
            <p class="tracking-data-notice error" id="trackingDataNotice" role="alert">Tracking locations could not be loaded. Refresh the page or contact an administrator.</p>
        <?php else: ?>
            <p class="tracking-data-notice" id="trackingDataNotice" role="status">A student must be deployed, grant GPS permission, keep the tracking page open, and have location sharing enabled by an admin.</p>
        <?php endif; ?>
    </section>

    <section class="student-section" aria-labelledby="trackingStudentsTitle">
        <div class="student-directory-header">
            <div class="student-directory-title">
                <h2 id="trackingStudentsTitle">Student Tracking List</h2>
                <p>Only students in your assigned program and section are listed. Active status is shown during OJT hours (8:00 AM–5:00 PM Philippine time).</p>
            </div>
            <div class="map-toolbar student-directory-toolbar">
                <div class="map-search">
                    <label class="map-search-label" for="trackingStudentSearch">Find a student</label>
                    <form class="map-search-box" id="trackingStudentSearchForm" role="search">
                        <input
                            id="trackingStudentSearch"
                            type="search"
                            placeholder="Name, student ID, or company"
                            autocomplete="off"
                        >
                        <button class="map-search-button" type="submit" aria-label="Search students" title="Search students">
                            <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                        </button>
                    </form>
                </div>
                <div class="map-filter">
                    <label for="trackingStudentSort">Sort students</label>
                    <select id="trackingStudentSort">
                        <option value="name">Name A to Z</option>
                        <option value="company">Company A to Z</option>
                        <option value="status">Status</option>
                    </select>
                </div>
                <div class="directory-view-controls">
                    <div class="map-filter">
                        <label for="trackingStudentStatus">Status</label>
                        <select id="trackingStudentStatus">
                            <option value="">All statuses</option>
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                    </div>
                    <button
                        type="button"
                        class="directory-view-toggle"
                        id="trackingViewToggle"
                        aria-pressed="false"
                    >Company Tracking</button>
                </div>
            </div>
        </div>

        <p class="student-directory-summary" id="trackingStudentSummary" role="status" aria-live="polite">
            Showing <?= count($trackingStudents) ?> of <?= count($trackingStudents) ?> students
        </p>

        <div class="student-directory-table-wrap" id="studentTrackingView">
            <table class="student-directory-table" id="trackingStudentsTable">
                <thead>
                    <tr>
                        <th scope="col">Student</th>
                        <th scope="col">OJT Company</th>
                        <th scope="col" class="directory-status-cell">Status</th>
                        <th scope="col" class="directory-actions-cell">Actions</th>
                    </tr>
                </thead>
                <tbody id="trackingStudentsBody">
                    <?php if ($trackingStudents === []): ?>
                        <tr>
                            <td colspan="4" class="student-directory-empty">
                                <?php if ($assignmentLoadError !== ''): ?>
                                    <?= clean($assignmentLoadError) ?>
                                <?php elseif ($assignedProgramSections === []): ?>
                                    No program and section assignments have been approved for your account yet.
                                <?php else: ?>
                                    There are no students in your assigned program and section.
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($trackingStudents as $trackingStudent): ?>
                            <?php
                            $rowHasIdentifier = $trackingStudent['student_id'] !== '';
                            $rowHasLocation = $trackingStudent['has_location'] && $rowHasIdentifier;
                            $rowCanTrack = $trackingStudent['student_is_active'] && $rowHasIdentifier;
                            $rowCanViewHistory = $trackingStudent['location_shared'] && $rowHasIdentifier;
                            $trackButtonActiveTitle = !$rowHasIdentifier
                                ? 'Student ID is unavailable'
                                : (!$trackingStudent['ojt_status_eligible']
                                ? 'Tracking is available only for active students'
                                : ($rowHasLocation
                                    ? 'Show the active student and deployed company on the map'
                                    : ($trackingStudent['has_company_location']
                                        ? 'Student location is unavailable; show the deployed company on the map'
                                        : 'No shared student or company location is available')));
                            $trackButtonTitle = !$withinOjtHours
                                ? 'Tracking is available only during OJT hours (8:00 AM–5:00 PM)'
                                : $trackButtonActiveTitle;
                            $companyDisplayName = $trackingStudent['company_rejected'] || $trackingStudent['company_pending']
                                ? 'No company assigned'
                                : ($trackingStudent['company'] !== '' ? $trackingStudent['company'] : 'Not assigned');
                            $studentSearchText = implode(' ', [
                                $trackingStudent['name'],
                                $trackingStudent['student_number'],
                                $companyDisplayName,
                                $trackingStudent['status']
                            ]);
                            ?>
                            <tr
                                data-student-row
                                data-student-search="<?= clean($studentSearchText) ?>"
                                data-student-search-base="<?= clean(implode(' ', [
                                    $trackingStudent['name'],
                                    $trackingStudent['student_number'],
                                    $companyDisplayName
                                ])) ?>"
                                data-student-name="<?= clean($trackingStudent['name']) ?>"
                                data-student-company="<?= clean($companyDisplayName) ?>"
                                data-student-status="<?= strtolower(clean($trackingStudent['status'])) ?>"
                                data-student-ojt-eligible="<?= $trackingStudent['ojt_status_eligible'] ? 'true' : 'false' ?>"
                                data-student-tracking-eligible="<?= $trackingStudent['tracking_active_eligible'] ? 'true' : 'false' ?>"
                            >
                                <td>
                                    <span class="directory-student-name"><?= clean($trackingStudent['name']) ?></span>
                                    <span class="directory-student-meta"><?= clean($trackingStudent['student_number'] !== '' ? $trackingStudent['student_number'] : 'Student ID unavailable') ?></span>
                                </td>
                                <td>
                                    <?= clean($companyDisplayName) ?>
                                </td>
                                <td class="directory-status-cell">
                                    <span class="directory-status <?= strtolower($trackingStudent['status']) ?>">
                                        <?= clean($trackingStudent['status']) ?>
                                    </span>
                                </td>
                                <td class="directory-actions-cell">
                                    <span class="directory-actions">
                                        <button
                                            type="button"
                                            class="directory-action track"
                                            data-track-student="<?= clean($trackingStudent['student_id']) ?>"
                                            data-active-title="<?= clean($trackButtonActiveTitle) ?>"
                                            <?= $rowCanTrack ? '' : 'disabled' ?>
                                            title="<?= clean($trackButtonTitle) ?>"
                                        >
                                            <i class="fa-solid fa-location-crosshairs" aria-hidden="true"></i>
                                            Track
                                        </button>
                                        <button
                                            type="button"
                                            class="directory-action history"
                                            data-student-history="<?= clean($trackingStudent['student_id']) ?>"
                                            <?= $rowCanViewHistory ? '' : 'disabled' ?>
                                            title="<?= $rowCanViewHistory ? 'View the student’s location history' : 'Location history is unavailable until it is shared with your department' ?>"
                                        >
                                            <i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i>
                                            History
                                        </button>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <tr id="trackingStudentsNoMatches" hidden>
                        <td colspan="4" class="student-directory-empty">No matching students found.</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div class="student-directory-table-wrap" id="companyTrackingView" hidden>
            <table class="student-directory-table">
                <thead>
                    <tr>
                        <th scope="col">Company</th>
                        <th scope="col">Longitude</th>
                        <th scope="col">Latitude</th>
                        <th scope="col">Students Assigned</th>
                    </tr>
                </thead>
                <tbody id="companyTrackingBody"></tbody>
            </table>
        </div>
    </section>

</div>

<div
    class="history-overlay"
    id="trackingHistoryOverlay"
    role="dialog"
    aria-modal="true"
    aria-labelledby="trackingHistoryTitle"
    hidden
>
    <div class="history-dialog">
        <button type="button" class="history-close-button" id="closeTrackingHistory" aria-label="Close location history">
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
        </button>
        <h2 id="trackingHistoryTitle">Location History</h2>
        <p id="trackingHistoryDescription">Recent location records shared with your department.</p>
        <div class="table-wrapper">
            <table class="history-table">
                <thead>
                    <tr>
                        <th>Date &amp; Time</th>
                        <th>Latitude</th>
                        <th>Longitude</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody id="trackingHistoryBody">
                    <tr><td class="history-state" colspan="4">Select History for a student to load records.</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>


<!-- =======================================================
     JAVASCRIPT
======================================================= -->

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>

const trackingStudentsData = <?= json_encode(
    $trackingStudents,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
) ?>;
const COMPANY_GEOFENCE_METERS = <?= ADVISER_COMPANY_GEOFENCE_METERS ?>;
const COMPANY_NEAR_METERS = <?= ADVISER_COMPANY_NEAR_METERS ?>;

function isWithinOjtHoursNow() {
    const timeParts = new Intl.DateTimeFormat("en-US", {
        timeZone: "Asia/Manila",
        hour: "2-digit",
        minute: "2-digit",
        hourCycle: "h23"
    }).formatToParts(new Date());
    const hourPart = timeParts.find(function (part) {
        return part.type === "hour";
    });
    const minutePart = timeParts.find(function (part) {
        return part.type === "minute";
    });
    if (!hourPart || !minutePart) {
        return false;
    }

    const minutes = Number(hourPart.value) * 60 + Number(minutePart.value);
    return minutes >= 8 * 60 && minutes < 17 * 60;
}

const mapElement = document.getElementById("trackingMap");
const trackingNotice = document.getElementById("trackingDataNotice");
const trackingRefreshStatus = document.getElementById("trackingRefreshStatus");
const trackingMarkers = new Map();
let mapTrackingStudents = trackingStudentsData;
let trackingMap = null;
let selectedCompanyMarker = null;
let selectedCompanyCircle = null;
let selectedStudentCompanyLine = null;
let selectedTrackingStudentId = null;
let trackingRefreshInProgress = false;

function isValidLocation(latitude, longitude) {
    return Number.isFinite(latitude) &&
        Number.isFinite(longitude) &&
        latitude >= -90 && latitude <= 90 &&
        longitude >= -180 && longitude <= 180;
}

function hasCompanyLocation(student) {
    return student.company_rejected !== true &&
        student.company_pending !== true &&
        Boolean(String(student.company || "").trim()) &&
        student.company_latitude !== null && student.company_latitude !== "" &&
        student.company_longitude !== null && student.company_longitude !== "" &&
        isValidLocation(
            Number(student.company_latitude),
            Number(student.company_longitude)
        );
}

function studentCompanyDistanceMeters(student) {
    if (
        student.latitude !== null && student.latitude !== "" &&
        student.longitude !== null && student.longitude !== "" &&
        isValidLocation(Number(student.latitude), Number(student.longitude)) &&
        hasCompanyLocation(student)
    ) {
        const toRadians = function (degrees) {
            return degrees * Math.PI / 180;
        };
        const studentLatitude = toRadians(Number(student.latitude));
        const companyLatitude = toRadians(Number(student.company_latitude));
        const latitudeDelta = companyLatitude - studentLatitude;
        const longitudeDelta = toRadians(
            Number(student.company_longitude) - Number(student.longitude)
        );
        const haversine = Math.sin(latitudeDelta / 2) * Math.sin(latitudeDelta / 2) +
            Math.cos(studentLatitude) * Math.cos(companyLatitude) *
            Math.sin(longitudeDelta / 2) * Math.sin(longitudeDelta / 2);
        const boundedHaversine = Math.min(1, Math.max(0, haversine));
        return 6371000 * 2 * Math.atan2(
            Math.sqrt(boundedHaversine),
            Math.sqrt(1 - boundedHaversine)
        );
    }

    return student.distance_meters !== null &&
        student.distance_meters !== undefined &&
        student.distance_meters !== "" &&
        Number.isFinite(Number(student.distance_meters))
        ? Number(student.distance_meters)
        : null;
}

function companyProximityStatus(student) {
    const distanceMeters = studentCompanyDistanceMeters(student);
    if (!hasCompanyLocation(student) || distanceMeters === null) {
        return { label: "Distance unavailable", color: "#8b98a5" };
    }
    if (distanceMeters <= COMPANY_GEOFENCE_METERS) {
        return { label: "At company", color: "#1f7a1f" };
    }
    if (distanceMeters <= COMPANY_NEAR_METERS) {
        return { label: "Near company", color: "#eab308" };
    }
    return { label: "Far from company", color: "#dc2626" };
}

function formatTrackingDistance(distanceMeters) {
    if (!Number.isFinite(distanceMeters)) {
        return "Unavailable";
    }
    return distanceMeters >= 1000
        ? (distanceMeters / 1000).toFixed(2) + " km"
        : Math.round(distanceMeters) + " m";
}

function createTrackingPopup(student) {
    const popup = document.createElement("div");
    const name = document.createElement("strong");
    name.textContent = student.name || "Student";
    popup.appendChild(name);

    const details = [
        "Student ID: " + (student.student_number || "Unavailable"),
        "OJT Company: " + (student.company_rejected || student.company_pending
            ? "No company assigned"
            : (student.company || "Not assigned")),
        "Student status: " + student.status,
        "Tracking: " + student.tracking_status,
        "Location freshness: " + (student.tracking_status === "Active" ? "Live" : "Last known / inactive"),
        "Proximity: " + companyProximityStatus(student).label,
        "Company location: " +
            (hasCompanyLocation(student)
                ? Number(student.company_latitude).toFixed(6) + ", " +
                    Number(student.company_longitude).toFixed(6)
                : "Unavailable"),
        "Distance to company: " +
            formatTrackingDistance(studentCompanyDistanceMeters(student)),
        student.last_tracking
            ? "Last update: " + formatTrackingDate(student.last_tracking)
            : "No location timestamp available"
    ];

    details.forEach(function (text) {
        const detail = document.createElement("div");
        detail.textContent = text;
        popup.appendChild(detail);
    });

    return popup;
}

function formatTrackingDate(value) {
    if (!value) {
        return "Unavailable";
    }

    const date = new Date(value);
    return Number.isNaN(date.getTime())
        ? String(value)
        : date.toLocaleString();
}

function mergeLiveTrackingStudents(liveStudents) {
    const withinOjtHours = isWithinOjtHoursNow();
    const liveStudentsByIdentifier = new Map();
    liveStudents.forEach(function (student) {
        if (student.student_id) {
            liveStudentsByIdentifier.set(
                "student:" + String(student.student_id).toLowerCase(),
                student
            );
        }
        if (student.mongo_id) {
            liveStudentsByIdentifier.set(
                "mongo:" + String(student.mongo_id).toLowerCase(),
                student
            );
        }
    });

    return trackingStudentsData.map(function (student) {
        const liveStudent =
            liveStudentsByIdentifier.get(
                "student:" + String(student.student_id || "").toLowerCase()
            ) ||
            liveStudentsByIdentifier.get(
                "mongo:" + String(student.mongo_id || "").toLowerCase()
            );
        if (!liveStudent) {
            return Object.assign({}, student, {
                location_shared: false,
                has_location: false,
                latitude: null,
                longitude: null
            });
        }

        const latitude = liveStudent.student_lat;
        const longitude = liveStudent.student_lng;
        const companyLatitude = liveStudent.company_lat ?? student.company_latitude;
        const companyLongitude = liveStudent.company_lng ?? student.company_longitude;
        const hasLocation = latitude !== null && longitude !== null &&
            isValidLocation(Number(latitude), Number(longitude));
        const hasCompanyLocation = companyLatitude !== null && companyLongitude !== null &&
            isValidLocation(Number(companyLatitude), Number(companyLongitude));

        return Object.assign({}, student, {
            name: liveStudent.name || student.name,
            company: liveStudent.company_name || student.company,
            company_rejected: liveStudent.company_rejected ?? student.company_rejected,
            company_pending: liveStudent.company_pending ?? student.company_pending,
            status: withinOjtHours ? "Active" : "Inactive",
            tracking_status: withinOjtHours && liveStudent.tracking_active ? "Active" : "Inactive",
            student_is_active: withinOjtHours,
            ojt_status_eligible: true,
            tracking_active_eligible: Boolean(liveStudent.tracking_active),
            location_shared: true,
            has_location: hasLocation,
            latitude: hasLocation ? Number(latitude) : null,
            longitude: hasLocation ? Number(longitude) : null,
            has_company_location: hasCompanyLocation,
            company_latitude: hasCompanyLocation ? Number(companyLatitude) : null,
            company_longitude: hasCompanyLocation ? Number(companyLongitude) : null,
            distance_meters: liveStudent.distance_meters ?? student.distance_meters,
            last_tracking: liveStudent.last_location_update || student.last_tracking
        });
    });
}

function clearSelectedTrackingOverlays() {
    if (selectedCompanyMarker) {
        trackingMap.removeLayer(selectedCompanyMarker);
        selectedCompanyMarker = null;
    }
    if (selectedCompanyCircle) {
        trackingMap.removeLayer(selectedCompanyCircle);
        selectedCompanyCircle = null;
    }
    if (selectedStudentCompanyLine) {
        trackingMap.removeLayer(selectedStudentCompanyLine);
        selectedStudentCompanyLine = null;
    }
}

function renderTrackingMarkers(students, fitBounds) {
    if (!trackingMap) {
        return;
    }

    trackingMarkers.forEach(function (marker) {
        trackingMap.removeLayer(marker);
    });
    trackingMarkers.clear();
    clearSelectedTrackingOverlays();

    const mapBounds = [];
    students.forEach(function (student) {
        if (
            !student.has_location ||
            !isValidLocation(Number(student.latitude), Number(student.longitude))
        ) {
            return;
        }

        const point = [Number(student.latitude), Number(student.longitude)];
        const marker = L.circleMarker(point, {
            radius: 9,
            color: "#ffffff",
            weight: 2,
            fillColor: companyProximityStatus(student).color,
            fillOpacity: 1
        }).addTo(trackingMap);
        marker.bindPopup(createTrackingPopup(student));
        trackingMarkers.set(String(student.student_id), marker);
        mapBounds.push(point);
    });

    if (fitBounds && mapBounds.length > 0) {
        trackingMap.fitBounds(mapBounds, { padding: [35, 35], maxZoom: 14 });
    }
    if (selectedTrackingStudentId) {
        showStudentOnMap(selectedTrackingStudentId, false);
    }
    if (mapBounds.length === 0) {
        trackingNotice.textContent =
            "No shared GPS positions are available. Confirm that an admin enabled adviser sharing and students have granted location permission.";
        trackingNotice.classList.remove("error");
    }
}

async function refreshTrackingMapLocations(fitBounds) {
    if (trackingRefreshInProgress || !trackingMap) {
        return false;
    }

    trackingRefreshInProgress = true;
    try {
        const response = await fetch(
            "adviser_intern_monitoring.php?api=live&_=" + Date.now(),
            {
                credentials: "same-origin",
                cache: "no-store",
                headers: { Accept: "application/json" }
            }
        );
        if (!response.ok) {
            throw new Error("Location service returned HTTP " + response.status + ".");
        }

        const result = await response.json();
        if (!result.success || !Array.isArray(result.students)) {
            throw new Error(result.message || "Unable to load current student locations.");
        }

        mapTrackingStudents = mergeLiveTrackingStudents(result.students);
        renderTrackingMarkers(mapTrackingStudents, fitBounds === true);
        trackingNotice.classList.remove("error");
        const freshLocationCount = mapTrackingStudents.filter(function (student) {
            return student.tracking_status === "Active" && student.has_location;
        }).length;
        if (trackingRefreshStatus) {
            trackingRefreshStatus.textContent =
                "Updated " + new Date().toLocaleTimeString() + " • " +
                freshLocationCount + " student" + (freshLocationCount === 1 ? "" : "s") +
                " currently sending GPS.";
        }
        if (trackingMarkers.size > 0) {
            trackingNotice.textContent =
                "Marker colors show distance from each student’s assigned OJT company. Inactive markers show the last shared position.";
        }
        return true;
    } catch (error) {
        console.error("Unable to refresh adviser tracking locations:", error);
        trackingNotice.textContent =
            error.message || "Unable to refresh student locations.";
        trackingNotice.classList.add("error");
        if (trackingRefreshStatus) {
            trackingRefreshStatus.textContent =
                "Live refresh failed. Retrying automatically; use Refresh to try again now.";
        }
        return false;
    } finally {
        trackingRefreshInProgress = false;
    }
}

if (typeof L === "undefined") {
    trackingNotice.textContent =
        "The map library could not be loaded. Refresh the page to try again.";
    trackingNotice.classList.add("error");
} else {
    trackingMap = L.map(mapElement, {
        scrollWheelZoom: true
    }).setView([12.8797, 121.7740], 6);

    L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {
        maxZoom: 19,
        attribution: "&copy; OpenStreetMap contributors"
    }).addTo(trackingMap);

    renderTrackingMarkers(mapTrackingStudents, true);
}

function showStudentOnMap(studentId, scrollMap) {
    const student = mapTrackingStudents.find(function (item) {
        return String(item.student_id) === String(studentId);
    });
    const marker = trackingMarkers.get(String(studentId));

    if (!student || !student.student_is_active || !trackingMap) {
        return;
    }

    selectedTrackingStudentId = String(studentId);
    clearSelectedTrackingOverlays();

    const studentPoint = marker ? marker.getLatLng() : null;
    const points = studentPoint ? [studentPoint] : [];

    if (hasCompanyLocation(student)) {
        const companyPoint = [
            Number(student.company_latitude),
            Number(student.company_longitude)
        ];
        const companyPopup = document.createElement("div");
        const companyName = document.createElement("strong");
        companyName.textContent = student.company || "OJT Company";
        companyPopup.appendChild(companyName);
        const companyLabel = document.createElement("div");
        companyLabel.textContent = "Company location: " +
            companyPoint[0].toFixed(6) + ", " + companyPoint[1].toFixed(6);
        companyPopup.appendChild(companyLabel);
        const distanceLabel = document.createElement("div");
        distanceLabel.textContent = "Distance from student: " +
            formatTrackingDistance(studentCompanyDistanceMeters(student));
        companyPopup.appendChild(distanceLabel);

        selectedCompanyMarker = L.marker(companyPoint)
            .addTo(trackingMap)
            .bindPopup(companyPopup);
        selectedCompanyCircle = L.circle(companyPoint, {
            radius: 50,
            color: "#39b54a",
            fillOpacity: 0.1,
            weight: 2
        }).addTo(trackingMap);
        if (studentPoint) {
            selectedStudentCompanyLine = L.polyline(
                [studentPoint, companyPoint],
                {
                    color: companyProximityStatus(student).color,
                    weight: 3,
                    opacity: 0.75,
                    dashArray: "7 7"
                }
            ).addTo(trackingMap).bindTooltip(
                "Direct distance: " + formatTrackingDistance(studentCompanyDistanceMeters(student)),
                { sticky: true }
            );
        }
        points.push(companyPoint);
    }

    if (points.length > 1) {
        trackingMap.fitBounds(points, { padding: [40, 40], maxZoom: 15 });
    } else if (points.length === 1) {
        trackingMap.setView(points[0], 16);
    }

    if (marker) {
        marker.openPopup();
    } else if (selectedCompanyMarker) {
        selectedCompanyMarker.openPopup();
        trackingNotice.textContent =
            "A current student location is unavailable to your adviser account. The deployed company location is shown instead.";
        trackingNotice.classList.remove("error");
    } else {
        trackingNotice.textContent =
            "No shared student location or deployed company location is available to display.";
        trackingNotice.classList.remove("error");
    }
    if (scrollMap !== false) {
        mapElement.scrollIntoView({ behavior: "smooth", block: "center" });
    }
}

document.querySelectorAll("[data-track-student]").forEach(function (button) {
    button.addEventListener("click", async function () {
        if (button.disabled) {
            return;
        }

        await refreshTrackingMapLocations(false);
        showStudentOnMap(button.dataset.trackStudent || "");
    });
});

const refreshMapButton = document.getElementById("refreshTrackingMap");
refreshMapButton.addEventListener("click", async function () {
    refreshMapButton.disabled = true;
    refreshMapButton.setAttribute("aria-busy", "true");
    refreshMapButton.innerHTML =
        '<i class="fa-solid fa-rotate fa-spin" aria-hidden="true"></i> Refreshing...';
    await refreshTrackingMapLocations(true);
    refreshMapButton.disabled = false;
    refreshMapButton.removeAttribute("aria-busy");
    refreshMapButton.innerHTML =
        '<i class="fa-solid fa-rotate" aria-hidden="true"></i> Refresh';
});

refreshTrackingMapLocations(true);
window.setInterval(function () {
    refreshTrackingMapLocations(false);
}, 5000);
document.addEventListener("visibilitychange", function () {
    if (!document.hidden) {
        refreshTrackingMapLocations(false);
    }
});
window.addEventListener("online", function () {
    refreshTrackingMapLocations(false);
});


/* =========================================================
   LOCATION HISTORY DIALOG
========================================================= */

const historyOverlay = document.getElementById("trackingHistoryOverlay");
const historyBody = document.getElementById("trackingHistoryBody");
const historyTitle = document.getElementById("trackingHistoryTitle");
const historyDescription = document.getElementById("trackingHistoryDescription");
const closeHistoryButton = document.getElementById("closeTrackingHistory");
let lastHistoryTrigger = null;

function setHistoryMessage(message, isError) {
    historyBody.replaceChildren();
    const row = document.createElement("tr");
    const cell = document.createElement("td");
    cell.colSpan = 4;
    cell.className = "history-state";
    cell.textContent = message;
    if (isError) {
        cell.style.color = "#b42318";
    }
    row.appendChild(cell);
    historyBody.appendChild(row);
}

function appendHistoryRecord(record) {
    const row = document.createElement("tr");
    const values = [
        formatTrackingDate(record.timestamp),
        Number.isFinite(Number(record.latitude)) ? Number(record.latitude).toFixed(6) : "Unavailable",
        Number.isFinite(Number(record.longitude)) ? Number(record.longitude).toFixed(6) : "Unavailable",
        record.status || "Location recorded"
    ];

    values.forEach(function (value) {
        const cell = document.createElement("td");
        cell.textContent = String(value);
        row.appendChild(cell);
    });
    historyBody.appendChild(row);
}

async function loadStudentHistory(student, trigger) {
    lastHistoryTrigger = trigger;
    historyTitle.textContent = "Location History — " + (student.name || student.student_number);
    historyDescription.textContent =
        "Showing recent location records shared with your department for " +
        (student.student_number || "this student") + ".";
    setHistoryMessage("Loading location history...", false);
    historyOverlay.hidden = false;
    document.body.style.overflow = "hidden";
    closeHistoryButton.focus();

    try {
        const query = new URLSearchParams({
            action: "history",
            student_id: student.student_id
        });
        const response = await fetch("adviser_tracking_api.php?" + query.toString(), {
            credentials: "same-origin"
        });
        let result;
        try {
            result = await response.json();
        } catch (parseError) {
            throw new Error("The server returned an invalid response.");
        }

        if (!response.ok || !result.success) {
            throw new Error(result.message || "Unable to load location history.");
        }

        historyBody.replaceChildren();
        if (!Array.isArray(result.history) || result.history.length === 0) {
            setHistoryMessage("No location history is available for this student.", false);
            return;
        }

        result.history.forEach(appendHistoryRecord);
    } catch (error) {
        setHistoryMessage(error.message || "Unable to load location history.", true);
    }
}

document.querySelectorAll("[data-student-history]").forEach(function (button) {
    button.addEventListener("click", function () {
        const student = trackingStudentsData.find(function (item) {
            return String(item.student_id) === String(button.dataset.studentHistory);
        });
        if (student) {
            loadStudentHistory(student, button);
        }
    });
});

function closeStudentHistory() {
    historyOverlay.hidden = true;
    document.body.style.overflow = "";
    if (lastHistoryTrigger) {
        lastHistoryTrigger.focus();
    }
}

closeHistoryButton.addEventListener("click", closeStudentHistory);
historyOverlay.addEventListener("click", function (event) {
    if (event.target === historyOverlay) {
        closeStudentHistory();
    }
});

document.addEventListener("keydown", function (event) {
    if (event.key === "Escape" && !historyOverlay.hidden) {
        closeStudentHistory();
    }
});

const trackingStudentSearchForm = document.getElementById("trackingStudentSearchForm");
const trackingStudentSearch = document.getElementById("trackingStudentSearch");
const trackingStudentSort = document.getElementById("trackingStudentSort");
const trackingStudentStatus = document.getElementById("trackingStudentStatus");
const trackingStudentSummary = document.getElementById("trackingStudentSummary");
const trackingStudentsBody = document.getElementById("trackingStudentsBody");
const trackingStudentRows = Array.from(
    trackingStudentsBody.querySelectorAll("[data-student-row]")
);
const activeTrackingCountElement = document.getElementById("activeTrackingCount");
const inactiveTrackingCountElement = document.getElementById("inactiveTrackingCount");
const trackingStudentsNoMatches = document.getElementById("trackingStudentsNoMatches");
const trackingViewToggle = document.getElementById("trackingViewToggle");
const trackingStudentsTitle = document.getElementById("trackingStudentsTitle");
const studentTrackingView = document.getElementById("studentTrackingView");
const companyTrackingView = document.getElementById("companyTrackingView");
const companyTrackingBody = document.getElementById("companyTrackingBody");

function isValidCompanyLocation(student) {
    return student.company_latitude !== null &&
        student.company_longitude !== null &&
        isValidLocation(
            Number(student.company_latitude),
            Number(student.company_longitude)
        );
}

function renderCompanyTracking() {
    const companiesByName = new Map();
    trackingStudentsData.forEach(function (student) {
        const companyName = (student.company || "").trim();
        const notApproved = student.company_rejected === true || student.company_pending === true;
        if (notApproved || !companyName) return;

        const companyKey = companyName.toLocaleLowerCase();
        if (!companiesByName.has(companyKey)) {
            companiesByName.set(companyKey, {
                name: companyName,
                students: [],
                latitude: null,
                longitude: null
            });
        }
        const company = companiesByName.get(companyKey);
        company.students.push(student);
        if (company.latitude === null && isValidCompanyLocation(student)) {
            company.latitude = Number(student.company_latitude);
            company.longitude = Number(student.company_longitude);
        }
    });

    companyTrackingBody.replaceChildren();
    if (companiesByName.size === 0) {
        const row = document.createElement("tr");
        const cell = document.createElement("td");
        cell.colSpan = 4;
        cell.className = "student-directory-empty";
        cell.textContent = "No assigned companies are available.";
        row.appendChild(cell);
        companyTrackingBody.appendChild(row);
        return;
    }

    companiesByName.forEach(function (company) {
        const row = document.createElement("tr");
        const companyCell = document.createElement("td");
        companyCell.textContent = company.name;
        row.appendChild(companyCell);
        [company.longitude, company.latitude].forEach(function (value) {
            const cell = document.createElement("td");
            cell.textContent = value === null
                ? "Unavailable"
                : (typeof value === "number" ? value.toFixed(6) : value);
            row.appendChild(cell);
        });

        const assignedCell = document.createElement("td");
        const details = document.createElement("details");
        details.className = "company-assigned-details";
        const summary = document.createElement("summary");
        summary.textContent = "View " + company.students.length + " assigned " +
            (company.students.length === 1 ? "student" : "students");
        details.appendChild(summary);

        const studentList = document.createElement("ul");
        studentList.className = "company-student-list";
        company.students.forEach(function (student) {
            const studentItem = document.createElement("li");
            studentItem.textContent = student.name +
                (student.student_number ? " (" + student.student_number + ")" : "");
            studentList.appendChild(studentItem);
        });
        details.appendChild(studentList);
        assignedCell.appendChild(details);
        row.appendChild(assignedCell);
        companyTrackingBody.appendChild(row);
    });
}

trackingViewToggle.addEventListener("click", function () {
    const showCompanyTracking = trackingViewToggle.getAttribute("aria-pressed") !== "true";
    trackingViewToggle.setAttribute("aria-pressed", String(showCompanyTracking));
    trackingViewToggle.textContent = showCompanyTracking
        ? "Student Tracking List"
        : "Company Tracking";
    trackingStudentsTitle.textContent = showCompanyTracking
        ? "Company Tracking"
        : "Student Tracking List";
    studentTrackingView.hidden = showCompanyTracking;
    companyTrackingView.hidden = !showCompanyTracking;
    trackingStudentSummary.hidden = showCompanyTracking;
    if (showCompanyTracking) {
        renderCompanyTracking();
    }
});

function updateTrackingStudentDirectory() {
    const query = trackingStudentSearch.value.trim().toLocaleLowerCase();
    const selectedStatus = trackingStudentStatus.value;
    const sortedRows = trackingStudentRows.slice().sort(function (left, right) {
        const sortKey = trackingStudentSort.value;
        const leftValue = left.dataset["student" + sortKey.charAt(0).toUpperCase() + sortKey.slice(1)] || "";
        const rightValue = right.dataset["student" + sortKey.charAt(0).toUpperCase() + sortKey.slice(1)] || "";
        return leftValue.localeCompare(rightValue, undefined, {
            numeric: true,
            sensitivity: "base"
        });
    });

    let visibleCount = 0;
    trackingStudentsBody.insertBefore(
        trackingStudentsNoMatches,
        trackingStudentsBody.firstChild
    );
    sortedRows.forEach(function (row) {
        const matchesSearch = !query ||
            (row.dataset.studentSearch || "").toLocaleLowerCase().includes(query);
        const matchesStatus = !selectedStatus ||
            row.dataset.studentStatus === selectedStatus;
        row.hidden = !(matchesSearch && matchesStatus);
        if (!row.hidden) {
            visibleCount++;
        }
        trackingStudentsBody.appendChild(row);
    });

    trackingStudentsNoMatches.hidden =
        visibleCount !== 0 || trackingStudentRows.length === 0;
    trackingStudentSummary.textContent =
        "Showing " + visibleCount + " of " + trackingStudentRows.length + " students";
}

let previousOjtHoursState = null;
function updateOjtHoursStatus() {
    const withinOjtHours = isWithinOjtHoursNow();
    const hoursStateChanged = previousOjtHoursState !== withinOjtHours;
    previousOjtHoursState = withinOjtHours;
    let activeTrackingCount = 0;

    const updateStudentStatus = function (student) {
        const studentIsActive = withinOjtHours && student.ojt_status_eligible === true;
        student.status = studentIsActive ? "Active" : "Inactive";
        student.student_is_active = studentIsActive;
        student.tracking_status = withinOjtHours && student.tracking_active_eligible === true
            ? "Active"
            : "Inactive";
    };
    trackingStudentsData.forEach(updateStudentStatus);
    if (mapTrackingStudents !== trackingStudentsData) {
        mapTrackingStudents.forEach(updateStudentStatus);
    }

    trackingStudentRows.forEach(function (row) {
        const isEligible = row.dataset.studentOjtEligible === "true";
        const isActive = withinOjtHours && isEligible;
        const status = isActive ? "Active" : "Inactive";
        const statusBadge = row.querySelector(".directory-status");
        if (statusBadge) {
            statusBadge.textContent = status;
            statusBadge.classList.toggle("active", isActive);
            statusBadge.classList.toggle("inactive", !isActive);
        }
        row.dataset.studentStatus = status.toLowerCase();
        row.dataset.studentSearch =
            (row.dataset.studentSearchBase || "") + " " + status;

        const trackingIsEligible = row.dataset.studentTrackingEligible === "true";
        if (withinOjtHours && trackingIsEligible) {
            activeTrackingCount++;
        }

        const trackButton = row.querySelector("[data-track-student]");
        if (trackButton) {
            const hasStudentId = Boolean(trackButton.dataset.trackStudent);
            trackButton.disabled = !isActive || !hasStudentId;
            trackButton.title = !hasStudentId
                ? "Student ID is unavailable"
                : (!withinOjtHours
                    ? "Tracking is available only during OJT hours (8:00 AM–5:00 PM)"
                    : (trackButton.dataset.activeTitle || "Tracking is available only for active students"));
        }
    });

    if (activeTrackingCountElement) {
        activeTrackingCountElement.textContent = String(activeTrackingCount);
    }
    if (inactiveTrackingCountElement) {
        inactiveTrackingCountElement.textContent = String(
            Math.max(0, trackingStudentsData.length - activeTrackingCount)
        );
    }

    updateTrackingStudentDirectory();
    if (hoursStateChanged && trackingMap) {
        renderTrackingMarkers(mapTrackingStudents, false);
    }
}

trackingStudentSearchForm.addEventListener("submit", function (event) {
    event.preventDefault();
    updateTrackingStudentDirectory();
});
trackingStudentSearch.addEventListener("input", updateTrackingStudentDirectory);
trackingStudentSort.addEventListener("change", updateTrackingStudentDirectory);
trackingStudentStatus.addEventListener("change", updateTrackingStudentDirectory);
updateOjtHoursStatus();
window.setInterval(updateOjtHoursStatus, 30000);

</script>

</body>

</html>
