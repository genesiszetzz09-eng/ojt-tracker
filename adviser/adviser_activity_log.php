<?php
/* ============================================================
   OJTRACK - ADVISER ACTIVITY LOG
   FILE: adviser_activity_log.php
   DATABASE: MongoDB Atlas
============================================================ */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

include __DIR__ . "/../db_connect.php";

/* ============================================================
   SESSION SECURITY
============================================================ */

if (!isset($_SESSION['adviser']) || !isset($_SESSION['department'])) {
    header("Location: adviserlogin.php");
    exit();
}

$adviserSession = $_SESSION['adviser'];
$department = (string)($_SESSION['department'] ?? '');

/* ============================================================
   DATABASE
============================================================ */

$activeActivityCollection = getActivityLogsCollection();
$archiveActivityCollection = getActivityLogArchiveCollection();
$archiveView = ($_GET['view'] ?? '') === 'archived';
$activityCollection = $archiveView
    ? $archiveActivityCollection
    : $activeActivityCollection;

/* ============================================================
   HELPERS
============================================================ */

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function getAdviserName($session): string
{
    if (is_array($session)) {

        return (string)(
            $session['full_name']
            ?? $session['name']
            ?? $session['username']
            ?? $session['adviser_name']
            ?? 'Adviser'
        );
    }

    return (string)$session;
}

function formatActivityDate($date): string
{
    try {

        if ($date instanceof MongoDB\BSON\UTCDateTime) {

            return $date
                ->toDateTime()
                ->setTimezone(
                    new DateTimeZone('Asia/Manila')
                )
                ->format('M d, Y h:i A');
        }

        if ($date instanceof DateTimeInterface) {

            return $date
                ->setTimezone(
                    new DateTimeZone('Asia/Manila')
                )
                ->format('M d, Y h:i A');
        }

        if (is_string($date) && $date !== '') {

            $dt = new DateTime($date);

            $dt->setTimezone(
                new DateTimeZone('Asia/Manila')
            );

            return $dt->format('M d, Y h:i A');
        }

    } catch (Throwable $e) {
        // Ignore formatting errors
    }

    return 'Unknown date';
}

function getActivityDateObject($date): ?DateTime
{
    try {

        if ($date instanceof MongoDB\BSON\UTCDateTime) {

            return $date
                ->toDateTime()
                ->setTimezone(
                    new DateTimeZone('Asia/Manila')
                );
        }

        if ($date instanceof DateTimeInterface) {

            return new DateTime(
                $date->format(DateTime::ATOM)
            );
        }

        if (is_string($date) && $date !== '') {

            $dt = new DateTime($date);

            $dt->setTimezone(
                new DateTimeZone('Asia/Manila')
            );

            return $dt;
        }

    } catch (Throwable $e) {
        return null;
    }

    return null;
}

/* ============================================================
   CURRENT ADVISER NAME
============================================================ */

$adviserName = getAdviserName($adviserSession);
$adviserId = resolveActivityActorId('adviser', $adviserName);
$ownerQuery = $adviserId !== null
    ? [
        '$or' => [
            ['adviser_id' => $adviserId],
            ['adviser_Id' => $adviserId],
        ],
    ]
    : null;

if ($ownerQuery === null) {
    $ownerQuery = ['_id' => ['$exists' => false]];
}

/* ============================================================
   ARCHIVE ACTIONS
============================================================ */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = (string)($_POST['action'] ?? '');

    try {
        if ($postAction === 'archive_logs') {
            $archivedCount = archiveActivityLogs($ownerQuery);
            $_SESSION['adviser_activity_success'] =
                number_format($archivedCount) . ' activity log(s) archived.';
            header('Location: adviser_activity_log.php?view=archived');
            exit();
        }

        if ($postAction === 'restore_log') {
            $restored = restoreActivityLog(
                trim((string)($_POST['log_id'] ?? '')),
                $ownerQuery
            );
            $_SESSION['adviser_activity_success'] = $restored
                ? 'Activity log restored to active logs.'
                : 'This activity log was not found in your archive.';
            header('Location: adviser_activity_log.php?view=archived');
            exit();
        }
    } catch (Throwable $e) {
        error_log('Unable to update adviser activity logs: ' . $e->getMessage());
        $_SESSION['adviser_activity_error'] = 'Unable to update your activity logs.';
        header('Location: adviser_activity_log.php' . ($archiveView ? '?view=archived' : ''));
        exit();
    }
}

/* ============================================================
   FILTERS
============================================================ */

$search = trim($_GET['search'] ?? '');
$archiveStateFilter = $archiveView
    ? [
        '$or' => [
            ['archived_at' => ['$ne' => null]],
            ['archived' => true]
        ]
    ]
    : [
        '$and' => [
            [
                '$or' => [
                    ['archived_at' => null],
                    ['archived_at' => ['$exists' => false]]
                ]
            ],
            ['archived' => ['$ne' => true]]
        ]
    ];

/* ============================================================
   SEARCH FILTER
============================================================ */

$andConditions = [$ownerQuery, $archiveStateFilter];

$query = [
    '$and' => $andConditions
];

/* ============================================================
   FETCH ACTIVITIES
============================================================ */

$activities = [];
$activityLoadError = '';

