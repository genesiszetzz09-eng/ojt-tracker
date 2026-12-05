<?php
/* ============================================================
   OJTRACK
   ADMIN ACTIVITY LOG

   FILE:
   admin_activity_log.php

   DATABASE:
   MongoDB Atlas

   FEATURES:
   - Admin-only access
   - Activity statistics
   - Search activity
   - Filter by action
   - Filter by date
   - Expand activity details
   - Delete individual activity
   - Clear activity logs
   - MongoDB compatible
   - Same CSS/theme as Admin Dashboard
============================================================ */

session_start();

require_once __DIR__ . "/../db_connect.php";
require_once __DIR__ . "/../admin_access.php";

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

/* ============================================================
   ADMIN SESSION SECURITY
============================================================ */

if (!isset($_SESSION['admin'])) {
    header("Location: ../main_login.php");
    exit();
}
enforceSippCoordinatorPageAccess();

/* ============================================================
   DATABASE
============================================================ */

$activeActivityCollection = getActivityLogsCollection();
$archiveActivityCollection = getActivityLogArchiveCollection();
$archiveView = ($_GET['view'] ?? '') === 'archived';
$allActivityView = !$archiveView && ($_GET['scope'] ?? '') === 'all';
$activityCollection = $archiveView
    ? $archiveActivityCollection
    : $activeActivityCollection;


/* ============================================================
   HELPERS
============================================================ */

function e($value): string
{
    if ($value instanceof MongoDB\BSON\UTCDateTime) {
        return e(
            $value
                ->toDateTime()
                ->format("Y-m-d H:i:s")
        );
    }

    if (is_array($value)) {
        return e(
            implode(
                ", ",
                array_map(
                    fn($item) => is_scalar($item)
                        ? (string)$item
                        : '',
                    $value
                )
            )
        );
    }

    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}


/* ============================================================
   GET CURRENT ADMIN NAME
============================================================ */

function getCurrentAdminName(): string
{
    $user = $_SESSION['admin'] ?? 'Admin';

    if (is_array($user)) {

        return (string)(
            $user['username']
            ?? $user['name']
            ?? $user['full_name']
            ?? $user['email']
            ?? 'Admin'
        );
    }

    return (string)$user;
}

$adminName = getCurrentAdminName();
$adminId = resolveActivityActorId('admin', $adminName);
$currentActorIsSippCoordinator = isCurrentSippCoordinator();
$nonAdminActorRoles = [];
foreach (['actor_role', 'user_role', 'role', 'account_type'] as $roleField) {
    $nonAdminActorRoles[] = [
        $roleField => [
            '$exists' => true,
            '$nin' => ['admin', 'administrator']
        ]
    ];
}
$ownerOrConditions = [
    [
        'admin_name' => $adminName,
        '$nor' => $nonAdminActorRoles
    ],
    [
        'admin' => $adminName,
        '$nor' => $nonAdminActorRoles
    ]
];
if ($adminId !== null) {
    $ownerOrConditions[] = ['admin_Id' => $adminId];
    $ownerOrConditions[] = ['admin_id' => $adminId];
}
foreach (['actor_role', 'user_role', 'role', 'account_type'] as $roleField) {
    foreach (['actor_name', 'created_by', 'username', 'user_name', 'actor', 'user'] as $identityField) {
        $ownerOrConditions[] = [
            $roleField => ['$in' => ['admin', 'administrator']],
            $identityField => $adminName
        ];
    }
}

$ownerQuery = ['$or' => $ownerOrConditions];
if ($ownerOrConditions === []) {
    $ownerQuery = ['_id' => ['$exists' => false]];
}


/* ============================================================
   ACTIVITY ICON
============================================================ */

function getActionIcon(string $action): string
{
    $action = strtolower($action);

    if (
        str_contains($action, 'login') ||
        str_contains($action, 'logout')
    ) {
        return 'fa-right-to-bracket';
    }

    if (
        str_contains($action, 'created') ||
        str_contains($action, 'added')
    ) {
        return 'fa-plus';
    }

    if (
        str_contains($action, 'updated') ||
        str_contains($action, 'edited')
    ) {
        return 'fa-pen';
    }

    if (
        str_contains($action, 'deleted') ||
        str_contains($action, 'removed')
    ) {
        return 'fa-trash';
    }

    if (
        str_contains($action, 'approved')
    ) {
        return 'fa-circle-check';
    }

    if (
        str_contains($action, 'rejected')
    ) {
        return 'fa-circle-xmark';
    }

    if (
        str_contains($action, 'password')
    ) {
        return 'fa-key';
    }

    if (
        str_contains($action, 'document')
    ) {
        return 'fa-file-lines';
    }

    if (
        str_contains($action, 'tracking') ||
        str_contains($action, 'location')
    ) {
        return 'fa-location-dot';
    }

    if (
        str_contains($action, 'company')
    ) {
        return 'fa-building';
    }

    if (
        str_contains($action, 'student')
    ) {
        return 'fa-user-graduate';
    }

    return 'fa-clock-rotate-left';
}


/* ============================================================
   ACTIVITY CLASS
============================================================ */

function getActionClass(string $action): string
{
    $action = strtolower($action);

    if (
        str_contains($action, 'delete') ||
        str_contains($action, 'reject')
    ) {
        return 'danger';
    }

    if (
        str_contains($action, 'approve') ||
        str_contains($action, 'create') ||
        str_contains($action, 'add')
    ) {
        return 'success';
    }

    if (
        str_contains($action, 'login') ||
        str_contains($action, 'logout')
    ) {
        return 'info';
    }

    if (
        str_contains($action, 'update') ||
        str_contains($action, 'edit')
    ) {
        return 'warning';
    }

    return 'default';
}


/* ============================================================
   FORMAT DATE
============================================================ */

function formatActivityDate($date): string
{
    $timezone = new DateTimeZone('Asia/Manila');

    if ($date instanceof MongoDB\BSON\UTCDateTime) {
        return $date
            ->toDateTime()
            ->setTimezone($timezone)
            ->format('M d, Y h:i A');
    }

    if ($date instanceof DateTimeInterface) {
        return DateTimeImmutable::createFromInterface($date)
            ->setTimezone($timezone)
            ->format('M d, Y h:i A');
    }

    if (is_numeric($date)) {
        return (new DateTimeImmutable('@' . (int)$date))
            ->setTimezone($timezone)
            ->format('M d, Y h:i A');
    }

    if (is_string($date) && trim($date) !== '') {
        try {
            return (new DateTimeImmutable($date))
                ->setTimezone($timezone)
                ->format('M d, Y h:i A');
        } catch (Throwable $e) {
            return 'Unknown date';
        }
    }

    return 'Unknown date';
}


/* ============================================================
   POST ACTIONS
============================================================ */

