<?php
/* ============================================================
   OJTRACK
   STUDENT ACTIVITY LOG

   FILE:
   activity_log.php

   DATABASE:
   MongoDB Atlas

   FEATURES:
   - Student-only activity history
   - MongoDB compatible
   - Search activities
   - Filter by action
   - Filter by date
   - Expandable activity details
   - Student-specific records
============================================================ */

session_start();

require_once __DIR__ . '/../db_connect.php';

/* ============================================================
   STUDENT SESSION SECURITY
============================================================ */

$student_id = $_SESSION['student_id'] ?? null;

if (!$student_id) {
    header("Location: Landingpage.html");
    exit();
}

$student_id = (string)$student_id;

/* ============================================================
   DATABASE
============================================================ */

$activityCollection =
    getActivityLogsCollection();

$studentsCollection =
    $conn->selectCollection("students");

/* ============================================================
   HELPER FUNCTIONS
============================================================ */

function clean($value): string
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

/* ============================================================
   GET STUDENT INFORMATION
============================================================ */

$student = null;

try {

    $studentDoc =
        $studentsCollection->findOne([
            'student_id' => $student_id
        ]);

    if ($studentDoc) {

        $student = json_decode(
            json_encode($studentDoc),
            true
        );
    }

} catch (Throwable $e) {

    error_log(
        "Student activity log student lookup error: " .
        $e->getMessage()
    );
}

/* ============================================================
   STUDENT NAME
============================================================ */

$studentName = 'Student';

if (is_array($student)) {

    $studentName =
        trim(
            (string)(
                $student['full_name']
                ?? ''
            )
        );

    if ($studentName === '') {

        $firstName =
            trim(
                (string)(
                    $student['first_name']
                    ?? ''
                )
            );

        $middleName =
            trim(
                (string)(
                    $student['middle_name']
                    ?? ''
                )
            );

        $lastName =
            trim(
                (string)(
                    $student['last_name']
                    ?? ''
                )
            );

        $studentName =
            trim(
                $firstName .
                ' ' .
                $middleName .
                ' ' .
                $lastName
            );
    }
}

if ($studentName === '') {
    $studentName = $student_id;
}

/* ============================================================
   STUDENT DEPARTMENT
============================================================ */

$department = '';

if (is_array($student)) {

    $department =
        (string)(
            $student['department']
            ?? ''
        );
}

/* ============================================================
   FORMAT DATE
============================================================ */

function formatActivityDate($date): string
{
    try {

        if (
            $date instanceof
            MongoDB\BSON\UTCDateTime
        ) {

            return $date
                ->toDateTime()
                ->setTimezone(
                    new DateTimeZone(
                        'Asia/Manila'
                    )
                )
                ->format(
                    'M d, Y h:i A'
                );
        }

        if (
            $date instanceof
            DateTimeInterface
        ) {

            return $date
                ->setTimezone(
                    new DateTimeZone(
                        'Asia/Manila'
                    )
                )
                ->format(
                    'M d, Y h:i A'
                );
        }

        if (
            is_string($date)
            &&
            $date !== ''
        ) {

            $dt =
                new DateTime($date);

            $dt->setTimezone(
                new DateTimeZone(
                    'Asia/Manila'
                )
            );

            return $dt->format(
                'M d, Y h:i A'
            );
        }

    } catch (Throwable $e) {

        // Ignore invalid date
    }

    return 'Unknown date';
}

/* ============================================================
   GET DATE OBJECT
============================================================ */

function getActivityDateObject($date): ?DateTime
{
    try {

        if (
            $date instanceof
            MongoDB\BSON\UTCDateTime
        ) {

            return $date
                ->toDateTime()
                ->setTimezone(
                    new DateTimeZone(
                        'Asia/Manila'
                    )
                );
        }

        if (
            $date instanceof
            DateTimeInterface
        ) {

            $dt =
                new DateTime(
                    $date->format(
                        DateTime::ATOM
                    )
                );

            $dt->setTimezone(
                new DateTimeZone(
                    'Asia/Manila'
                )
            );

            return $dt;
        }

        if (
            is_string($date)
            &&
            $date !== ''
        ) {

            $dt =
                new DateTime($date);

            $dt->setTimezone(
                new DateTimeZone(
                    'Asia/Manila'
                )
            );

            return $dt;
        }

    } catch (Throwable $e) {

        return null;
    }

    return null;
}