try {

    if ($adviserId === null) {
        throw new RuntimeException('Unable to resolve the signed-in adviser account ID.');
    }

    $cursor = $activityCollection->find(
        $query,
        [
            'sort' => [
                'date' => -1,
                'created' => -1
            ],
            'limit' => 300
        ]
    );

    foreach ($cursor as $document) {

        $activities[] = $document;
    }

    if ($archiveView) {
        $legacyArchiveQuery = [
            '$and' => [
                $ownerQuery,
                [
                    '$or' => [
                        ['archived_at' => ['$ne' => null]],
                        ['archived' => true],
                    ],
                ],
            ],
        ];
        foreach ($activeActivityCollection->find($legacyArchiveQuery, [
            'sort' => ['date' => -1, 'created' => -1, '_id' => -1],
            'limit' => 300,
        ]) as $legacyActivity) {
            $activities[] = $legacyActivity;
        }
    }

} catch (Throwable $e) {

    $activities = [];
    error_log('Unable to load adviser activity logs: ' . $e->getMessage());
    $activityLoadError = 'Your activity logs could not be loaded. Please try again.';
}

$activityTableLogs = [];
$getActivityField = static function ($activity, array $fields, string $default = ''): string {
    foreach ($fields as $field) {
        if (isset($activity[$field]) && is_scalar($activity[$field])) {
            $value = trim((string)$activity[$field]);
            if ($value !== '') {
                return $value;
            }
        }
    }

    return $default;
};
$normalizeActivityAction = static function (string $action): string {
    $normalized = strtolower(trim($action));

    if (in_array($normalized, ['ojt approved', 'company assigned', 'company set'], true)) {
        return 'Set Company';
    }
    if (in_array($normalized, ['ojt rejected', 'ojt declined', 'deployment rejected'], true)) {
        return 'Decline';
    }
    if ($normalized === 'company created') {
        return 'Add';
    }
    if ($normalized === 'company updated') {
        return 'Edit';
    }
    if ($normalized === 'documents approved') {
        return 'Approve Documents';
    }
    if ($normalized === 'documents rejected') {
        return 'Decline';
    }

    return trim($action) !== '' ? trim($action) : 'Activity';
};
foreach ($activities as $activity) {
    $logId = isset($activity['_id']) && $activity['_id'] instanceof MongoDB\BSON\ObjectId
        ? (string)$activity['_id']
        : '';
    if ($logId === '') {
        continue;
    }

    $dateValue = $activity['date']
        ?? $activity['created']
        ?? $activity['created_at']
        ?? $activity['timestamp']
        ?? null;
    if ($dateValue instanceof MongoDB\BSON\UTCDateTime) {
        $dateSortValue = $dateValue->toDateTime()->getTimestamp();
    } elseif ($dateValue instanceof DateTimeInterface) {
        $dateSortValue = $dateValue->getTimestamp();
    } elseif (is_scalar($dateValue) && trim((string)$dateValue) !== '') {
        $parsedDate = strtotime((string)$dateValue);
        $dateSortValue = $parsedDate === false ? 0 : $parsedDate;
    } else {
        $dateSortValue = 0;
    }

    $storedAction = $getActivityField($activity, ['action', 'activity'], 'Activity');
    $details = $getActivityField($activity, ['details', 'description']);
    $normalizedStoredAction = strtolower(trim($storedAction));
    if (
        in_array($normalizedStoredAction, ['ojt approved', 'ojt rejected', 'ojt declined'], true) &&
        str_starts_with(strtolower($details), 'ojt company:')
    ) {
        $company = trim(substr($details, strlen('OJT Company:')));
        $details = $normalizedStoredAction === 'ojt approved'
            ? 'Approved the OJT company request and set company to ' . $company . '.'
            : 'Declined the OJT company request for ' . $company . '.';
    }

    $activityTableLogs[] = [
        'id' => $logId,
        'action_by' => $getActivityField($activity, ['action_by', 'actor_name', 'created_by'], $adviserName),
        'action' => $normalizeActivityAction($storedAction),
        'date' => formatActivityDate($dateValue),
        'date_sort' => $dateSortValue,
        'details' => $details !== '' ? $details : 'No details recorded',
        'record' => $getActivityField(
            $activity,
            ['record_affected', 'target_user', 'affected_record', 'student_name', 'target_student'],
            'No affected record recorded'
        ),
        'archived_at' => formatActivityDate($activity['archived_at'] ?? null)
    ];
}

$successMessage = (string)($_SESSION['adviser_activity_success'] ?? '');
$errorMessage = (string)($_SESSION['adviser_activity_error'] ?? '');
unset($_SESSION['adviser_activity_success'], $_SESSION['adviser_activity_error']);

?>
<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1.0"
>

<title>Activity Log | Adviser | OJTRACK</title>

<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"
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

body {

    font-family:
        Inter,
        "Segoe UI",
        Arial,
        sans-serif;

    background:
        linear-gradient(
            135deg,
            #edf8ef 0%,
            #f7fbf8 50%,
            #eef7f0 100%
        );

    color: #1d2b1f;

    min-height: 100vh;
}

/* ============================================================
   SIDEBAR
============================================================ */

