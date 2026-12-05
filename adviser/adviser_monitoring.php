<?php

session_start();
include __DIR__ . "/../db_connect.php";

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


/* =========================================================
   GET STUDENTS
========================================================= */

$students = [];

try {

    $studentsCollection = $conn->selectCollection('students');

    $studentQuery = [];

    if ($department !== '') {
        $studentQuery['department'] = $department;
    }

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

        $students[] = $student;
    }

} catch (Throwable $e) {

    error_log(
        "Adviser monitoring student error: " .
        $e->getMessage()
    );

    $students = [];
}


/* =========================================================
   GET DEPLOYMENTS
========================================================= */

$deployments = [];

try {

    $deploymentsCollection =
        $conn->selectCollection('deployments');

    $deploymentCursor =
        $deploymentsCollection->find([]);

    foreach ($deploymentCursor as $deploymentDoc) {

        $deployment =
            json_decode(
                json_encode($deploymentDoc),
                true
            );

        $deploymentStudentId =
            (string)($deployment['student_id'] ?? '');

        if ($deploymentStudentId !== '') {

            $deployments[$deploymentStudentId] =
                $deployment;
        }
    }

} catch (Throwable $e) {

    error_log(
        "Adviser deployment error: " .
        $e->getMessage()
    );

    $deployments = [];
}


/* =========================================================
   GET TRACKING DATA
========================================================= */

$tracking = [];

try {

    $trackingCollection =
        $conn->selectCollection('ojt_tracking');

    $trackingCursor =
        $trackingCollection->find(
            [],
            [
                'sort' => [
                    'timestamp' => -1
                ]
            ]
        );

    foreach ($trackingCursor as $trackingDoc) {

        $track =
            json_decode(
                json_encode($trackingDoc),
                true
            );

        $trackingStudentId =
            (string)($track['student_id'] ?? '');

        if (
            $trackingStudentId !== '' &&
            !isset($tracking[$trackingStudentId])
        ) {

            $tracking[$trackingStudentId] =
                $track;
        }
    }

} catch (Throwable $e) {

    error_log(
        "Adviser tracking error: " .
        $e->getMessage()
    );

    $tracking = [];
}


/* =========================================================
   BUILD MONITORING DATA
========================================================= */

$monitoringStudents = [];

$totalStudents = count($students);
$deployedCount = 0;
$notDeployedCount = 0;
$trackingCount = 0;