/* ============================================================
   FILTERS
============================================================ */

$search =
    trim(
        $_GET['search'] ?? ''
    );

$actionFilter =
    trim(
        $_GET['action'] ?? ''
    );

$dateFilter =
    trim(
        $_GET['date'] ?? ''
    );

/* ============================================================
   BASE QUERY
============================================================ */

/*
   Student activity logs can be stored using different
   field names depending on which page created the log.

   We support:
   - target_user
   - student_id
   - user
   - username
*/

$studentIdentityQuery = [
    '$or' => [

        [
            'target_user' =>
                $student_id
        ],

        [
            'student_id' =>
                $student_id
        ],

        [
            'user' =>
                $student_id
        ],

        [
            'username' =>
                $student_id
        ]
    ]
];

$andConditions = [];

/* ============================================================
   STUDENT FILTER
============================================================ */

$andConditions[] =
    $studentIdentityQuery;

/* ============================================================
   SEARCH
============================================================ */

if ($search !== '') {

    $andConditions[] = [

        '$or' => [

            [
                'action' => [
                    '$regex' =>
                        $search,
                    '$options' =>
                        'i'
                ]
            ],

            [
                'description' => [
                    '$regex' =>
                        $search,
                    '$options' =>
                        'i'
                ]
            ],

            [
                'details' => [
                    '$regex' =>
                        $search,
                    '$options' =>
                        'i'
                ]
            ],

            [
                'target_user' => [
                    '$regex' =>
                        $search,
                    '$options' =>
                        'i'
                ]
            ]
        ]
    ];
}

/* ============================================================
   ACTION FILTER
============================================================ */

if ($actionFilter !== '') {

    $andConditions[] = [

        'action' =>
            $actionFilter
    ];
}

/* ============================================================
   DATE FILTER
============================================================ */

if ($dateFilter !== '') {

    try {

        $selectedDate =
            new DateTime(
                $dateFilter,
                new DateTimeZone(
                    'Asia/Manila'
                )
            );

        $startOfDay =
            clone $selectedDate;

        $startOfDay->setTime(
            0,
            0,
            0
        );

        $endOfDay =
            clone $selectedDate;

        $endOfDay->setTime(
            23,
            59,
            59
        );

        $andConditions[] = [

            'created_at' => [

                '$gte' =>
                    new MongoDB\BSON\UTCDateTime(
                        $startOfDay
                            ->getTimestamp()
                        * 1000
                    ),

                '$lte' =>
                    new MongoDB\BSON\UTCDateTime(
                        $endOfDay
                            ->getTimestamp()
                        * 1000
                    )
            ]
        ];

    } catch (Throwable $e) {

        // Ignore invalid date
    }
}

/* ============================================================
   FINAL QUERY
============================================================ */

$query = [

    '$and' =>
        $andConditions
];

/* ============================================================
   FETCH ACTIVITIES
============================================================ */

$activities = [];

try {

    $cursor =
        $activityCollection->find(

            $query,

            [
                'sort' => [
                    'created_at' => -1
                ],

                'limit' => 300
            ]
        );

    foreach ($cursor as $document) {

        $activity =
            json_decode(
                json_encode($document),
                true
            );

        if (is_array($activity)) {

            $activities[] =
                $activity;
        }
    }

} catch (Throwable $e) {

    error_log(
        "Student activity log error: " .
        $e->getMessage()
    );

    $activities = [];
}

/* ============================================================
   STATISTICS
============================================================ */

$totalActivities =
    count($activities);

$todayActivities = 0;

$documentActivities = 0;

$ojtActivities = 0;

$today =
    new DateTime(
        'today',
        new DateTimeZone(
            'Asia/Manila'
        )
    );

