<?php

session_start();

include "db_connect.php";

/* =========================================================
   SUPER ADMIN SESSION CHECK
========================================================= */

if (!isset($_SESSION['superadmin'])) {
    header("Location: superadminlogin.php");
    exit();
}


/* =========================================================
   DEFAULT VALUES
========================================================= */

$totalStudents = 0;
$dashboardCompanies = [];
$dashboardCompanyLoadError = false;


/* =========================================================
   MONGODB DATA
========================================================= */

try {

    $studentsCollection =
        $conn->selectCollection('students');

    $totalStudents =
        (int)$studentsCollection->countDocuments([]);

} catch (Throwable $e) {

    error_log(
        'Superadmin dashboard error: ' .
        $e->getMessage()
    );

}

try {
    $companyCollection = $conn->selectCollection('company');
    $companyIndexes = [];
    foreach ($companyCollection->find([], ['sort' => ['company_name' => 1, 'name' => 1]]) as $company) {
        $companyName = trim((string)(
            $company['company_name']
            ?? $company['name']
            ?? $company['company']
            ?? ''
        ));
        if ($companyName === '') {
            continue;
        }

        $latitude = null;
        foreach (['latitude', 'company_latitude', 'company_lat', 'companyLatitude', 'companyLat'] as $field) {
            if (isset($company[$field]) && is_numeric($company[$field])) {
                $candidate = (float)$company[$field];
                if ($candidate >= -90 && $candidate <= 90) {
                    $latitude = $candidate;
                    break;
                }
            }
        }

        $longitude = null;
        foreach (['longitude', 'company_longitude', 'company_lng', 'companyLongitude', 'companyLng'] as $field) {
            if (isset($company[$field]) && is_numeric($company[$field])) {
                $candidate = (float)$company[$field];
                if ($candidate >= -180 && $candidate <= 180) {
                    $longitude = $candidate;
                    break;
                }
            }
        }

        $dashboardCompanies[] = [
            'name' => $companyName,
            'department' => trim((string)($company['department'] ?? '')),
            'latitude' => $latitude,
            'longitude' => $longitude,
            'assigned_students' => []
        ];
        $companyIndexes[strtolower($companyName)] = count($dashboardCompanies) - 1;
    }

    $deploymentsCollection = $conn->selectCollection('deployments');
    $studentsCollection = $conn->selectCollection('students');
    $selectedCompanyNames = [];
    $assignedStudentIndexes = [];
    $deploymentCursor = $deploymentsCollection->find([
        'status' => new MongoDB\BSON\Regex('^\\s*(approved|deployed)\\s*$', 'i')
    ]);
    foreach ($deploymentCursor as $deployment) {
        $companyName = trim((string)(
            $deployment['company_name']
            ?? $deployment['ojt_company']
            ?? $deployment['ojt_company_name']
            ?? $deployment['company']
            ?? ''
        ));
        if ($companyName === '') {
            continue;
        }

        $companyKey = strtolower($companyName);
        $selectedCompanyNames[$companyKey] = true;
        $latitude = null;
        $longitude = null;
        if (isset($deployment['latitude']) && is_numeric($deployment['latitude'])) {
            $candidate = (float)$deployment['latitude'];
            if ($candidate >= -90 && $candidate <= 90) {
                $latitude = $candidate;
            }
        }
        if (isset($deployment['longitude']) && is_numeric($deployment['longitude'])) {
            $candidate = (float)$deployment['longitude'];
            if ($candidate >= -180 && $candidate <= 180) {
                $longitude = $candidate;
            }
        }

        if (!isset($companyIndexes[$companyKey])) {
            $companyIndexes[$companyKey] = count($dashboardCompanies);
            $dashboardCompanies[] = [
                'name' => $companyName,
                'department' => trim((string)($deployment['department'] ?? '')),
                'latitude' => $latitude,
                'longitude' => $longitude,
                'assigned_students' => []
            ];
        } else {
            $companyIndex = $companyIndexes[$companyKey];
            if ($dashboardCompanies[$companyIndex]['latitude'] === null) {
                $dashboardCompanies[$companyIndex]['latitude'] = $latitude;
            }
            if ($dashboardCompanies[$companyIndex]['longitude'] === null) {
                $dashboardCompanies[$companyIndex]['longitude'] = $longitude;
            }
            if ($dashboardCompanies[$companyIndex]['department'] === '') {
                $dashboardCompanies[$companyIndex]['department'] = trim((string)($deployment['department'] ?? ''));
            }
        }

        $deploymentStudentId = '';
        foreach ([
            'student_number',
            'student_id',
            'studentId',
            'studentID',
            'id_number',
            'school_id'
        ] as $studentIdField) {
            if (isset($deployment[$studentIdField])) {
                $deploymentStudentId = trim((string)$deployment[$studentIdField]);
                if ($deploymentStudentId !== '') {
                    break;
                }
            }
        }
        if ($deploymentStudentId === '') {
            continue;
        }

        $studentKey = strtolower($deploymentStudentId);
        if (isset($assignedStudentIndexes[$companyKey][$studentKey])) {
            continue;
        }
        $studentQuery = ['$or' => []];
        foreach ([
            'student_number',
            'student_id',
            'studentId',
            'studentID',
            'id_number',
            'school_id'
        ] as $studentIdField) {
            $studentQuery['$or'][] = [$studentIdField => $deploymentStudentId];
        }
        $student = $studentsCollection->findOne($studentQuery);
        if (!$student) {
            continue;
        }

        $firstName = trim((string)($student['first_name'] ?? $student['firstname'] ?? $student['firstName'] ?? ''));
        $middleName = trim((string)($student['middle_name'] ?? $student['middlename'] ?? $student['middleName'] ?? ''));
        $lastName = trim((string)($student['last_name'] ?? $student['lastname'] ?? $student['lastName'] ?? ''));
        $studentName = trim($firstName . ' ' . $middleName . ' ' . $lastName);
        if ($studentName === '') {
            $studentName = trim((string)($student['full_name'] ?? $student['fullname'] ?? $student['name'] ?? ''));
        }
        $companyIndex = $companyIndexes[$companyKey];
        $dashboardCompanies[$companyIndex]['assigned_students'][] = [
            'student_id' => trim((string)(
                $student['student_number']
                ?? $student['student_id']
                ?? $student['studentId']
                ?? $student['studentID']
                ?? $deploymentStudentId
            )),
            'name' => $studentName !== '' ? $studentName : 'Unnamed Student',
            'department' => trim((string)($student['department'] ?? $deployment['department'] ?? '')),
            'academic_program' => trim((string)(
                $student['academic_program']
                ?? $student['program']
                ?? $student['course']
                ?? $deployment['program']
                ?? ''
            )),
            'section' => trim((string)($student['section'] ?? $deployment['section'] ?? ''))
        ];
        $assignedStudentIndexes[$companyKey][$studentKey] = true;
    }
    $dashboardCompanies = array_values(array_filter(
        $dashboardCompanies,
        static fn(array $company): bool =>
            isset($selectedCompanyNames[strtolower($company['name'])])
    ));
} catch (Throwable $e) {
    $dashboardCompanyLoadError = true;
    $dashboardCompanies = [];
    error_log('Superadmin company tracking error: ' . $e->getMessage());
}


/* =========================================================
   DASHBOARD DATA
========================================================= */

?>

<!DOCTYPE html>

<html lang="en">

<head>

<meta charset="UTF-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1.0"
>

<title>Director/OJT Head Dashboard - OJTRACK</title>


<!-- FONT AWESOME -->

<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css"
>


<link
    rel="stylesheet"
    href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
>


<style>

/* =========================================================
   GLOBAL
========================================================= */

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: Arial, Helvetica, sans-serif;
}


body {

    background:
        linear-gradient(
            135deg,
            #eef7ee,
            #e4f0e4
        );

    min-height: 100vh;

    overflow-x: hidden;

    color: #222;
}