$successMessage = '';
$errorMessage = '';
/* ============================================================
   DELETE SINGLE ACTIVITY
============================================================ */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'delete_activity'
) {

    try {

        $id =
            trim($_POST['activity_id'] ?? '');

        if ($id === '') {
            throw new Exception(
                'Invalid activity.'
            );
        }

        $objectId =
            new MongoDB\BSON\ObjectId($id);

        $deleteResult = $activityCollection->deleteOne([
            '$and' => [
                ['_id' => $objectId],
                $ownerQuery
            ]
        ]);

        if ($deleteResult->getDeletedCount() > 0) {
            $successMessage = 'Activity log deleted successfully.';
        } else {
            $errorMessage = 'That activity was not found in your own logs.';
        }

    } catch (Throwable $e) {

        $errorMessage =
            'Unable to delete activity.';
    }
}


if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = (string)($_POST['action'] ?? '');

    try {
        if ($postAction === 'archive_logs') {
            $archivedCount = archiveActivityLogs($ownerQuery);
            $_SESSION['admin_activity_success'] =
                number_format($archivedCount) . ' activity log(s) archived.';
            header('Location: admin_activity_log.php?view=archived');
            exit();
        }

        if ($postAction === 'restore_log') {
            $restored = restoreActivityLog(
                trim((string)($_POST['log_id'] ?? '')),
                $ownerQuery
            );
            $_SESSION['admin_activity_success'] = $restored
                ? 'Activity log restored to active logs.'
                : 'This activity log was not found in your archive.';
            header('Location: admin_activity_log.php?view=archived');
            exit();
        }
    } catch (Throwable $e) {
        error_log('Unable to update admin activity logs: ' . $e->getMessage());
        $_SESSION['admin_activity_error'] = 'Unable to update your activity logs.';
        header('Location: admin_activity_log.php' . ($archiveView ? '?view=archived' : ''));
        exit();
    }
}

$successMessage = (string)($_SESSION['admin_activity_success'] ?? $successMessage);
$errorMessage = (string)($_SESSION['admin_activity_error'] ?? $errorMessage);
unset($_SESSION['admin_activity_success'], $_SESSION['admin_activity_error']);


/* ============================================================
   FILTERS
============================================================ */

$search =
    trim($_GET['search'] ?? '');
$refreshUrl = 'admin_activity_log.php?' . http_build_query(array_filter([
    'view' => $archiveView ? 'archived' : null,
    'scope' => $allActivityView ? 'all' : null,
    'search' => $search !== '' ? $search : null,
], static fn($value) => $value !== null));

/* ============================================================
   BUILD QUERY
============================================================ */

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
$queryConditions = $allActivityView
    ? [$archiveStateFilter]
    : [$ownerQuery, $archiveStateFilter];


/* SEARCH */

if ($search !== '') {

    $queryConditions[] = ['$or' => [

        [
            'action' =>
                new MongoDB\BSON\Regex(
                    preg_quote($search),
                    'i'
                )
        ],

        [
            'description' =>
                new MongoDB\BSON\Regex(
                    preg_quote($search),
                    'i'
                )
        ],

        [
            'target_user' =>
                new MongoDB\BSON\Regex(
                    preg_quote($search),
                    'i'
                )
        ],

        [
            'created_by' =>
                new MongoDB\BSON\Regex(
                    preg_quote($search),
                    'i'
                )
        ],

        [
            'action_by' =>
                new MongoDB\BSON\Regex(
                    preg_quote($search),
                    'i'
                )
        ],

        [
            'performed_by' =>
                new MongoDB\BSON\Regex(
                    preg_quote($search),
                    'i'
                )
        ],

        [
            'actor_name' =>
                new MongoDB\BSON\Regex(
                    preg_quote($search),
                    'i'
                )
        ],

        [
            'admin_name' =>
                new MongoDB\BSON\Regex(
                    preg_quote($search),
                    'i'
                )
        ],

        [
            'admin' =>
                new MongoDB\BSON\Regex(
                    preg_quote($search),
                    'i'
                )
        ],

        [
            'details' =>
                new MongoDB\BSON\Regex(
                    preg_quote($search),
                    'i'
                )
        ],

        [
            'activity' =>
                new MongoDB\BSON\Regex(
                    preg_quote($search),
                    'i'
                )
        ],

        [
            'record_affected' =>
                new MongoDB\BSON\Regex(
                    preg_quote($search),
                    'i'
                )
        ]
    ]];
}


$query = ['$and' => $queryConditions];


/* ============================================================
   LOAD ACTIVITIES
============================================================ */

$activities = [];