foreach ($activities as $activity) {

    /* ---------------------------------------------
       DATE
    --------------------------------------------- */

    $dateObject =
        getActivityDateObject(
            $activity['created_at']
            ?? null
        );

    if ($dateObject) {

        if (
            $dateObject->format(
                'Y-m-d'
            )
            ===
            $today->format(
                'Y-m-d'
            )
        ) {

            $todayActivities++;
        }
    }

    /* ---------------------------------------------
       ACTION
    --------------------------------------------- */

    $action =
        strtolower(
            (string)(
                $activity['action']
                ?? ''
            )
        );

    $description =
        strtolower(
            (string)(
                $activity['description']
                ?? ''
            )
        );

    /* ---------------------------------------------
       DOCUMENT ACTIVITIES
    --------------------------------------------- */

    if (
        str_contains(
            $action,
            'document'
        )
        ||
        str_contains(
            $description,
            'document'
        )
        ||
        str_contains(
            $action,
            'upload'
        )
        ||
        str_contains(
            $description,
            'upload'
        )
    ) {

        $documentActivities++;
    }

    /* ---------------------------------------------
       OJT ACTIVITIES
    --------------------------------------------- */

    if (
        str_contains(
            $action,
            'ojt'
        )
        ||
        str_contains(
            $description,
            'ojt'
        )
        ||
        str_contains(
            $action,
            'deployment'
        )
        ||
        str_contains(
            $description,
            'deployment'
        )
        ||
        str_contains(
            $action,
            'location'
        )
        ||
        str_contains(
            $description,
            'location'
        )
        ||
        str_contains(
            $action,
            'tracking'
        )
        ||
        str_contains(
            $description,
            'tracking'
        )
    ) {

        $ojtActivities++;
    }
}

/* ============================================================
   GET AVAILABLE ACTIONS
============================================================ */

$availableActions = [];

try {

    $actionCursor =
        $activityCollection->find(

            $studentIdentityQuery,

            [
                'projection' => [
                    'action' => 1
                ]
            ]
        );

    foreach (
        $actionCursor as $doc
    ) {

        $action =
            (string)(
                $doc['action']
                ?? ''
            );

        if ($action !== '') {

            $availableActions[
                $action
            ] = true;
        }
    }

} catch (Throwable $e) {

    // Ignore
}

$availableActions =
    array_keys(
        $availableActions
    );

sort($availableActions);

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
    Activity Log | OJTRACK
</title>

<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css"
>

<style>

/* ============================================================
   GLOBAL
============================================================ */

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

html {
    scroll-behavior: smooth;
}

body {

    font-family:
        Inter,
        system-ui,
        -apple-system,
        "Segoe UI",
        Roboto,
        Arial,
        sans-serif;

    min-height: 100vh;

    color: #1f2937;

    background:
        linear-gradient(
            135deg,
            #edf8ef 0%,
            #f7fbf8 50%,
            #eef7f0 100%
        );
}

/* ============================================================
   MAIN CONTAINER
============================================================ */

.container {

    width: min(
        1150px,
        calc(100% - 40px)
    );

    margin: 35px auto 50px;
}

/* ============================================================
   HEADER
============================================================ */

.header {

    background: white;

    border-radius: 18px;

    padding: 25px 30px;

    margin-bottom: 25px;

    box-shadow:
        0 8px 25px
        rgba(20,82,20,.08);

    border:
        1px solid
        #e5eee6;

    display: flex;

    align-items: center;

    justify-content: space-between;

    gap: 20px;
}

.header-left {

    display: flex;

    align-items: center;

    gap: 15px;
}

.logo-icon {

    width: 52px;
    height: 52px;

    border-radius: 15px;

    display: flex;

    align-items: center;
    justify-content: center;

    color: white;

    background:
        linear-gradient(
            135deg,
            #145214,
            #39b54a
        );

    font-size: 22px;

    box-shadow:
        0 6px 15px
        rgba(20,82,20,.15);
}

.header h1 {

    color: #145214;

    font-size: 25px;

    font-weight: 800;

    margin-bottom: 4px;
}

.header p {

    color: #748077;

    font-size: 13px;
}

/* ============================================================
   STUDENT PROFILE
============================================================ */

.student-info {

    display: flex;

    align-items: center;

    gap: 11px;
}

.student-avatar {

    width: 42px;
    height: 42px;

    border-radius: 50%;

    background:
        #eaf7ea;

    color: #145214;

    display: flex;

    align-items: center;
    justify-content: center;

    font-size: 16px;
}

.student-text strong {

    display: block;

    color: #26362a;

    font-size: 13px;
}

.student-text span {

    display: block;

    color: #829086;

    font-size: 11px;

    margin-top: 2px;
}

/* ============================================================
   BACK BUTTON
============================================================ */