.sidebar {

    position: fixed;

    top: 0;
    left: 0;

    width: 260px;
    height: 100vh;

    background:
        linear-gradient(
            180deg,
            #145214,
            #1f7a1f
        );

    color: white;

    padding: 25px 18px;

    box-shadow:
        4px 0 20px
        rgba(20, 82, 20, 0.12);

    z-index: 1000;

    overflow-y: auto;
}

.logo {

    display: flex;

    align-items: center;

    gap: 12px;

    padding:
        5px 10px 28px;

    border-bottom:
        1px solid
        rgba(255,255,255,.18);

    margin-bottom: 20px;
}

.logo-icon {

    width: 43px;
    height: 43px;

    display: flex;

    align-items: center;
    justify-content: center;

    border-radius: 12px;

    background:
        rgba(255,255,255,.16);

    font-size: 20px;
}

.logo-text {

    font-size: 20px;

    font-weight: 800;

    letter-spacing: .5px;
}

.logo-subtitle {

    font-size: 11px;

    opacity: .75;

    margin-top: 2px;
}

/* ============================================================
   NAV
============================================================ */

.nav {

    display: flex;

    flex-direction: column;

    gap: 7px;
}

.nav a {

    display: flex;

    align-items: center;

    gap: 13px;

    padding: 13px 15px;

    color: white;

    text-decoration: none;

    border-radius: 11px;

    font-size: 14px;

    font-weight: 600;

    transition: .25s ease;
}

.nav a i {

    width: 20px;

    text-align: center;

    font-size: 16px;
}

.nav a:hover {

    background:
        rgba(255,255,255,.14);

    transform:
        translateX(4px);
}

.nav a.active {

    background: white;

    color: #145214;

    box-shadow:
        0 5px 15px
        rgba(0,0,0,.10);
}

/* ============================================================
   MAIN
============================================================ */

.main {

    margin-left: 260px;

    padding:
        35px 40px;

    min-height: 100vh;
}

/* ============================================================
   PAGE HEADER
============================================================ */

.page-header {

    background: white;

    border-radius: 14px;

    padding: 16px 20px;

    margin-bottom: 25px;

    box-shadow:
        0 4px 14px
        rgba(20,82,20,.06);

    border:
        1px solid
        #e4eee5;
}

.header-title h1 {

    font-size: 26px;

    color: #145214;

    margin-bottom: 5px;
}

.header-title p {

    color: #708070;

    font-size: 14px;
}

.header-user {

    display: flex;

    align-items: center;

    gap: 12px;
}

.header-avatar {

    width: 46px;
    height: 46px;

    border-radius: 50%;

    background:
        linear-gradient(
            135deg,
            #145214,
            #39b54a
        );

    color: white;

    display: flex;

    align-items: center;
    justify-content: center;

    font-weight: 800;

    font-size: 15px;
}

.header-user-info strong {

    display: block;

    font-size: 14px;

    color: #1f2e22;
}

.header-user-info span {

    display: block;

    font-size: 12px;

    color: #7b897c;

    margin-top: 2px;
}

/* ============================================================
   STAT CARDS
============================================================ */

.stats-grid {

    display: grid;

    grid-template-columns:
        repeat(4, 1fr);

    gap: 20px;

    margin-bottom: 25px;
}

.stat-card {

    background: white;

    border-radius: 18px;

    padding: 22px;

    border:
        1px solid
        #e4eee5;

    box-shadow:
        0 8px 25px
        rgba(20,82,20,.08);

    display: flex;

    align-items: center;

    gap: 15px;

    transition: .25s ease;
}

.stat-card:hover {

    transform:
        translateY(-3px);

    box-shadow:
        0 12px 28px
        rgba(20,82,20,.12);
}

.stat-icon {

    width: 50px;
    height: 50px;

    flex-shrink: 0;

    border-radius: 13px;

    background: #eaf7ea;

    color: #1f7a1f;

    display: flex;

    align-items: center;
    justify-content: center;

    font-size: 20px;
}

.stat-info span {

    display: block;

    font-size: 12px;

    color: #78867a;

    margin-bottom: 4px;

    font-weight: 600;
}

.stat-info strong {

    display: block;

    color: #145214;

    font-size: 24px;
}

/* ============================================================
   ACTIVITY SECTION
============================================================ */

.activity-card {

    background: white;

    border-radius: 18px;

    border:
        1px solid
        #e4eee5;

    box-shadow:
        0 8px 25px
        rgba(20,82,20,.08);

    overflow: hidden;
}

.activity-header {

    padding:
        22px 25px;

    border-bottom:
        1px solid
        #e6eee7;

    display: flex;

    align-items: center;

    justify-content: space-between;

    gap: 15px;
}

.activity-header {
    display: none;
}

.activity-title {

    display: flex;

    align-items: center;

    gap: 11px;
}

.activity-title-icon {

    width: 40px;
    height: 40px;

    border-radius: 11px;

    background: #eaf7ea;

    color: #1f7a1f;

    display: flex;

    align-items: center;
    justify-content: center;
}

.activity-title h2 {

    font-size: 18px;

    color: #145214;
}

.activity-title p {

    font-size: 12px;

    color: #7b897c;

    margin-top: 3px;
}

/* ============================================================
   FILTERS
============================================================ */