/* =========================================================
   SIDEBAR
   KEEPING YOUR SIDEBAR STYLE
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

    color: white;

    padding: 20px;

    overflow-y: auto;

    box-shadow:
        5px 0 20px
        rgba(0, 0, 0, 0.10);

    z-index: 1000;
}


.sidebar h2 {

    text-align: center;

    margin-bottom: 35px;

    font-size: 28px;

    letter-spacing: 1px;

    font-weight: bold;
}


.sidebar a {

    display: flex;

    align-items: center;

    gap: 12px;

    color: white;

    text-decoration: none;

    padding: 14px 16px;

    margin-bottom: 12px;

    border-radius: 12px;

    transition: 0.3s;

    font-weight: bold;

    font-size: 15px;
}


.sidebar a:hover,
.sidebar a.active {

    background:
        rgba(
            144,
            238,
            144,
            0.22
        );

    box-shadow:
        0 0 0 1px
        rgba(255,255,255,0.15),

        0 0 16px
        rgba(144,238,144,0.38);

    transform:
        translateX(6px);

    border-left:
        3px solid #d9fdd9;
}


/* =========================================================
   SIDEBAR SCROLLBAR
========================================================= */

.sidebar::-webkit-scrollbar {

    width: 7px;
}


.sidebar::-webkit-scrollbar-thumb {

    background:
        rgba(255,255,255,0.3);

    border-radius: 10px;
}


/* =========================================================
   MAIN
========================================================= */

.main {

    margin-left: 260px;

    padding: 25px;

    min-height: 100vh;
}


/* =========================================================
   HEADER
========================================================= */

.header {

    display: flex;

    justify-content: space-between;

    align-items: center;

    padding: 20px 24px;

    background: white;

    border-radius: 15px;

    box-shadow:
        0 10px 25px
        rgba(20,82,20,0.08);

    margin-bottom: 25px;

    animation:
        fadeIn 0.5s ease;
}


.header-left {

    display: flex;

    align-items: center;

    gap: 14px;
}


.header-icon {

    width: 46px;

    height: 46px;

    display: flex;

    align-items: center;

    justify-content: center;

    border-radius: 12px;

    background:
        linear-gradient(
            135deg,
            #145214,
            #39b54a
        );

    color: white;

    font-size: 20px;

    box-shadow:
        0 6px 15px
        rgba(20,82,20,0.20);
}


.header h2 {

    font-size: 22px;

    color: #145214;

    margin-bottom: 4px;
}


.header p {

    color: #777;

    font-size: 13px;
}


/* =========================================================
   STAT CARDS
========================================================= */

.cards {

    display: grid;

    grid-template-columns:
        repeat(
            3,
            minmax(0, 1fr)
        );

    gap: 20px;

    margin-bottom: 25px;
}


.card {

    position: relative;

    overflow: hidden;

    background: white;

    padding: 24px;

    border-radius: 18px;

    box-shadow:
        0 10px 25px
        rgba(20,82,20,0.08);

    transition:
        transform 0.25s ease,
        box-shadow 0.25s ease;

    min-height: 145px;

    animation:
        fadeIn 0.5s ease;
}


.card:hover {

    transform:
        translateY(-7px);

    box-shadow:
        0 16px 32px
        rgba(20,82,20,0.14);
}


/* Decorative circle */

.card::after {

    content: "";

    position: absolute;

    width: 110px;

    height: 110px;

    right: -35px;

    bottom: -40px;

    border-radius: 50%;

    background:
        rgba(31,122,31,0.08);

    transition: 0.3s;
}


.card:hover::after {

    transform:
        scale(1.25);
}


.card-top {

    display: flex;

    align-items: center;

    justify-content: space-between;

    margin-bottom: 14px;
}


.card-icon {

    width: 46px;

    height: 46px;

    border-radius: 12px;

    display: flex;

    align-items: center;

    justify-content: center;

    background:
        #eaf6ea;

    color:
        #145214;

    font-size: 20px;

    transition: 0.3s;
}


.card:hover .card-icon {

    background:
        #145214;

    color: white;

    transform:
        rotate(5deg)
        scale(1.05);
}


.card h3 {

    font-size: 14px;

    color: #647064;

    font-weight: 600;

    margin-bottom: 7px;
}


.card-number {

    font-size: 34px;

    font-weight: bold;

    color: #145214;

    line-height: 1;
}


/* =========================================================
   DASHBOARD GRID
========================================================= */

.dashboard-grid {

    display: grid;

    grid-template-columns:
        minmax(0, 1.7fr)
        minmax(320px, 1fr);

    gap: 20px;

    margin-bottom: 25px;
}


/* =========================================================
   CHART BOX
========================================================= */

.chart-box {

    background: white;

    border-radius: 18px;

    padding: 22px;

    box-shadow:
        0 10px 25px
        rgba(20,82,20,0.08);

    min-height: 390px;

    animation:
        fadeIn 0.6s ease;

    transition:
        transform 0.25s ease,
        box-shadow 0.25s ease;
}


.chart-box:hover {

    transform:
        translateY(-3px);

    box-shadow:
        0 15px 30px
        rgba(20,82,20,0.12);
}

.tracking-map-panel {
    grid-column: 1 / -1;
    min-height: 0;
}

.tracking-map {
    height: 480px;
    width: 100%;
    border-radius: 12px;
    background: #eef4ee;
    z-index: 0;
}

.tracking-map-toolbar {
    display: flex;
    align-items: center;
    gap: 12px;
}

.tracking-map-status {
    color: #647064;
    font-size: 12px;
    text-align: right;
}

.tracking-map-status.is-error {
    color: #b42318;
}

.tracking-refresh-button {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    border: 0;
    border-radius: 9px;
    padding: 9px 12px;
    color: #fff;
    background: #145214;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
    transition: background .2s ease, transform .2s ease;
}

.tracking-refresh-button:hover {
    background: #1f7a1f;
    transform: translateY(-1px);
}

.tracking-refresh-button:disabled {
    cursor: wait;
    opacity: .7;
    transform: none;
}

.tracking-legend {
    display: flex;
    flex-wrap: wrap;
    gap: 16px;
    margin-top: 12px;
    color: #647064;
    font-size: 12px;
}

.tracking-legend-item {
    display: inline-flex;
    align-items: center;
    gap: 7px;
}

.tracking-legend-dot {
    width: 11px;
    height: 11px;
    border-radius: 50%;
}

.tracking-legend-dot.on-site,
.tracking-marker.student.on-site {
    background: #16803c;
}

.tracking-legend-dot.nearby,
.tracking-marker.student.nearby {
    background: #eab308;
}

.tracking-legend-dot.far,
.tracking-marker.student.far {
    background: #dc2626;
}

.tracking-legend-dot.unavailable,
.tracking-marker.student.unavailable {
    background: #64748b;
}

.tracking-legend-dot.company {
    background: #16803c;
}

.tracking-marker {
    display: block;
    width: 14px;
    height: 14px;
    border: 2px solid #fff;
    border-radius: 50%;
    box-shadow: 0 2px 8px rgba(0, 0, 0, .35);
}

.tracking-marker.company {
    background: #16803c;
}

.tracking-students-panel {
    min-height: 0;
    margin-bottom: 25px;
}

.student-list-header {
    display: flex;
    flex-direction: column;
    align-items: stretch;
    gap: 14px;
    margin-bottom: 18px;
}

.student-list-tools {
    display: grid;
    grid-template-columns: minmax(180px, 1fr) repeat(5, minmax(105px, 140px)) auto;
    align-items: center;
    width: 100%;
    min-width: 0;
    gap: 8px;
}

.student-list-heading p {
    margin-top: 5px;
    color: #8a938a;
    font-size: 12px;
}

.student-search-form {
    display: flex;
    width: 100%;
    min-width: 0;
    gap: 8px;
}

.student-search-form input {
    min-width: 0;
    flex: 1;
    height: 40px;
    padding: 0 12px;
    border: 1px solid #d5e2d5;
    border-radius: 9px;
    outline: none;
    color: #263326;
    background: #fbfdfb;
}

.student-search-form input:focus {
    border-color: #1f7a1f;
    box-shadow: 0 0 0 3px rgba(31, 122, 31, .12);
}