.back-button {

    display: inline-flex;

    align-items: center;

    gap: 8px;

    text-decoration: none;

    color: #145214;

    background: white;

    border:
        1px solid
        #dfe9e0;

    border-radius: 10px;

    padding:
        10px 15px;

    font-size: 13px;

    font-weight: 700;

    margin-bottom: 20px;

    transition: .2s;
}

.back-button:hover {

    background: #eaf7ea;

    transform:
        translateX(-2px);
}

/* ============================================================
   STATISTICS
============================================================ */

.stats {

    display: grid;

    grid-template-columns:
        repeat(4, 1fr);

    gap: 18px;

    margin-bottom: 22px;
}

.stat-card {

    background: white;

    border:
        1px solid
        #e4eee5;

    border-radius: 16px;

    padding: 20px;

    box-shadow:
        0 8px 25px
        rgba(20,82,20,.07);

    display: flex;

    align-items: center;

    gap: 14px;

    transition: .25s;
}

.stat-card:hover {

    transform:
        translateY(-3px);

    box-shadow:
        0 12px 28px
        rgba(20,82,20,.11);
}

.stat-icon {

    width: 46px;
    height: 46px;

    border-radius: 13px;

    background: #eaf7ea;

    color: #1f7a1f;

    display: flex;

    align-items: center;
    justify-content: center;

    font-size: 18px;
}

.stat-label {

    font-size: 11px;

    color: #7b887d;

    font-weight: 600;

    margin-bottom: 4px;
}

.stat-number {

    font-size: 22px;

    font-weight: 800;

    color: #145214;
}

/* ============================================================
   MAIN CARD
============================================================ */

.activity-card {

    background: white;

    border:
        1px solid
        #e4eee5;

    border-radius: 18px;

    box-shadow:
        0 8px 25px
        rgba(20,82,20,.08);

    overflow: hidden;
}

/* ============================================================
   CARD HEADER
============================================================ */

.card-header {

    padding: 22px 25px;

    display: flex;

    align-items: center;

    justify-content: space-between;

    border-bottom:
        1px solid
        #e7eee8;

    gap: 15px;
}

.card-title {

    display: flex;

    align-items: center;

    gap: 11px;
}

.card-title-icon {

    width: 40px;
    height: 40px;

    border-radius: 11px;

    background: #eaf7ea;

    color: #1f7a1f;

    display: flex;

    align-items: center;
    justify-content: center;
}

.card-title h2 {

    color: #145214;

    font-size: 18px;

    margin-bottom: 3px;
}

.card-title p {

    color: #7b887d;

    font-size: 12px;
}

/* ============================================================
   FILTER BAR
============================================================ */

.filters {

    padding: 18px 25px;

    background: #f8fbf8;

    border-bottom:
        1px solid
        #e7eee8;

    display: grid;

    grid-template-columns:
        1fr
        180px
        155px
        auto;

    gap: 10px;
}

.search-box {

    position: relative;
}

.search-box i {

    position: absolute;

    left: 13px;

    top: 50%;

    transform:
        translateY(-50%);

    color: #8a978d;

    font-size: 13px;
}

.filters input,
.filters select {

    width: 100%;

    height: 42px;

    border:
        1px solid
        #dbe6dc;

    border-radius: 10px;

    background: white;

    color: #354438;

    outline: none;

    font-size: 13px;

    padding: 0 12px;
}

.search-box input {

    padding-left: 38px;
}

.filters input:focus,
.filters select:focus {

    border-color:
        #39b54a;

    box-shadow:
        0 0 0 3px
        rgba(57,181,74,.10);
}

.filter-btn {

    height: 42px;

    padding:
        0 17px;

    border: none;

    border-radius: 10px;

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );

    color: white;

    cursor: pointer;

    font-size: 13px;

    font-weight: 700;

    transition: .2s;
}

.filter-btn:hover {

    transform:
        translateY(-1px);
}

.clear-btn {

    height: 42px;

    padding:
        0 15px;

    display: flex;

    align-items: center;
    justify-content: center;

    border:
        1px solid
        #dbe6dc;

    border-radius: 10px;

    background: white;

    color: #5e7061;

    text-decoration: none;

    font-size: 13px;

    font-weight: 700;
}

.clear-btn:hover {

    background: #edf6ee;
}

/* ============================================================
   ACTIVITY LIST
============================================================ */

.activity-list {

    padding:
        8px 25px 25px;
}