.filters {

    padding:
        18px 25px;

    background: #f8fbf8;

    border-bottom:
        1px solid
        #e6eee7;

    display: grid;

    grid-template-columns:
        1fr
        180px
        160px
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

    color: #8a988b;

    font-size: 13px;
}

.filters input,
.filters select {

    width: 100%;

    height: 42px;

    border:
        1px solid
        #d9e5da;

    border-radius: 10px;

    background: white;

    color: #39473b;

    padding:
        0 13px;

    outline: none;

    font-size: 13px;
}

.search-box input {

    padding-left: 38px;
}

.filters input:focus,
.filters select:focus {

    border-color: #39b54a;

    box-shadow:
        0 0 0 3px
        rgba(57,181,74,.10);
}

.filter-btn {

    height: 42px;

    border: none;

    border-radius: 10px;

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );

    color: white;

    font-size: 13px;

    font-weight: 700;

    padding:
        0 18px;

    cursor: pointer;

    transition: .2s;
}

.filter-btn:hover {

    transform:
        translateY(-1px);
}

/* ============================================================
   ACTIVITY LIST
============================================================ */

.activity-list {

    padding: 8px 25px 25px;
}

.activity-item {

    display: flex;

    gap: 17px;

    padding:
        18px 5px;

    border-bottom:
        1px solid
        #edf1ed;

    cursor: pointer;

    transition: .2s;
}

.activity-item:last-child {

    border-bottom: none;
}

.activity-item:hover {

    background: #fbfdfb;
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

    margin-top: 2px;
}

.activity-content {

    flex: 1;

    min-width: 0;
}

.activity-top {

    display: flex;

    align-items: center;

    justify-content: space-between;

    gap: 12px;
}

.activity-action {

    font-size: 14px;

    font-weight: 800;

    color: #234126;
}

.activity-date {

    color: #89958b;

    font-size: 11px;

    white-space: nowrap;
}

.activity-description {

    color: #69766b;

    font-size: 13px;

    line-height: 1.5;

    margin-top: 5px;
}

.activity-meta {

    display: flex;

    align-items: center;

    gap: 8px;

    margin-top: 9px;

    flex-wrap: wrap;
}

.activity-badge {

    display: inline-flex;

    align-items: center;

    gap: 5px;

    padding:
        5px 9px;

    border-radius: 20px;

    background: #f0f6f1;

    color: #55705a;

    font-size: 10px;

    font-weight: 700;
}

.activity-details {

    display: none;

    margin-top: 13px;

    padding: 14px;

    background: #f7faf7;

    border:
        1px solid
        #e4ece5;

    border-radius: 11px;

    font-size: 12px;

    color: #59665b;

    line-height: 1.7;
}

.activity-item.open
.activity-details {

    display: block;
}

/* ============================================================
   EMPTY STATE
============================================================ */

.empty-state {

    padding:
        70px 20px;

    text-align: center;

    color: #819083;
}

.empty-state-icon {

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

    color: #456047;

    font-size: 16px;

    margin-bottom: 6px;
}

.empty-state p {

    font-size: 13px;
}

/* ============================================================
   MOBILE MENU
============================================================ */

.mobile-toggle {

    display: none;

    position: fixed;

    top: 16px;
    left: 16px;

    width: 43px;
    height: 43px;

    border: none;

    border-radius: 10px;

    background: #145214;

    color: white;

    z-index: 1100;

    cursor: pointer;

    font-size: 17px;
}

/* ============================================================
   RESPONSIVE
============================================================ */

@media (max-width: 1100px) {

    .stats-grid {

        grid-template-columns:
            repeat(2, 1fr);
    }

    .filters {

        grid-template-columns:
            1fr
            1fr;
    }
}

@media (max-width: 850px) {

    .sidebar {

        transform:
            translateX(-100%);

        transition:
            .3s ease;
    }

    .sidebar.open {

        transform:
            translateX(0);
    }

    .main {

        margin-left: 0;

        padding:
            25px 20px;
    }

    .mobile-toggle {

        display: flex;

        align-items: center;
        justify-content: center;
    }

    .page-header {

        padding-left: 70px;
    }
}

@media (max-width: 650px) {

    .main {

        padding:
            20px 15px;
    }

    .page-header {

        flex-direction: column;

        align-items: flex-start;

        padding: 20px;
    }

    .stats-grid {

        grid-template-columns: 1fr;
    }

    .filters {

        grid-template-columns: 1fr;
    }

    .activity-header {

        align-items: flex-start;
    }

    .activity-list {

        padding:
            8px 15px 20px;
    }

    .activity-top {

        flex-direction: column;

        align-items: flex-start;

        gap: 4px;
    }

    .activity-date {

        white-space: normal;
    }

}

.own-activity-table-wrap {
    overflow-x: auto;
    padding: 0 24px 24px;
}

.activity-toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
    padding: 16px 24px;
    background: #f8fbf8;
    border-bottom: 1px solid #e6eee7;
}

.activity-toolbar-filters,
.activity-toolbar-actions {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
}

.activity-toolbar-filters {
    flex: 1 1 240px;
}

.activity-toolbar-actions {
    justify-content: flex-end;
}

.activity-toolbar .search-box {
    flex: 1 1 200px;
}

.activity-toolbar .search-box input {
    height: 40px;
    border: 1px solid #dcebdc;
    border-radius: 10px;
    background: #fff;
    color: #39473b;
    padding: 0 12px;
    font-size: 12px;
}