.student-search-button {
    width: 42px;
    height: 40px;
    border: 0;
    border-radius: 9px;
    color: #fff;
    background: #145214;
    cursor: pointer;
    transition: background .2s ease, transform .2s ease;
}

.student-search-button:hover {
    background: #1f7a1f;
    transform: translateY(-1px);
}

.student-list-filter {
    width: 100%;
    min-width: 0;
    height: 40px;
    padding: 0 30px 0 10px;
    border: 1px solid #d5e2d5;
    border-radius: 9px;
    color: #263326;
    background: #fbfdfb;
    font: inherit;
    font-size: 12px;
}

.student-list-filter:focus-visible {
    outline: 2px solid rgba(31, 122, 31, .3);
    outline-offset: 1px;
}

.tracking-view-toggle {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    min-height: 40px;
    padding: 0 12px;
    border: 1px solid #cfe1cf;
    border-radius: 9px;
    color: #145214;
    background: #eaf6ea;
    font: inherit;
    font-size: 12px;
    font-weight: 700;
    white-space: nowrap;
    cursor: pointer;
    transition: background .2s ease, transform .2s ease;
}

.tracking-view-toggle:hover {
    background: #d7eed7;
    transform: translateY(-1px);
}

.tracking-view-toggle.is-active {
    border-color: #145214;
    color: #fff;
    background: #145214;
}

.tracking-view-toggle.is-active:hover {
    background: #1f7a1f;
}

.company-table {
    min-width: 650px;
}

.company-assigned-button {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    min-height: 34px;
    padding: 0 11px;
    border: 0;
    border-radius: 8px;
    color: #145214;
    background: #eaf6ea;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
}

.company-assigned-button:hover {
    background: #d7eed7;
}

.company-assigned-button[aria-expanded="true"] {
    color: #fff;
    background: #145214;
}

.company-assigned-button .fa-chevron-down {
    transition: transform .2s ease;
}

.company-assigned-button[aria-expanded="true"] .fa-chevron-down {
    transform: rotate(180deg);
}

.company-assigned-row td {
    padding: 0;
    background: #f7fbf7;
}

.company-assigned-panel {
    padding: 14px 18px;
}

.company-assigned-student {
    padding: 10px 0;
    border-bottom: 1px solid #e5eee5;
    color: #596459;
    font-size: 13px;
}

.company-assigned-student:last-child {
    border-bottom: 0;
}

.company-assigned-student strong {
    color: #145214;
}

.student-list-summary {
    margin: 0 0 10px;
    color: #778077;
    font-size: 12px;
}

.student-table-wrap {
    overflow-x: auto;
    border: 1px solid #e3ece3;
    border-radius: 12px;
}

.student-table {
    width: 100%;
    min-width: 850px;
    border-collapse: collapse;
    text-align: left;
}

.student-table th,
.student-table td {
    padding: 13px 15px;
    border-bottom: 1px solid #edf2ed;
    vertical-align: middle;
}

.student-table th {
    color: #647064;
    background: #f6faf6;
    font-size: 11px;
    letter-spacing: .04em;
    text-transform: uppercase;
}

.student-table td {
    color: #344034;
    font-size: 13px;
}

.student-table tbody tr:last-child td {
    border-bottom: 0;
}

.student-table tbody tr:hover {
    background: #f8fcf8;
}

.student-name {
    color: #1f3a1f;
    font-weight: 700;
}

.student-secondary {
    display: block;
    margin-top: 4px;
    color: #7a857a;
    font-size: 11px;
}

.student-status-cell,
.student-action-cell {
    text-align: right;
    white-space: nowrap;
}

.student-tracking-status {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 6px 9px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 700;
}

.student-tracking-status::before {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    content: "";
}

.student-tracking-status.is-active {
    color: #166534;
    background: #e9f8ee;
}

.student-tracking-status.is-active::before {
    background: #16a34a;
}

.student-tracking-status.is-inactive {
    color: #687168;
    background: #f0f2f0;
}

.student-tracking-status.is-inactive::before {
    background: #9aa39a;
}

.student-list-actions {
    display: inline-flex;
    justify-content: flex-end;
    gap: 7px;
}

.student-list-action {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    min-height: 34px;
    padding: 0 10px;
    border: 1px solid transparent;
    border-radius: 8px;
    font-size: 11px;
    font-weight: 700;
    cursor: pointer;
    transition: background .2s ease, transform .2s ease;
}

.student-list-action:hover:not(:disabled) {
    transform: translateY(-1px);
}

.student-list-action.track {
    color: #145214;
    background: #eaf6ea;
}

.student-list-action.track:hover:not(:disabled) {
    background: #d7eed7;
}

.student-list-action.history {
    color: #315275;
    background: #edf4fb;
}

.student-list-action.history:hover:not(:disabled) {
    background: #dceaf8;
}

.student-list-action:disabled {
    cursor: not-allowed;
    opacity: .5;
}

.student-list-empty {
    padding: 28px !important;
    color: #778077 !important;
    text-align: center;
}

.tracking-history-backdrop {
    position: fixed;
    inset: 0;
    z-index: 2000;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 18px;
    background: rgba(15, 23, 15, .55);
}

.tracking-history-backdrop.is-open {
    display: flex;
}

.tracking-history-dialog {
    width: min(620px, 100%);
    max-height: min(82vh, 760px);
    overflow: hidden;
    border-radius: 16px;
    background: #fff;
    box-shadow: 0 20px 60px rgba(0, 0, 0, .22);
}

.tracking-history-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 18px 20px;
    border-bottom: 1px solid #e8eee8;
}

.tracking-history-header h3 {
    color: #145214;
    font-size: 17px;
}

.tracking-history-header p {
    margin-top: 4px;
    color: #778077;
    font-size: 12px;
}

.tracking-history-close {
    width: 36px;
    height: 36px;
    border: 0;
    border-radius: 9px;
    color: #536053;
    background: #f1f5f1;
    cursor: pointer;
}

.tracking-history-list {
    max-height: calc(min(82vh, 760px) - 78px);
    overflow-y: auto;
    padding: 14px 20px 20px;
}

.tracking-history-item {
    padding: 12px 0;
    border-bottom: 1px solid #edf2ed;
    color: #596459;
    font-size: 12px;
    line-height: 1.65;
}

.tracking-history-item:last-child {
    border-bottom: 0;
}

.tracking-history-item strong {
    color: #145214;
}

.tracking-history-empty {
    padding: 28px 12px;
    color: #778077;
    text-align: center;
    font-size: 13px;
}

.chart-header {

    display: flex;

    align-items: center;

    justify-content: space-between;

    margin-bottom: 18px;
}


.chart-title {

    display: flex;

    align-items: center;

    gap: 10px;
}


.chart-title-icon {

    width: 38px;

    height: 38px;

    border-radius: 10px;

    background:
        #eaf6ea;

    color:
        #145214;

    display: flex;

    align-items: center;

    justify-content: center;
}


.chart-title h3 {

    color:
        #145214;

    font-size: 17px;
}


.chart-title p {

    color:
        #8a938a;

    font-size: 12px;

    margin-top: 3px;
}


/* =========================================================
   QUICK INFO
========================================================= */

.info-panel {

    background: white;

    border-radius: 18px;

    padding: 22px;

    box-shadow:
        0 10px 25px
        rgba(20,82,20,0.08);

    animation:
        fadeIn 0.7s ease;
}


.info-panel h3 {

    color:
        #145214;

    font-size:
        17px;

    margin-bottom:
        8px;
}


.info-panel p {

    color:
        #707870;

    font-size:
        13px;

    line-height:
        1.6;
}


/* =========================================================
   ANIMATION
========================================================= */

@keyframes fadeIn {

    from {

        opacity: 0;

        transform:
            translateY(20px);
    }

    to {

        opacity: 1;

        transform:
            translateY(0);
    }
}


/* =========================================================
   RESPONSIVE
========================================================= */

@media(max-width: 1000px) {

    .student-list-tools {
        grid-template-columns: repeat(4, minmax(0, 1fr));
    }

    .student-search-form {
        grid-column: 1 / -1;
    }

    .cards {

        grid-template-columns:
            repeat(
                3,
                1fr
            );
    }

    .dashboard-grid {

        grid-template-columns:
            1fr;
    }
}