try {

    $cursor =
        $activityCollection->find(
            $query,
            [
                'sort' => [
                    'date' => -1,
                    'created' => -1,
                    '_id' => -1,
                ],
                'limit' => 500
            ]
        );

    foreach ($cursor as $activity) {
        $activities[] = $activity;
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

    $errorMessage =
        'Unable to load activity logs.';
}


$lastLogin = 'Unknown date';
$lastLogout = 'Unknown date';

try {
    foreach ($activeActivityCollection->find($ownerQuery, [
        'sort' => ['date' => -1, 'created' => -1, '_id' => -1],
        'limit' => 1500,
        'projection' => [
            'action' => 1,
            'date' => 1,
            'created' => 1,
            'created_at' => 1,
            'timestamp' => 1
        ]
    ]) as $ownActivity) {
        $action = strtolower((string)($ownActivity['action'] ?? ''));
        $date = $ownActivity['date']
            ?? $ownActivity['created']
            ?? $ownActivity['created_at']
            ?? $ownActivity['timestamp']
            ?? null;

        $isLogout = str_contains($action, 'logout')
            || str_contains($action, 'log out')
            || str_contains($action, 'sign out');
        $isLogin = !$isLogout && (
            str_contains($action, 'login')
            || str_contains($action, 'log in')
            || str_contains($action, 'sign in')
        );

        if ($isLogin && $lastLogin === 'Unknown date') {
            $lastLogin = formatActivityDate($date);
        } elseif ($isLogout && $lastLogout === 'Unknown date') {
            $lastLogout = formatActivityDate($date);
        }
    }
} catch (Throwable $e) {
    error_log('Unable to load own admin login activity: ' . $e->getMessage());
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
$resolveActivityActorName = static function ($activity) use ($adminId, $adminName): string {
    foreach ([
        'action_by',
        'actor_name',
        'created_by',
        'user_name',
        'username',
        'admin_name',
        'admin',
    ] as $actorField) {
        if (isset($activity[$actorField]) && is_scalar($activity[$actorField])) {
            $actorName = trim((string)$activity[$actorField]);
            if ($actorName !== '') {
                return $actorName;
            }
        }
    }

    $activityAdminId = $activity['admin_Id'] ?? $activity['admin_id'] ?? null;
    if ($activityAdminId instanceof MongoDB\BSON\ObjectId) {
        try {
            $admin = getAdminsCollection()->findOne(
                ['_id' => $activityAdminId],
                ['projection' => ['username' => 1, 'name' => 1, 'full_name' => 1, 'email' => 1]]
            );
            if ($admin !== null) {
                foreach (['username', 'name', 'full_name', 'email'] as $field) {
                    if (isset($admin[$field]) && is_scalar($admin[$field]) && trim((string)$admin[$field]) !== '') {
                        return trim((string)$admin[$field]);
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('Unable to resolve admin activity actor name: ' . $e->getMessage());
        }
    }

    if (
        $activityAdminId !== null &&
        $adminId !== null &&
        strtolower((string)$activityAdminId) === strtolower((string)$adminId)
    ) {
        return $adminName;
    }

    return 'Unknown';
};
$resolveActivityActorRole = static function ($activity) use ($adminId, $currentActorIsSippCoordinator): string {
    $storedActorRole = isset($activity['actor_role']) && is_scalar($activity['actor_role'])
        ? strtolower(str_replace([' ', '-'], '_', trim((string)$activity['actor_role'])))
        : '';
    $activityAdminId = $activity['admin_id'] ?? $activity['admin_Id'] ?? null;
    $isCurrentCoordinatorActivity = $currentActorIsSippCoordinator
        && $adminId !== null
        && strtolower((string)$activityAdminId) === strtolower((string)$adminId);

    if ($storedActorRole === 'sipp_coordinator' || $isCurrentCoordinatorActivity) {
        return 'SIPP Coordinator';
    }

    if (!empty($activity['admin_id']) || !empty($activity['admin_Id'])) {
        return 'Admin';
    }
    if (!empty($activity['adviser_id']) || !empty($activity['adviser_Id'])) {
        return 'Adviser';
    }

    return 'Superadmin';
};
$labelSippCoordinatorAction = static function (string $value): string {
    return preg_replace('/\b(?:administrator|admin)\b/i', 'SIPP Coordinator', $value) ?? $value;
};

foreach ($activities as $activity) {
    $logId = isset($activity['_id']) && $activity['_id'] instanceof MongoDB\BSON\ObjectId
        ? (string)$activity['_id']
        : '';
    if ($logId === '') {
        continue;
    }

    $actionBy = $resolveActivityActorName($activity);
    $actorRole = $resolveActivityActorRole($activity);
    $storedAction = $getActivityField($activity, ['action', 'activity'], 'Activity');
    $details = $getActivityField($activity, ['details', 'description']);
    $action = $normalizeActivityAction($storedAction);
    if ($actorRole === 'SIPP Coordinator') {
        $action = $labelSippCoordinatorAction($action);
        $details = $labelSippCoordinatorAction($details);
    }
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
    $recordAffected = $getActivityField(
        $activity,
        ['record_affected', 'target_user', 'affected_record', 'student_name', 'target_student'],
        'No affected record recorded'
    );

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

    $activityTableLogs[] = [
        'id' => $logId,
        'action_by' => $actionBy,
        'actor_role' => $actorRole,
        'action' => $action,
        'date' => formatActivityDate($dateValue),
        'date_sort' => $dateSortValue,
        'details' => $details !== '' ? $details : 'No details recorded',
        'record' => $recordAffected,
        'archived_at' => formatActivityDate($activity['archived_at'] ?? null)
    ];
}

/* ============================================================
   ADMIN NAME
============================================================ */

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
        Activity Log | OJTRACK Admin
    </title>


    <!-- FONT AWESOME -->

    <link
        rel="stylesheet"
        href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"
    >


    <style>

        /* =====================================================
           ROOT
        ===================================================== */

        :root {

            --green-dark: #145214;
            --green: #1f7a1f;
            --green-light: #eaf7ea;
            --green-soft: #f3faf3;

            --white: #ffffff;

            --text: #172117;
            --muted: #6f786f;

            --border: #e3e9e3;

            --danger: #c62828;
            --danger-light: #fff0f0;

            --warning: #b77900;
            --warning-light: #fff8df;

            --info: #1769aa;
            --info-light: #edf7ff;

            --shadow:
                0 8px 25px rgba(
                    20,
                    82,
                    20,
                    .08
                );

            --radius: 16px;
        }


        /* =====================================================
           RESET
        ===================================================== */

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
                #f5f8f5;

            color:
                var(--text);

            min-height: 100vh;
        }


        button,
        input,
        select {

            font-family: inherit;
        }


        /* =====================================================
           SIDEBAR
        ===================================================== */

        .sidebar {

            position: fixed;

            top: 0;
            left: 0;

            width: 250px;

            height: 100vh;

            background:
                linear-gradient(
                    180deg,
                    #145214 0%,
                    #1f7a1f 100%
                );

            color: white;

            padding:
                22px 15px;

            z-index: 1000;

            box-shadow:
                5px 0 20px
                rgba(0,0,0,.08);
        }


        .logo {

            display: flex;

            align-items: center;

            gap: 12px;

            padding:
                8px 10px 25px;

            border-bottom:
                1px solid
                rgba(255,255,255,.16);

            margin-bottom:
                20px;
        }


        .logo-icon {

            width: 43px;
            height: 43px;

            border-radius: 12px;

            display: flex;

            align-items: center;
            justify-content: center;

            background:
                rgba(255,255,255,.15);

            font-size: 20px;
        }


        .logo-text {

            font-size: 18px;

            font-weight: 800;

            letter-spacing:
                .5px;
        }


        .logo-sub {

            font-size: 10px;

            opacity: .75;

            margin-top: 2px;
        }


        .nav-title {

            font-size: 10px;

            text-transform: uppercase;

            letter-spacing:
                1.2px;

            opacity: .65;

            padding:
                0 12px 9px;
        }


        .nav {

            display: flex;

            flex-direction: column;

            gap: 5px;
        }


        .nav a {

            color: white;

            text-decoration: none;

            display: flex;

            align-items: center;

            gap: 13px;

            padding:
                12px 13px;

            border-radius: 10px;

            font-size: 14px;

            transition:
                .2s ease;
        }


        .nav a i {

            width: 20px;

            text-align: center;

            font-size: 15px;
        }


        .nav a:hover {

            background:
                rgba(255,255,255,.12);

            transform:
                translateX(2px);
        }


        .nav a.active {

            background:
                white;

            color:
                var(--green-dark);

            font-weight:
                700;

            box-shadow:
                0 5px 15px
                rgba(0,0,0,.10);
        }


        .logout {

            position: absolute;

            bottom: 20px;

            left: 15px;

            right: 15px;
        }


        .logout a {

            background:
                rgba(255,255,255,.10);
        }


        /* =====================================================
           MAIN
        ===================================================== */

        .main {

            margin-left: 250px;

            min-height: 100vh;

            padding:
                25px 30px;
        }


        /* =====================================================
           TOPBAR
        ===================================================== */

        .topbar {

            display: flex;

            justify-content:
                space-between;

            align-items:
                center;

            margin-bottom:
                25px;
        }

        .topbar-left {
            display: flex;
            align-items: center;
            width: 100%;
        }

        .activity-scope-switch {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }

        .activity-title-card {
            display: flex;
            flex-direction: column;
            gap: 5px;
            flex: 1;
            width: 100%;
            box-sizing: border-box;
            padding: 16px 20px;
            border: 1px solid var(--border);
            border-radius: 14px;
            background: #fff;
            box-shadow: var(--shadow);
            color: inherit;
            text-align: left;
        }


        .page-title h1 {

            font-size: 27px;

            color:
                #173517;

            margin-bottom:
                5px;
        }


        .page-title p {

            color:
                var(--muted);

            font-size: 13px;
        }


        .admin-badge {

            display: flex;

            align-items: center;

            gap: 10px;

            background:
                white;

            border:
                1px solid
                var(--border);

            padding:
                9px 14px;

            border-radius:
                12px;

            box-shadow:
                var(--shadow);

            font-size: 13px;

            font-weight:
                600;
        }


        .admin-avatar {

            width: 34px;
            height: 34px;

            border-radius: 50%;

            background:
                var(--green-light);

            color:
                var(--green-dark);

            display: flex;

            align-items: center;
            justify-content: center;
        }


        /* =====================================================
           ALERTS
        ===================================================== */

        .alert {

            padding:
                13px 16px;

            border-radius:
                10px;

            margin-bottom:
                20px;

            font-size:
                13px;

            display: flex;

            align-items: center;

            gap: 9px;
        }


        .alert.success {

            background:
                #eaf7ea;

            color:
                #176117;

            border:
                1px solid #c8e7c8;
        }


        .alert.error {

            background:
                #fff0f0;

            color:
                #a51d1d;

            border:
                1px solid #f0c5c5;
        }


        /* =====================================================
           STAT CARDS
        ===================================================== */

        .stats {

            display: grid;

            grid-template-columns:
                repeat(4, 1fr);

            gap: 18px;

            margin-bottom:
                25px;
        }


        .stat-card {

            background:
                white;

            border:
                1px solid
                var(--border);

            border-radius:
                var(--radius);

            padding:
                19px;

            box-shadow:
                var(--shadow);

            display: flex;

            align-items:
                center;

            justify-content:
                space-between;

            transition:
                .2s ease;
        }


        .stat-card:hover {

            transform:
                translateY(-3px);

            box-shadow:
                0 12px 30px
                rgba(20,82,20,.12);
        }


        .stat-info span {

            display: block;

            font-size:
                12px;

            color:
                var(--muted);

            margin-bottom:
                7px;
        }


        .stat-info strong {

            font-size:
                27px;

            color:
                var(--green-dark);
        }


        .stat-icon {

            width: 50px;
            height: 50px;

            border-radius:
                14px;

            display: flex;

            align-items: center;
            justify-content: center;

            background:
                var(--green-light);

            color:
                var(--green-dark);

            font-size:
                19px;
        }


        /* =====================================================
           CONTENT CARD
        ===================================================== */

        .content-card {

            background:
                white;

            border:
                1px solid
                var(--border);

            border-radius:
                var(--radius);

            box-shadow:
                var(--shadow);

            overflow:
                hidden;
        }


        .content-header {

            padding:
                19px 22px;

            display: flex;

            justify-content:
                space-between;

            align-items:
                center;

            border-bottom:
                1px solid
                var(--border);
        }


        .content-header h2 {

            font-size:
                17px;

            color:
                #173517;
        }


        .content-header p {

            font-size:
                12px;

            color:
                var(--muted);

            margin-top:
                4px;
        }


        /* =====================================================
           FILTERS
        ===================================================== */

        .filters {

            padding:
                17px 22px;

            background:
                #fafcf9;

            border-bottom:
                1px solid
                var(--border);

            display: grid;

            grid-template-columns:
                1.7fr 1fr 1fr auto;

            gap: 10px;
        }


        .input-box {

            position: relative;
        }


        .input-box i {

            position: absolute;

            left: 13px;

            top: 50%;

            transform:
                translateY(-50%);

            color:
                #849084;

            font-size:
                13px;
        }


        .input-box input,
        .input-box select {

            width: 100%;

            height: 42px;

            border:
                1px solid
                var(--border);

            border-radius:
                9px;

            padding:
                0 12px 0 37px;

            outline:
                none;

            background:
                white;

            color:
                var(--text);

            font-size:
                13px;
        }


        .input-box select {

            padding-left:
                12px;
        }


        .input-box input:focus,
        .input-box select:focus {

            border-color:
                var(--green);

            box-shadow:
                0 0 0 3px
                rgba(31,122,31,.08);
        }


        .filter-btn {

            height: 42px;

            border: none;

            border-radius: 9px;

            padding:
                0 17px;

            background:
                var(--green);

            color:
                white;

            cursor:
                pointer;

            font-weight:
                700;

            transition:
                .2s ease;
        }


        .filter-btn:hover {

            background:
                var(--green-dark);

            transform:
                translateY(-1px);
        }


        /* =====================================================
           TABLE
        ===================================================== */

        .table-wrap {

            overflow-x:
                auto;
        }


        table {

            width: 100%;

            border-collapse:
                collapse;

            min-width:
                900px;
        }


        thead th {

            background:
                #f5faf5;

            color:
                #607060;

            font-size:
                11px;

            text-transform:
                uppercase;

            letter-spacing:
                .5px;

            text-align:
                left;

            padding:
                14px 17px;

            border-bottom:
                1px solid
                var(--border);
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
            color: var(--green-dark);
            outline: none;
        }

        .activity-sort-indicator {
            color: var(--green);
        }


        tbody td {

            padding:
                15px 17px;

            border-bottom:
                1px solid
                #edf1ed;

            font-size:
                13px;

            vertical-align:
                middle;
        }

        .owner-activity-table {
            width: 100%;
            min-width: 900px;
            table-layout: fixed;
        }

        .owner-activity-table th,
        .owner-activity-table td {
            padding: 12px 10px;
            white-space: normal;
            overflow-wrap: anywhere;
            word-break: break-word;
        }

        .owner-activity-table:not(.is-archived) th:nth-child(1),
        .owner-activity-table:not(.is-archived) td:nth-child(1) {
            width: 16%;
        }

        .owner-activity-table:not(.is-archived) th:nth-child(2),
        .owner-activity-table:not(.is-archived) td:nth-child(2) {
            width: 14%;
        }

        .owner-activity-table:not(.is-archived) th:nth-child(3),
        .owner-activity-table:not(.is-archived) td:nth-child(3) {
            width: 27%;
        }

        .owner-activity-table:not(.is-archived) th:nth-child(4),
        .owner-activity-table:not(.is-archived) td:nth-child(4) {
            width: 17%;
        }

        .owner-activity-table:not(.is-archived) th:nth-child(5),
        .owner-activity-table:not(.is-archived) td:nth-child(5) {
            width: 26%;
        }

        .owner-activity-table.is-monitoring {
            min-width: 1100px;
        }

        .owner-activity-table.is-monitoring th:nth-child(1),
        .owner-activity-table.is-monitoring td:nth-child(1) {
            width: 13%;
        }

        .owner-activity-table.is-monitoring th:nth-child(2),
        .owner-activity-table.is-monitoring td:nth-child(2) {
            width: 11%;
        }

        .owner-activity-table.is-monitoring th:nth-child(3),
        .owner-activity-table.is-monitoring td:nth-child(3) {
            width: 23%;
        }

        .owner-activity-table.is-monitoring th:nth-child(4),
        .owner-activity-table.is-monitoring td:nth-child(4) {
            width: 15%;
        }

        .owner-activity-table.is-monitoring th:nth-child(5),
        .owner-activity-table.is-monitoring td:nth-child(5) {
            width: 10%;
        }

        .owner-activity-table.is-monitoring th:nth-child(6),
        .owner-activity-table.is-monitoring td:nth-child(6) {
            width: 28%;
        }

        .owner-activity-table.is-archived {
            min-width: 1120px;
        }

        .owner-activity-table.is-archived th:nth-child(1),
        .owner-activity-table.is-archived td:nth-child(1) {
            width: 13%;
        }

        .owner-activity-table.is-archived th:nth-child(2),
        .owner-activity-table.is-archived td:nth-child(2) {
            width: 11%;
        }

        .owner-activity-table.is-archived th:nth-child(3),
        .owner-activity-table.is-archived td:nth-child(3) {
            width: 24%;
        }

        .owner-activity-table.is-archived th:nth-child(4),
        .owner-activity-table.is-archived td:nth-child(4) {
            width: 15%;
        }

        .owner-activity-table.is-archived th:nth-child(5),
        .owner-activity-table.is-archived td:nth-child(5) {
            width: 20%;
        }

        .owner-activity-table.is-archived th:nth-child(6),
        .owner-activity-table.is-archived td:nth-child(6) {
            width: 10%;
        }

        .owner-activity-table.is-archived th:nth-child(7),
        .owner-activity-table.is-archived td:nth-child(7) {
            width: 7%;
        }

        .owner-activity-table td {
            vertical-align: top;
        }

        .owner-activity-user {
            color: var(--green-dark);
            font-weight: 700;
        }

        .owner-activity-role {
            display: inline-block;
            margin-top: 6px;
            padding: 3px 8px;
            border-radius: 999px;
            background: var(--green-light);
            color: var(--green-dark);
            font-size: 10px;
            font-weight: 700;
        }

        .owner-activity-detail {
            line-height: 1.45;
        }

        .owner-activity-date {
            display: block;
            margin-top: 5px;
            color: #718071;
            font-size: 11px;
            font-weight: 400;
        }

        .owner-activity-empty {
            padding: 30px;
            color: #718071;
            text-align: center;
        }

        .activity-toolbar {
            padding: 16px 22px;
            background: #fafcf9;
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
        }

        .activity-toolbar-search,
        .activity-toolbar-actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
        }

        .activity-toolbar-search {
            flex: 1 1 220px;
        }

        .activity-toolbar-search .input-box {
            flex: 1 1 220px;
        }

        .activity-toolbar-search input {
            width: 100%;
            height: 40px;
            padding: 0 12px 0 37px;
            border: 1px solid var(--border);
            border-radius: 9px;
            outline: none;
            background: #fff;
            color: var(--text);
            font-size: 13px;
        }

        .activity-toolbar-actions {
            justify-content: flex-end;
        }

        .activity-filter-button,
        .activity-tool-button {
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


        tbody tr {

            transition:
                .18s ease;
        }


        tbody tr:hover {

            background:
                #f8fcf8;
        }


        .activity-cell {

            display: flex;

            align-items:
                center;

            gap: 11px;
        }


        .activity-icon {

            width: 37px;
            height: 37px;

            min-width: 37px;

            border-radius:
                10px;

            display: flex;

            align-items: center;
            justify-content: center;

            font-size:
                13px;
        }


        .activity-icon.success {

            background:
                #eaf7ea;

            color:
                #218221;
        }


        .activity-icon.danger {

            background:
                var(--danger-light);

            color:
                var(--danger);
        }


        .activity-icon.warning {

            background:
                var(--warning-light);

            color:
                var(--warning);
        }


        .activity-icon.info {

            background:
                var(--info-light);

            color:
                var(--info);
        }


        .activity-icon.default {

            background:
                #f0f3f0;

            color:
                #657065;
        }


        .activity-name {

            font-weight:
                700;

            color:
                #213821;
        }


        .activity-description {

            font-size:
                12px;

            color:
                var(--muted);

            margin-top:
                3px;

            max-width:
                320px;
        }


        .badge {

            display:
                inline-flex;

            align-items:
                center;

            padding:
                5px 9px;

            border-radius:
                20px;

            font-size:
                11px;

            font-weight:
                700;

            background:
                var(--green-light);

            color:
                var(--green-dark);
        }


        .role-badge {

            background:
                #f1f5f1;

            color:
                #5f695f;
        }


        .date-text {

            color:
                #667066;

            font-size:
                12px;

            white-space:
                nowrap;
        }


        /* =====================================================
           ACTION BUTTONS
        ===================================================== */

        .row-actions {

            display:
                flex;

            gap:
                6px;
        }


        .icon-btn {

            width: 34px;
            height: 34px;

            border:
                1px solid
                var(--border);

            background:
                white;

            border-radius:
                8px;

            display:
                flex;

            align-items:
                center;

            justify-content:
                center;

            cursor:
                pointer;

            color:
                #647064;

            transition:
                .2s ease;
        }


        .icon-btn:hover {

            background:
                var(--green-light);

            color:
                var(--green-dark);

            border-color:
                #c8dfc8;
        }


        .icon-btn.delete:hover {

            background:
                var(--danger-light);

            color:
                var(--danger);

            border-color:
                #efcccc;
        }


        /* =====================================================
           DETAILS
        ===================================================== */

        .details-row {

            display:
                none;

            background:
                #fbfdfb;
        }


        .details-row.show {

            display:
                table-row;
        }


        .details-content {

            padding:
                18px 22px;

            border-left:
                3px solid
                var(--green);
        }


        .details-grid {

            display:
                grid;

            grid-template-columns:
                repeat(3, 1fr);

            gap:
                13px;
        }


        .detail-item {

            background:
                white;

            border:
                1px solid
                var(--border);

            border-radius:
                9px;

            padding:
                11px 13px;
        }


        .detail-label {

            display:
                block;

            font-size:
                10px;

            color:
                #7b857b;

            text-transform:
                uppercase;

            letter-spacing:
                .5px;

            margin-bottom:
                5px;
        }


        .detail-value {

            font-size:
                12px;

            color:
                #253525;

            word-break:
                break-word;
        }


        /* =====================================================
           EMPTY STATE
        ===================================================== */

        .empty {

            text-align:
                center;

            padding:
                60px 20px;

            color:
                var(--muted);
        }


        .empty i {

            font-size:
                38px;

            color:
                #bdd5bd;

            margin-bottom:
                13px;
        }


        .empty h3 {

            color:
                #4b594b;

            margin-bottom:
                5px;
        }


        .empty p {

            font-size:
                12px;
        }


        /* =====================================================
           MOBILE MENU
        ===================================================== */

        .mobile-menu {

            display:
                none;

            width: 40px;
            height: 40px;

            border: none;

            border-radius: 9px;

            background:
                var(--green);

            color:
                white;

            cursor:
                pointer;
        }


        /* =====================================================
           RESPONSIVE
        ===================================================== */

        @media (max-width: 1100px) {

            .stats {

                grid-template-columns:
                    repeat(2, 1fr);
            }

            .filters {

                grid-template-columns:
                    1fr 1fr;
            }

        }


        @media (max-width: 800px) {

            .sidebar {

                transform:
                    translateX(-100%);

                transition:
                    .25s ease;
            }


            .sidebar.open {

                transform:
                    translateX(0);
            }


            .main {

                margin-left:
                    0;

                padding:
                    18px;
            }


            .mobile-menu {

                display:
                    inline-flex;

                align-items:
                    center;

                justify-content:
                    center;
            }


            .topbar {

                align-items:
                    flex-start;
            }


            .topbar-left {

                display:
                    flex;

                flex-direction:
                    column;

                align-items:
                    stretch;

                gap:
                    10px;
            }

            .activity-scope-switch {
                gap: 6px;
            }


            .admin-badge {

                display:
                    none;
            }


            .filters {

                grid-template-columns:
                    1fr;
            }


            .details-grid {

                grid-template-columns:
                    1fr;
            }

        }


        @media (max-width: 520px) {

            .stats {

                grid-template-columns:
                    1fr;
            }


            .page-title h1 {

                font-size:
                    23px;
            }


            .content-header {

                align-items:
                    flex-start;

                flex-direction:
                    column;

                gap:
                    10px;
            }

        }

    </style>

</head>


<body>


<?php include __DIR__ . '/admin_sidebar.php'; ?>


<!-- =========================================================
     MAIN
========================================================= -->

<main class="main">


    <!-- =====================================================
         TOPBAR
    ===================================================== -->

    <div class="topbar">

        <div class="topbar-left">

            <button
                class="mobile-menu"
                onclick="toggleSidebar()"
            >
                <i class="fa-solid fa-bars"></i>
            </button>


            <div class="page-title activity-title-card">
                <h1>Activity Log</h1>
                <p>Monitor administrative activities and system actions.</p>
            </div>

        </div>

    </div>


    <!-- =====================================================
         ALERTS
    ===================================================== -->

    <?php if ($successMessage): ?>

        <div class="alert success">

            <i class="fa-solid fa-circle-check"></i>

            <?= e($successMessage) ?>

        </div>

    <?php endif; ?>


    <?php if ($errorMessage): ?>

        <div class="alert error">

            <i class="fa-solid fa-circle-exclamation"></i>

            <?= e($errorMessage) ?>

        </div>

    <?php endif; ?>


    <!-- =====================================================
         ACTIVITY CONTENT
    ===================================================== -->

    <section class="content-card">


        <!-- =================================================
             FILTERS
        ================================================= -->

        <form method="GET" class="activity-toolbar">
            <?php if ($archiveView): ?>
                <input type="hidden" name="view" value="archived">
            <?php elseif ($allActivityView): ?>
                <input type="hidden" name="scope" value="all">
            <?php endif; ?>

            <div class="activity-toolbar-search">
                <div class="input-box">
                    <i class="fa-solid fa-magnifying-glass"></i>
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
                    class="activity-filter-button<?= $allActivityView ? '' : ' active' ?>"
                    id="myActivityButton"
                    aria-pressed="<?= $allActivityView ? 'false' : 'true' ?>"
                >
                    <i class="fa-solid fa-user"></i>
                    My Activity
                </button>
                <?php if ($archiveView): ?>
                    <a class="activity-tool-button" href="admin_activity_log.php<?= $search !== '' ? '?search=' . rawurlencode($search) : '' ?>">
                        <i class="fa-solid fa-arrow-left"></i>
                        Active Logs
                    </a>
                <?php else: ?>
                    <?php if (!$allActivityView && $activities !== []): ?>
                        <button type="button" class="activity-tool-button" id="archiveLogsButton">
                            <i class="fa-solid fa-box-archive"></i>
                            Archive My Logs
                        </button>
                    <?php endif; ?>
                    <a
                        class="activity-tool-button"
                        href="admin_activity_log.php?<?= e(http_build_query(array_filter([
                            'view' => 'archived',
                            'search' => $search !== '' ? $search : null
                        ], static fn($value) => $value !== null))) ?>"
                    >
                        <i class="fa-solid fa-box-open"></i>
                        View My Archive
                    </a>
                <?php endif; ?>

            </div>
        </form>

        <div class="table-wrap">
            <table class="owner-activity-table<?= $archiveView ? ' is-archived' : ($allActivityView ? ' is-monitoring' : '') ?>" id="ownerActivityTable" aria-live="polite">
                <thead></thead>
                <tbody></tbody>
            </table>
        </div>
        <script type="application/json" id="adminActivityTableData"><?= json_encode(
            $activityTableLogs,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        ) ?></script>

        <!-- =================================================
             LEGACY TABLE
        ================================================= -->

        <div class="table-wrap" style="display:none;">

            <?php if (!empty($activities)): ?>

                <table>

                    <thead>

                        <tr>

                            <th>
                                Activity
                            </th>

                            <th>
                                Target User
                            </th>

                            <th>
                                Role
                            </th>

                            <th>
                                Performed By
                            </th>

                            <th>
                                Date & Time
                            </th>

                            <th>
                                Action
                            </th>

                        </tr>

                    </thead>


                    <tbody>

                    <?php foreach ($activities as $index => $activity): ?>

                        <?php

                        $action =
                            (string)(
                                $activity['action']
                                ?? 'System Activity'
                            );

                        $description =
                            (string)(
                                $activity['details']
                                ?? $activity['description']
                                ?? ''
                            );

                        $targetUser =
                            (string)(
                                $activity['record_affected']
                                ?? '—'
                            );

                        $targetRole = '—';

                        $createdBy =
                            $resolveActivityActorName($activity);

                        $ipAddress = '—';

                        $details =
                            (string)(
                                $activity['details']
                                ?? '—'
                            );

                        if ($resolveActivityActorRole($activity) === 'SIPP Coordinator') {
                            $action = $labelSippCoordinatorAction($action);
                            $description = $labelSippCoordinatorAction($description);
                            $details = $labelSippCoordinatorAction($details);
                        }

                        $actionClass =
                            getActionClass($action);

                        $actionIcon =
                            getActionIcon($action);

                        $activityId =
                            isset($activity['_id'])
                                ? (string)$activity['_id']
                                : '';

                        ?>

                        <!-- MAIN ROW -->

                        <tr>

                            <td>

                                <div class="activity-cell">

                                    <div
                                        class="activity-icon <?= e($actionClass) ?>"
                                    >

                                        <i
                                            class="fa-solid <?= e($actionIcon) ?>"
                                        ></i>

                                    </div>


                                    <div>

                                        <div class="activity-name">

                                            <?= e($action) ?>

                                        </div>


                                        <div class="activity-description">

                                            <?= e($description ?: 'No description available.') ?>

                                        </div>

                                    </div>

                                </div>

                            </td>


                            <td>

                                <?= e($targetUser) ?>

                            </td>


                            <td>

                                <?php if ($targetRole !== '—'): ?>

                                    <span class="badge role-badge">

                                        <?= e(
                                            ucfirst(
                                                $targetRole
                                            )
                                        ) ?>

                                    </span>

                                <?php else: ?>

                                    <span
                                        style="color:#9aa39a;"
                                    >
                                        —
                                    </span>

                                <?php endif; ?>

                            </td>


                            <td>

                                <strong>
                                    <?= e($createdBy) ?>
                                </strong>

                            </td>


                            <td>

                                <span class="date-text">

                                    <?= e(
                                        formatActivityDate(
                                            $activity['date']
                                            ??
                                            $activity['created']
                                            ??
                                            $activity['created_at']
                                            ?? null
                                        )
                                    ) ?>

                                </span>

                            </td>


                            <td>

                                <div class="row-actions">


                                    <!-- DETAILS -->

                                    <button
                                        type="button"
                                        class="icon-btn"
                                        title="View Details"
                                        onclick="toggleDetails(<?= $index ?>)"
                                    >

                                        <i class="fa-solid fa-eye"></i>

                                    </button>


                                    <!-- DELETE -->

                                    <?php if ($activityId): ?>

                                        <button
                                            type="button"
                                            class="icon-btn delete"
                                            title="Delete"
                                            onclick="deleteActivity('<?= e($activityId) ?>')"
                                        >

                                            <i class="fa-solid fa-trash"></i>

                                        </button>

                                    <?php endif; ?>


                                </div>

                            </td>

                        </tr>


                        <!-- DETAILS ROW -->

                        <tr
                            id="details-<?= $index ?>"
                            class="details-row"
                        >

                            <td
                                colspan="6"
                            >

                                <div class="details-content">

                                    <div class="details-grid">


                                        <div class="detail-item">

                                            <span class="detail-label">
                                                Action
                                            </span>

                                            <span class="detail-value">
                                                <?= e($action) ?>
                                            </span>

                                        </div>


                                        <div class="detail-item">

                                            <span class="detail-label">
                                                Target User
                                            </span>

                                            <span class="detail-value">
                                                <?= e($targetUser) ?>
                                            </span>

                                        </div>


                                        <div class="detail-item">

                                            <span class="detail-label">
                                                Target Role
                                            </span>

                                            <span class="detail-value">
                                                <?= e($targetRole) ?>
                                            </span>

                                        </div>


                                        <div class="detail-item">

                                            <span class="detail-label">
                                                Performed By
                                            </span>

                                            <span class="detail-value">
                                                <?= e($createdBy) ?>
                                            </span>

                                        </div>


                                        <div class="detail-item">

                                            <span class="detail-label">
                                                IP Address
                                            </span>

                                            <span class="detail-value">
                                                <?= e($ipAddress) ?>
                                            </span>

                                        </div>


                                        <div class="detail-item">

                                            <span class="detail-label">
                                                Date & Time
                                            </span>

                                            <span class="detail-value">
                                                <?= e(
                                                    formatActivityDate(
                                                        $activity['date']
                                                        ??
                                                        $activity['created']
                                                        ??
                                                        $activity['created_at']
                                                        ?? null
                                                    )
                                                ) ?>
                                            </span>

                                        </div>


                                        <div
                                            class="detail-item"
                                            style="grid-column:1/-1;"
                                        >

                                            <span class="detail-label">
                                                Details
                                            </span>

                                            <span class="detail-value">
                                                <?= e($details) ?>
                                            </span>

                                        </div>


                                    </div>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>


            <?php else: ?>

                <div class="empty">

                    <i class="fa-solid fa-clock-rotate-left"></i>

                    <h3>
                        No Activity Found
                    </h3>

                    <p>
                        There are no activity records matching your filters.
                    </p>

                </div>

            <?php endif; ?>

        </div>

    </section>