.activity-toolbar .search-box input {
    width: 100%;
    padding-left: 36px;
}

.activity-filter-button,
.activity-tool-button {
    flex: 0 0 auto;
    min-height: 40px;
    padding: 0 14px;
    border: 1px solid #dcebdc;
    border-radius: 10px;
    background: #fff;
    color: #496349;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    text-decoration: none;
    white-space: nowrap;
    transition: .18s ease;
}

.activity-filter-button:hover,
.activity-filter-button.active,
.activity-tool-button:hover {
    border-color: #2f8b34;
    background: #eaf7ea;
    color: #145214;
}

.activity-filter-button:focus-visible,
.activity-tool-button:focus-visible {
    outline: 3px solid rgba(47,139,52,.25);
    outline-offset: 2px;
}

.activity-tool-button:active {
    transform: scale(.96);
}

.activity-flash {
    margin: 0 24px 12px;
    padding: 11px 14px;
    border-radius: 10px;
    font-size: 13px;
    font-weight: 700;
}

.activity-flash.success {
    background: #eaf7ea;
    color: #145214;
}

.activity-flash.error {
    background: #fff0f0;
    color: #9b3030;
}

.own-activity-table {
    width: 100%;
    min-width: 900px;
    table-layout: auto;
    border-collapse: collapse;
    color: #2b432b;
    font-size: 12px;
}

.own-activity-table th,
.own-activity-table td {
    padding: 12px 14px;
    border-bottom: 1px solid #e8f0e8;
    text-align: left;
    vertical-align: top;
    overflow-wrap: anywhere;
}

.own-activity-table.is-archived {
    min-width: 1120px;
}

.own-activity-table th {
    background: #f4faf4;
    color: #456245;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: .04em;
    text-transform: uppercase;
    white-space: nowrap;
}

.activity-sort-button {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 0;
    border: 0;
    background: transparent;
    color: inherit;
    font: inherit;
    letter-spacing: inherit;
    text-transform: inherit;
    cursor: pointer;
}

.activity-sort-button:hover,
.activity-sort-button:focus-visible {
    color: #145214;
    outline: none;
}

.activity-sort-indicator {
    color: #1f7a1f;
}

.own-activity-table tbody tr:hover {
    background: #f8fcf8;
}

.own-activity-user {
    color: #214921;
    font-weight: 800;
}

.own-activity-role {
    display: inline-block;
    margin-top: 6px;
    padding: 3px 8px;
    border-radius: 999px;
    background: #eaf7ea;
    color: #28632b;
    font-size: 10px;
    font-weight: 800;
}

.own-activity-detail {
    line-height: 1.45;
}

.activity-table-action {
    min-width: 120px;
}

.activity-restore-form {
    margin: 0;
}

.activity-restore-button {
    min-height: 34px;
    padding: 0 10px;
    border: 1px solid #dcebdc;
    border-radius: 8px;
    background: #fff;
    color: #496349;
    font-size: 11px;
    font-weight: 800;
    cursor: pointer;
}

.activity-restore-button:hover {
    border-color: #2f8b34;
    background: #eaf7ea;
    color: #145214;
}

.activity-table-empty {
    padding: 24px !important;
    color: #738273;
    text-align: center !important;
}

.own-activity-date {
    display: block;
    margin-top: 5px;
    color: #718371;
    font-size: 10px;
    font-weight: 600;
}

.own-activity-empty {
    padding: 24px !important;
    color: #738273;
    text-align: center !important;
}

</style>

</head>

<body>

<!-- ============================================================
     MOBILE MENU
============================================================ -->

<button
    class="mobile-toggle"
    onclick="toggleSidebar()"
>
    <i class="fas fa-bars"></i>
</button>

<!-- ============================================================
     SIDEBAR
============================================================ -->

<?php include __DIR__ . '/adviser_sidebar.php'; ?>
<aside class="sidebar" id="sidebar">

    <div class="logo">

        <div class="logo-icon">
            <i class="fas fa-location-dot"></i>
        </div>

        <div>

            <div class="logo-text">
                OJTRACK
            </div>

            <div class="logo-subtitle">
                ADVISER PORTAL
            </div>

        </div>

    </div>

    <nav class="nav">

        <a href="adviserpage.php">
            <i class="fas fa-chart-pie"></i>
            <span>Dashboard</span>
        </a>

        <a href="adviser_documents.php">
            <i class="fas fa-file-lines"></i>
            <span>Student Documents</span>
        </a>

        <a href="adviser_intern_monitoring.php">
            <i class="fas fa-location-crosshairs"></i>
            <span>OJT Monitoring</span>
        </a>

        <a href="adviser_student_evaluation.php">
            <i class="fas fa-clipboard-check"></i>
            <span>Student Evaluation</span>
        </a>

        <a
            href="adviser_activity_log.php"
            class="active"
        >
            <i class="fas fa-clock-rotate-left"></i>
            <span>Activity Log</span>
        </a>

        <a href="adviserprofile.php">
            <i class="fas fa-user-circle"></i>
            <span>Profile</span>
        </a>

        <a href="adviserlogout.php">
            <i class="fas fa-right-from-bracket"></i>
            <span>Logout</span>
        </a>

    </nav>

