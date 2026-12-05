<?php

session_start();

include __DIR__ . "/../db_connect.php";

/* ============================================================
   ADMIN SESSION CHECK
============================================================ */

if (!isset($_SESSION['admin'])) {
    header("Location: ../main_login.php");
    exit();
}

require_once __DIR__ . '/../admin_access.php';
enforceSippCoordinatorPageAccess();

$adminStudentScope = currentAdminStudentScopeFilter();


/* ============================================================
   MONGODB COLLECTIONS
============================================================ */

try {

    $studentsColl   = getStudentsCollection();
    $companiesColl  = $conn->selectCollection('ojt_companies');
} catch (Throwable $e) {

    error_log("Dashboard MongoDB error: " . $e->getMessage());

    $studentsColl = null;
    $companiesColl = null;
}


/* ============================================================
   DEFAULT VALUES
============================================================ */

$totalStudents = 0;
$activeStudents = 0;
$inactiveStudents = 0;
$deployedOJT = 0;
$pendingOJT = 0;

$departmentCounts = [
    "COA"  => 0,
    "CCSE" => 0,
    "CCST" => 0,
    "CAS"  => 0,
    "CTED" => 0,
    "HM"   => 0,
    "BA"   => 0
];
$coordinatorDepartment = isCurrentSippCoordinator()
    ? currentSippCoordinatorDepartment()
    : '';
$coordinatorChartDepartment = [
    'COE' => 'CCSE',
    'CTHM' => 'HM',
    'CBAM' => 'BA'
][$coordinatorDepartment] ?? $coordinatorDepartment;

/* ============================================================
   DASHBOARD DATA
============================================================ */

try {

    if ($studentsColl !== null) {

        /* ----------------------------------------------------
           TOTAL STUDENTS
        ---------------------------------------------------- */

        $totalStudents = (int)$studentsColl->countDocuments($adminStudentScope);


        /* ----------------------------------------------------
           ACTIVE AND INACTIVE STUDENTS
        ---------------------------------------------------- */

        $activeStatusValues = ['Active', 'active', 'Deployed', 'deployed'];
        $activeStudents = (int)$studentsColl->countDocuments(combineAdminStudentFilter([
            '$or' => [
                ['status' => ['$in' => $activeStatusValues]],
                [
                    '$and' => [
                        ['$or' => [['status' => null], ['status' => ['$exists' => false]]]],
                        ['ojt_status' => ['$in' => $activeStatusValues]]
                    ]
                ]
            ]
        ]));
        $inactiveStudents = max(0, $totalStudents - $activeStudents);


        /* ----------------------------------------------------
           DEPLOYED
        ---------------------------------------------------- */

        $deployedOJT = (int)$studentsColl->countDocuments(combineAdminStudentFilter([
            'ojt_status' => 'Deployed'
        ]));


        /* ----------------------------------------------------
           PENDING

           Everything that is not Deployed is counted as
           pending for the dashboard.
        ---------------------------------------------------- */

        $pendingOJT = (int)$studentsColl->countDocuments(combineAdminStudentFilter([
            'ojt_status' => [
                '$ne' => 'Deployed'
            ]
        ]));


        /* ----------------------------------------------------
           DEPARTMENT COUNTS
        ---------------------------------------------------- */

        foreach ($departmentCounts as $department => $count) {
            if ($coordinatorDepartment !== '' && $department !== $coordinatorChartDepartment) {
                continue;
            }
            $departmentValues = $coordinatorDepartment !== ''
                ? sippCoordinatorDepartmentAliases($coordinatorDepartment)
                : [$department];
            $departmentCounts[$department] = (int)$studentsColl->countDocuments(
                combineAdminStudentFilter([
                    '$or' => [
                        ['department' => ['$in' => $departmentValues]],
                        ['dept' => ['$in' => $departmentValues]]
                    ]
                ])
            );
        }


    }

} catch (Throwable $e) {

    error_log(
        "Dashboard data error: " .
        $e->getMessage()
    );

}


/* ============================================================
   HELPER
============================================================ */

function e($value)
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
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

<title>OJTRACK SIPP Dashboard</title>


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

/* ============================================================
   GLOBAL
============================================================ */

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


body {

    min-height: 100vh;

    background:
        linear-gradient(
            135deg,
            #eef8ef,
            #f7fbf8,
            #edf7ef
        );

    color: #0f172a;

}


/* ============================================================
   MAIN
============================================================ */

.main {

    margin-left: 260px;

    width:
        calc(100% - 260px);

    padding: 25px 30px;

}


/* ============================================================
   HEADER
============================================================ */

.header {

    background: white;

    border-radius: 18px;

    padding: 22px 25px;

    margin-bottom: 22px;

    display: flex;

    justify-content: space-between;

    align-items: center;

    box-shadow:
        0 8px 25px
        rgba(
            20,
            82,
            20,
            0.08
        );

}


.header-left h1 {

    color: #145214;

    font-size: 25px;

    font-weight: 800;

    margin-bottom: 5px;

    transition: color .2s ease;

}

.header-left h1 i {

    display: inline-block;

    transition: transform .2s ease;

}

.header-left h1:hover {

    color: #1f7a1f;

}

.header-left h1:hover i {

    transform: translateY(-2px) rotate(-5deg);

}


.header-left p {

    color: #64748b;

    font-size: 14px;

}


.header-badge {

    display: flex;

    align-items: center;

    gap: 8px;

    background: #eaf7ea;

    color: #145214;

    padding: 10px 15px;

    border-radius: 30px;

    font-weight: 700;

    font-size: 13px;

}


.header-badge i {

    font-size: 14px;

}


/* ============================================================
   SUMMARY CARDS
============================================================ */

.summary-cards {

    display: grid;

    grid-template-columns:
        repeat(3, minmax(0, 1fr));

    gap: 20px;

    margin-bottom: 22px;

}


.summary-card {

    background: white;

    border-radius: 18px;

    padding: 24px;

    position: relative;

    overflow: hidden;

    box-shadow:
        0 8px 25px
        rgba(
            20,
            82,
            20,
            0.08
        );

    transition:
        transform .25s ease,
        box-shadow .25s ease;

}


.summary-card:hover {

    transform:
        translateY(-5px);

    box-shadow:
        0 15px 35px
        rgba(
            20,
            82,
            20,
            0.13
        );

}


.summary-card::before {

    content: "";

    position: absolute;

    top: 0;
    left: 0;

    width: 100%;

    height: 5px;

    background:
        linear-gradient(
            90deg,
            #145214,
            #39b54a
        );

}


.summary-card-content {

    display: flex;

    justify-content: space-between;

    align-items: center;

}


.summary-title {

    color: #64748b;

    font-size: 14px;

    font-weight: 700;

    margin-bottom: 9px;

}


.summary-number {

    color: #145214;

    font-size: 35px;

    font-weight: 900;

    line-height: 1;

}


.summary-subtitle {

    color: #94a3b8;

    font-size: 12px;

    margin-top: 9px;

}


.summary-icon {

    width: 58px;

    height: 58px;

    border-radius: 15px;

    display: flex;

    align-items: center;

    justify-content: center;

    background: #eaf7ea;

    color: #145214;

    font-size: 24px;

}


.document-progress {

    margin-top: 14px;

}


.progress-track {

    width: 100%;

    height: 8px;

    background: #edf2f7;

    border-radius: 20px;

    overflow: hidden;

}


.progress-fill {

    height: 100%;

    background:
        linear-gradient(
            90deg,
            #145214,
            #39b54a
        );

    border-radius: 20px;

    transition: width 1s ease;

}


/* ============================================================
   CHART SECTION
============================================================ */