</main>


<!-- =========================================================
     HIDDEN FORMS
========================================================= -->

<form
    id="deleteForm"
    method="POST"
    style="display:none;"
>

    <input
        type="hidden"
        name="action"
        value="delete_activity"
    >

    <input
        type="hidden"
        name="activity_id"
        id="deleteActivityId"
    >

</form>


<script>

/* ============================================================
   SIDEBAR
============================================================ */

function toggleSidebar()
{
    const sidebar =
        document.getElementById('sidebar');

    sidebar.classList.toggle('open');
}


/* ============================================================
   ACTIVITY DETAILS
============================================================ */

function toggleDetails(index)
{
    const row =
        document.getElementById(
            'details-' + index
        );

    if (!row) {
        return;
    }

    row.classList.toggle('show');
}


/* ============================================================
   DELETE ACTIVITY
============================================================ */

function deleteActivity(id)
{
    if (!id) {
        return;
    }

    const confirmed =
        confirm(
            'Are you sure you want to delete this activity log?'
        );

    if (!confirmed) {
        return;
    }

    document.getElementById(
        'deleteActivityId'
    ).value = id;

    document.getElementById(
        'deleteForm'
    ).submit();
}


/* ============================================================
   AUTO HIDE ALERT
============================================================ */

setTimeout(function()
{
    document
        .querySelectorAll('.alert')
        .forEach(function(alert)
        {
            alert.style.opacity = '0';

            alert.style.transition =
                'opacity .4s ease';

            setTimeout(function()
            {
                alert.remove();
            }, 400);
        });

}, 4000);