</aside>

<!-- ============================================================
     MAIN
============================================================ -->

<main class="main">

    <!-- ========================================================
         HEADER
    ======================================================== -->

    <div class="page-header">

        <div class="header-title">

            <h1>
                Activity Log
            </h1>

            <p>
                Monitor activity recorded for your adviser account.
            </p>

        </div>

    </div>

    <!-- ========================================================
         ACTIVITY CARD
    ======================================================== -->

    <section class="activity-card">

        <?php if ($successMessage !== ''): ?>
            <div class="activity-flash success" role="status">
                <i class="fa-solid fa-circle-check"></i>
                <?= e($successMessage) ?>
            </div>
        <?php endif; ?>

        <?php if ($errorMessage !== ''): ?>
            <div class="activity-flash error" role="alert">
                <i class="fa-solid fa-circle-exclamation"></i>
                <?= e($errorMessage) ?>
            </div>
        <?php endif; ?>

        <?php if ($activityLoadError !== ''): ?>
            <div class="activity-flash error" role="alert">
                <i class="fa-solid fa-circle-exclamation"></i>
                <?= e($activityLoadError) ?>
            </div>
        <?php endif; ?>

        <!-- ====================================================
             FILTERS
        ==================================================== -->

        <form
            method="GET"
            class="activity-toolbar"
        >
            <?php if ($archiveView): ?>
                <input type="hidden" name="view" value="archived">
            <?php endif; ?>

            <div class="activity-toolbar-filters">
                <div class="search-box">

                    <i class="fas fa-search"></i>

                    <input
                        type="text"
                        name="search"
                        placeholder="Search activities..."
                        value="<?= e($search) ?>"
                        id="ownerActivitySearch"
                    >

                </div>
            </div>

            <div class="activity-toolbar-actions">
                <button
                    type="button"
                    class="activity-filter-button active"
                    id="myActivityButton"
                    aria-pressed="true"
                >
                    <i class="fa-solid fa-user"></i>
                    My Activity
                </button>

                <?php if ($archiveView): ?>
                    <a class="activity-tool-button" href="adviser_activity_log.php<?= $search !== '' ? '?search=' . rawurlencode($search) : '' ?>">
                        <i class="fa-solid fa-arrow-left"></i>
                        Active Logs
                    </a>
                <?php else: ?>
                    <?php if ($activities !== []): ?>
                        <button type="button" class="activity-tool-button" id="archiveLogsButton">
                            <i class="fa-solid fa-box-archive"></i>
                            Archive My Logs
                        </button>
                    <?php endif; ?>
                    <a
                        class="activity-tool-button"
                        href="adviser_activity_log.php?<?= e(http_build_query(array_filter([
                            'view' => 'archived',
                            'search' => $search !== '' ? $search : null
                        ], static fn($value) => $value !== null))) ?>"
                    >
                        <i class="fa-solid fa-box-open"></i>
                        View Archive
                    </a>
                <?php endif; ?>

            </div>
        </form>

        <div class="own-activity-table-wrap">
            <table class="own-activity-table<?= $archiveView ? ' is-archived' : '' ?>" id="ownerActivityTable" aria-live="polite">
                <thead></thead>
                <tbody></tbody>
            </table>
        </div>
        <script type="application/json" id="adviserActivityTableData"><?= json_encode(
            $activityTableLogs,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        ) ?></script>

        <!-- ====================================================
             LEGACY ACTIVITY LIST
        ==================================================== -->

        <div class="activity-list" style="display:none;">

            <?php if (empty($activities)): ?>

                <div class="empty-state">

                    <div class="empty-state-icon">

                        <i class="fas fa-clock"></i>

                    </div>

                    <h3>
                        No Activity Found
                    </h3>

                    <p>
                        No activities match the current filters.
                    </p>

                </div>

            <?php else: ?>

                <?php foreach ($activities as $index => $activity): ?>

                    <?php

                    $action =
                        (string)(
                            $activity['action']
                            ?? 'Activity'
                        );

                    $description =
                        (string)(
                            $activity['activity']
                            ?? $activity['details']
                            ?? 'No description available.'
                        );

                    $targetUser =
                        (string)(
                            $activity['record_affected']
                            ?? ''
                        );

                    $targetRole = '';

                    $createdBy =
                        $adviserName;

                    $ipAddress = 'Not recorded';

                    $details =
                        (string)(
                            $activity['details']
                            ?? ''
                        );

                    $createdAt =
                        formatActivityDate(
                            $activity['created']
                            ?? $activity['created_at']
                            ?? null
                        );

                    /* Determine icon */

                    $lowerAction =
                        strtolower($action);

                    $icon = 'fa-clock-rotate-left';

                    if (
                        str_contains($lowerAction, 'login')
                    ) {
                        $icon = 'fa-right-to-bracket';

                    } elseif (
                        str_contains($lowerAction, 'logout')
                    ) {
                        $icon = 'fa-right-from-bracket';

                    } elseif (
                        str_contains($lowerAction, 'document')
                    ) {
                        $icon = 'fa-file-lines';

                    } elseif (
                        str_contains($lowerAction, 'evaluation') ||
                        str_contains($lowerAction, 'evaluated')
                    ) {
                        $icon = 'fa-clipboard-check';

                    } elseif (
                        str_contains($lowerAction, 'monitor') ||
                        str_contains($lowerAction, 'tracking') ||
                        str_contains($lowerAction, 'location')
                    ) {
                        $icon = 'fa-location-dot';

                    } elseif (
                        str_contains($lowerAction, 'update') ||
                        str_contains($lowerAction, 'edit')
                    ) {
                        $icon = 'fa-pen';

                    } elseif (
                        str_contains($lowerAction, 'password')
                    ) {
                        $icon = 'fa-lock';

                    }

                    ?>

                    <div
                        class="activity-item"
                        onclick="toggleActivity(this)"
                    >

                        <div class="activity-icon">

                            <i
                                class="fas <?= e($icon) ?>"
                            ></i>

                        </div>

                        <div class="activity-content">

                            <div class="activity-top">

                                <div class="activity-action">

                                    <?= e($action) ?>

                                </div>

                                <div class="activity-date">

                                    <?= e($createdAt) ?>

                                </div>

                            </div>

                            <div class="activity-description">

                                <?= e($description) ?>

                            </div>

                            <div class="activity-meta">

                                <?php if ($targetUser !== ''): ?>

                                    <span class="activity-badge">

                                        <i class="fas fa-user"></i>

                                        <?= e($targetUser) ?>

                                    </span>

                                <?php endif; ?>

                                <?php if ($targetRole !== ''): ?>

                                    <span class="activity-badge">

                                        <i class="fas fa-id-badge"></i>

                                        <?= e($targetRole) ?>

                                    </span>

                                <?php endif; ?>

                                <span class="activity-badge">

                                    <i class="fas fa-user-tie"></i>

                                    <?= e($createdBy) ?>

                                </span>

                            </div>

                            <div class="activity-details">

                                <strong>
                                    Activity Details
                                </strong>

                                <br>

                                <strong>
                                    Action:
                                </strong>

                                <?= e($action) ?>

                                <br>

                                <strong>
                                    Description:
                                </strong>

                                <?= e($description) ?>

                                <?php if ($targetUser !== ''): ?>

                                    <br>

                                    <strong>
                                        Target User:
                                    </strong>

                                    <?= e($targetUser) ?>

                                <?php endif; ?>

                                <?php if ($targetRole !== ''): ?>

                                    <br>

                                    <strong>
                                        Target Role:
                                    </strong>

                                    <?= e($targetRole) ?>

                                <?php endif; ?>

                                <br>

                                <strong>
                                    Created By:
                                </strong>

                                <?= e($createdBy) ?>

                                <br>

                                <strong>
                                    IP Address:
                                </strong>

                                <?= e($ipAddress) ?>

                                <?php if ($details !== ''): ?>

                                    <br>

                                    <strong>
                                        Additional Details:
                                    </strong>

                                    <?= e($details) ?>

                                <?php endif; ?>

                            </div>

                        </div>

                    </div>

                <?php endforeach; ?>

            <?php endif; ?>

        </div>

    </section>