.activity {

    display: flex;

    align-items: flex-start;

    gap: 15px;

    padding:
        18px 5px;

    border-bottom:
        1px solid
        #edf2ed;

    cursor: pointer;

    transition: .2s;
}

.activity:last-child {

    border-bottom: none;
}

.activity:hover {

    background: #fbfdfb;

    border-radius: 10px;
}

.activity-icon {

    width: 43px;
    height: 43px;

    flex-shrink: 0;

    border-radius: 12px;

    background: #eaf7ea;

    color: #1f7a1f;

    display: flex;

    align-items: center;
    justify-content: center;

    font-size: 16px;
}

.activity-content {

    flex: 1;

    min-width: 0;
}

.activity-header-row {

    display: flex;

    align-items: center;

    justify-content: space-between;

    gap: 15px;
}

.activity-action {

    color: #28412c;

    font-size: 14px;

    font-weight: 800;
}

.activity-date {

    color: #89958b;

    font-size: 11px;

    white-space: nowrap;
}

.activity-description {

    color: #6c796e;

    font-size: 13px;

    line-height: 1.5;

    margin-top: 5px;
}

.activity-badge {

    display: inline-flex;

    align-items: center;

    gap: 5px;

    background: #f0f6f1;

    color: #5c715f;

    padding:
        5px 9px;

    border-radius: 20px;

    font-size: 10px;

    font-weight: 700;

    margin-top: 9px;
}

/* ============================================================
   DETAILS
============================================================ */

.activity-details {

    display: none;

    margin-top: 13px;

    padding: 14px 15px;

    border-radius: 11px;

    background: #f7faf7;

    border:
        1px solid
        #e1ebe2;

    color: #5c695e;

    font-size: 12px;

    line-height: 1.8;
}

.activity.open
.activity-details {

    display: block;
}

.detail-label {

    color: #315735;

    font-weight: 800;
}

/* ============================================================
   EMPTY STATE
============================================================ */

.empty-state {

    padding:
        65px 20px;

    text-align: center;

    color: #7d8b80;
}

.empty-icon {

    width: 65px;
    height: 65px;

    margin:
        0 auto 15px;

    border-radius: 18px;

    background: #eaf7ea;

    color: #39b54a;

    display: flex;

    align-items: center;
    justify-content: center;

    font-size: 25px;
}

.empty-state h3 {

    color: #456048;

    font-size: 16px;

    margin-bottom: 5px;
}

.empty-state p {

    font-size: 13px;
}

/* ============================================================
   RESPONSIVE
============================================================ */

@media (max-width: 1000px) {

    .stats {

        grid-template-columns:
            repeat(2, 1fr);
    }

    .filters {

        grid-template-columns:
            1fr
            1fr;
    }
}

@media (max-width: 700px) {

    .container {

        width:
            calc(100% - 24px);

        margin-top: 20px;
    }

    .header {

        flex-direction: column;

        align-items: flex-start;

        padding: 20px;
    }

    .student-info {

        width: 100%;
    }

    .stats {

        grid-template-columns: 1fr;
    }

    .filters {

        grid-template-columns: 1fr;

        padding: 15px;
    }

    .card-header {

        padding: 18px;
    }

    .activity-list {

        padding:
            5px 15px 20px;
    }

    .activity-header-row {

        flex-direction: column;

        align-items: flex-start;

        gap: 4px;
    }

    .activity-date {

        white-space: normal;
    }
}

</style>

</head>

<body>