@media(max-width: 768px) {

    .sidebar {

        width: 200px;
    }

    .main {

        margin-left: 200px;

        padding: 15px;
    }

    .cards {

        grid-template-columns:
            1fr;
    }

    .header {

        padding: 17px;
    }

    .chart-box {

        min-height: 350px;
    }

    .tracking-map {
        height: 360px;
    }

    .tracking-map-toolbar {
        align-items: flex-end;
        flex-direction: column;
    }

    .tracking-map-status {
        text-align: right;
    }

    .student-list-header {
        flex-direction: column;
    }

    .student-list-actions {
        flex-direction: column;
    }
}


@media(max-width: 520px) {

    .student-list-tools {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .sidebar {

        width: 100%;

        height: auto;

        position: relative;
    }

    .main {

        margin-left: 0;

        padding: 12px;
    }

    .sidebar h2 {

        margin-bottom: 20px;
    }

    .header-left {

        align-items: flex-start;
    }

    .header h2 {

        font-size: 18px;
    }

    .card-number {

        font-size: 30px;
    }
}

</style>

</head>


<body>


<!-- =========================================================
     SIDEBAR
     YOUR SIDEBAR - NOT CHANGED
========================================================= -->

<?php include __DIR__ . '/superadmin_sidebar.php'; ?>


<!-- =========================================================
     MAIN CONTENT
========================================================= -->

<div class="main">


    <!-- =====================================================
         HEADER
    ===================================================== -->

    <div class="header">

        <div class="header-left">

            <div class="header-icon">

                <i class="fa-solid fa-chart-line"></i>

            </div>

            <div>

                <h2>
                    Director/OJT Head Dashboard
                </h2>

                <p>
                    OJTRACK system overview and monitoring
                </p>

            </div>

        </div>

    </div>


    <!-- =====================================================
         STAT CARDS
    ===================================================== -->

    <div class="cards">


        <!-- TOTAL INTERN STUDENTS -->

        <div class="card">

            <div class="card-top">

                <div>

                    <h3>
                        Total Intern Student
                    </h3>

                    <div class="card-number">
                        <?= number_format($totalStudents) ?>
                    </div>

                </div>

                <div class="card-icon">

                    <i class="fa-solid fa-user-graduate"></i>

                </div>

            </div>

        </div>


        <!-- ACTIVE TRACKING -->

        <div class="card">

            <div class="card-top">

                <div>

                    <h3>
                        Active Students
                    </h3>

                    <div class="card-number" id="activeTrackingCount" aria-live="polite">
                        ...
                    </div>

                </div>

                <div class="card-icon">

                    <i class="fa-solid fa-location-dot"></i>

                </div>

            </div>

        </div>


        <!-- INACTIVE TRACKING -->

        <div class="card">

            <div class="card-top">

                <div>

                    <h3>
                        Inactive Students
                    </h3>

                    <div class="card-number" id="inactiveTrackingCount" aria-live="polite">
                        ...
                    </div>

                </div>

                <div class="card-icon">

                    <i class="fa-solid fa-location-crosshairs"></i>

                </div>

            </div>

        </div>


    </div>


    <!-- =====================================================
         LIVE STUDENT GEOLOCATION
    ===================================================== -->

    <div class="dashboard-grid">

        <div class="chart-box tracking-map-panel">

            <div class="chart-header">

                <div class="chart-title">

                    <div class="chart-title-icon">

                        <i class="fa-solid fa-map-location-dot"></i>

                    </div>

                    <div>

                        <h3>
                            Live Student Geolocation
                        </h3>

                        <p>
                            Only students with active location permission are shown
                        </p>

                    </div>

                </div>

                <div class="tracking-map-toolbar">
                    <div class="tracking-map-status" id="trackingMapStatus" role="status" aria-live="polite">
                        Loading permitted live locations...
                    </div>
                    <button class="tracking-refresh-button" id="refreshTrackingMap" type="button">
                        <i class="fa-solid fa-rotate"></i>
                        Refresh
                    </button>
                </div>

            </div>

            <div class="tracking-map" id="studentTrackingMap" aria-label="Map of students sharing their live location and their OJT companies"></div>
            <div class="tracking-legend" aria-label="Map legend">
                <span class="tracking-legend-item">
                    <span class="tracking-legend-dot on-site"></span>
                    At company (within 50 m)
                </span>
                <span class="tracking-legend-item">
                    <span class="tracking-legend-dot nearby"></span>
                    Near company (over 50 m to 500 m)
                </span>
                <span class="tracking-legend-item">
                    <span class="tracking-legend-dot far"></span>
                    Far from company (over 500 m)
                </span>
                <span class="tracking-legend-item">
                    <span class="tracking-legend-dot unavailable"></span>
                    Distance unavailable
                </span>
                <span class="tracking-legend-item">
                    <span class="tracking-legend-dot company"></span>
                    OJT company
                </span>
            </div>

        </div>


    </div>

    <section class="chart-box tracking-students-panel" aria-labelledby="studentListTitle">
        <div class="student-list-header">
            <div class="student-list-heading">
                <div class="chart-title">
                    <div class="chart-title-icon">
                        <i class="fa-solid fa-users"></i>
                    </div>
                    <div>
                        <h3 id="studentListTitle">Student Tracking List</h3>
                        <p id="studentListDescription">Search students, view their tracking status, and open their location history.</p>
                    </div>
                </div>
            </div>

            <div class="student-list-tools">
                <form class="student-search-form" id="studentSearchForm" role="search">
                    <input
                        id="studentSearchInput"
                        type="search"
                        placeholder="Search name, ID, department, program, major, section, or company..."
                        aria-label="Search students or companies by name, ID, department, program, major, section, or company"
                    >
                    <button class="student-search-button" type="submit" aria-label="Search students" title="Search students">
                        <i class="fa-solid fa-magnifying-glass"></i>
                    </button>
                </form>
                <select class="student-list-filter" id="studentDepartmentFilter" aria-label="Filter by department">
                    <option value="">All departments</option>
                </select>
                <select class="student-list-filter" id="studentProgramFilter" aria-label="Filter by program">
                    <option value="">All programs</option>
                </select>
                <select class="student-list-filter" id="studentMajorFilter" aria-label="Filter by major">
                    <option value="">All majors</option>
                </select>
                <select class="student-list-filter" id="studentSectionFilter" aria-label="Filter by section">
                    <option value="">All sections</option>
                </select>
                <select class="student-list-filter" id="studentSortFilter" aria-label="Sort students">
                    <option value="">Sort: Default</option>
                    <option value="name-asc">Name: A to Z</option>
                    <option value="name-desc">Name: Z to A</option>
                    <option value="program">Program: A to Z</option>
                    <option value="major">Major: A to Z</option>
                    <option value="section">Section: A to Z</option>
                    <option value="company">Company: A to Z</option>
                </select>
                <button class="tracking-view-toggle" id="trackingViewToggle" type="button" aria-pressed="false">
                    <i class="fa-solid fa-building"></i>
                    Company tracking
                </button>
            </div>
        </div>

        <p class="student-list-summary" id="studentListSummary" role="status" aria-live="polite">
            Loading student list...
        </p>

        <div class="student-table-wrap" id="studentTrackingTableView">
            <table class="student-table">
                <thead>
                    <tr>
                        <th scope="col">Student</th>
                        <th scope="col">OJT Company</th>
                        <th scope="col">Section</th>
                        <th scope="col" class="student-status-cell">Status</th>
                        <th scope="col" class="student-action-cell">Actions</th>
                    </tr>
                </thead>
                <tbody id="studentListBody">
                    <tr>
                        <td class="student-list-empty" colspan="5">Loading student list...</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div class="student-table-wrap" id="companyTrackingTableView" hidden>
            <table class="student-table company-table">
                <thead>
                    <tr>
                        <th scope="col">Company</th>
                        <th scope="col">Longitude</th>
                        <th scope="col">Latitude</th>
                        <th scope="col">Students assigned</th>
                    </tr>
                </thead>
                <tbody id="companyListBody">
                    <tr>
                        <td class="student-list-empty" colspan="4">Loading company list...</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <div class="tracking-history-backdrop" id="trackingHistoryModal" aria-hidden="true">
        <section class="tracking-history-dialog" role="dialog" aria-modal="true" aria-labelledby="trackingHistoryTitle">
            <header class="tracking-history-header">
                <div>
                    <h3 id="trackingHistoryTitle">Location History</h3>
                    <p id="trackingHistoryStudent"></p>
                </div>
                <button class="tracking-history-close" type="button" data-close-history aria-label="Close location history">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </header>
            <div class="tracking-history-list" id="trackingHistoryList" aria-live="polite"></div>
        </section>
    </div>

    <!-- =====================================================
         INFORMATION PANEL
    ===================================================== -->

    <div class="info-panel">

        <h3>
            OJTRACK Internship Overview
        </h3>

        <p>
            Active students have granted location permission and have live tracking enabled.
            Inactive students are not currently being tracked. The map refreshes automatically
            and shows permitted locations when coordinates are available.
        </p>

    </div>


</div>


<!-- LIVE GEOLOCATION MAP -->
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
const totalDashboardStudents = <?= (int)$totalStudents ?>;
const initialDashboardCompanies = <?= json_encode(
    $dashboardCompanies,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
) ?: '[]' ?>;
const dashboardCompanyLoadError = <?= $dashboardCompanyLoadError ? 'true' : 'false' ?>;
const trackingMap = L.map('studentTrackingMap', { scrollWheelZoom: true })
    .setView([14.5995, 120.9842], 6);
const trackingLayers = L.layerGroup().addTo(trackingMap);
const activeCountElement = document.getElementById('activeTrackingCount');
const inactiveCountElement = document.getElementById('inactiveTrackingCount');
const trackingStatusElement = document.getElementById('trackingMapStatus');
const refreshButton = document.getElementById('refreshTrackingMap');
const studentListBody = document.getElementById('studentListBody');
const studentListSummary = document.getElementById('studentListSummary');
const studentSearchForm = document.getElementById('studentSearchForm');
const studentSearchInput = document.getElementById('studentSearchInput');
const studentDepartmentFilter = document.getElementById('studentDepartmentFilter');
const studentProgramFilter = document.getElementById('studentProgramFilter');
const studentMajorFilter = document.getElementById('studentMajorFilter');
const studentSectionFilter = document.getElementById('studentSectionFilter');
const studentSortFilter = document.getElementById('studentSortFilter');
const trackingViewToggle = document.getElementById('trackingViewToggle');
const studentTrackingTableView = document.getElementById('studentTrackingTableView');
const companyTrackingTableView = document.getElementById('companyTrackingTableView');
const companyListBody = document.getElementById('companyListBody');
const trackingHistoryModal = document.getElementById('trackingHistoryModal');
const trackingHistoryStudent = document.getElementById('trackingHistoryStudent');
const trackingHistoryList = document.getElementById('trackingHistoryList');
let trackingRefreshInProgress = false;
let dashboardStudents = [];
let dashboardCompanies = Array.isArray(initialDashboardCompanies)
    ? initialDashboardCompanies
    : [];
let trackingView = 'students';
let expandedCompanyKey = '';
let studentMarkers = new Map();
let trackingMapHasFitted = false;

L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '&copy; OpenStreetMap contributors',
    maxZoom: 19
}).addTo(trackingMap);

function escapeTrackingHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function readTrackingCoordinate(row, latitudeKey, longitudeKey) {
    const latitudeValue = row[latitudeKey];
    const longitudeValue = row[longitudeKey];
    if (latitudeValue === null || latitudeValue === undefined || latitudeValue === '' ||
        longitudeValue === null || longitudeValue === undefined || longitudeValue === '') {
        return null;
    }

    const latitude = Number(latitudeValue);
    const longitude = Number(longitudeValue);
    if (!Number.isFinite(latitude) || !Number.isFinite(longitude) ||
        latitude < -90 || latitude > 90 || longitude < -180 || longitude > 180) {
        return null;
    }

    return { latitude, longitude };
}

function trackingIcon(type, status = '') {
    const statusClass = status ? ` ${status}` : '';
    return L.divIcon({
        className: '',
        html: `<span class="tracking-marker ${type}${statusClass}"></span>`,
        iconSize: [18, 18],
        iconAnchor: [9, 9]
    });
}

function trackingDistanceMeters(first, second) {
    const radians = degrees => degrees * Math.PI / 180;
    const latitudeDelta = radians(second.latitude - first.latitude);
    const longitudeDelta = radians(second.longitude - first.longitude);
    const value = Math.sin(latitudeDelta / 2) ** 2 +
        Math.cos(radians(first.latitude)) *
        Math.cos(radians(second.latitude)) *
        Math.sin(longitudeDelta / 2) ** 2;
    return 6371000 * 2 * Math.atan2(
        Math.sqrt(value),
        Math.sqrt(Math.max(0, 1 - value))
    );
}

function getTrackingProximity(studentPosition, companyPosition, companyNotApproved) {
    if (!studentPosition || !companyPosition || companyNotApproved) {
        return { status: 'unavailable', label: 'Distance unavailable', distance: null, color: '#64748b' };
    }

    const distance = trackingDistanceMeters(studentPosition, companyPosition);
    if (distance <= 50) {
        return { status: 'on-site', label: 'At company', distance, color: '#16803c' };
    }
    if (distance <= 500) {
        return { status: 'nearby', label: 'Near company', distance, color: '#eab308' };
    }
    return { status: 'far', label: 'Far from company', distance, color: '#dc2626' };
}

function getStudentKey(student) {
    return String(
        student.mongo_id ||
        student.id ||
        student.student_id ||
        student.studentId ||
        ''
    );
}

function isStudentTrackingActive(student) {
    return student.location_permission === true &&
        student.tracking_active === true;
}

function studentFilterValue(student, field) {
    if (
        field === 'company_name' &&
        (student.company_rejected === true || student.company_pending === true)
    ) {
        return 'No company assigned';
    }
    return String(student[field] || '').trim();
}

const studentDepartmentOptions = ['COA', 'COE', 'CCST', 'CAS', 'CTED', 'CTHM', 'CBAM'];
const studentDepartmentAliases = {
    COA: ['COA'],
    COE: ['COE', 'CCSE'],
    CCST: ['CCST'],
    CAS: ['CAS'],
    CTED: ['CTED'],
    CTHM: ['CTHM', 'HM'],
    CBAM: ['CBAM', 'BA']
};

function matchesStudentDepartment(student, selectedDepartment) {
    if (!selectedDepartment) return true;
    const aliases = studentDepartmentAliases[selectedDepartment] || [selectedDepartment];
    return aliases.includes(studentFilterValue(student, 'department').toUpperCase());
}

function matchesCompanyDepartment(value, selectedDepartment) {
    if (!selectedDepartment) return true;
    const aliases = studentDepartmentAliases[selectedDepartment] || [selectedDepartment];
    return aliases.includes(String(value || '').trim().toUpperCase());
}

function setStudentFilterOptions(select, values, placeholder) {
    const previousValue = select.value;
    select.textContent = '';

    const allOption = document.createElement('option');
    allOption.value = '';
    allOption.textContent = placeholder;
    select.appendChild(allOption);

    values.forEach(value => {
        const option = document.createElement('option');
        option.value = value;
        option.textContent = value;
        select.appendChild(option);
    });

    select.value = values.includes(previousValue) ? previousValue : '';
}