</main>

<script>

/* ============================================================
   SIDEBAR
============================================================ */

function toggleSidebar() {

    const sidebar =
        document.getElementById("sidebar");

    sidebar.classList.toggle("open");
}

/* ============================================================
   ACTIVITY DETAILS
============================================================ */

function toggleActivity(element) {

    element.classList.toggle("open");
}

const ownerActivitySearch =
    document.getElementById('ownerActivitySearch');

const adviserActivityData = JSON.parse(
    document.getElementById('adviserActivityTableData').textContent || '[]'
);
const adviserArchiveView = <?= json_encode($archiveView) ?>;
const adviserActivityTable = document.getElementById('ownerActivityTable');
const adviserActivityHead = adviserActivityTable.querySelector('thead');
const adviserActivityBody = adviserActivityTable.querySelector('tbody');
let adviserActivitySort = { key: 'date_sort', direction: 'desc' };

function createActivityNode(tagName, className, text)
{
    const node = document.createElement(tagName);
    if (className) {
        node.className = className;
    }
    if (text !== undefined && text !== null) {
        node.textContent = String(text);
    }
    return node;
}

function appendRestoreActivityForm(cell, logId)
{
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = 'adviser_activity_log.php?view=archived';
    form.className = 'activity-restore-form';

    const actionInput = document.createElement('input');
    actionInput.type = 'hidden';
    actionInput.name = 'action';
    actionInput.value = 'restore_log';

    const idInput = document.createElement('input');
    idInput.type = 'hidden';
    idInput.name = 'log_id';
    idInput.value = logId;

    const button = createActivityNode('button', 'activity-restore-button', 'Restore');
    button.type = 'submit';
    const icon = document.createElement('i');
    icon.className = 'fa-solid fa-rotate-left';
    icon.setAttribute('aria-hidden', 'true');
    button.prepend(icon, document.createTextNode(' '));
    form.append(actionInput, idInput, button);
    cell.appendChild(form);
}