foreach ($students as $student) {

    $studentId =
        (string)($student['student_id'] ?? '');

    if ($studentId === '') {
        continue;
    }

    $firstName =
        (string)($student['first_name'] ?? '');

    $lastName =
        (string)($student['last_name'] ?? '');

    $studentDepartment =
        (string)($student['department'] ?? '');

    $company =
        (string)($student['ojt_company'] ?? '');

    $ojtStatus =
        (string)($student['ojt_status'] ?? '');

    $isDeployed =
        strtolower(trim($ojtStatus)) === 'deployed';

    if ($isDeployed) {
        $deployedCount++;
    } else {
        $notDeployedCount++;
    }


    /* -----------------------------------------------------
       DEPLOYMENT INFORMATION
    ----------------------------------------------------- */

    $deployment =
        $deployments[$studentId] ?? [];

    if ($company === '') {

        $company =
            (string)($deployment['company_name'] ?? '');
    }


    /* -----------------------------------------------------
       COMPANY LOCATION
    ----------------------------------------------------- */

    $companyLatitude =
        $deployment['latitude'] ??
        $student['latitude'] ??
        null;

    $companyLongitude =
        $deployment['longitude'] ??
        $student['longitude'] ??
        null;


    /* -----------------------------------------------------
       STUDENT TRACKING LOCATION
    ----------------------------------------------------- */

    $latestTracking =
        $tracking[$studentId] ?? [];

    $studentLatitude =
        $latestTracking['latitude'] ?? null;

    $studentLongitude =
        $latestTracking['longitude'] ?? null;

    $lastTracking =
        $latestTracking['timestamp'] ?? null;

    if (
        $studentLatitude !== null &&
        $studentLongitude !== null
    ) {

        $trackingCount++;
    }


    $monitoringStudents[] = [

        'student_id' =>
            $studentId,

        'name' =>
            trim($firstName . ' ' . $lastName),

        'department' =>
            $studentDepartment,

        'company' =>
            $company,

        'status' =>
            $isDeployed
                ? 'Deployed'
                : 'Not Deployed',

        'company_latitude' =>
            is_numeric($companyLatitude)
                ? (float)$companyLatitude
                : null,

        'company_longitude' =>
            is_numeric($companyLongitude)
                ? (float)$companyLongitude
                : null,

        'student_latitude' =>
            is_numeric($studentLatitude)
                ? (float)$studentLatitude
                : null,

        'student_longitude' =>
            is_numeric($studentLongitude)
                ? (float)$studentLongitude
                : null,

        'last_tracking' =>
            $lastTracking
    ];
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

<title>
    OJT Monitoring | Adviser | OJTRACK
</title>


<!-- FONT AWESOME -->

<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css"
>


<!-- LEAFLET MAP -->

<link
    rel="stylesheet"
    href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
/>

<script
    src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js">
</script>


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
   LOGOUT
========================================================= */

.logout-btn {

    background:
        linear-gradient(
            135deg,
            #145214,
            #39b54a
        );

    color: white;

    border: none;

    padding: 11px 18px;

    border-radius: 10px;

    cursor: pointer;

    font-weight: 700;

    display: flex;

    align-items: center;

    gap: 8px;

    transition: 0.2s;
}


.logout-btn:hover {

    transform: translateY(-2px);

    box-shadow:
        0 8px 18px rgba(20,82,20,0.2);
}


/* =========================================================
   CARDS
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


/* =========================================================
   MONITORING SECTION
========================================================= */

.monitoring-section {

    background: white;

    padding: 25px;

    border-radius: 18px;

    box-shadow: var(--shadow);

    border:
        1px solid rgba(20,82,20,0.05);

    margin-bottom: 25px;
}


.section-header {

    display: flex;

    justify-content: space-between;

    align-items: center;

    margin-bottom: 20px;

    gap: 15px;
}


.section-header h2 {

    color: var(--green-dark);

    font-size: 20px;

    font-weight: 800;
}


.section-header p {

    color: var(--text-muted);

    font-size: 13px;

    margin-top: 4px;
}


/* =========================================================
   SEARCH
========================================================= */

.search-box {

    position: relative;

    width: 300px;
}


.search-box i {

    position: absolute;

    left: 13px;

    top: 50%;

    transform: translateY(-50%);

    color: #9ca3af;
}


.search-box input {

    width: 100%;

    padding:
        11px 14px 11px 38px;

    border:
        1px solid #dfe7df;

    border-radius: 10px;

    outline: none;

    font-size: 13px;

    transition: 0.2s;
}


.search-box input:focus {

    border-color:
        var(--green-light);

    box-shadow:
        0 0 0 3px rgba(57,181,74,0.1);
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

    min-width: 1000px;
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


/* =========================================================
   STUDENT ID
========================================================= */

.student-id {

    font-weight: 700;

    color: var(--green-dark);
}


/* =========================================================
   STUDENT NAME
========================================================= */

.student-name {

    font-weight: 700;

    color: #1f2937;
}


/* =========================================================
   STATUS
========================================================= */

.status {

    display: inline-flex;

    align-items: center;

    gap: 6px;

    padding: 6px 12px;

    border-radius: 30px;

    font-size: 11px;

    font-weight: 800;

    white-space: nowrap;
}


.status.deployed {

    background:
        #e7f7ea;

    color:
        #176b24;
}


.status.not-deployed {

    background:
        #fff3df;

    color:
        #a35c00;
}


.status.tracking {

    background:
        #e6f4ff;

    color:
        #075985;
}


.status.no-tracking {

    background:
        #f3f4f6;

    color:
        #6b7280;
}


/* =========================================================
   LOCATION BUTTON
========================================================= */

.location-btn {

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

    border: none;

    padding: 9px 14px;

    border-radius: 9px;

    font-size: 12px;

    font-weight: 700;

    cursor: pointer;

    transition: 0.2s;
}


.location-btn:hover {

    transform:
        translateY(-2px);

    box-shadow:
        0 7px 15px rgba(20,82,20,0.2);
}


.location-btn:disabled {

    background: #b8c5b9;

    cursor: not-allowed;

    transform: none;

    box-shadow: none;
}


/* =========================================================
   MAP SECTION
========================================================= */

.map-section {

    background: white;

    padding: 25px;

    border-radius: 18px;

    box-shadow: var(--shadow);

    border:
        1px solid rgba(20,82,20,0.05);
}


.map-header {

    margin-bottom: 15px;
}


.map-header h2 {

    color: var(--green-dark);

    font-size: 20px;

    font-weight: 800;

    margin-bottom: 5px;
}


.map-header p {

    color: var(--text-muted);

    font-size: 13px;
}


#map {

    width: 100%;

    height: 450px;

    border-radius: 15px;

    overflow: hidden;

    border:
        1px solid #e5ece6;
}


/* =========================================================
   MAP INFO
========================================================= */

.map-info {

    margin-top: 15px;

    display: grid;

    grid-template-columns:
        repeat(3, 1fr);

    gap: 15px;
}


.map-info-box {

    background:
        #f7faf7;

    border:
        1px solid #e7eee8;

    border-radius: 12px;

    padding: 15px;
}


.map-info-box span {

    display: block;

    color: var(--text-muted);

    font-size: 11px;

    text-transform: uppercase;

    font-weight: 700;

    margin-bottom: 5px;
}


.map-info-box strong {

    color: var(--green-dark);

    font-size: 13px;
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
   REFRESH INDICATOR
========================================================= */

.refresh-status {

    display: inline-flex;

    align-items: center;

    gap: 7px;

    color: var(--text-muted);

    font-size: 12px;
}


.refresh-dot {

    width: 8px;

    height: 8px;

    background: #39b54a;

    border-radius: 50%;

    animation: pulse 1.5s infinite;
}


@keyframes pulse {

    0% {
        opacity: 1;
    }

    50% {
        opacity: 0.35;
    }

    100% {
        opacity: 1;
    }
}


/* =========================================================
   RESPONSIVE
========================================================= */

@media (max-width: 1000px) {

    .cards {

        grid-template-columns:
            repeat(2, 1fr);
    }

    .map-info {

        grid-template-columns:
            repeat(2, 1fr);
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


    .section-header {

        flex-direction: column;

        align-items: flex-start;
    }


    .search-box {

        width: 100%;
    }


    .map-info {

        grid-template-columns: 1fr;
    }


    #map {

        height: 350px;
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

    <!-- STUDENT EVALUATION -->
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
                OJT Monitoring
            </h1>

            <p>
                Welcome, <?= clean($adviserName) ?>.
                Monitor OJT students under
                <?= clean($department) ?>.
            </p>

        </div>


        <div class="refresh-status">

            <span class="refresh-dot"></span>

            Live Monitoring

        </div>

    </div>



    <!-- ===================================================
         CARDS
    =================================================== -->

    <div class="cards">


        <div class="card">

            <h3>
                Total Students
            </h3>

            <p>
                <?= $totalStudents ?>
            </p>

        </div>


        <div class="card">

            <h3>
                Deployed Students
            </h3>

            <p>
                <?= $deployedCount ?>
            </p>

        </div>


        <div class="card">

            <h3>
                Currently Tracked
            </h3>

            <p>
                <?= $trackingCount ?>
            </p>

        </div>

    </div>



    <!-- ===================================================
         STUDENT MONITORING
    =================================================== -->

    <div class="monitoring-section">


        <div class="section-header">

            <div>

                <h2>
                    Student OJT Monitoring
                </h2>

                <p>
                    Students under the
                    <?= clean($department) ?>
                    department
                </p>

            </div>


            <div class="search-box">

                <i class="fa-solid fa-search"></i>

                <input
                    type="text"
                    id="searchInput"
                    placeholder="Search student..."
                >

            </div>

        </div>



        <div class="table-wrapper">

            <table id="monitoringTable">


                <thead>

                    <tr>

                        <th>
                            Student ID
                        </th>

                        <th>
                            Name
                        </th>

                        <th>
                            Department
                        </th>

                        <th>
                            OJT Company
                        </th>

                        <th>
                            Status
                        </th>

                        <th>
                            Tracking
                        </th>

                        <th>
                            Last Location
                        </th>

                        <th>
                            Action
                        </th>

                    </tr>

                </thead>



                <tbody>


                <?php if (empty($monitoringStudents)): ?>

                    <tr>

                        <td
                            colspan="8"
                            class="empty-state"
                        >

                            <i
                                class="fa-solid fa-location-crosshairs">
                            </i>

                            <h3>
                                No Students Found
                            </h3>

                            <p>
                                There are currently no
                                students available for
                                monitoring.
                            </p>

                        </td>

                    </tr>


                <?php else: ?>


                    <?php foreach ($monitoringStudents as $row): ?>


                        <?php

                        $hasTracking =
                            $row['student_latitude'] !== null &&
                            $row['student_longitude'] !== null;

                        ?>


                        <tr
                            data-student-id="<?= clean($row['student_id']) ?>"
                        >


                            <!-- STUDENT ID -->

                            <td>

                                <span class="student-id">

                                    <?= clean(
                                        $row['student_id']
                                    ) ?>

                                </span>

                            </td>



                            <!-- NAME -->

                            <td>

                                <span class="student-name">

                                    <?= clean(
                                        $row['name']
                                    ) ?>

                                </span>

                            </td>



                            <!-- DEPARTMENT -->

                            <td>

                                <?= clean(
                                    $row['department']
                                ) ?>

                            </td>



                            <!-- COMPANY -->

                            <td>

                                <?= clean(
                                    $row['company'] !== ''
                                        ? $row['company']
                                        : 'Not assigned'
                                ) ?>

                            </td>



                            <!-- STATUS -->

                            <td>

                                <?php if (
                                    strtolower(
                                        $row['status']
                                    ) === 'deployed'
                                ): ?>

                                    <span
                                        class="status deployed"
                                    >

                                        <i
                                            class="fa-solid fa-circle-check">
                                        </i>

                                        Deployed

                                    </span>

                                <?php else: ?>

                                    <span
                                        class="status not-deployed"
                                    >

                                        <i
                                            class="fa-solid fa-clock">
                                        </i>

                                        Not Deployed

                                    </span>

                                <?php endif; ?>

                            </td>



                            <!-- TRACKING -->

                            <td>

                                <?php if ($hasTracking): ?>

                                    <span
                                        class="status tracking"
                                    >

                                        <i
                                            class="fa-solid fa-location-dot">
                                        </i>

                                        Tracking

                                    </span>

                                <?php else: ?>

                                    <span
                                        class="status no-tracking"
                                    >

                                        <i
                                            class="fa-solid fa-location-slash">
                                        </i>

                                        No Data

                                    </span>

                                <?php endif; ?>

                            </td>



                            <!-- LAST LOCATION -->

                            <td>

                                <?php if ($hasTracking): ?>

                                    <?= clean(
                                        number_format(
                                            $row['student_latitude'],
                                            6
                                        )
                                    ) ?>

                                    ,

                                    <?= clean(
                                        number_format(
                                            $row['student_longitude'],
                                            6
                                        )
                                    ) ?>

                                <?php else: ?>

                                    <span
                                        style="color:#9ca3af;"
                                    >
                                        No location
                                    </span>

                                <?php endif; ?>

                            </td>



                            <!-- ACTION -->

                            <td>

                                <button
                                    class="location-btn"
                                    onclick="showStudentLocation(
                                        <?= json_encode($row['student_id']) ?>
                                    )"
                                    <?= !$hasTracking ? 'disabled' : '' ?>
                                >

                                    <i
                                        class="fa-solid fa-map-location-dot">
                                    </i>

                                    View Location

                                </button>

                            </td>


                        </tr>


                    <?php endforeach; ?>


                <?php endif; ?>


                </tbody>

            </table>

        </div>

    </div>



    <!-- ===================================================
         MAP
    =================================================== -->

    <div class="map-section">


        <div class="map-header">

            <h2>
                Student Location Map
            </h2>

            <p>
                Select a student from the monitoring
                table to view their latest location.
            </p>

        </div>


        <div id="map"></div>


        <div class="map-info">


            <div class="map-info-box">

                <span>
                    Student
                </span>

                <strong id="selectedStudent">
                    No student selected
                </strong>

            </div>


            <div class="map-info-box">

                <span>
                    Company
                </span>

                <strong id="selectedCompany">
                    No company selected
                </strong>

            </div>


            <div class="map-info-box">

                <span>
                    Last Update
                </span>

                <strong id="selectedTime">
                    No tracking data
                </strong>

            </div>

        </div>

    </div>


</div>



<script>

/* =========================================================
   STUDENT DATA
========================================================= */

const studentsData =
    <?= json_encode(
        $monitoringStudents,
        JSON_HEX_TAG |
        JSON_HEX_APOS |
        JSON_HEX_AMP |
        JSON_HEX_QUOT
    ) ?>;


/* =========================================================
   MAP INITIALIZATION
========================================================= */

let map;

let studentMarker = null;

let companyMarker = null;

let companyCircle = null;


const defaultLat = 14.0650;

const defaultLng = 121.3250;


map = L.map("map").setView(
    [defaultLat, defaultLng],
    13
);


L.tileLayer(
    "https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png",
    {
        maxZoom: 19,
        attribution:
            '&copy; OpenStreetMap contributors'
    }
).addTo(map);


/* =========================================================
   ICONS
========================================================= */

const studentIcon =
    L.divIcon({

        className: "",

        html:
            '<div style="' +
            'background:#145214;' +
            'width:38px;' +
            'height:38px;' +
            'border-radius:50%;' +
            'display:flex;' +
            'align-items:center;' +
            'justify-content:center;' +
            'color:white;' +
            'border:3px solid white;' +
            'box-shadow:0 3px 10px rgba(0,0,0,.25);' +
            '">' +

            '<i class="fa-solid fa-user" ' +
            'style="font-size:15px;"></i>' +

            '</div>',

        iconSize: [38, 38],

        iconAnchor: [19, 19]

    });


const companyIcon =
    L.divIcon({

        className: "",

        html:
            '<div style="' +
            'background:#39b54a;' +
            'width:38px;' +
            'height:38px;' +
            'border-radius:50%;' +
            'display:flex;' +
            'align-items:center;' +
            'justify-content:center;' +
            'color:white;' +
            'border:3px solid white;' +
            'box-shadow:0 3px 10px rgba(0,0,0,.25);' +
            '">' +

            '<i class="fa-solid fa-building" ' +
            'style="font-size:15px;"></i>' +

            '</div>',

        iconSize: [38, 38],

        iconAnchor: [19, 19]

    });


/* =========================================================
   SHOW STUDENT LOCATION
========================================================= */

function showStudentLocation(studentId)
{

    const student =
        studentsData.find(
            function(item)
            {
                return String(item.student_id) ===
                    String(studentId);
            }
        );


    if (!student) {

        alert(
            "Student information could not be found."
        );

        return;
    }


    if (
        student.student_latitude === null ||
        student.student_longitude === null
    ) {

        alert(
            "No tracking location is available for this student."
        );

        return;
    }


    const studentLat =
        parseFloat(student.student_latitude);

    const studentLng =
        parseFloat(student.student_longitude);


    /* -----------------------------------------------------
       REMOVE OLD MARKERS
    ----------------------------------------------------- */

    if (studentMarker) {

        map.removeLayer(studentMarker);

        studentMarker = null;
    }


    if (companyMarker) {

        map.removeLayer(companyMarker);

        companyMarker = null;
    }


    if (companyCircle) {

        map.removeLayer(companyCircle);

        companyCircle = null;
    }


    /* -----------------------------------------------------
       STUDENT MARKER
    ----------------------------------------------------- */

    studentMarker =
        L.marker(
            [studentLat, studentLng],
            {
                icon: studentIcon
            }
        )
        .addTo(map)
        .bindPopup(
            "<strong>" +
            escapeHtml(student.name) +
            "</strong><br>" +
            "Student ID: " +
            escapeHtml(student.student_id) +
            "<br>" +
            "Current Student Location"
        )
        .openPopup();


    const mapPoints = [
        [studentLat, studentLng]
    ];


    /* -----------------------------------------------------
       COMPANY MARKER
    ----------------------------------------------------- */

    if (
        student.company_latitude !== null &&
        student.company_longitude !== null
    ) {

        const companyLat =
            parseFloat(student.company_latitude);

        const companyLng =
            parseFloat(student.company_longitude);


        companyMarker =
            L.marker(
                [companyLat, companyLng],
                {
                    icon: companyIcon
                }
            )
            .addTo(map)
            .bindPopup(
                "<strong>" +
                escapeHtml(
                    student.company ||
                    "OJT Company"
                ) +
                "</strong><br>" +
                "Company Location"
            );


        companyCircle =
            L.circle(
                [companyLat, companyLng],
                {
                    radius: 50,

                    fillOpacity: 0.12,

                    weight: 2
                }
            )
            .addTo(map);


        mapPoints.push(
            [companyLat, companyLng]
        );
    }


    /* -----------------------------------------------------
       FIT MAP
    ----------------------------------------------------- */

    if (mapPoints.length > 1) {

        map.fitBounds(
            mapPoints,
            {
                padding: [50, 50]
            }
        );

    } else {

        map.setView(
            [studentLat, studentLng],
            17
        );
    }


    /* -----------------------------------------------------
       UPDATE INFORMATION
    ----------------------------------------------------- */

    document.getElementById(
        "selectedStudent"
    ).textContent =
        student.name ||
        student.student_id;


    document.getElementById(
        "selectedCompany"
    ).textContent =
        student.company ||
        "Not assigned";


    document.getElementById(
        "selectedTime"
    ).textContent =
        formatDate(student.last_tracking);
}


/* =========================================================
   DATE FORMAT
========================================================= */

function formatDate(value)
{

    if (!value) {

        return "No tracking data";
    }


    const date =
        new Date(value);


    if (isNaN(date.getTime())) {

        return String(value);
    }


    return date.toLocaleString();
}


/* =========================================================
   HTML ESCAPE
========================================================= */

function escapeHtml(value)
{

    return String(value)
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#039;");
}


/* =========================================================
   SEARCH
========================================================= */

const searchInput =
    document.getElementById(
        "searchInput"
    );


searchInput.addEventListener(
    "keyup",
    function()
    {

        const value =
            this.value
                .toLowerCase()
                .trim();


        const rows =
            document.querySelectorAll(
                "#monitoringTable tbody tr"
            );


        rows.forEach(
            function(row)
            {

                const text =
                    row.innerText
                        .toLowerCase();


                row.style.display =
                    text.includes(value)
                        ? ""
                        : "none";

            }
        );

    }
);


/* =========================================================
   AUTO REFRESH
========================================================= */

setInterval(
    function()
    {

        /*
         * Reload the page every 10 seconds
         * so the adviser receives the newest
         * MongoDB tracking information.
         */

        window.location.reload();

    },
    10000
);

</script>


</body>

</html>