<div class="container">

    <!-- ========================================================
         HEADER
    ======================================================== -->

    <div class="header">

        <div class="header-left">

            <div class="logo-icon">

                <i class="fas fa-location-dot"></i>

            </div>

            <div>

                <h1>
                    OJTRACK SYSTEM
                </h1>

                <p>
                    Student Activity History
                </p>

            </div>

        </div>

        <div class="student-info">

            <div class="student-avatar">

                <i class="fas fa-user"></i>

            </div>

            <div class="student-text">

                <strong>
                    <?= clean($studentName) ?>
                </strong>

                <span>
                    <?= clean($student_id) ?>

                    <?php if ($department !== ''): ?>

                        • <?= clean($department) ?>

                    <?php endif; ?>

                </span>

            </div>

        </div>

    </div>

    <!-- ========================================================
         BACK
    ======================================================== -->

    <a
        href="homepage.php"
        class="back-button"
    >

        <i class="fas fa-arrow-left"></i>

        Back to Homepage

    </a>

    <!-- ========================================================
         STATISTICS
    ======================================================== -->

    <div class="stats">

        <div class="stat-card">

            <div class="stat-icon">

                <i class="fas fa-list-check"></i>

            </div>

            <div>

                <div class="stat-label">
                    Total Activities
                </div>

                <div class="stat-number">
                    <?= number_format($totalActivities) ?>
                </div>

            </div>

        </div>

        <div class="stat-card">

            <div class="stat-icon">

                <i class="fas fa-calendar-day"></i>

            </div>

            <div>

                <div class="stat-label">
                    Today's Activities
                </div>

                <div class="stat-number">
                    <?= number_format($todayActivities) ?>
                </div>

            </div>

        </div>

        <div class="stat-card">

            <div class="stat-icon">

                <i class="fas fa-file-lines"></i>

            </div>

            <div>

                <div class="stat-label">
                    Document Activities
                </div>

                <div class="stat-number">
                    <?= number_format($documentActivities) ?>
                </div>

            </div>

        </div>

        <div class="stat-card">

            <div class="stat-icon">

                <i class="fas fa-location-crosshairs"></i>

            </div>

            <div>

                <div class="stat-label">
                    OJT Activities
                </div>

                <div class="stat-number">
                    <?= number_format($ojtActivities) ?>
                </div>

            </div>

        </div>

    </div>

    <!-- ========================================================
         ACTIVITY CARD
    ======================================================== -->

    <section class="activity-card">

        <div class="card-header">

            <div class="card-title">

                <div class="card-title-icon">

                    <i class="fas fa-clock-rotate-left"></i>

                </div>

                <div>

                    <h2>
                        My Activity History
                    </h2>

                    <p>
                        Your recent activities in OJTRACK
                    </p>

                </div>

            </div>

        </div>

        <!-- ====================================================
             FILTERS
        ==================================================== -->

        <form
            method="GET"
            class="filters"
        >

            <div class="search-box">

                <i class="fas fa-search"></i>

                <input
                    type="text"
                    name="search"
                    value="<?= clean($search) ?>"
                    placeholder="Search activities..."
                >

            </div>

            <select name="action">

                <option value="">
                    All Actions
                </option>

                <?php foreach (
                    $availableActions
                    as $action
                ): ?>

                    <option
                        value="<?= clean($action) ?>"
                        <?= (
                            $actionFilter === $action
                            ? 'selected'
                            : ''
                        ) ?>
                    >

                        <?= clean($action) ?>

                    </option>

                <?php endforeach; ?>

            </select>

            <input
                type="date"
                name="date"
                value="<?= clean($dateFilter) ?>"
            >

            <div
                style="
                    display:flex;
                    gap:8px;
                "
            >

                <button
                    type="submit"
                    class="filter-btn"
                >

                    <i class="fas fa-filter"></i>

                    Filter

                </button>

                <a
                    href="activity_log.php"
                    class="clear-btn"
                >
                    Clear
                </a>

            </div>

        </form>

        <!-- ====================================================
             ACTIVITY LIST
        ==================================================== -->

        <div class="activity-list">

            <?php if (
                empty($activities)
            ): ?>

                <div class="empty-state">

                    <div class="empty-icon">

                        <i class="fas fa-clock"></i>

                    </div>

                    <h3>
                        No Activity Found
                    </h3>

                    <p>
                        Your activity history will appear here.
                    </p>

                </div>

            <?php else: ?>

                <?php foreach (
                    $activities
                    as $activity
                ): ?>

                    <?php

                    $action =
                        (string)(
                            $activity['action']
                            ?? 'Activity'
                        );

                    $description =
                        (string)(
                            $activity['description']
                            ?? 'No description available.'
                        );

                    $targetUser =
                        (string)(
                            $activity['target_user']
                            ?? $student_id
                        );

                    $targetRole =
                        (string)(
                            $activity['target_role']
                            ?? 'Student'
                        );

                    $createdBy =
                        (string)(
                            $activity['created_by']
                            ?? 'System'
                        );

                    $ipAddress =
                        (string)(
                            $activity['ip_address']
                            ?? 'Not recorded'
                        );

                    $details =
                        (string)(
                            $activity['details']
                            ?? ''
                        );

                    $createdAt =
                        formatActivityDate(
                            $activity['created_at']
                            ?? null
                        );

                    /* -----------------------------------------
                       ICON
                    ----------------------------------------- */

                    $lowerAction =
                        strtolower(
                            $action
                        );

                    $icon =
                        'fa-clock-rotate-left';

                    if (
                        str_contains(
                            $lowerAction,
                            'login'
                        )
                    ) {

                        $icon =
                            'fa-right-to-bracket';

                    } elseif (
                        str_contains(
                            $lowerAction,
                            'logout'
                        )
                    ) {

                        $icon =
                            'fa-right-from-bracket';

                    } elseif (
                        str_contains(
                            $lowerAction,
                            'document'
                        )
                        ||
                        str_contains(
                            $lowerAction,
                            'upload'
                        )
                    ) {

                        $icon =
                            'fa-file-arrow-up';

                    } elseif (
                        str_contains(
                            $lowerAction,
                            'deployment'
                        )
                        ||
                        str_contains(
                            $lowerAction,
                            'ojt'
                        )
                    ) {

                        $icon =
                            'fa-briefcase';

                    } elseif (
                        str_contains(
                            $lowerAction,
                            'location'
                        )
                        ||
                        str_contains(
                            $lowerAction,
                            'tracking'
                        )
                    ) {

                        $icon =
                            'fa-location-dot';

                    } elseif (
                        str_contains(
                            $lowerAction,
                            'evaluation'
                        )
                    ) {

                        $icon =
                            'fa-clipboard-check';

                    } elseif (
                        str_contains(
                            $lowerAction,
                            'password'
                        )
                    ) {

                        $icon =
                            'fa-lock';

                    } elseif (
                        str_contains(
                            $lowerAction,
                            'update'
                        )
                        ||
                        str_contains(
                            $lowerAction,
                            'edit'
                        )
                    ) {

                        $icon =
                            'fa-pen';
                    }

                    ?>

                    <div
                        class="activity"
                        onclick="toggleActivity(this)"
                    >

                        <div class="activity-icon">

                            <i
                                class="fas <?= clean($icon) ?>"
                            ></i>

                        </div>

                        <div class="activity-content">

                            <div class="activity-header-row">

                                <div class="activity-action">

                                    <?= clean($action) ?>

                                </div>

                                <div class="activity-date">

                                    <?= clean($createdAt) ?>

                                </div>

                            </div>

                            <div class="activity-description">

                                <?= clean($description) ?>

                            </div>

                            <span class="activity-badge">

                                <i class="fas fa-user"></i>

                                <?= clean($student_id) ?>

                            </span>

                            <div class="activity-details">

                                <div>

                                    <span class="detail-label">
                                        Action:
                                    </span>

                                    <?= clean($action) ?>

                                </div>

                                <div>

                                    <span class="detail-label">
                                        Description:
                                    </span>

                                    <?= clean($description) ?>

                                </div>

                                <div>

                                    <span class="detail-label">
                                        Student ID:
                                    </span>

                                    <?= clean($targetUser) ?>

                                </div>

                                <div>

                                    <span class="detail-label">
                                        Role:
                                    </span>

                                    <?= clean($targetRole) ?>

                                </div>

                                <div>

                                    <span class="detail-label">
                                        Date:
                                    </span>

                                    <?= clean($createdAt) ?>

                                </div>

                                <div>

                                    <span class="detail-label">
                                        Recorded By:
                                    </span>

                                    <?= clean($createdBy) ?>

                                </div>

                                <?php if (
                                    $details !== ''
                                ): ?>

                                    <div>

                                        <span class="detail-label">
                                            Details:
                                        </span>

                                        <?= clean($details) ?>

                                    </div>

                                <?php endif; ?>

                            </div>

                        </div>

                    </div>

                <?php endforeach; ?>

            <?php endif; ?>

        </div>

    </section>

</div>

<script>

/* ============================================================
   ACTIVITY EXPAND / COLLAPSE
============================================================ */

function toggleActivity(element) {

    element.classList.toggle(
        "open"
    );
}

/* ============================================================
   PREVENT FORM BUTTON CLICKS FROM TOGGLING ACTIVITY
============================================================ */

document
    .querySelector(".filters")
    ?.addEventListener(
        "click",
        function(event) {

            event.stopPropagation();

        }
    );

</script>

</body>

</html>