function renderAdviserActivities()
{
    const query = ownerActivitySearch.value.trim().toLowerCase();
    const filtered = adviserActivityData.filter(function (log) {
        return [
            log.action_by,
            log.action,
            log.details,
            log.record,
            log.date,
            log.archived_at
        ].join(' ').toLowerCase().includes(query);
    });

    const columns = [
        { key: 'date_sort', label: 'Date' },
        { key: 'action', label: 'Action' },
        { key: 'details', label: 'Details' },
        { key: 'record', label: 'Record Affected' }
    ];
    if (adviserArchiveView) {
        columns.push({ key: 'archived_at', label: 'Archived At' });
        columns.push({ key: 'restore', label: 'Action' });
    }

    const header = document.createElement('tr');
    columns.forEach(function (column) {
        const cell = document.createElement('th');
        if (column.key === 'restore') {
            cell.textContent = column.label;
        } else {
            const sortButton = createActivityNode(
                'button',
                'activity-sort-button',
                column.label
            );
            sortButton.type = 'button';
            sortButton.dataset.sortKey = column.key;
            sortButton.setAttribute('aria-label', 'Sort by ' + column.label);
            if (adviserActivitySort.key === column.key) {
                cell.setAttribute(
                    'aria-sort',
                    adviserActivitySort.direction === 'asc' ? 'ascending' : 'descending'
                );
                sortButton.appendChild(
                    createActivityNode(
                        'span',
                        'activity-sort-indicator',
                        adviserActivitySort.direction === 'asc' ? ' ▲' : ' ▼'
                    )
                );
            }
            cell.appendChild(sortButton);
        }
        header.appendChild(cell);
    });
    adviserActivityHead.replaceChildren(header);
    adviserActivityBody.replaceChildren();
    adviserActivityHead.querySelectorAll('[data-sort-key]').forEach(function (button) {
        button.addEventListener('click', function () {
            const key = button.dataset.sortKey;
            if (!key) return;

            if (adviserActivitySort.key === key) {
                adviserActivitySort.direction = adviserActivitySort.direction === 'asc'
                    ? 'desc'
                    : 'asc';
            } else {
                adviserActivitySort = { key: key, direction: 'asc' };
            }
            renderAdviserActivities();
        });
    });

    if (filtered.length === 0) {
        const row = document.createElement('tr');
        const message = adviserArchiveView
            ? 'No archived activity logs found.'
            : 'No activity records match the current filters.';
        const cell = createActivityNode('td', 'activity-table-empty', message);
        cell.colSpan = columns.length;
        row.appendChild(cell);
        adviserActivityBody.appendChild(row);
        return;
    }

    filtered.sort(function (firstLog, secondLog) {
        if (adviserActivitySort.key === 'date_sort') {
            const firstDate = Number(firstLog.date_sort) || 0;
            const secondDate = Number(secondLog.date_sort) || 0;
            return adviserActivitySort.direction === 'asc'
                ? firstDate - secondDate
                : secondDate - firstDate;
        }

        const firstValue = String(firstLog[adviserActivitySort.key] || '');
        const secondValue = String(secondLog[adviserActivitySort.key] || '');
        const comparison = firstValue.localeCompare(secondValue, undefined, {
            sensitivity: 'base',
            numeric: true
        });
        return adviserActivitySort.direction === 'asc' ? comparison : -comparison;
    });

    filtered.forEach(function (log) {
        const row = document.createElement('tr');
        row.appendChild(createActivityNode('td', '', log.date || 'Unknown date'));
        row.appendChild(createActivityNode('td', '', log.action || 'Activity'));

        const details = log.details || 'No details recorded';
        const detailsCell = createActivityNode('td', 'own-activity-detail', details);
        detailsCell.title = details;
        row.appendChild(detailsCell);
        row.appendChild(createActivityNode('td', 'own-activity-detail', log.record || 'No affected record recorded'));

        if (adviserArchiveView) {
            row.appendChild(createActivityNode('td', '', log.archived_at || 'Unknown date'));
            const actionCell = createActivityNode('td', 'activity-table-action');
            appendRestoreActivityForm(actionCell, log.id);
            row.appendChild(actionCell);
        }

        adviserActivityBody.appendChild(row);
    });
}

if (ownerActivitySearch) {
    ownerActivitySearch.addEventListener('input', renderAdviserActivities);
}

renderAdviserActivities();

function submitAdviserActivityAction(action)
{
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = 'adviser_activity_log.php';

    const actionInput = document.createElement('input');
    actionInput.type = 'hidden';
    actionInput.name = 'action';
    actionInput.value = action;
    form.appendChild(actionInput);
    document.body.appendChild(form);
    form.submit();
}

const archiveLogsButton = document.getElementById('archiveLogsButton');
if (archiveLogsButton) {
    archiveLogsButton.addEventListener('click', function () {
        if (window.confirm('Archive all of your active activity logs?')) {
            submitAdviserActivityAction('archive_logs');
        }
    });
}

document.getElementById('myActivityButton').addEventListener('click', function () {
    window.location.href = adviserArchiveView
        ? 'adviser_activity_log.php?view=archived'
        : 'adviser_activity_log.php';
});

/* ============================================================
   CLOSE SIDEBAR AFTER CLICKING LINK
============================================================ */

document
    .querySelectorAll(".nav a")
    .forEach(function(link) {

        link.addEventListener(
            "click",
            function() {

                if (
                    window.innerWidth <= 850
                ) {

                    document
                        .getElementById("sidebar")
                        .classList.remove("open");
                }

            }
        );

    });

</script>

</body>
</html>