.dashboard-grid {

    display: grid;

    grid-template-columns:
        1.5fr
        1fr;

    gap: 20px;

    margin-bottom: 22px;

}

.map-card {
    margin-bottom: 22px;
    padding: 22px;
    border: 1px solid #e3eee3;
    border-radius: 16px;
    background: #fff;
    box-shadow: 0 8px 25px rgba(20,82,20,.08);
}

.map-header,.map-title,.map-toolbar,.map-footer,.map-status {
    display: flex;
    align-items: center;
}

.map-header {
    justify-content: space-between;
    gap: 18px;
    margin-bottom: 18px;
}

.map-title { gap: 12px; }
.map-title-icon {
    display: grid;
    place-items: center;
    width: 42px;
    height: 42px;
    flex: 0 0 42px;
    border-radius: 10px;
    color: #145214;
    background: #eaf7ea;
}
.map-title h2 { margin: 0 0 4px; color: #145214; font-size: 18px; }
.map-title p,.map-footer { color: #64748b; font-size: 12px; }
.map-status { gap: 7px; color: #64748b; font-size: 12px; font-weight: 700; white-space: nowrap; }
.map-status-dot { width: 8px; height: 8px; border-radius: 50%; background: #94a3b8; }
.map-status-dot.live { background: #22a447; box-shadow: 0 0 0 4px rgba(34,164,71,.12); }
.map-refresh-button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: 0 0 auto;
    gap: 7px;
    min-height: 36px;
    padding: 0 11px;
    border: 1px solid #cbd9cb;
    border-radius: 8px;
    color: #145214;
    background: #fff;
    font: inherit;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
    transition: background .2s ease, border-color .2s ease;
}
.map-refresh-button:hover:not(:disabled) { border-color: #1f7a1f; color: #fff; background: #1f7a1f; }
.map-refresh-button:focus-visible { outline: 2px solid rgba(31,122,31,.35); outline-offset: 2px; }
.map-refresh-button:disabled { cursor: wait; opacity: .65; }
.map-toolbar {
    display: grid;
    grid-template-columns: minmax(190px,1.5fr) repeat(4,minmax(105px,1fr)) minmax(210px,1.5fr);
    align-items: end;
    gap: 10px;
}
.map-search,.map-filter { min-width: 0; }
.map-search-label,.map-filter label { display: block; margin-bottom: 6px; color: #64748b; font-size: 10px; font-weight: 800; text-transform: uppercase; }
.map-search-box { display: flex; align-items: center; min-height: 42px; overflow: hidden; border: 1px solid #cbd9cb; border-radius: 8px; background: #fff; }
.map-search-box:focus-within { outline: 2px solid rgba(31,122,31,.28); border-color: #1f7a1f; }
.map-search-button { display: grid; place-items: center; width: 42px; height: 40px; flex: 0 0 42px; border: 0; color: #17631c; background: transparent; cursor: pointer; transition: color .2s ease, background .2s ease; }
.map-search-box input { width: 100%; min-width: 0; height: 40px; border: 0; outline: 0; padding: 0 0 0 10px; color: #173117; background: transparent; font: inherit; font-size: 13px; }
.map-search-button:hover { color: #fff; background: #1f7a1f; }
.map-filter select { width: 100%; min-height: 42px; padding: 0 30px 0 10px; border: 1px solid #cbd9cb; border-radius: 8px; color: #173117; background: #fff; font: inherit; font-size: 12px; transition: color .2s ease, border-color .2s ease, background .2s ease; }
.map-filter select:hover { border-color: #1f7a1f; color: #145214; background: #eaf7ea; }
.map-filter select:focus-visible { outline: 2px solid rgba(31,122,31,.35); outline-offset: 2px; }
.directory-view-controls { display: flex; align-items: flex-end; gap: 8px; }
.directory-view-controls .map-filter { flex: 1; }
.directory-view-controls .map-filter select { min-width: 0; }
.directory-view-toggle {
    flex: 0 0 auto;
    min-height: 42px;
    padding: 0 10px;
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
.directory-view-toggle:focus-visible { color: #fff; background: #1f7a1f; outline: none; }
#dashboardMap { width: 100%; height: 480px; border: 1px solid #dfe9df; border-radius: 10px; background: #eef4ee; }
.map-legend { display: flex; flex-wrap: wrap; gap: 12px 18px; margin-top: 12px; color: #64748b; font-size: 12px; }
.map-legend-item { display: inline-flex; align-items: center; gap: 7px; }
.map-legend-dot { width: 12px; height: 12px; flex: 0 0 12px; border: 2px solid #fff; border-radius: 50%; box-shadow: 0 1px 5px rgba(0,0,0,.25); }
.map-legend-dot.on-site { background: #16803c; }
.map-legend-dot.nearby { background: #eab308; }
.map-legend-dot.far { background: #dc2626; }
.map-legend-dot.unavailable { background: #64748b; }
.map-legend-dot.company { border-radius: 2px; background: #0f766e; transform: rotate(45deg); }
.company-map-marker { display: block; width: 14px; height: 14px; border: 2px solid #fff; border-radius: 2px; background: #0f766e; box-shadow: 0 2px 8px rgba(0,0,0,.35); transform: rotate(45deg); }
.map-footer { justify-content: space-between; gap: 12px; margin-top: 12px; line-height: 1.5; }
.map-empty { padding: 12px 14px; margin-bottom: 12px; border-radius: 8px; color: #6b5014; background: #fff8df; font-size: 12px; }
.map-empty[hidden] { display: none; }
.company-assigned-details summary { color: #145214; font-size: 12px; font-weight: 800; cursor: pointer; }
.company-assigned-details summary:focus-visible { outline: 2px solid rgba(31,122,31,.35); outline-offset: 3px; }
.company-student-list { margin: 0; padding: 8px 0 0 20px; color: #334155; font-size: 12px; }
.company-student-list li + li { margin-top: 5px; }
.student-map-marker { width: 16px; height: 16px; border: 3px solid #fff; border-radius: 50%; background: #16803a; box-shadow: 0 2px 8px rgba(0,0,0,.35); }
.leaflet-popup-content { line-height: 1.55; }

.student-directory-card { margin-top: 20px; }
.student-directory-header {
    display: flex;
    flex-direction: column;
    align-items: stretch;
    gap: 14px;
    margin-bottom: 18px;
}
.student-directory-title h2 { margin: 0 0 5px; color: #145214; font-size: 18px; }
.student-directory-title p { color: #64748b; font-size: 12px; }
.student-directory-summary { margin: 0 0 10px; color: #64748b; font-size: 12px; }
.student-directory-table-wrap { overflow-x: auto; border: 1px solid #e3eee3; border-radius: 10px; }
.student-directory-table { width: 100%; min-width: 720px; border-collapse: collapse; text-align: left; }
.student-directory-table th,
.student-directory-table td { padding: 13px 15px; border-bottom: 1px solid #edf2ed; vertical-align: middle; }
.student-directory-table th {
    color: #64748b;
    background: #f6faf6;
    font-size: 10px;
    letter-spacing: .04em;
    text-transform: uppercase;
}
.student-directory-table td { color: #334155; font-size: 13px; }
.student-directory-table tbody tr:last-child td { border-bottom: 0; }
.student-directory-table tbody tr:hover { background: #f8fcf8; }
.directory-student-name { color: #173117; font-weight: 800; }
.directory-student-meta { display: block; margin-top: 4px; color: #64748b; font-size: 11px; }
.directory-status-cell,
.directory-actions-cell { text-align: right; white-space: nowrap; }
.directory-status {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 6px 9px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 800;
}
.directory-status::before { width: 7px; height: 7px; border-radius: 50%; content: ""; }
.directory-status.active { color: #166534; background: #e9f8ee; }
.directory-status.active::before { background: #16a34a; }
.directory-status.inactive { color: #687168; background: #f0f2f0; }
.directory-status.inactive::before { background: #9aa39a; }
.directory-actions { display: inline-flex; justify-content: flex-end; gap: 7px; }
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
.directory-action:hover:not(:disabled) { transform: translateY(-1px); }
.directory-action.track { color: #145214; background: #eaf7ea; }
.directory-action.track:hover:not(:disabled) { color: #fff; background: #1f7a1f; }
.directory-action.history { color: #315275; background: #edf4fb; }
.directory-action.history:hover:not(:disabled) { color: #fff; background: #1f7a1f; }
.directory-action:disabled { cursor: not-allowed; opacity: .5; }
.student-directory-empty { padding: 28px !important; color: #64748b !important; text-align: center; }
.location-history-backdrop {
    position: fixed;
    inset: 0;
    z-index: 2000;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 18px;
    background: rgba(15,23,15,.55);
}
.location-history-backdrop.open { display: flex; }
.location-history-dialog {
    width: min(620px,100%);
    max-height: 82vh;
    overflow: hidden;
    border-radius: 16px;
    background: #fff;
    box-shadow: 0 20px 60px rgba(0,0,0,.22);
}
.location-history-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 18px 20px;
    border-bottom: 1px solid #e8eee8;
}
.location-history-header h2 { color: #145214; font-size: 17px; }
.location-history-header p { margin-top: 4px; color: #64748b; font-size: 12px; }
.location-history-close {
    width: 36px;
    height: 36px;
    border: 0;
    border-radius: 9px;
    color: #536053;
    background: #f1f5f1;
    cursor: pointer;
}
.location-history-list { max-height: calc(82vh - 78px); overflow-y: auto; padding: 14px 20px 20px; }
.location-history-item { padding: 12px 0; border-bottom: 1px solid #edf2ed; color: #596459; font-size: 12px; line-height: 1.65; }
.location-history-item:last-child { border-bottom: 0; }
.location-history-item strong { color: #145214; }
.location-history-empty { padding: 28px 12px; color: #64748b; text-align: center; font-size: 13px; }

@media (max-width: 1000px) {
    .map-toolbar { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}

@media (max-width: 600px) {
    .map-card { padding: 16px; }
    .map-header,.map-footer { align-items: flex-start; flex-direction: column; }
    .map-status { align-self: stretch; justify-content: space-between; white-space: normal; }
    #mapStatusText { white-space: normal; }
    .map-toolbar { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .map-search { grid-column: 1 / -1; }
    .directory-actions { align-items: flex-end; flex-direction: column; }
    #dashboardMap { height: 360px; }
}


.chart-card {

    background: white;

    border-radius: 18px;

    padding: 20px;

    box-shadow:
        0 8px 25px
        rgba(
            20,
            82,
            20,
            0.08
        );

}


.chart-header {

    display: flex;

    justify-content: space-between;

    align-items: center;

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

    background: #eaf7ea;

    color: #145214;

    display: flex;

    align-items: center;

    justify-content: center;

}


.chart-title h2 {

    font-size: 17px;

    color: #145214;

    font-weight: 800;

}


.chart-title p {

    font-size: 12px;

    color: #94a3b8;

    margin-top: 2px;

}


.chart-container {

    position: relative;

    height: 300px;

}


.pie-container {

    position: relative;

    height: 300px;

    display: flex;

    justify-content: center;

    align-items: center;

}


/* ============================================================
   DEPLOYMENT REQUEST SECTION
============================================================ */

.request-card {

    background: white;

    border-radius: 18px;

    padding: 20px;

    box-shadow:
        0 8px 25px
        rgba(
            20,
            82,
            20,
            0.08
        );

    margin-bottom: 30px;

}


.request-header {

    display: flex;

    justify-content: space-between;

    align-items: center;

    margin-bottom: 18px;

}


.request-title {

    display: flex;

    align-items: center;

    gap: 11px;

}


.request-title-icon {

    width: 40px;

    height: 40px;

    background: #eaf7ea;

    color: #145214;

    border-radius: 11px;

    display: flex;

    align-items: center;

    justify-content: center;

}


.request-title h2 {

    font-size: 18px;

    color: #145214;

    font-weight: 800;

}


.request-title p {

    font-size: 12px;

    color: #94a3b8;

    margin-top: 2px;

}


.view-more-btn {

    border: none;

    text-decoration: none;

    display: inline-flex;

    align-items: center;

    gap: 8px;

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );

    color: white;

    padding: 10px 16px;

    border-radius: 10px;

    font-size: 13px;

    font-weight: 700;

    cursor: pointer;

    transition: .25s ease;

}


.view-more-btn:hover {

    transform:
        translateY(-2px);

    box-shadow:
        0 8px 18px
        rgba(
            20,
            82,
            20,
            0.22
        );

}


/* ============================================================
   TABLE
============================================================ */

.table-wrapper {

    overflow-x: auto;

}


.request-table {

    width: 100%;

    border-collapse: collapse;

    min-width: 700px;

}


.request-table thead th {

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );

    color: white;

    padding: 13px 12px;

    text-align: center;

    font-size: 13px;

    font-weight: 700;

}


.request-table thead th:first-child {

    border-radius: 10px 0 0 10px;

}


.request-table thead th:last-child {

    border-radius: 0 10px 10px 0;

}


.request-table tbody tr {

    border-bottom:
        1px solid #edf2f7;

    transition:
        background .2s ease;

}


.request-table tbody tr:hover {

    background: #f6fbf6;

}


.request-table td {

    padding: 13px 12px;

    text-align: center;

    color: #334155;

    font-size: 13px;

}


.student-id {

    color: #145214;

    font-weight: 800;

}


.student-name {

    font-weight: 700;

    color: #0f172a;

}


.company-name {

    font-weight: 700;

    color: #145214;

}


.department-badge {

    display: inline-flex;

    align-items: center;

    padding: 5px 10px;

    background: #eaf7ea;

    color: #145214;

    border-radius: 20px;

    font-size: 11px;

    font-weight: 800;

}


.pending-badge {

    display: inline-flex;

    align-items: center;

    gap: 5px;

    padding: 5px 10px;

    border-radius: 20px;

    background: #fff7ed;

    color: #ea580c;

    font-size: 11px;

    font-weight: 800;

}


.table-view-btn {

    display: inline-flex;

    align-items: center;

    justify-content: center;

    gap: 6px;

    padding: 8px 13px;

    border: none;

    border-radius: 8px;

    background: #145214;

    color: white;

    text-decoration: none;

    font-size: 12px;

    font-weight: 700;

    transition: .2s ease;

}


.table-view-btn:hover {

    background: #1f7a1f;

    transform:
        translateY(-1px);

}


.no-requests {

    padding: 45px 20px;

    text-align: center;

}


.no-requests-icon {

    width: 60px;

    height: 60px;

    margin: 0 auto 12px;

    background: #eaf7ea;

    color: #145214;

    border-radius: 50%;

    display: flex;

    align-items: center;

    justify-content: center;

    font-size: 24px;

}


.no-requests h3 {

    color: #145214;

    font-size: 16px;

    margin-bottom: 5px;

}


.no-requests p {

    color: #94a3b8;

    font-size: 13px;

}


/* ============================================================
   REQUEST COUNT
============================================================ */

.request-count {

    display: inline-flex;

    align-items: center;

    justify-content: center;

    min-width: 24px;

    height: 24px;

    padding: 0 7px;

    border-radius: 20px;

    background: #ef4444;

    color: white;

    font-size: 11px;

    font-weight: 800;

}


/* ============================================================
   RESPONSIVE
============================================================ */

@media (max-width: 1100px) {

    .dashboard-grid {

        grid-template-columns: 1fr;

    }

}


@media (max-width: 800px) {

    .main {

        margin-left: 0;

        width: 100%;

        padding: 18px;

    }


    .summary-cards {
        grid-template-columns: 1fr;
    }


    .header {

        flex-direction: column;

        align-items: flex-start;

        gap: 15px;

    }


    .request-header {

        flex-direction: column;

        align-items: flex-start;

        gap: 12px;

    }


    .view-more-btn {

        width: 100%;

        justify-content: center;

    }

}


@media (max-width: 500px) {

    .main {

        padding: 12px;

    }


    .header-left h1 {

        font-size: 21px;

    }


    .summary-number {

        font-size: 30px;

    }


    .chart-container,
    .pie-container {

        height: 250px;

    }

}

</style>

</head>


<body>


<!-- ============================================================
     ADMIN SIDEBAR
============================================================ -->

<?php include __DIR__ . '/admin_sidebar.php'; ?>


<!-- ============================================================
     MAIN CONTENT
============================================================ -->

<div class="main">


    <!-- ========================================================
         HEADER
    ========================================================= -->

    <div class="header">

        <div class="header-left">

            <h1>
                <i class="fa-solid fa-gauge-high"></i>
                SIPP Dashboard
            </h1>

            <p>
                Overview of students, documents, OJT deployment,
                and deployment requests.
            </p>

        </div>


    </div>


    <!-- ========================================================
         SUMMARY CARDS
    ========================================================= -->

    <div class="summary-cards">


        <!-- TOTAL STUDENTS -->

        <div class="summary-card">

            <div class="summary-card-content">

                <div>

                    <div class="summary-title">
                        Total Students
                    </div>

                    <div class="summary-number">
                        <?= e($totalStudents) ?>
                    </div>

                    <div class="summary-subtitle">
                        Registered students
                    </div>

                </div>


                <div class="summary-icon">

                    <i class="fa-solid fa-user-graduate"></i>

                </div>

            </div>

        </div>


        <!-- ACTIVE STUDENTS -->

        <div class="summary-card">

            <div class="summary-card-content">

                <div>

                    <div class="summary-title">
                        Active Students
                    </div>

                    <div class="summary-number">
                        <?= e($activeStudents) ?>
                    </div>

                    <div class="summary-subtitle">
                        Active or deployed accounts
                    </div>

                </div>


                <div class="summary-icon">

                    <i class="fa-solid fa-user-check"></i>

                </div>

            </div>

        </div>


        <!-- INACTIVE STUDENTS -->

        <div class="summary-card">

            <div class="summary-card-content">

                <div>

                    <div class="summary-title">
                        Inactive Students
                    </div>

                    <div class="summary-number">
                        <?= e($inactiveStudents) ?>
                    </div>

                    <div class="summary-subtitle">
                        Pending or inactive accounts
                    </div>

                </div>


                <div class="summary-icon">

                    <i class="fa-solid fa-user-clock"></i>

                </div>

            </div>

        </div>

    </div>


    <!-- ========================================================
         CHARTS
    ========================================================= -->

    <section class="map-card" aria-labelledby="mapTitle">
        <div class="map-header">
            <div class="map-title">
                <div class="map-title-icon"><i class="fa-solid fa-map-location-dot" aria-hidden="true"></i></div>
                <div>
                    <h2 id="mapTitle">Intern Geolocation</h2>
                    <p>Current locations shared by students during OJT hours</p>
                </div>
            </div>
            <div class="map-status" role="status" aria-live="polite">
                <span class="map-status-dot" id="mapStatusDot"></span>
                <span id="mapStatusText">Loading shared locations...</span>
                <button class="map-refresh-button" id="refreshDashboardLocations" type="button" aria-label="Refresh shared locations" title="Refresh shared locations">
                    <i class="fa-solid fa-rotate" id="refreshDashboardLocationsIcon" aria-hidden="true"></i>
                    Refresh
                </button>
            </div>
        </div>

        <div class="map-empty" id="mapEmpty" hidden></div>
        <div id="dashboardMap" role="application" aria-label="Map of students sharing their OJT location"></div>
        <div class="map-legend" aria-label="Map legend">
            <span class="map-legend-item"><span class="map-legend-dot on-site"></span>At company (within 50 m)</span>
            <span class="map-legend-item"><span class="map-legend-dot nearby"></span>Near company (over 50 m to 500 m)</span>
            <span class="map-legend-item"><span class="map-legend-dot far"></span>Far from company (over 500 m)</span>
            <span class="map-legend-item"><span class="map-legend-dot unavailable"></span>Distance unavailable</span>
            <span class="map-legend-item"><span class="map-legend-dot company"></span>OJT company</span>
        </div>
        <div class="map-footer">
            <span id="mapResultCount">Waiting for location data</span>
            <span>Only students who accepted the request and allowed browser location access appear on the map.</span>
        </div>
    </section>

    <section class="map-card student-directory-card" aria-labelledby="studentDirectoryTitle">
        <div class="student-directory-header">
            <div class="student-directory-title">
                <h2 id="studentDirectoryTitle">Student Tracking List</h2>
                <p id="studentDirectoryDescription">Use the controls below to filter students and the map, then review tracking status or history.</p>
            </div>
            <div class="map-toolbar student-directory-toolbar">
                <div class="map-search">
                    <label class="map-search-label" for="studentSearch">Find a student</label>
                    <form class="map-search-box" id="studentSearchForm" role="search">
                        <input id="studentSearch" type="search" placeholder="Name, ID, program, major, section, or company" autocomplete="off">
                        <button class="map-search-button" id="studentSearchButton" type="submit" aria-label="Search students" title="Search students">
                            <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                        </button>
                    </form>
                </div>
                <div class="map-filter">
                    <label for="studentSort">Sort students</label>
                    <select id="studentSort">
                        <option value="name">Name A to Z</option>
                        <option value="company">Company A to Z</option>
                        <option value="distance">Nearest to company</option>
                    </select>
                </div>
                <div class="map-filter">
                    <label for="programFilter">Program</label>
                    <select id="programFilter"><option value="">All programs</option></select>
                </div>
                <div class="map-filter">
                    <label for="majorFilter">Major</label>
                    <select id="majorFilter"><option value="">All majors</option></select>
                </div>
                <div class="map-filter">
                    <label for="sectionFilter">Section</label>
                    <select id="sectionFilter"><option value="">All sections</option></select>
                </div>
                <div class="directory-view-controls">
                    <div class="map-filter">
                        <label for="statusFilter">Status</label>
                        <select id="statusFilter">
                            <option value="">All statuses</option>
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                    </div>
                    <button
                        type="button"
                        class="directory-view-toggle"
                        id="trackingViewToggle"
                        aria-label="Switch between student and company tracking"
                        aria-pressed="false"
                    >Company Tracking</button>
                </div>
            </div>
        </div>

        <p class="student-directory-summary" id="studentDirectorySummary" role="status" aria-live="polite">
            Loading student list...
        </p>

        <div class="student-directory-table-wrap" id="studentTrackingView">
            <table class="student-directory-table">
                <thead>
                    <tr>
                        <th scope="col">Student</th>
                        <th scope="col">OJT Company</th>
                        <th scope="col" class="directory-status-cell">Status</th>
                        <th scope="col" class="directory-actions-cell">Actions</th>
                    </tr>
                </thead>
                <tbody id="studentDirectoryBody">
                    <tr>
                        <td class="student-directory-empty" colspan="4">Loading student list...</td>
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

    <div class="location-history-backdrop" id="locationHistoryModal" aria-hidden="true">
        <section class="location-history-dialog" role="dialog" aria-modal="true" aria-labelledby="locationHistoryTitle">
            <header class="location-history-header">
                <div>
                    <h2 id="locationHistoryTitle">Location History</h2>
                    <p id="locationHistoryStudent"></p>
                </div>
                <button class="location-history-close" type="button" data-close-location-history aria-label="Close location history">
                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                </button>
            </header>
            <div class="location-history-list" id="locationHistoryList" aria-live="polite"></div>
        </section>
    </div>

    </div>


<!-- ============================================================
     JAVASCRIPT
============================================================ -->

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>

<script>



/* ============================================================
   CONSENT-AWARE DASHBOARD MAP
============================================================ */

const dashboardMapElement = document.getElementById('dashboardMap');
const locationMap = L.map(dashboardMapElement, { scrollWheelZoom: false }).setView([12.8797, 121.7740], 6);
const locationMarkers = L.featureGroup().addTo(locationMap);
const mapSearch = document.getElementById('studentSearch');
const mapSearchForm = document.getElementById('studentSearchForm');
const mapSort = document.getElementById('studentSort');
const programFilter = document.getElementById('programFilter');
const majorFilter = document.getElementById('majorFilter');
const sectionFilter = document.getElementById('sectionFilter');
const statusFilter = document.getElementById('statusFilter');
const mapEmpty = document.getElementById('mapEmpty');
const mapStatusText = document.getElementById('mapStatusText');
const mapStatusDot = document.getElementById('mapStatusDot');
const refreshLocationsButton = document.getElementById('refreshDashboardLocations');
const refreshLocationsIcon = document.getElementById('refreshDashboardLocationsIcon');
const mapResultCount = document.getElementById('mapResultCount');
const studentMapMarkers = new Map();
const selectedTrackingLayers = L.layerGroup().addTo(locationMap);
const studentDirectoryBody = document.getElementById('studentDirectoryBody');
const studentDirectorySummary = document.getElementById('studentDirectorySummary');
const trackingViewToggle = document.getElementById('trackingViewToggle');
const studentDirectoryTitle = document.getElementById('studentDirectoryTitle');
const studentDirectoryDescription = document.getElementById('studentDirectoryDescription');
const studentTrackingView = document.getElementById('studentTrackingView');
const companyTrackingView = document.getElementById('companyTrackingView');
const companyTrackingBody = document.getElementById('companyTrackingBody');
const locationHistoryModal = document.getElementById('locationHistoryModal');
const locationHistoryStudent = document.getElementById('locationHistoryStudent');
const locationHistoryList = document.getElementById('locationHistoryList');
let liveStudents = [];
let hasInitialMapView = false;
let dashboardLocationsLoading = false;

L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '&copy; OpenStreetMap contributors',
    maxZoom: 19
}).addTo(locationMap);

function escapeMapText(value) {
    return String(value ?? '').replace(/[&<>"']/g, character => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
    })[character]);
}

function validStudentLocation(student) {
    if (student.student_lat === null || student.student_lat === ''
        || student.student_lng === null || student.student_lng === '') return false;
    const latitude = Number(student.student_lat);
    const longitude = Number(student.student_lng);
    return Number.isFinite(latitude) && Number.isFinite(longitude)
        && latitude >= -90 && latitude <= 90
        && longitude >= -180 && longitude <= 180;
}

function validCompanyLocation(student) {
    if (student.company_lat === null || student.company_lat === ''
        || student.company_lng === null || student.company_lng === '') return false;
    const latitude = Number(student.company_lat);
    const longitude = Number(student.company_lng);
    return Number.isFinite(latitude) && Number.isFinite(longitude)
        && latitude >= -90 && latitude <= 90
        && longitude >= -180 && longitude <= 180;
}

function studentCompanyDistanceMeters(student) {
    if (!validStudentLocation(student) || !studentHasCompany(student)
        || !validCompanyLocation(student)) return null;

    const toRadians = degrees => degrees * Math.PI / 180;
    const studentLatitude = toRadians(Number(student.student_lat));
    const companyLatitude = toRadians(Number(student.company_lat));
    const latitudeDelta = companyLatitude - studentLatitude;
    const longitudeDelta = toRadians(Number(student.company_lng) - Number(student.student_lng));
    const haversine = Math.sin(latitudeDelta / 2) ** 2
        + Math.cos(studentLatitude) * Math.cos(companyLatitude)
        * Math.sin(longitudeDelta / 2) ** 2;
    const boundedHaversine = Math.min(1, Math.max(0, haversine));
    return 6371000 * 2 * Math.atan2(
        Math.sqrt(boundedHaversine),
        Math.sqrt(1 - boundedHaversine)
    );
}

function studentCompanyProximity(student) {
    const distance = studentCompanyDistanceMeters(student);
    if (distance === null) {
        return { distance: null, label: 'Distance unavailable', color: '#64748b' };
    }
    if (distance <= 50) {
        return { distance, label: 'At company', color: '#16803c' };
    }
    if (distance <= 500) {
        return { distance, label: 'Near company', color: '#eab308' };
    }
    return { distance, label: 'Far from company', color: '#dc2626' };
}

function formatMapDistance(distanceMeters) {
    if (!Number.isFinite(distanceMeters)) return 'Unavailable';
    return distanceMeters >= 1000
        ? (distanceMeters / 1000).toFixed(2) + ' km'
        : Math.round(distanceMeters) + ' m';
}

function companyMapIcon() {
    return L.divIcon({
        className: '',
        html: '<span class="company-map-marker"></span>',
        iconSize: [18, 18],
        iconAnchor: [9, 9]
    });
}

function studentsSharingLocation() {
    return liveStudents.filter(student =>
        student.location_permission === true
        && student.tracking_active === true
        && validStudentLocation(student)
    );
}

function fillMapFilter(select, values, placeholder) {
    const selected = select.value;
    const uniqueValues = [...new Set(values.map(value => String(value || '').trim()).filter(Boolean))]
        .sort((left, right) => left.localeCompare(right));
    select.replaceChildren(new Option(placeholder, ''));
    uniqueValues.forEach(value => select.add(new Option(value, value)));
    if (uniqueValues.includes(selected)) select.value = selected;
}

function studentKey(student) {
    return String(student.mongo_id || student.id || student.student_id || '');
}

function sortStudents(students) {
    return students.sort((left, right) => {
        if (mapSort.value === 'company') {
            return studentCompanyDisplayName(left).localeCompare(
                studentCompanyDisplayName(right),
                undefined,
                { numeric: true, sensitivity: 'base' }
            );
        }
        if (mapSort.value === 'distance') {
            return Number(left.distance_meters ?? Infinity) - Number(right.distance_meters ?? Infinity);
        }
        return String(left.name || '').localeCompare(
            String(right.name || ''),
            undefined,
            { numeric: true, sensitivity: 'base' }
        );
    });
}

function renderDashboardMap(fitMap = false) {
    const sharedStudents = studentsSharingLocation();
    fillMapFilter(programFilter, liveStudents.map(student => student.academic_program), 'All programs');
    const programStudents = liveStudents.filter(student =>
        !programFilter.value || student.academic_program === programFilter.value
    );
    fillMapFilter(majorFilter, programStudents.map(student => student.major), 'All majors');
    const majorStudents = programStudents.filter(student =>
        !majorFilter.value || student.major === majorFilter.value
    );
    fillMapFilter(sectionFilter, majorStudents.map(student => student.section), 'All sections');

    const query = mapSearch.value.trim().toLowerCase();
    const program = programFilter.value;
    const major = majorFilter.value;
    const section = sectionFilter.value;
    const status = statusFilter.value;
    const filteredStudents = sharedStudents.filter(student => {
        const searchable = [
            student.name,
            student.student_id,
            studentCompanyDisplayName(student),
            student.department,
            student.academic_program,
            student.major,
            student.section,
            studentIsTracking(student) ? 'active' : 'inactive'
        ]
            .join(' ').toLowerCase();
        return (!query || searchable.includes(query))
            && (!program || student.academic_program === program)
            && (!major || student.major === major)
            && (!section || student.section === section)
            && (!status || (status === 'active'
                ? studentIsTracking(student)
                : !studentIsTracking(student)));
    });

    sortStudents(filteredStudents);

    locationMarkers.clearLayers();
    selectedTrackingLayers.clearLayers();
    studentMapMarkers.clear();
    filteredStudents.forEach(student => {
        const latitude = Number(student.student_lat);
        const longitude = Number(student.student_lng);
        const proximity = studentCompanyProximity(student);
        const marker = L.circleMarker([latitude, longitude], {
            radius: 8,
            color: '#ffffff',
            weight: 2,
            fillColor: proximity.color,
            fillOpacity: 0.95
        });
        marker.bindPopup(
            '<strong>' + escapeMapText(student.name) + '</strong>'
            + '<br>Student ID: ' + escapeMapText(student.student_id)
            + '<br>Program: ' + escapeMapText(student.academic_program || 'Not recorded')
            + '<br>Major: ' + escapeMapText(student.major || 'Not recorded')
            + '<br>Company: ' + escapeMapText(
                studentCompanyDisplayName(student)
            )
            + '<br>Company location: ' + (studentHasCompany(student) && validCompanyLocation(student)
                ? escapeMapText(Number(student.company_lat).toFixed(6) + ', ' + Number(student.company_lng).toFixed(6))
                : 'Unavailable')
            + '<br>Proximity: ' + escapeMapText(proximity.label)
            + '<br>Distance to company: ' + escapeMapText(formatMapDistance(proximity.distance))
            + '<br>Last update: ' + escapeMapText(student.last_location_update || 'Unavailable')
        );
        locationMarkers.addLayer(marker);
        studentMapMarkers.set(studentKey(student), marker);
    });

    mapResultCount.textContent = filteredStudents.length + ' of ' + sharedStudents.length + ' students sharing live location';
    mapEmpty.hidden = filteredStudents.length > 0;
    if (sharedStudents.length === 0) {
        mapEmpty.textContent = 'No students are currently sharing live location. A student must accept a tracking request and allow location access before their location appears here.';
    } else if (filteredStudents.length === 0) {
        mapEmpty.textContent = 'No students match these search and filter settings.';
    }

    if (fitMap && filteredStudents.length > 0) {
        locationMap.fitBounds(locationMarkers.getBounds(), { padding: [28, 28], maxZoom: 15 });
        hasInitialMapView = true;
    } else if (!hasInitialMapView && filteredStudents.length > 0) {
        locationMap.fitBounds(locationMarkers.getBounds(), { padding: [28, 28], maxZoom: 15 });
        hasInitialMapView = true;
    }
}

function studentIsTracking(student) {
    return student.location_permission === true
        && student.tracking_active === true;
}

function studentCompanyNotApproved(student) {
    return student.company_rejected === true || student.company_pending === true;
}

function studentCompanyDisplayName(student) {
    return studentCompanyNotApproved(student)
        ? 'No company assigned'
        : (String(student.company_name || '').trim() || 'No company assigned');
}

function studentHasCompany(student) {
    if (studentCompanyNotApproved(student)) return false;

    const company = String(student.company_name || '').trim().toLowerCase();
    return company !== '' &&
        !['none', 'n/a', 'na', 'null', 'no company', 'no company assigned', 'no ojt company', 'not assigned', 'unassigned'].includes(company);
}

function renderStudentDirectory() {
    const query = mapSearch.value.trim().toLowerCase();
    const program = programFilter.value;
    const major = majorFilter.value;
    const section = sectionFilter.value;
    const status = statusFilter.value;
    const filteredStudents = liveStudents.filter(student => {
        const searchableValues = [
            student.name,
            student.student_id,
            student.studentId,
            student.id_number,
            student.department,
            student.academic_program,
            student.major,
            student.section,
            studentCompanyDisplayName(student),
            studentIsTracking(student) ? 'active' : 'inactive'
        ];
        return (!query || searchableValues.some(value =>
            String(value || '').toLowerCase().includes(query)
        ))
            && (!program || student.academic_program === program)
            && (!major || student.major === major)
            && (!section || student.section === section)
            && (!status || (status === 'active'
                ? studentIsTracking(student)
                : !studentIsTracking(student)));
    });

    sortStudents(filteredStudents);
    studentDirectorySummary.textContent =
        'Showing ' + filteredStudents.length + ' of ' + liveStudents.length + ' students';

    if (filteredStudents.length === 0) {
        studentDirectoryBody.innerHTML =
            '<tr><td class="student-directory-empty" colspan="4">No matching students found.</td></tr>';
        return;
    }

    studentDirectoryBody.innerHTML = filteredStudents.map(student => {
        const key = studentKey(student);
        const active = studentIsTracking(student);
        const hasCompany = studentHasCompany(student);
        const canTrack = active && validStudentLocation(student) && hasCompany;
        const studentName = escapeMapText(student.name || 'Unnamed Student');
        const studentNumber = escapeMapText(
            student.student_id || student.studentId || student.id_number || 'No student ID'
        );
        const company = escapeMapText(studentCompanyDisplayName(student));
        const program = escapeMapText(
            [student.department, student.academic_program, student.major]
                .filter(Boolean)
                .join(' | ') || 'Program not listed'
        );

        return `
            <tr>
                <td>
                    <span class="directory-student-name">${studentName}</span>
                    <span class="directory-student-meta">${studentNumber}</span>
                </td>
                <td>
                    ${company}
                    <span class="directory-student-meta">${program}</span>
                </td>
                <td class="directory-status-cell">
                    <span class="directory-status ${active ? 'active' : 'inactive'}">
                        ${active ? 'Active' : 'Inactive'}
                    </span>
                </td>
                <td class="directory-actions-cell">
                    <span class="directory-actions">
                        <button
                            class="directory-action track"
                            type="button"
                            data-directory-action="track"
                            data-student-key="${escapeMapText(key)}"
                            title="${!hasCompany ? 'Assign a company before tracking' : canTrack ? 'Show this student on the map' : 'No permitted live location is available'}"
                            ${hasCompany ? '' : 'disabled'}
                        >
                            <i class="fa-solid fa-location-crosshairs" aria-hidden="true"></i>
                            Track
                        </button>
                        <button
                            class="directory-action history"
                            type="button"
                            data-directory-action="history"
                            data-student-key="${escapeMapText(key)}"
                            title="View this student's location history"
                        >
                            <i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i>
                            History
                        </button>
                    </span>
                </td>
            </tr>
        `;
    }).join('');
}

function renderCompanyTracking() {
    const companies = new Map();
    liveStudents.forEach(student => {
        if (studentCompanyNotApproved(student) || !studentHasCompany(student)) return;

        const name = String(student.company_name || '').trim()
            || 'No company assigned';
        const key = name.toLocaleLowerCase();
        if (!companies.has(key)) {
            companies.set(key, {
                name,
                students: [],
                latitude: null,
                longitude: null
            });
        }

        const company = companies.get(key);
        company.students.push(student);
        if (company.latitude === null && validCompanyLocation(student)) {
            company.latitude = Number(student.company_lat);
            company.longitude = Number(student.company_lng);
        }
    });

    companyTrackingBody.replaceChildren();
    if (companies.size === 0) {
        const row = document.createElement('tr');
        const cell = document.createElement('td');
        cell.colSpan = 4;
        cell.className = 'student-directory-empty';
        cell.textContent = liveStudents.length === 0
            ? 'Student data is unavailable or no students are assigned to a company.'
            : 'No assigned companies are available.';
        row.appendChild(cell);
        companyTrackingBody.appendChild(row);
        return;
    }

    [...companies.values()]
        .sort((left, right) => left.name.localeCompare(right.name, undefined, {
            numeric: true,
            sensitivity: 'base'
        }))
        .forEach(company => {
            const row = document.createElement('tr');
            const companyCell = document.createElement('td');
            companyCell.textContent = company.name;
            row.appendChild(companyCell);
            [company.longitude, company.latitude].forEach(value => {
                const cell = document.createElement('td');
                cell.textContent = value === null
                    ? 'Unavailable'
                    : (typeof value === 'number' ? value.toFixed(6) : value);
                row.appendChild(cell);
            });

            const assignedCell = document.createElement('td');
            const details = document.createElement('details');
            details.className = 'company-assigned-details';
            const summary = document.createElement('summary');
            summary.textContent = 'View ' + company.students.length + ' assigned '
                + (company.students.length === 1 ? 'student' : 'students');
            details.appendChild(summary);

            const studentList = document.createElement('ul');
            studentList.className = 'company-student-list';
            company.students.forEach(student => {
                const item = document.createElement('li');
                const studentId = student.student_id || student.studentId || student.id_number;
                item.textContent = (student.name || 'Unnamed Student')
                    + (studentId ? ' (' + studentId + ')' : '');
                studentList.appendChild(item);
            });
            details.appendChild(studentList);
            assignedCell.appendChild(details);
            row.appendChild(assignedCell);
            companyTrackingBody.appendChild(row);
        });
}

trackingViewToggle.addEventListener('click', () => {
    const showCompanyTracking = trackingViewToggle.getAttribute('aria-pressed') !== 'true';
    trackingViewToggle.setAttribute('aria-pressed', String(showCompanyTracking));
    trackingViewToggle.textContent = showCompanyTracking
        ? 'Student Tracking List'
        : 'Company Tracking';
    studentDirectoryTitle.textContent = showCompanyTracking
        ? 'Company Tracking'
        : 'Student Tracking List';
    studentDirectoryDescription.textContent = showCompanyTracking
        ? 'Company coordinates and students assigned to each company.'
        : 'Use the controls below to filter students and the map, then review tracking status or history.';
    studentDirectorySummary.hidden = showCompanyTracking;
    studentTrackingView.hidden = showCompanyTracking;
    companyTrackingView.hidden = !showCompanyTracking;
    if (showCompanyTracking) renderCompanyTracking();
});

async function showLocationHistory(student) {
    const studentNumber =
        student.student_id || student.studentId || student.id_number || '';
    locationHistoryStudent.textContent =
        (student.name || 'Unnamed Student') +
        (studentNumber ? ' (' + studentNumber + ')' : '');
    locationHistoryList.innerHTML =
        '<div class="location-history-empty"><i class="fa-solid fa-spinner fa-spin"></i><br><br>Loading location history...</div>';
    locationHistoryModal.classList.add('open');
    locationHistoryModal.setAttribute('aria-hidden', 'false');

    try {
        const mongoId = student.mongo_id || student.id || '';
        const identifier = mongoId
            ? { mongo_id: mongoId }
            : { student_id: student.student_id || student.studentId || student.id_number || '' };
        const params = new URLSearchParams(identifier);
        const response = await fetch(
            'admin_intern_monitoring.php?api=history&' + params.toString(),
            {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json' }
            }
        );
        if (!response.ok) {
            throw new Error('History service returned HTTP ' + response.status + '.');
        }

        const data = await response.json();
        if (!data.success || !Array.isArray(data.history)) {
            throw new Error(data.message || 'Location history could not be loaded.');
        }

        locationHistoryList.innerHTML = data.history.length
            ? data.history.map((record, index) => {
                const formatNumber = (value, digits, unit = '') => {
                    if (value === null || value === undefined || value === ''
                        || !Number.isFinite(Number(value))) return 'N/A';
                    return Number(value).toFixed(digits) + unit;
                };
                return `
                    <article class="location-history-item">
                        <strong>#${index + 1} - ${escapeMapText(record.timestamp || 'Time unavailable')}</strong><br>
                        Coordinates: ${formatNumber(record.latitude, 6)}, ${formatNumber(record.longitude, 6)}<br>
                        Accuracy: ${formatNumber(record.accuracy, 1, ' m')}<br>
                        Distance to company: ${formatNumber(record.distance_meters, 1, ' m')} |
                        ${record.inside_company ? 'Inside' : 'Outside'} company geofence
                    </article>
                `;
            }).join('')
            : '<div class="location-history-empty">No tracking history found.</div>';
    } catch (error) {
        console.error('Unable to load student location history:', error);
        locationHistoryList.innerHTML =
            '<div class="location-history-empty">' +
            escapeMapText(error.message || 'Unable to load location history.') +
            '</div>';
    }
}

function closeLocationHistory() {
    locationHistoryModal.classList.remove('open');
    locationHistoryModal.setAttribute('aria-hidden', 'true');
}

async function loadDashboardLocations(showRefreshingStatus = false) {
    if (dashboardLocationsLoading) return;

    dashboardLocationsLoading = true;
    refreshLocationsButton.disabled = true;
    refreshLocationsIcon.classList.add('fa-spin');
    if (showRefreshingStatus) {
        mapStatusText.textContent = 'Refreshing shared locations...';
    }

    try {
        const response = await fetch('admin_intern_monitoring.php?api=dashboard_students&_=' + Date.now(), {
            credentials: 'same-origin',
            cache: 'no-store'
        });
        const contentType = (response.headers.get('content-type') || '').toLowerCase();
        if (!contentType.includes('application/json')) {
            throw new Error(response.ok
                ? 'Location service returned an unexpected response. Refresh the page and try again.'
                : 'Location service returned HTTP ' + response.status + ' instead of JSON.');
        }
        const data = await response.json();
        if (!response.ok || !data.success || !Array.isArray(data.students)) {
            throw new Error(data.message || 'Location data could not be loaded.');
        }
        liveStudents = data.students;
        const sharedLocationCount = studentsSharingLocation().length;
        mapStatusText.textContent = sharedLocationCount > 0 ? 'Live sharing' : 'Waiting for shared locations';
        mapStatusDot.classList.toggle('live', sharedLocationCount > 0);
        renderDashboardMap(false);
        renderStudentDirectory();
        if (!companyTrackingView.hidden) renderCompanyTracking();
    } catch (error) {
        liveStudents = [];
        locationMarkers.clearLayers();
        studentMapMarkers.clear();
        renderDashboardMap(false);
        studentDirectorySummary.textContent = 'Student list unavailable.';
        studentDirectoryBody.innerHTML =
            '<tr><td class="student-directory-empty" colspan="4">Unable to load student data. Please try again.</td></tr>';
        if (!companyTrackingView.hidden) renderCompanyTracking();
        mapStatusText.textContent = 'Location data unavailable';
        mapEmpty.textContent = error.message || 'Unable to load shared locations.';
        mapEmpty.hidden = false;
    } finally {
        dashboardLocationsLoading = false;
        refreshLocationsButton.disabled = false;
        refreshLocationsIcon.classList.remove('fa-spin');
    }
}

studentDirectoryBody.addEventListener('click', event => {
    const button = event.target.closest('button[data-directory-action]');
    if (!button) return;

    const student = liveStudents.find(
        row => studentKey(row) === button.dataset.studentKey
    );
    if (!student) return;

    if (button.dataset.directoryAction === 'history') {
        showLocationHistory(student);
        return;
    }

    if (button.dataset.directoryAction === 'track') {
        const hasCompany = studentHasCompany(student);
        if (!studentIsTracking(student) || !validStudentLocation(student) || !hasCompany) {
            mapEmpty.textContent =
                !hasCompany
                    ? (student.name || 'This student') + ' has no company assigned, so tracking is unavailable.'
                    : (student.name || 'This student') + ' does not have a permitted live location available to display.';
            mapEmpty.hidden = false;
            dashboardMapElement.scrollIntoView({ behavior: 'smooth', block: 'center' });
            return;
        }

        mapSearch.value = '';
        programFilter.value = '';
        majorFilter.value = '';
        sectionFilter.value = '';
        statusFilter.value = '';
        renderDashboardMap(true);
        renderStudentDirectory();

        const marker = studentMapMarkers.get(studentKey(student));
        if (!marker) return;

        const studentPoint = marker.getLatLng();
        const points = [studentPoint];
        if (studentHasCompany(student) && validCompanyLocation(student)) {
            const companyPoint = [Number(student.company_lat), Number(student.company_lng)];
            const proximity = studentCompanyProximity(student);
            const companyMarker = L.marker(companyPoint, { icon: companyMapIcon() })
                .bindPopup(
                    '<strong>' + escapeMapText(studentCompanyDisplayName(student)) + '</strong>'
                    + '<br>Company location'
                    + '<br>Proximity: ' + escapeMapText(proximity.label)
                    + '<br>Distance from ' + escapeMapText(student.name || 'student')
                    + ': ' + escapeMapText(formatMapDistance(proximity.distance))
                );
            const distanceLine = L.polyline([studentPoint, companyPoint], {
                color: proximity.color,
                weight: 3,
                opacity: 0.8,
                dashArray: '7 7'
            }).bindTooltip(
                proximity.label + ': ' + formatMapDistance(proximity.distance),
                { sticky: true }
            );
            selectedTrackingLayers.addLayer(companyMarker);
            selectedTrackingLayers.addLayer(distanceLine);
            points.push(companyPoint);
        }

        if (points.length > 1) {
            locationMap.fitBounds(points, { padding: [40, 40], maxZoom: 15 });
        } else {
            locationMap.setView(studentPoint, 17, { animate: true });
        }
        marker.openPopup();
        dashboardMapElement.scrollIntoView({ behavior: 'smooth', block: 'center' });
        setTimeout(() => locationMap.invalidateSize(), 250);
    }
});
locationHistoryModal.addEventListener('click', event => {
    if (event.target === locationHistoryModal
        || event.target.closest('[data-close-location-history]')) {
        closeLocationHistory();
    }
});
document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && locationHistoryModal.classList.contains('open')) {
        closeLocationHistory();
    }
});
mapSearchForm.addEventListener('submit', event => {
    event.preventDefault();
    renderDashboardMap(true);
    renderStudentDirectory();
});
mapSearch.addEventListener('input', () => {
    renderDashboardMap(true);
    renderStudentDirectory();
});
mapSort.addEventListener('change', () => {
    renderDashboardMap(true);
    renderStudentDirectory();
});
programFilter.addEventListener('change', () => {
    majorFilter.value = '';
    sectionFilter.value = '';
    renderDashboardMap(true);
    renderStudentDirectory();
});
majorFilter.addEventListener('change', () => {
    sectionFilter.value = '';
    renderDashboardMap(true);
    renderStudentDirectory();
});
sectionFilter.addEventListener('change', () => {
    renderDashboardMap(true);
    renderStudentDirectory();
});
statusFilter.addEventListener('change', () => {
    renderDashboardMap(true);
    renderStudentDirectory();
});
refreshLocationsButton.addEventListener('click', () => loadDashboardLocations(true));

loadDashboardLocations();
setInterval(loadDashboardLocations, 15000);
setTimeout(() => locationMap.invalidateSize(), 100);

/* ============================================================
   DATA FROM PHP
============================================================ */

const departmentLabels = <?= json_encode(
    $coordinatorDepartment !== ''
        ? [$coordinatorDepartment]
        : ['COA', 'CCSE', 'CCST', 'CAS', 'CTED', 'HM', 'BA'],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
) ?>;

const departmentData = <?= json_encode(
    $coordinatorDepartment !== ''
        ? [(int)($departmentCounts[$coordinatorChartDepartment] ?? 0)]
        : array_values($departmentCounts)
) ?>;


const deployedOJT =
    <?= (int)$deployedOJT ?>;


const pendingOJT =
    <?= (int)$pendingOJT ?>;


/* ============================================================
   DEPARTMENT BAR GRAPH
============================================================ */

const departmentCanvas =
    document.getElementById(
        "departmentChart"
    );


if (departmentCanvas) {

    new Chart(
        departmentCanvas,
        {

            type: "bar",

            data: {

                labels:
                    departmentLabels,

                datasets: [

                    {

                        label:
                            "Number of Students",

                        data:
                            departmentData,

                        backgroundColor:
                            "#145214",

                        hoverBackgroundColor:
                            "#39b54a",

                        borderRadius: 8,

                        borderSkipped: false

                    }

                ]

            },

            options: {

                responsive: true,

                maintainAspectRatio: false,

                interaction: {

                    intersect: false,

                    mode: "index"

                },

                plugins: {

                    legend: {

                        display: false

                    },

                    tooltip: {

                        enabled: true,

                        callbacks: {

                            label:
                                function(context) {

                                    return (
                                        " Students: " +
                                        context.raw
                                    );

                                }

                        }

                    }

                },

                scales: {

                    y: {

                        beginAtZero: true,

                        ticks: {

                            precision: 0,

                            color: "#64748b"

                        },

                        grid: {

                            color:
                                "#edf2f7"

                        }

                    },

                    x: {

                        ticks: {

                            color: "#475569",

                            font: {

                                weight: "700"

                            }

                        },

                        grid: {

                            display: false

                        }

                    }

                },

                animation: {

                    duration: 900,

                    easing: "easeOutQuart"

                }

            }

        }

    );

}


/* ============================================================
   DEPLOYMENT PIE GRAPH
============================================================ */

const deploymentCanvas =
    document.getElementById(
        "deploymentChart"
    );


if (deploymentCanvas) {

    new Chart(
        deploymentCanvas,
        {

            type: "pie",

            data: {

                labels: [

                    "Deployed",

                    "Pending"

                ],

                datasets: [

                    {

                        data: [

                            deployedOJT,

                            pendingOJT

                        ],

                        backgroundColor: [

                            "#145214",

                            "#f97316"

                        ],

                        hoverBackgroundColor: [

                            "#1f7a1f",

                            "#fb923c"

                        ],

                        borderWidth: 3,

                        borderColor: "#ffffff"

                    }

                ]

            },

            options: {

                responsive: true,

                maintainAspectRatio: false,

                plugins: {

                    legend: {

                        position: "bottom",

                        labels: {

                            padding: 18,

                            usePointStyle: true,

                            font: {

                                weight: "700"

                            }

                        }

                    },

                    tooltip: {

                        callbacks: {

                            label:
                                function(context) {

                                    const value =
                                        context.raw;

                                    const total =
                                        deployedOJT +
                                        pendingOJT;

                                    const percentage =
                                        total > 0
                                            ? Math.round(
                                                (
                                                    value /
                                                    total
                                                ) * 100
                                            )
                                            : 0;

                                    return (
                                        " " +
                                        context.label +
                                        ": " +
                                        value +
                                        " (" +
                                        percentage +
                                        "%)"
                                    );

                                }

                        }

                    }

                },

                animation: {

                    animateRotate: true,

                    animateScale: true,

                    duration: 900

                }

            }

        }

    );

}


</script>

</body>

</html>