/* ============================================================
   ENTER KEY SEARCH
============================================================ */

document
    .querySelectorAll('.filters input')
    .forEach(function(input)
    {
        input.addEventListener(
            'keypress',
            function(event)
            {
                if (event.key === 'Enter') {

                    this.form.submit();

                }
            }
        );
    });

const ownerActivitySearch =
    document.getElementById('ownerActivitySearch');

const adminActivityData = JSON.parse(
    document.getElementById('adminActivityTableData').textContent || '[]'
);
const adminArchiveView = <?= json_encode($archiveView) ?>;
const adminAllActivityView = <?= json_encode($allActivityView) ?>;
const adminActivityTable = document.getElementById('ownerActivityTable');
const adminActivityHead = adminActivityTable.querySelector('thead');
const adminActivityBody = adminActivityTable.querySelector('tbody');
let adminActivitySort = { key: 'date_sort', direction: 'desc' };

function createAdminActivityNode(tagName, className, text)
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

function renderAdminActivities()
{
    const query = ownerActivitySearch.value.trim().toLowerCase();
    const filtered = adminActivityData.filter(function (log) {
        return [
            log.actor_role,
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
    ];
    if (adminAllActivityView) {
        columns.push({ key: 'actor_role', label: 'Role' });
    }
    columns.push({ key: 'record', label: 'Record Affected' });
    if (adminArchiveView) {
        columns.push({ key: 'archived_at', label: 'Archived At' });
        columns.push({ key: 'restore', label: 'Action' });
    }

    const header = document.createElement('tr');
    columns.forEach(function (column) {
        const cell = document.createElement('th');
        if (column.key === 'restore') {
            cell.textContent = column.label;
        } else {
            const sortButton = createAdminActivityNode(
                'button',
                'activity-sort-button',
                column.label
            );
            sortButton.type = 'button';
            sortButton.dataset.sortKey = column.key;
            sortButton.setAttribute(
                'aria-label',
                'Sort by ' + column.label
            );
            if (adminActivitySort.key === column.key) {
                cell.setAttribute(
                    'aria-sort',
                    adminActivitySort.direction === 'asc'
                        ? 'ascending'
                        : 'descending'
                );
                sortButton.appendChild(
                    createAdminActivityNode(
                        'span',
                        'activity-sort-indicator',
                        adminActivitySort.direction === 'asc' ? ' ▲' : ' ▼'
                    )
                );
            }
            cell.appendChild(sortButton);
        }
        header.appendChild(cell);
    });
    adminActivityHead.replaceChildren(header);
    adminActivityBody.replaceChildren();
    adminActivityHead.querySelectorAll('[data-sort-key]').forEach(function (button) {
        button.addEventListener('click', function () {
            const key = button.dataset.sortKey;
            if (!key) return;

            if (adminActivitySort.key === key) {
                adminActivitySort.direction = adminActivitySort.direction === 'asc'
                    ? 'desc'
                    : 'asc';
            } else {
                adminActivitySort = { key: key, direction: 'asc' };
            }
            renderAdminActivities();
        });
    });

    if (filtered.length === 0) {
        const row = document.createElement('tr');
        const cell = createAdminActivityNode(
            'td',
            'activity-table-empty',
            adminArchiveView
                ? 'No archived activity logs found.'
                : 'No activity records match the current filters.'
        );
        cell.colSpan = columns.length;
        row.appendChild(cell);
        adminActivityBody.appendChild(row);
        return;
    }

    filtered.sort(function (firstLog, secondLog) {
        if (adminActivitySort.key === 'date_sort') {
            const firstDate = Number(firstLog.date_sort) || 0;
            const secondDate = Number(secondLog.date_sort) || 0;
            return adminActivitySort.direction === 'asc'
                ? firstDate - secondDate
                : secondDate - firstDate;
        }

        const firstValue = String(firstLog[adminActivitySort.key] || '');
        const secondValue = String(secondLog[adminActivitySort.key] || '');
        const comparison = firstValue.localeCompare(secondValue, undefined, {
            sensitivity: 'base',
            numeric: true
        });

        return adminActivitySort.direction === 'asc' ? comparison : -comparison;
    });

    filtered.forEach(function (log) {
        const row = document.createElement('tr');
        row.appendChild(createAdminActivityNode('td', '', log.date || 'Unknown date'));
        row.appendChild(createAdminActivityNode('td', '', log.action || 'Activity'));
        const details = log.details || 'No details recorded';
        const detailsCell = createAdminActivityNode('td', 'owner-activity-detail', details);
        detailsCell.title = details;
        row.appendChild(detailsCell);
        if (adminAllActivityView) {
            row.appendChild(createAdminActivityNode('td', 'owner-activity-role', log.actor_role || 'Unknown'));
        }
        row.appendChild(createAdminActivityNode('td', 'owner-activity-detail', log.record || 'No affected record recorded'));

        if (adminArchiveView) {
            row.appendChild(createAdminActivityNode('td', '', log.archived_at || 'Unknown date'));
            const actionCell = createAdminActivityNode('td', 'activity-table-action');
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'admin_activity_log.php?view=archived';
            form.className = 'activity-restore-form';

            const actionInput = document.createElement('input');
            actionInput.type = 'hidden';
            actionInput.name = 'action';
            actionInput.value = 'restore_log';
            const idInput = document.createElement('input');
            idInput.type = 'hidden';
            idInput.name = 'log_id';
            idInput.value = log.id;

            const restoreButton = createAdminActivityNode('button', 'activity-restore-button', 'Restore');
            restoreButton.type = 'submit';
            const restoreIcon = document.createElement('i');
            restoreIcon.className = 'fa-solid fa-rotate-left';
            restoreIcon.setAttribute('aria-hidden', 'true');
            restoreButton.prepend(restoreIcon, document.createTextNode(' '));
            form.append(actionInput, idInput, restoreButton);
            actionCell.appendChild(form);
            row.appendChild(actionCell);
        }

        adminActivityBody.appendChild(row);
    });
}

ownerActivitySearch.addEventListener('input', renderAdminActivities);
renderAdminActivities();

function submitAdminActivityAction(action)
{
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = 'admin_activity_log.php';
    const actionInput = document.createElement('input');
    actionInput.type = 'hidden';
    actionInput.name = 'action';
    actionInput.value = action;
    form.appendChild(actionInput);
    document.body.appendChild(form);
    form.submit();
}

function navigateToActivityScope(showAll)
{
    const query = new URLSearchParams();
    const search = ownerActivitySearch.value.trim();
    if (showAll) {
        query.set('scope', 'all');
    } else if (adminArchiveView) {
        query.set('view', 'archived');
    }
    if (search !== '') {
        query.set('search', search);
    }
    window.location.href = 'admin_activity_log.php' + (query.toString() ? '?' + query.toString() : '');
}

document.getElementById('myActivityButton').addEventListener('click', function () {
    navigateToActivityScope(false);
});

const archiveLogsButton = document.getElementById('archiveLogsButton');
if (archiveLogsButton) {
    archiveLogsButton.addEventListener('click', function () {
        if (window.confirm('Archive all of your active activity logs?')) {
            submitAdminActivityAction('archive_logs');
        }
    });
}

</script>


</body>

</html>