function updateStudentFilters() {
    setStudentFilterOptions(
        studentDepartmentFilter,
        studentDepartmentOptions,
        'All departments'
    );

    const selectedDepartment = studentDepartmentFilter.value;
    const departmentStudents = dashboardStudents.filter(student =>
        matchesStudentDepartment(student, selectedDepartment)
    );
    const programs = [...new Set(
        departmentStudents.map(student => studentFilterValue(student, 'academic_program')).filter(Boolean)
    )].sort((a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' }));
    setStudentFilterOptions(studentProgramFilter, programs, 'All programs');

    const selectedProgram = studentProgramFilter.value;
    const majorStudents = departmentStudents.filter(student =>
        !selectedProgram || studentFilterValue(student, 'academic_program') === selectedProgram
    );
    const majors = [...new Set(
        majorStudents.map(student => studentFilterValue(student, 'major')).filter(Boolean)
    )].sort((a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' }));
    setStudentFilterOptions(studentMajorFilter, majors, 'All majors');

    const selectedMajor = studentMajorFilter.value;
    const sectionStudents = majorStudents.filter(student =>
        !selectedMajor || studentFilterValue(student, 'major') === selectedMajor
    );
    const sections = [...new Set(
        sectionStudents.map(student => studentFilterValue(student, 'section')).filter(Boolean)
    )].sort((a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' }));
    setStudentFilterOptions(studentSectionFilter, sections, 'All sections');
}

function companyKey(value) {
    return String(value || '').trim().toLocaleLowerCase();
}

function getAssignedStudentKey(student) {
    return String(
        student.student_id ||
        student.studentId ||
        student.id_number ||
        getStudentKey(student)
    ).trim().toLowerCase();
}

function getCompaniesWithAssignments() {
    const companyMap = new Map();
    dashboardCompanies.forEach(company => {
        const key = companyKey(company.name);
        if (key) {
            const assignedStudents = Array.isArray(company.assigned_students)
                ? company.assigned_students
                : [];
            companyMap.set(key, {
                ...company,
                assignedStudents,
                assignedStudentKeys: new Set(assignedStudents.map(getAssignedStudentKey))
            });
        }
    });

    dashboardStudents.forEach(student => {
        if (student.company_rejected === true || student.company_pending === true) return;

        const name = studentFilterValue(student, 'company_name');
        const key = companyKey(name);
        if (!key) return;

        if (!companyMap.has(key)) {
            companyMap.set(key, {
                name,
                department: studentFilterValue(student, 'department'),
                latitude: null,
                longitude: null,
                assignedStudents: [],
                assignedStudentKeys: new Set()
            });
        }

        const company = companyMap.get(key);
        if (!company.department) {
            company.department = studentFilterValue(student, 'department');
        }
        if (company.latitude === null || company.longitude === null) {
            const coordinates = readTrackingCoordinate(student, 'company_lat', 'company_lng');
            if (coordinates) {
                company.latitude = coordinates.latitude;
                company.longitude = coordinates.longitude;
            }
        }
        const studentKey = getAssignedStudentKey(student);
        if (!company.assignedStudentKeys.has(studentKey)) {
            company.assignedStudents.push(student);
            company.assignedStudentKeys.add(studentKey);
        }
    });

    return [...companyMap.values()].filter(company =>
        company.assignedStudents.length > 0
    );
}

function renderCompanyList() {
    const query = studentSearchInput.value.trim().toLowerCase();
    const selectedDepartment = studentDepartmentFilter.value;
    const selectedProgram = studentProgramFilter.value;
    const selectedMajor = studentMajorFilter.value;
    const selectedSection = studentSectionFilter.value;
    const allCompanies = getCompaniesWithAssignments();
    const companies = allCompanies.filter(company => {
        const matchingStudents = company.assignedStudents.filter(student =>
            (!selectedProgram || studentFilterValue(student, 'academic_program') === selectedProgram) &&
            (!selectedMajor || studentFilterValue(student, 'major') === selectedMajor) &&
            (!selectedSection || studentFilterValue(student, 'section') === selectedSection) &&
            matchesStudentDepartment(student, selectedDepartment)
        );
        const departmentMatches = matchesCompanyDepartment(company.department, selectedDepartment) ||
            matchingStudents.length > 0;
        const searchValues = [
            company.name,
            company.department,
            ...company.assignedStudents.flatMap(student => [
                student.name,
                student.student_id,
                student.studentId,
                student.id_number
            ])
        ];
        const hasMatchingStudentFilters =
            (!selectedProgram && !selectedMajor && !selectedSection) || matchingStudents.length > 0;
        return departmentMatches && hasMatchingStudentFilters && (!query || searchValues.some(value =>
            String(value || '').toLowerCase().includes(query)
        ));
    });
    const companySortDirection = studentSortFilter.value === 'name-desc' ? -1 : 1;
    if (['company', 'name-asc', 'name-desc'].includes(studentSortFilter.value)) {
        companies.sort((left, right) =>
            companySortDirection * String(left.name || '').localeCompare(
                String(right.name || ''),
                undefined,
                { numeric: true, sensitivity: 'base' }
            )
        );
    }

    studentListSummary.textContent = dashboardCompanyLoadError
        ? `Showing ${companies.length} of ${allCompanies.length} companies. Company records could not be fully loaded.`
        : `Showing ${companies.length} of ${allCompanies.length} companies`;
    if (companies.length === 0) {
        const emptyMessage = dashboardCompanyLoadError && allCompanies.length === 0
            ? 'Unable to load selected company records.'
            : query || selectedDepartment || selectedProgram || selectedMajor || selectedSection
                ? 'No matching companies found.'
                : 'No students have selected a company yet.';
        companyListBody.innerHTML =
            `<tr><td class="student-list-empty" colspan="4">${emptyMessage}</td></tr>`;
        return;
    }

    companyListBody.innerHTML = companies.map(company => {
        const key = companyKey(company.name);
        const companyName = escapeTrackingHtml(company.name || 'Unnamed Company');
        const longitude = company.longitude !== null && company.longitude !== '' &&
            Number.isFinite(Number(company.longitude))
            ? Number(company.longitude).toFixed(6)
            : 'N/A';
        const latitude = company.latitude !== null && company.latitude !== '' &&
            Number.isFinite(Number(company.latitude))
            ? Number(company.latitude).toFixed(6)
            : 'N/A';
        const expanded = key === expandedCompanyKey;
        const assignedStudents = company.assignedStudents
            .slice()
            .sort((left, right) =>
                String(left.name || '').localeCompare(
                    String(right.name || ''),
                    undefined,
                    { sensitivity: 'base' }
                )
            );
        const assignedStudentRows = assignedStudents.length
            ? assignedStudents.map(student => {
                const studentName = escapeTrackingHtml(student.name || 'Unnamed Student');
                const studentId = escapeTrackingHtml(
                    student.student_id || student.studentId || student.id_number || 'No student ID'
                );
                const details = escapeTrackingHtml(
                    [student.department, student.academic_program, student.section]
                        .filter(Boolean)
                        .join(' | ') || 'Department not listed'
                );
                return `
                    <div class="company-assigned-student">
                        <strong>${studentName}</strong>
                        <span class="student-secondary">${studentId} | ${details}</span>
                    </div>
                `;
            }).join('')
            : '<div class="student-list-empty">No students are assigned to this company.</div>';
        return `
            <tr>
                <td><span class="student-name">${companyName}</span></td>
                <td>${longitude}</td>
                <td>${latitude}</td>
                <td>
                    <button
                        class="company-assigned-button"
                        type="button"
                        data-company-name="${companyName}"
                        aria-expanded="${expanded ? 'true' : 'false'}"
                    >
                        <i class="fa-solid fa-user-graduate"></i>
                        ${company.assignedStudents.length} students
                        <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                    </button>
                </td>
            </tr>
            ${expanded ? `
                <tr class="company-assigned-row">
                    <td colspan="4">
                        <div class="company-assigned-panel">${assignedStudentRows}</div>
                    </td>
                </tr>
            ` : ''}
        `;
    }).join('');
}

function renderCurrentTrackingList() {
    if (trackingView === 'companies') {
        renderCompanyList();
    } else {
        renderStudentList();
    }
}

function renderStudentList() {
    const query = studentSearchInput.value.trim().toLowerCase();
    const selectedDepartment = studentDepartmentFilter.value;
    const selectedProgram = studentProgramFilter.value;
    const selectedMajor = studentMajorFilter.value;
    const selectedSection = studentSectionFilter.value;
    const filteredStudents = dashboardStudents.filter(student => {
        const searchableValues = [
            student.name,
            student.student_id,
            student.studentId,
            student.id_number,
            student.department,
            student.academic_program,
            student.major,
            student.section,
            studentFilterValue(student, 'company_name'),
            isStudentTrackingActive(student) ? 'active' : 'inactive'
        ];
        return (!query || searchableValues.some(value =>
            String(value || '').toLowerCase().includes(query)
        ))
            && matchesStudentDepartment(student, selectedDepartment)
            && (!selectedProgram || studentFilterValue(student, 'academic_program') === selectedProgram)
            && (!selectedMajor || studentFilterValue(student, 'major') === selectedMajor)
            && (!selectedSection || studentFilterValue(student, 'section') === selectedSection);
    });
    const sortOptions = {
        'name-asc': { field: 'name', direction: 1 },
        'name-desc': { field: 'name', direction: -1 },
        program: { field: 'academic_program', direction: 1 },
        major: { field: 'major', direction: 1 },
        section: { field: 'section', direction: 1 },
        company: { field: 'company_name', direction: 1 }
    };
    const sortOption = sortOptions[studentSortFilter.value];
    if (sortOption) {
        filteredStudents.sort((left, right) =>
            sortOption.direction * studentFilterValue(left, sortOption.field).localeCompare(
                studentFilterValue(right, sortOption.field),
                undefined,
                { numeric: true, sensitivity: 'base' }
            )
        );
    }

    studentListSummary.textContent =
        `Showing ${filteredStudents.length} of ${dashboardStudents.length} students`;

    if (filteredStudents.length === 0) {
        studentListBody.innerHTML =
            '<tr><td class="student-list-empty" colspan="5">No matching students found.</td></tr>';
        return;
    }

    studentListBody.innerHTML = filteredStudents.map(student => {
        const key = getStudentKey(student);
        const active = isStudentTrackingActive(student);
        const hasCoordinates =
            readTrackingCoordinate(student, 'student_lat', 'student_lng') !== null;
        const canTrack = active && hasCoordinates;
        const studentName = escapeTrackingHtml(student.name || 'Unnamed Student');
        const studentNumber = escapeTrackingHtml(
            student.student_id || student.studentId || student.id_number || 'No student ID'
        );
        const company = escapeTrackingHtml(
            studentFilterValue(student, 'company_name') || 'No company assigned'
        );
        const program = escapeTrackingHtml(
            [student.department, student.academic_program, student.major]
                .filter(Boolean)
                .join(' | ') || 'Program not listed'
        );
        const section = escapeTrackingHtml(student.section || 'Not listed');

        return `
            <tr>
                <td>
                    <span class="student-name">${studentName}</span>
                    <span class="student-secondary">${studentNumber}</span>
                </td>
                <td>
                    ${company}
                    <span class="student-secondary">${program}</span>
                </td>
                <td>${section}</td>
                <td class="student-status-cell">
                    <span class="student-tracking-status ${active ? 'is-active' : 'is-inactive'}">
                        ${active ? 'Active' : 'Inactive'}
                    </span>
                </td>
                <td class="student-action-cell">
                    <span class="student-list-actions">
                        <button
                            class="student-list-action track"
                            type="button"
                            data-action="track"
                            data-student-key="${escapeTrackingHtml(key)}"
                            title="${canTrack ? 'Center the map on this student' : 'No permitted live location is available'}"
                            ${canTrack ? '' : 'disabled'}
                        >
                            <i class="fa-solid fa-location-crosshairs"></i>
                            Track
                        </button>
                        <button
                            class="student-list-action history"
                            type="button"
                            data-action="history"
                            data-student-key="${escapeTrackingHtml(key)}"
                            title="View this student's location history"
                        >
                            <i class="fa-solid fa-clock-rotate-left"></i>
                            History
                        </button>
                    </span>
                </td>
            </tr>
        `;
    }).join('');
}

function setTrackingView(mode) {
    trackingView = mode;
    const showingCompanies = mode === 'companies';
    studentTrackingTableView.hidden = showingCompanies;
    companyTrackingTableView.hidden = !showingCompanies;
    trackingViewToggle.setAttribute('aria-pressed', showingCompanies ? 'true' : 'false');
    trackingViewToggle.classList.toggle('is-active', showingCompanies);
    renderCurrentTrackingList();
}

async function showTrackingHistory(student) {
    const studentNumber =
        student.student_id || student.studentId || student.id_number || '';
    trackingHistoryStudent.textContent =
        `${student.name || 'Unnamed Student'}${studentNumber ? ` (${studentNumber})` : ''}`;
    trackingHistoryList.innerHTML =
        '<div class="tracking-history-empty"><i class="fa-solid fa-spinner fa-spin"></i><br><br>Loading location history...</div>';
    trackingHistoryModal.classList.add('is-open');
    trackingHistoryModal.setAttribute('aria-hidden', 'false');

    try {
        const mongoId = student.mongo_id || student.id || '';
        const historyIdentifier = mongoId
            ? { mongo_id: mongoId }
            : { student_id: student.student_id || student.studentId || student.id_number || '' };
        const params = new URLSearchParams(historyIdentifier);
        const response = await fetch(
            'admin/admin_intern_monitoring.php?api=history&' + params.toString(),
            {
                cache: 'no-store',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' }
            }
        );
        if (!response.ok) {
            throw new Error(`History service returned HTTP ${response.status}.`);
        }

        const payload = await response.json();
        if (!payload || payload.success !== true || !Array.isArray(payload.history)) {
            throw new Error(payload && payload.message
                ? payload.message
                : 'The history service returned an unexpected response.');
        }

        trackingHistoryList.innerHTML = payload.history.length
            ? payload.history.map((record, index) => {
                const latitude = record.latitude !== null &&
                    record.latitude !== undefined &&
                    Number.isFinite(Number(record.latitude))
                    ? Number(record.latitude).toFixed(6)
                    : 'N/A';
                const longitude = record.longitude !== null &&
                    record.longitude !== undefined &&
                    Number.isFinite(Number(record.longitude))
                    ? Number(record.longitude).toFixed(6)
                    : 'N/A';
                const accuracy = record.accuracy !== null &&
                    record.accuracy !== undefined &&
                    Number.isFinite(Number(record.accuracy))
                    ? `${Number(record.accuracy).toFixed(1)} m`
                    : 'N/A';
                const distance = record.distance_meters !== null &&
                    record.distance_meters !== undefined &&
                    Number.isFinite(Number(record.distance_meters))
                    ? `${Number(record.distance_meters).toFixed(1)} m`
                    : 'N/A';

                return `
                    <article class="tracking-history-item">
                        <strong>#${index + 1} - ${escapeTrackingHtml(record.timestamp || 'Time unavailable')}</strong><br>
                        Coordinates: ${latitude}, ${longitude}<br>
                        Accuracy: ${accuracy}<br>
                        Distance to company: ${distance} |
                        ${record.inside_company ? 'Inside' : 'Outside'} company geofence
                    </article>
                `;
            }).join('')
            : '<div class="tracking-history-empty">No tracking history found.</div>';
    } catch (error) {
        console.error('Unable to load student location history:', error);
        trackingHistoryList.innerHTML =
            `<div class="tracking-history-empty">${escapeTrackingHtml(error.message || 'Unable to load location history.')}</div>`;
    }
}

function closeTrackingHistory() {
    trackingHistoryModal.classList.remove('is-open');
    trackingHistoryModal.setAttribute('aria-hidden', 'true');
}

async function refreshTrackingLocations() {
    if (trackingRefreshInProgress) return;

    trackingRefreshInProgress = true;
    refreshButton.disabled = true;
    trackingStatusElement.classList.remove('is-error');
    trackingStatusElement.textContent = 'Refreshing permitted live locations...';

    try {
        const response = await fetch(
            'admin/admin_intern_monitoring.php?api=dashboard_students&_=' + Date.now(),
            {
                cache: 'no-store',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' }
            }
        );
        if (!response.ok) {
            throw new Error(`Location service returned HTTP ${response.status}.`);
        }

        const payload = await response.json();
        if (!payload || payload.success !== true || !Array.isArray(payload.students)) {
            throw new Error(payload && payload.message
                ? payload.message
                : 'The location service returned an unexpected response.');
        }

        const activeCount = Number(payload.active_tracking_total);
        if (!Number.isInteger(activeCount) || activeCount < 0 || activeCount > totalDashboardStudents) {
            throw new Error('The active tracking count is invalid.');
        }

        const trackedStudents = payload.students.filter(student =>
            student && student.location_permission === true && student.tracking_active === true
        );
        const mapPoints = [];
        const knownCompanies = new Set();
        studentMarkers = new Map();
        trackingLayers.clearLayers();

        trackedStudents.forEach(student => {
            const studentPosition = readTrackingCoordinate(student, 'student_lat', 'student_lng');
            const companyPosition = readTrackingCoordinate(student, 'company_lat', 'company_lng');
            if (!studentPosition) return;

            const studentName = escapeTrackingHtml(student.name || 'Student');
            const studentId = escapeTrackingHtml(
                student.student_id || student.studentId || student.id_number || 'Not available'
            );
            const companyNotApproved =
                student.company_rejected === true || student.company_pending === true;
            const companyName = escapeTrackingHtml(companyNotApproved
                ? 'No company assigned'
                : (student.company_name || 'OJT company not listed'));
            const lastUpdate = escapeTrackingHtml(student.last_location_update || 'Not available');
            const proximity = getTrackingProximity(
                studentPosition,
                companyPosition,
                companyNotApproved
            );
            const distanceText = proximity.distance === null
                ? 'Unavailable'
                : proximity.distance < 1000
                    ? `${Math.round(proximity.distance)} m`
                    : `${(proximity.distance / 1000).toFixed(2)} km`;

            const studentMarker = L.marker(
                [studentPosition.latitude, studentPosition.longitude],
                {
                    icon: trackingIcon('student', proximity.status),
                    title: `${student.name || 'Student'} - ${proximity.label}`
                }
            ).bindPopup(
                `<strong>${studentName}</strong><br>` +
                `Student ID: ${studentId}<br>` +
                `OJT company: ${companyName}<br>` +
                `Proximity: ${escapeTrackingHtml(proximity.label)}<br>` +
                `Distance: ${escapeTrackingHtml(distanceText)}<br>` +
                `Last update: ${lastUpdate}`
            );
            trackingLayers.addLayer(studentMarker);
            studentMarkers.set(getStudentKey(student), studentMarker);
            mapPoints.push([studentPosition.latitude, studentPosition.longitude]);

            if (companyPosition && !companyNotApproved) {
                const companyKey = `${companyName}|${companyPosition.latitude}|${companyPosition.longitude}`;
                if (!knownCompanies.has(companyKey)) {
                    knownCompanies.add(companyKey);
                    const companyMarker = L.marker(
                        [companyPosition.latitude, companyPosition.longitude],
                        { icon: trackingIcon('company') }
                    ).bindPopup(`<strong>OJT Company</strong><br>${companyName}`);
                    trackingLayers.addLayer(companyMarker);
                }

                const routeLine = L.polyline([
                    [companyPosition.latitude, companyPosition.longitude],
                    [studentPosition.latitude, studentPosition.longitude]
                ], {
                    color: proximity.color,
                    dashArray: '6 7',
                    opacity: 0.65,
                    weight: 2
                });
                trackingLayers.addLayer(routeLine);
                mapPoints.push([companyPosition.latitude, companyPosition.longitude]);
            }
        });

        activeCountElement.textContent = activeCount.toLocaleString();
        inactiveCountElement.textContent = Math.max(
            totalDashboardStudents - activeCount,
            0
        ).toLocaleString();
        dashboardStudents = payload.students;
        updateStudentFilters();
        renderCurrentTrackingList();

        if (mapPoints.length > 0 && !trackingMapHasFitted) {
            trackingMap.fitBounds(L.latLngBounds(mapPoints), {
                padding: [30, 30],
                maxZoom: 15
            });
            trackingMapHasFitted = true;
        }

        const mappedCount = trackedStudents.filter(student =>
            readTrackingCoordinate(student, 'student_lat', 'student_lng') !== null
        ).length;
        const waitingCount = Math.max(activeCount - mappedCount, 0);
        const refreshedAt = new Date().toLocaleTimeString();
        trackingStatusElement.textContent = mappedCount > 0
            ? `${mappedCount} location${mappedCount === 1 ? '' : 's'} mapped` +
              (waitingCount > 0 ? ` | ${waitingCount} waiting for coordinates` : '') +
              ` | Updated ${refreshedAt}`
            : activeCount > 0
                ? `${activeCount} active student${activeCount === 1 ? '' : 's'} waiting for coordinates`
                : `No students are actively sharing a location | Updated ${refreshedAt}`;
    } catch (error) {
        trackingLayers.clearLayers();
        studentMarkers.clear();
        dashboardStudents = [];
        updateStudentFilters();
        activeCountElement.textContent = 'N/A';
        inactiveCountElement.textContent = 'N/A';
        studentListBody.innerHTML = '<tr><td class="student-list-empty" colspan="5">Unable to load student data. Please try again.</td></tr>';
        renderCurrentTrackingList();
        console.error('Unable to refresh superadmin live locations:', error);
        trackingStatusElement.textContent = error instanceof Error
            ? `Unable to load locations: ${error.message}`
            : 'Unable to load current student locations. Please try again.';
        trackingStatusElement.classList.add('is-error');
    } finally {
        trackingRefreshInProgress = false;
        refreshButton.disabled = false;
    }
}

refreshButton.addEventListener('click', refreshTrackingLocations);
document.addEventListener('visibilitychange', () => {
    if (!document.hidden) refreshTrackingLocations();
});
studentSearchForm.addEventListener('submit', event => {
    event.preventDefault();
    renderCurrentTrackingList();
});
studentSearchInput.addEventListener('input', renderCurrentTrackingList);
studentDepartmentFilter.addEventListener('change', () => {
    studentProgramFilter.value = '';
    studentMajorFilter.value = '';
    studentSectionFilter.value = '';
    updateStudentFilters();
    renderCurrentTrackingList();
});
studentProgramFilter.addEventListener('change', () => {
    studentMajorFilter.value = '';
    studentSectionFilter.value = '';
    updateStudentFilters();
    renderCurrentTrackingList();
});
studentMajorFilter.addEventListener('change', () => {
    studentSectionFilter.value = '';
    updateStudentFilters();
    renderCurrentTrackingList();
});
studentSectionFilter.addEventListener('change', renderCurrentTrackingList);
studentSortFilter.addEventListener('change', renderCurrentTrackingList);
trackingViewToggle.addEventListener('click', () => {
    setTrackingView(trackingView === 'students' ? 'companies' : 'students');
});
studentListBody.addEventListener('click', event => {
    const button = event.target.closest('button[data-action]');
    if (!button) return;

    const student = dashboardStudents.find(
        row => getStudentKey(row) === button.dataset.studentKey
    );
    if (!student) return;

    if (button.dataset.action === 'history') {
        showTrackingHistory(student);
        return;
    }

    if (button.dataset.action === 'track') {
        const marker = studentMarkers.get(getStudentKey(student));
        if (!marker) return;

        trackingMap.setView(marker.getLatLng(), 17, { animate: true });
        marker.openPopup();
        document.getElementById('studentTrackingMap').scrollIntoView({
            behavior: 'smooth',
            block: 'center'
        });
        setTimeout(() => trackingMap.invalidateSize(), 250);
    }
});
companyListBody.addEventListener('click', event => {
    const button = event.target.closest('button[data-company-name]');
    if (!button) return;

    const key = companyKey(button.dataset.companyName);
    expandedCompanyKey = expandedCompanyKey === key ? '' : key;
    renderCompanyList();
});
trackingHistoryModal.addEventListener('click', event => {
    if (event.target === trackingHistoryModal ||
        event.target.closest('[data-close-history]')) {
        closeTrackingHistory();
    }
});
document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && trackingHistoryModal.classList.contains('is-open')) {
        closeTrackingHistory();
    }
});
setTimeout(() => trackingMap.invalidateSize(), 100);
refreshTrackingLocations();
setInterval(refreshTrackingLocations, 5000);
</script>

</body>

</html>