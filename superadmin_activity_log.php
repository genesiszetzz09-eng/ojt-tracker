<?php

session_start();

require_once __DIR__ . '/db_connect.php';

/* =========================================================
   SUPER ADMIN ACCESS
========================================================= */

if (
    !isset($_SESSION['superadmin']) ||
    empty($_SESSION['superadmin'])
) {
    header("Location: superadminlogin.php");
    exit();
}


/* =========================================================
   MONGODB COLLECTIONS
========================================================= */

try {

    $activeActivityCollection = getActivityLogsCollection();
    $archiveActivityCollection = getActivityLogArchiveCollection();
    $superadminUsersCollection = getSuperadminCollection();
    $adminUsersCollection = getAdminsCollection();
    $adviserUsersCollection = getAdvisersCollection();
    $studentUsersCollection = getStudentsCollection();

} catch (Throwable $e) {

    die(
        "MongoDB collection error: " .
        htmlspecialchars($e->getMessage())
    );
}


/* =========================================================
   CURRENT SUPERADMIN
========================================================= */

$currentSuperadmin = null;
$superadminId = null;

try {

    $sessionSuperadmin = $_SESSION['superadmin'] ?? null;

    $superadminId = null;

    if (is_array($sessionSuperadmin)) {

        $superadminId =
            $sessionSuperadmin['superadmin_id']
            ?? $sessionSuperadmin['id']
            ?? $sessionSuperadmin['email']
            ?? $sessionSuperadmin['username']
            ?? null;

    } elseif ($sessionSuperadmin !== null) {

        $superadminId = (string)$sessionSuperadmin;

    }

    if ($superadminId !== null && $superadminId !== '') {

        $superadminQuery = [
            '$or' => [
                ['superadmin_id' => $superadminId],
                ['email' => $superadminId],
                ['username' => $superadminId]
            ]
        ];

        try {
            $superadminQuery['$or'][] = [
                '_id' => new MongoDB\BSON\ObjectId((string)$superadminId)
            ];
        } catch (Throwable $e) {
            // Session identifiers may be usernames rather than MongoDB ObjectIds.
        }

        $currentSuperadmin = $superadminUsersCollection->findOne($superadminQuery);

    }

} catch (Throwable $e) {

    $currentSuperadmin = null;
}

$currentSuperadminName = (string)(
    $_SESSION['superadmin_name']
    ?? $currentSuperadmin['username']
    ?? $currentSuperadmin['name']
    ?? $superadminId
    ?? 'Superadmin'
);
$superadminActorId = resolveActivityActorId('superadmin', $currentSuperadminName);
$archiveView = ($_GET['view'] ?? '') === 'archived';
$activityCollection = $archiveView
    ? $archiveActivityCollection
    : $activeActivityCollection;
$ownerConditions = [
    [
        'action_by' => $currentSuperadminName,
        'admin_id' => null,
        'adviser_id' => null,
    ],
];
if ($superadminActorId !== null) {
    $ownerConditions[] = ['superadmin_Id' => $superadminActorId];
    $ownerConditions[] = ['superadmin_id' => $superadminActorId];
}
$ownerFilter = ['$or' => $ownerConditions];


/* =========================================================
   DELETE ONE LOG
========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $postAction = $_POST['action'] ?? '';

    if ($postAction !== '' && $currentSuperadminName === '') {
        $_SESSION['activity_log_error'] =
            "Unable to identify the signed-in superadmin for this activity log action.";
        header("Location: superadmin_activity_log.php");
        exit();
    }

    if ($postAction === 'delete_log') {

        $logId = $_POST['log_id'] ?? '';

        try {

            if ($logId !== '') {

                $objectId = null;

                try {
                    $objectId = new MongoDB\BSON\ObjectId($logId);
                } catch (Throwable $e) {
                    $objectId = null;
                }

                if ($objectId !== null) {

                    $activityCollection->deleteOne([
                        '$and' => [
                            ['_id' => $objectId],
                            $ownerFilter
                        ]
                    ]);
                }
            }

        } catch (Throwable $e) {

            $_SESSION['activity_log_error'] =
                "Unable to delete the activity log.";
        }

        header("Location: superadmin_activity_log.php");
        exit();
    }


    if ($postAction === 'archive_logs') {

        try {
            $archiveCount = archiveActivityLogs($ownerFilter);
            $_SESSION['activity_log_success'] =
                number_format($archiveCount) .
                " activity log(s) archived.";

        } catch (Throwable $e) {

            error_log('Unable to archive activity logs: ' . $e->getMessage());
            $_SESSION['activity_log_error'] =
                "Unable to archive activity logs.";
        }

        header("Location: superadmin_activity_log.php?view=archived");
        exit();
    }

    if ($postAction === 'restore_log') {

        $logId = trim((string)($_POST['log_id'] ?? ''));

        try {
            $restored = restoreActivityLog($logId, $ownerFilter);
            $_SESSION['activity_log_success'] =
                $restored
                    ? "Activity log restored to active logs."
                    : "This activity log was not found in the archive.";
        } catch (Throwable $e) {
            error_log('Unable to restore activity log: ' . $e->getMessage());
            $_SESSION['activity_log_error'] =
                "Unable to restore the activity log.";
        }

        header("Location: superadmin_activity_log.php?view=archived");
        exit();
    }
}


/* =========================================================
   FILTERS
========================================================= */

$search = trim($_GET['search'] ?? '');

$adminIdentities = [];
$adviserIdentities = [];
$superadminIdentities = [];
$studentIdentities = [];
$studentAccounts = [];
$studentActivityIdentityValues = [];
$activityActorNamesById = [
    'admin' => [],
    'adviser' => [],
    'superadmin' => [],
    'student' => []
];

$addIdentities = static function (&$identities, $document, array $fields): void {
    foreach ($fields as $field) {
        if (
            isset($document[$field]) &&
            (is_scalar($document[$field]) || $document[$field] instanceof MongoDB\BSON\ObjectId)
        ) {
            $identity = strtolower(trim((string)$document[$field]));
            if ($identity !== '') {
                $identities[$identity] = true;
            }
        }
    }
};

try {
    foreach ($adminUsersCollection->find([], [
        'projection' => [
            'username' => 1,
            'name' => 1,
            'full_name' => 1,
            'email' => 1,
            'status' => 1
        ]
    ]) as $admin) {
        $addIdentities($adminIdentities, $admin, ['_id', 'username', 'name', 'full_name', 'email']);
        $adminId = isset($admin['_id']) ? strtolower((string)$admin['_id']) : '';
        $adminName = trim((string)($admin['username'] ?? $admin['name'] ?? $admin['full_name'] ?? $admin['email'] ?? ''));
        if ($adminId !== '' && $adminName !== '') {
            $activityActorNamesById['admin'][$adminId] = $adminName;
        }
    }
} catch (Throwable $e) {
    error_log('Unable to load admin identities for activity logs: ' . $e->getMessage());
}

try {
    foreach ($adviserUsersCollection->find([], [
        'projection' => [
            'adviser_name' => 1,
            'fullname' => 1,
            'full_name' => 1,
            'name' => 1,
            'username' => 1,
            'email' => 1,
            'adviser_id' => 1,
            'status' => 1
        ]
    ]) as $adviser) {
        $addIdentities($adviserIdentities, $adviser, [
            'adviser_name',
            'fullname',
            'full_name',
            'name',
            'username',
            'email',
            'adviser_id',
            '_id'
        ]);
        $adviserId = isset($adviser['_id']) ? strtolower((string)$adviser['_id']) : '';
        $adviserName = trim((string)($adviser['adviser_name'] ?? $adviser['fullname'] ?? $adviser['full_name'] ?? $adviser['name'] ?? $adviser['username'] ?? $adviser['email'] ?? ''));
        if ($adviserId !== '' && $adviserName !== '') {
            $activityActorNamesById['adviser'][$adviserId] = $adviserName;
        }
    }
} catch (Throwable $e) {
    error_log('Unable to load adviser identities for activity logs: ' . $e->getMessage());
}

$currentSuperadminIdentities = [];
$addIdentities($currentSuperadminIdentities, $_SESSION, ['superadmin_name']);
$addIdentities($currentSuperadminIdentities, ['identity' => $superadminId ?? ''], ['identity']);
$addIdentities($currentSuperadminIdentities, $currentSuperadmin ?? [], [
    'username',
    'name',
    'full_name',
    'email',
    'superadmin_id',
    'id',
    '_id'
]);
foreach (array_keys($currentSuperadminIdentities) as $identity) {
    $superadminIdentities[$identity] = true;
}

try {
    foreach ($superadminUsersCollection->find([], [
        'projection' => [
            'username' => 1,
            'name' => 1,
            'full_name' => 1,
            'email' => 1,
            'superadmin_id' => 1,
            'id' => 1,
            'status' => 1
        ]
    ]) as $superadmin) {
        $addIdentities($superadminIdentities, $superadmin, [
            'username',
            'name',
            'full_name',
            'email',
            'superadmin_id',
            'id',
            '_id'
        ]);
        $superadminIdValue = isset($superadmin['_id']) ? strtolower((string)$superadmin['_id']) : '';
        $superadminName = trim((string)($superadmin['username'] ?? $superadmin['name'] ?? $superadmin['full_name'] ?? $superadmin['email'] ?? ''));
        if ($superadminIdValue !== '' && $superadminName !== '') {
            $activityActorNamesById['superadmin'][$superadminIdValue] = $superadminName;
        }
    }
} catch (Throwable $e) {
    error_log('Unable to load superadmin identities for activity logs: ' . $e->getMessage());
}

try {
    foreach ($studentUsersCollection->find([], [
        'projection' => [
            'student_id' => 1,
            'student_number' => 1,
            'studentId' => 1,
            'studentID' => 1,
            'id_number' => 1,
            'school_id' => 1,
            'first_name' => 1,
            'middle_name' => 1,
            'last_name' => 1,
            'full_name' => 1,
            'fullname' => 1,
            'name' => 1,
            'username' => 1,
            'email' => 1,
            'email_address' => 1
        ]
    ]) as $student) {
        $studentAccounts[] = $student;
        $studentFields = [
            '_id',
            'student_id',
            'student_number',
            'studentId',
            'studentID',
            'id_number',
            'school_id',
            'full_name',
            'fullname',
            'name',
            'username',
            'email',
            'email_address'
        ];
        $addIdentities($studentIdentities, $student, $studentFields);

        $studentName = trim((string)(
            $student['full_name']
            ?? $student['fullname']
            ?? $student['name']
            ?? trim(
                (string)($student['first_name'] ?? '') . ' ' .
                (string)($student['middle_name'] ?? '') . ' ' .
                (string)($student['last_name'] ?? '')
            )
        ));
        if ($studentName === '') {
            $studentName = trim((string)(
                $student['student_number']
                ?? $student['student_id']
                ?? $student['email_address']
                ?? $student['email']
                ?? 'Student'
            ));
        }

        foreach ($studentFields as $field) {
            if (
                isset($student[$field]) &&
                (is_scalar($student[$field]) || $student[$field] instanceof MongoDB\BSON\ObjectId)
            ) {
                $studentIdentityValue = trim((string)$student[$field]);
                $studentIdentity = strtolower($studentIdentityValue);
                if ($studentIdentity !== '') {
                    $activityActorNamesById['student'][$studentIdentity] = $studentName;
                    $studentActivityIdentityValues[] = $studentIdentityValue;
                }
            }
        }
    }
    $studentActivityIdentityValues = array_values(array_unique($studentActivityIdentityValues));
} catch (Throwable $e) {
    error_log('Unable to load student identities for activity logs: ' . $e->getMessage());
}


/* =========================================================
   BUILD MONGODB QUERY
========================================================= */

$filter = ['$and' => [$ownerFilter]];


/* =========================================================
   SEARCH
========================================================= */

$safeSearch = preg_quote($search, '/');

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
$filter['$and'][] = $archiveStateFilter;
if ($search !== '') {
    $filter['$and'][] = [
        '$or' => [
            ['action' => ['$regex' => $safeSearch, '$options' => 'i']],
            ['action_by' => ['$regex' => $safeSearch, '$options' => 'i']],
            ['activity' => ['$regex' => $safeSearch, '$options' => 'i']],
            ['details' => ['$regex' => $safeSearch, '$options' => 'i']],
            ['record_affected' => ['$regex' => $safeSearch, '$options' => 'i']]
        ]
    ];
}


/* =========================================================
   GET ACTIVITY LOGS
========================================================= */

$activities = [];
$activityLoadError = '';

if ($currentSuperadminName === '') {
    $activityLoadError = 'The signed-in superadmin could not be identified, so activity logs were not loaded.';
} else {
    try {

        $cursor = $activityCollection->find(
            $filter,
            [
                'sort' => [
                    'date' => -1,
                    'created' => -1,
                    '_id' => -1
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
                    $ownerFilter,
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
                'limit' => 500,
            ]) as $legacyActivity) {
                $activities[] = $legacyActivity;
            }
        }

    } catch (Throwable $e) {
        error_log('Unable to fetch activity timeline records: ' . $e->getMessage());
        $activityLoadError = 'Activity logs could not be loaded from the configured activity logs collection.';
        $activities = [];
    }
}


/* =========================================================
   HELPERS
========================================================= */

function getActivityValue($activity, $fields, $default = '')
{
    foreach ($fields as $field) {

        if (
            isset($activity[$field]) &&
            $activity[$field] !== null &&
            $activity[$field] !== ''
        ) {
            return $activity[$field];
        }
    }

    return $default;
}


function getActivityActorRole(
    $activity,
    array $adminIdentities,
    array $adviserIdentities,
    array $superadminIdentities,
    array $studentIdentities
): string
{
    foreach (['actor_role', 'user_role', 'role', 'account_type'] as $field) {
        if (!isset($activity[$field]) || !is_scalar($activity[$field])) {
            continue;
        }

        $role = strtolower(str_replace([' ', '-'], '_', trim((string)$activity[$field])));
        if (in_array($role, ['student', 'learner'], true)) {
            return 'student';
        }
        if ($role === 'sipp_coordinator') {
            return 'admin';
        }
    }

    if (!empty($activity['superadmin_id']) || !empty($activity['superadmin_Id'])) {
        return 'superadmin';
    }
    if (!empty($activity['admin_id']) || !empty($activity['admin_Id'])) {
        return 'admin';
    }
    if (!empty($activity['adviser_id']) || !empty($activity['adviser_Id'])) {
        return 'adviser';
    }

    $actionBy = strtolower(trim((string)($activity['action_by'] ?? '')));
    if ($actionBy !== '' && isset($superadminIdentities[$actionBy])) {
        return 'superadmin';
    }

    foreach (['actor_role', 'user_role', 'role', 'account_type'] as $field) {
        if (!isset($activity[$field]) || !is_scalar($activity[$field])) {
            continue;
        }

        $role = strtolower(trim((string)$activity[$field]));

        if (in_array($role, ['admin', 'administrator'], true)) {
            return 'admin';
        }

        if (in_array($role, ['adviser', 'advisor'], true)) {
            return 'adviser';
        }

        if (in_array($role, ['superadmin', 'super_admin', 'subadmin', 'sub_admin'], true)) {
            return 'superadmin';
        }
    }

    foreach ([
        'superadmin_name' => 'superadmin',
        'admin_name' => 'admin',
        'adviser_name' => 'adviser'
    ] as $field => $role) {
        if (!empty($activity[$field])) {
            return $role;
        }
    }

    foreach ([
        'student_id',
        'student_Id',
        'student_number',
        'studentId',
        'studentID',
        'action_by',
        'student_name',
        'target_user',
        'user',
        'username'
    ] as $field) {
        if (!isset($activity[$field]) || !is_scalar($activity[$field])) {
            continue;
        }

        $identity = strtolower(trim((string)$activity[$field]));
        if ($identity !== '' && isset($studentIdentities[$identity])) {
            return 'student';
        }
    }

    foreach (['created_by', 'actor', 'user_name', 'username', 'user', 'admin', 'adviser', 'superadmin'] as $field) {
        if (!isset($activity[$field]) || !is_scalar($activity[$field])) {
            continue;
        }

        $identity = strtolower(trim((string)$activity[$field]));
        if ($identity === '') {
            continue;
        }

        if (isset($superadminIdentities[$identity])) {
            return 'superadmin';
        }

        if (isset($adminIdentities[$identity])) {
            return 'admin';
        }

        if (isset($adviserIdentities[$identity])) {
            return 'adviser';
        }
        if (isset($studentIdentities[$identity])) {
            return 'student';
        }
    }

    return '';
}

function getActivityRoleLabel(string $role): string
{
    return [
        'admin' => 'SIPP Coordinator',
        'adviser' => 'Adviser',
        'superadmin' => 'Director/OJT Head',
        'student' => 'Student'
    ][$role] ?? '';
}

function relabelActivityText(string $text, string $role): string
{
    if ($role === 'admin') {
        return preg_replace('/\b(?:administrator|admin)\b/i', 'SIPP Coordinator', $text) ?? $text;
    }
    if ($role === 'superadmin') {
        return preg_replace('/\bsuper[\s_-]*admin\b/i', 'Director/OJT Head', $text) ?? $text;
    }

    return $text;
}


function formatActivityDate($value)
{
    if ($value instanceof MongoDB\BSON\UTCDateTime) {

        try {

            return $value
                ->toDateTime()
                ->setTimezone(
                    new DateTimeZone('Asia/Manila')
                )
                ->format('M d, Y h:i A');

        } catch (Throwable $e) {

            return '';
        }
    }


    if ($value instanceof DateTimeInterface) {

        return $value
            ->setTimezone(
                new DateTimeZone('Asia/Manila')
            )
            ->format('M d, Y h:i A');
    }


    if (is_numeric($value)) {

        $date = new DateTime();

        $date->setTimestamp((int)$value);

        return $date
            ->setTimezone(
                new DateTimeZone('Asia/Manila')
            )
            ->format('M d, Y h:i A');
    }


    if (is_string($value) && trim($value) !== '') {

        try {

            $date = new DateTime($value);

            return $date
                ->setTimezone(
                    new DateTimeZone('Asia/Manila')
                )
                ->format('M d, Y h:i A');

        } catch (Throwable $e) {
            return $value;
        }
    }

    return 'Unknown date';
}


function getActivityActorName($activity, string $role = '', array $actorNamesById = []): string
{
    $foreignKeyFields = [
        'admin' => ['admin_id', 'admin_Id'],
        'adviser' => ['adviser_id', 'adviser_Id'],
        'superadmin' => 'superadmin_Id',
        'student' => [
            'student_id',
            'student_Id',
            'student_number',
            'studentId',
            'studentID',
            'action_by',
            'student_name',
            'target_user',
            'user',
            'username'
        ]
    ];
    $foreignKeyFieldsForRole = $foreignKeyFields[$role] ?? [];
    foreach ((array)$foreignKeyFieldsForRole as $foreignKeyField) {
        if (
            isset($activity[$foreignKeyField]) &&
            (is_scalar($activity[$foreignKeyField]) || $activity[$foreignKeyField] instanceof MongoDB\BSON\ObjectId)
        ) {
            $actorId = strtolower((string)$activity[$foreignKeyField]);
            if (isset($actorNamesById[$role][$actorId])) {
                return $actorNamesById[$role][$actorId];
            }
        }
    }
    if ($role === 'student') {
        foreach ((array)$foreignKeyFieldsForRole as $foreignKeyField) {
            if (!isset($activity[$foreignKeyField]) || !is_scalar($activity[$foreignKeyField])) {
                continue;
            }
            $studentIdentity = strtolower(trim((string)$activity[$foreignKeyField]));
            if (isset($actorNamesById[$role][$studentIdentity])) {
                return $actorNamesById[$role][$studentIdentity];
            }
        }
    }

    if (isset($activity['action_by']) && is_scalar($activity['action_by'])) {
        return trim((string)$activity['action_by']);
    }

    $roleFields = [
        'admin' => ['admin_name', 'admin'],
        'adviser' => ['adviser_name', 'adviser'],
        'superadmin' => ['superadmin_name', 'superadmin'],
        'student' => ['student_name', 'student', 'target_user', 'username']
    ];

    $fields = array_merge(
        $roleFields[$role] ?? [],
        ['actor_name', 'created_by', 'user_name', 'username', 'actor', 'user']
    );

    $actor = getActivityValue($activity, $fields, '');
    return is_scalar($actor) ? trim((string)$actor) : '';
}


$monitorUsers = [];
$monitorIdentityLookup = [];
$monitorActivities = [];
$monitorLoadError = '';

$registerMonitorAccount = static function ($account, string $role, array $nameFields, array $identityFields) use (&$monitorUsers, &$monitorIdentityLookup): void {
    $displayName = getActivityValue($account, $nameFields, '');
    $displayName = is_scalar($displayName) ? trim((string)$displayName) : '';

    if ($displayName === '' && $role === 'student') {
        $displayName = trim(
            (string)($account['first_name'] ?? '') . ' ' .
            (string)($account['middle_name'] ?? '') . ' ' .
            (string)($account['last_name'] ?? '')
        );
        if ($displayName === '') {
            $displayName = trim((string)(
                $account['student_number']
                ?? $account['student_id']
                ?? $account['email_address']
                ?? $account['email']
                ?? ''
            ));
        }
    }

    if ($displayName === '') {
        return;
    }

    $identities = [];
    foreach ($identityFields as $field) {
        if (isset($account[$field]) && is_scalar($account[$field])) {
            $identity = strtolower(trim((string)$account[$field]));
            if ($identity !== '') {
                $identities[$identity] = true;
            }
        }
    }
    if (isset($account['_id'])) {
        $identities[strtolower((string)$account['_id'])] = true;
    }

    $primaryIdentity = array_key_first($identities) ?? strtolower($displayName);
    $key = $role . ':' . $primaryIdentity;

    if (!isset($monitorUsers[$key])) {
        $email = getActivityValue($account, ['email', 'email_address'], '');
        $monitorUsers[$key] = [
            'key' => $key,
            'name' => $displayName,
            'role' => $role,
            'email' => is_scalar($email) ? (string)$email : '',
            'status' => (string)getActivityValue($account, ['status', 'account_status'], 'Unknown'),
            'lastLogin' => 'Unknown date',
            'lastLogout' => 'Unknown date',
            'activities' => []
        ];
    }

    foreach (array_keys($identities) as $identity) {
        $monitorIdentityLookup[$role . ':' . $identity] = $key;
    }
    $monitorIdentityLookup[$role . ':' . strtolower($displayName)] = $key;
};

$accountProjections = [
    'username' => 1,
    'name' => 1,
    'full_name' => 1,
    'fullname' => 1,
    'adviser_name' => 1,
    'adviser_id' => 1,
    'email' => 1,
    'email_address' => 1,
    'status' => 1,
    'account_status' => 1,
    'student_id' => 1,
    'student_number' => 1,
    'studentId' => 1,
    'studentID' => 1,
    'id_number' => 1,
    'school_id' => 1,
    'first_name' => 1,
    'middle_name' => 1,
    'last_name' => 1
];

try {
    foreach ($adminUsersCollection->find([], ['projection' => $accountProjections]) as $account) {
        $registerMonitorAccount(
            $account,
            'admin',
            ['name', 'full_name', 'fullname', 'username'],
            ['username', 'name', 'full_name', 'fullname', 'email', 'email_address']
        );
    }
} catch (Throwable $e) {
    error_log('Unable to load admin accounts for activity monitor: ' . $e->getMessage());
    $monitorLoadError = 'Some admin accounts could not be loaded.';
}

try {
    foreach ($adviserUsersCollection->find([], ['projection' => $accountProjections]) as $account) {
        $registerMonitorAccount(
            $account,
            'adviser',
            ['adviser_name', 'fullname', 'full_name', 'name', 'username'],
            ['adviser_name', 'fullname', 'full_name', 'name', 'username', 'email', 'email_address', 'adviser_id']
        );
    }
} catch (Throwable $e) {
    error_log('Unable to load adviser accounts for activity monitor: ' . $e->getMessage());
    $monitorLoadError = 'Some adviser accounts could not be loaded.';
}

try {
    foreach ($superadminUsersCollection->find([], ['projection' => $accountProjections]) as $account) {
        $registerMonitorAccount(
            $account,
            'superadmin',
            ['username', 'name', 'full_name', 'fullname', 'email'],
            ['username', 'name', 'full_name', 'fullname', 'email', 'email_address', 'superadmin_id', 'id']
        );
    }
} catch (Throwable $e) {
    error_log('Unable to load superadmin accounts for activity monitor: ' . $e->getMessage());
    $monitorLoadError = 'Some superadmin accounts could not be loaded.';
}

foreach ($studentAccounts as $account) {
    $registerMonitorAccount(
        $account,
        'student',
        ['full_name', 'fullname', 'name'],
        [
            'student_id',
            'student_number',
            'studentId',
            'studentID',
            'id_number',
            'school_id',
            'email',
            'email_address'
        ]
    );
}

$registerMonitorAccount(
    [
        'username' => $currentSuperadminName,
        'superadmin_id' => (string)($superadminId ?? ''),
    ],
    'superadmin',
    ['username'],
    ['username', 'superadmin_id']
);

if ($currentSuperadminName === '') {
    $monitorLoadError = 'The signed-in superadmin could not be identified, so activity logs were not loaded.';
} else {
    try {
        $studentActivityConditions = [
            ['actor_role' => new MongoDB\BSON\Regex('^student$', 'i')],
            ['user_role' => new MongoDB\BSON\Regex('^student$', 'i')],
            ['role' => new MongoDB\BSON\Regex('^student$', 'i')],
            ['account_type' => new MongoDB\BSON\Regex('^student$', 'i')]
        ];
        if ($studentActivityIdentityValues !== []) {
            foreach ([
                'student_id',
                'student_Id',
                'student_number',
                'studentId',
                'studentID',
                'target_user',
                'user',
                'username'
            ] as $identityField) {
                $studentActivityConditions[] = [
                    $identityField => ['$in' => $studentActivityIdentityValues]
                ];
            }
        }

        $activityActorConditions = [
            $ownerFilter,
            ['admin_id' => ['$exists' => true, '$ne' => null]],
            ['admin_Id' => ['$exists' => true, '$ne' => null]],
            ['adviser_id' => ['$exists' => true, '$ne' => null]],
            ['adviser_Id' => ['$exists' => true, '$ne' => null]],
            ['$or' => $studentActivityConditions]
        ];
        $monitorActivityFilter = [
            '$and' => [
                $archiveStateFilter,
                ['$or' => $activityActorConditions]
            ]
        ];
        $monitorCursor = $activityCollection->find(
            $monitorActivityFilter,
            [
                'sort' => ['date' => -1, 'created' => -1, '_id' => -1],
                'limit' => 1500
            ]
        );

        foreach ($monitorCursor as $log) {
            $monitorActivities[] = $log;
            $role = getActivityActorRole(
                $log,
                $adminIdentities,
                $adviserIdentities,
                $superadminIdentities,
                $studentIdentities
            );
            $actorName = getActivityActorName($log, $role, $activityActorNamesById);

            if ($role === '' || $actorName === '') {
                continue;
            }

            if (
                $role === 'superadmin' &&
                strtolower($actorName) !== strtolower($currentSuperadminName) &&
                strtolower($actorName) !== strtolower((string)$superadminId)
            ) {
                continue;
            }

            $actorIdentity = strtolower($actorName);
            $key = $monitorIdentityLookup[$role . ':' . $actorIdentity] ?? null;

            if ($key === null) {
                $key = $role . ':' . $actorIdentity;
                $monitorUsers[$key] = $monitorUsers[$key] ?? [
                    'key' => $key,
                    'name' => $actorName,
                    'role' => $role,
                    'email' => '',
                    'status' => 'Unknown',
                    'lastLogin' => 'Unknown date',
                    'lastLogout' => 'Unknown date',
                    'activities' => []
                ];
                $monitorIdentityLookup[$role . ':' . $actorIdentity] = $key;
            }

            $action = (string)getActivityValue($log, ['action'], 'Activity');
            $createdAt = getActivityValue($log, ['date', 'created', 'created_at', 'timestamp'], null);
            $affectedRecord = getActivityValue($log, ['record_affected'], '');
            $activityText = getActivityValue($log, ['activity', 'details'], '');
            $details = getActivityValue($log, ['details'], '');
            $action = is_scalar($action) ? relabelActivityText((string)$action, $role) : 'Activity';
            $activityText = is_scalar($activityText) ? relabelActivityText((string)$activityText, $role) : '';
            $details = is_scalar($details) ? relabelActivityText((string)$details, $role) : '';

            $monitorUsers[$key]['activities'][] = [
                'action' => $action,
                'activity' => $activityText,
                'details' => $details,
                'date' => formatActivityDate($createdAt),
                'affectedRecord' => is_scalar($affectedRecord) && trim((string)$affectedRecord) !== ''
                    ? (string)$affectedRecord
                    : 'No affected record recorded',
                'archivedAt' => formatActivityDate(getActivityValue($log, ['archived_at'], null))
            ];

            $normalizedAction = strtolower($action);
            $isLogin = (
                str_contains($normalizedAction, 'login') ||
                str_contains($normalizedAction, 'log in') ||
                str_contains($normalizedAction, 'sign in')
            ) && !str_contains($normalizedAction, 'logout');
            $isLogout = (
                str_contains($normalizedAction, 'logout') ||
                str_contains($normalizedAction, 'log out') ||
                str_contains($normalizedAction, 'sign out')
            );

            if ($isLogin && $monitorUsers[$key]['lastLogin'] === 'Unknown date') {
                $monitorUsers[$key]['lastLogin'] = formatActivityDate($createdAt);
            }
            if ($isLogout && $monitorUsers[$key]['lastLogout'] === 'Unknown date') {
                $monitorUsers[$key]['lastLogout'] = formatActivityDate($createdAt);
            }
        }
    } catch (Throwable $e) {
        error_log('Unable to load activity details for user monitor: ' . $e->getMessage());
        $monitorLoadError = 'User activity details could not be loaded.';
    }
}

foreach ($monitorUsers as $key => $user) {
    if (
        $user['role'] === 'superadmin' &&
        strcasecmp($user['name'], $currentSuperadminName) !== 0 &&
        strcasecmp($user['name'], (string)$superadminId) !== 0
    ) {
        unset($monitorUsers[$key]);
    }
}

uasort($monitorUsers, static function (array $left, array $right): int {
    $roleOrder = ['admin' => 0, 'adviser' => 1, 'student' => 2, 'superadmin' => 3];
    $roleComparison = ($roleOrder[$left['role']] ?? 3) <=> ($roleOrder[$right['role']] ?? 3);
    return $roleComparison !== 0
        ? $roleComparison
        : strcasecmp($left['name'], $right['name']);
});


function getActivityIcon($action)
{
    $action = strtolower((string)$action);

    if (
        str_contains($action, 'login') ||
        str_contains($action, 'logged')
    ) {
        return 'fa-right-to-bracket';
    }

    if (
        str_contains($action, 'logout') ||
        str_contains($action, 'sign out')
    ) {
        return 'fa-right-from-bracket';
    }

    if (
        str_contains($action, 'delete') ||
        str_contains($action, 'remove')
    ) {
        return 'fa-trash';
    }

    if (
        str_contains($action, 'approve') ||
        str_contains($action, 'approved')
    ) {
        return 'fa-circle-check';
    }

    if (
        str_contains($action, 'reject') ||
        str_contains($action, 'rejected')
    ) {
        return 'fa-circle-xmark';
    }

    if (
        str_contains($action, 'update') ||
        str_contains($action, 'edit')
    ) {
        return 'fa-pen-to-square';
    }

    if (
        str_contains($action, 'create') ||
        str_contains($action, 'add') ||
        str_contains($action, 'register')
    ) {
        return 'fa-plus';
    }

    if (
        str_contains($action, 'upload') ||
        str_contains($action, 'document')
    ) {
        return 'fa-file-arrow-up';
    }

    if (
        str_contains($action, 'password')
    ) {
        return 'fa-key';
    }

    if (
        str_contains($action, 'tracking') ||
        str_contains($action, 'location')
    ) {
        return 'fa-location-dot';
    }

    return 'fa-clock-rotate-left';
}


function getActivityIconClass($action)
{
    $action = strtolower((string)$action);

    if (
        str_contains($action, 'delete') ||
        str_contains($action, 'remove') ||
        str_contains($action, 'reject')
    ) {
        return 'danger';
    }

    if (
        str_contains($action, 'approve') ||
        str_contains($action, 'login') ||
        str_contains($action, 'create') ||
        str_contains($action, 'add')
    ) {
        return 'success';
    }

    if (
        str_contains($action, 'update') ||
        str_contains($action, 'edit')
    ) {
        return 'warning';
    }

    return 'default';
}

$archiveTableLogs = [];
$normalizeMonitorAction = static function (string $action): string {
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
foreach ($monitorActivities as $activity) {
    $logId = isset($activity['_id']) && $activity['_id'] instanceof MongoDB\BSON\ObjectId
        ? (string)$activity['_id']
        : '';
    if ($logId === '') {
        continue;
    }

    $role = getActivityActorRole(
        $activity,
        $adminIdentities,
        $adviserIdentities,
        $superadminIdentities,
        $studentIdentities
    );
    if (!in_array($role, ['superadmin', 'admin', 'adviser', 'student'], true)) {
        continue;
    }
    $dateValue = getActivityValue($activity, ['date', 'created', 'created_at', 'timestamp'], null);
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
    $storedAction = (string)getActivityValue($activity, ['action', 'activity'], 'System Activity');
    $details = (string)getActivityValue($activity, ['details', 'description'], '');
    $normalizedAction = strtolower(trim($storedAction));
    if (
        in_array($normalizedAction, ['ojt approved', 'ojt rejected', 'ojt declined'], true) &&
        str_starts_with(strtolower($details), 'ojt company:')
    ) {
        $company = trim(substr($details, strlen('OJT Company:')));
        $details = $normalizedAction === 'ojt approved'
            ? 'Approved the OJT company request and set company to ' . $company . '.'
            : 'Declined the OJT company request for ' . $company . '.';
    }
    $displayAction = relabelActivityText($normalizeMonitorAction($storedAction), $role);
    $details = relabelActivityText($details, $role);

    $archiveTableLogs[] = [
        'id' => $logId,
        'role' => $role,
        'can_restore' => $role === 'superadmin'
            && strtolower((string)getActivityValue($activity, ['action_by'], '')) === strtolower($currentSuperadminName),
        'action' => $displayAction,
        'date' => formatActivityDate($dateValue),
        'date_sort' => $dateSortValue,
        'details' => $details !== '' ? $details : 'No details recorded',
        'record' => is_scalar($activity['record_affected'] ?? null) && trim((string)$activity['record_affected']) !== ''
            ? trim((string)$activity['record_affected'])
            : 'No affected record recorded',
        'archived_at' => formatActivityDate(getActivityValue($activity, ['archived_at'], null))
    ];
}


/* =========================================================
   SESSION MESSAGES
========================================================= */

$successMessage =
    $_SESSION['activity_log_success'] ?? '';

$errorMessage =
    $_SESSION['activity_log_error'] ?? '';

unset(
    $_SESSION['activity_log_success'],
    $_SESSION['activity_log_error']
);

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
    OJTRACK | Director/OJT Head Activity Logs
</title>


<!-- =====================================================
     FONT AWESOME
===================================================== -->

<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"
>


<style>

/* =========================================================
   GLOBAL
========================================================= */

* {
    box-sizing: border-box;
}

html {
    scroll-behavior: smooth;
}

body {
    margin: 0;
    font-family:
        Arial,
        Helvetica,
        sans-serif;

    background:
        linear-gradient(
            135deg,
            #f3faf3,
            #eef7ee
        );

    color: #173817;
}


/* =========================================================
   MAIN CONTENT
========================================================= */

.main {
    margin-left: 260px;
    min-height: 100vh;
    padding: 30px;
    transition: margin-left .25s ease;
}


/* =========================================================
   PAGE HEADER
========================================================= */

.page-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 20px;

    margin-bottom: 25px;
}

.activity-hero {
    padding: 20px 22px;
    border: 1px solid #dcebdc;
    border-radius: 20px;
    background: linear-gradient(135deg, #fff, #f4fbf4);
    box-shadow: 0 8px 24px rgba(20, 82, 20, .07);
    transition: border-color .2s ease, box-shadow .2s ease, transform .2s ease;
}

.activity-hero:hover {
    border-color: #b9dcb9;
    box-shadow: 0 12px 30px rgba(20, 82, 20, .11);
    transform: translateY(-2px);
}

.page-title {
    display: flex;
    align-items: center;
    gap: 14px;
}

.page-title-icon {
    width: 52px;
    height: 52px;

    display: flex;
    align-items: center;
    justify-content: center;

    border-radius: 15px;

    background:
        linear-gradient(
            135deg,
            #145214,
            #2f8b34
        );

    color: white;

    font-size: 21px;

    box-shadow:
        0 8px 22px
        rgba(20, 82, 20, .18);
}

.page-title h1 {
    margin: 0;

    font-size: 27px;

    color: #145214;
}

.page-title p {
    margin: 5px 0 0;

    color: #668066;

    font-size: 13px;
}

.activity-hero-button {
    min-height: 40px;
    padding: 0 13px;
    border: 1px solid #d5e6d5;
    border-radius: 10px;
    background: #fff;
    color: #315531;
    font: inherit;
    font-size: 12px;
    font-weight: 800;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    text-decoration: none;
    white-space: nowrap;
    cursor: pointer;
    transition: background .2s ease, border-color .2s ease, color .2s ease, transform .2s ease, box-shadow .2s ease;
}

.activity-hero-button:hover {
    border-color: #2f8b34;
    background: #eaf7ea;
    color: #145214;
    box-shadow: 0 6px 14px rgba(20, 82, 20, .1);
    transform: translateY(-1px);
}

.activity-hero-button:active {
    transform: scale(.97);
}

.activity-hero-button:focus-visible {
    outline: 2px solid #2f8b34;
    outline-offset: 3px;
}

.activity-hero-refresh {
    color: #fff;
    border-color: #1f7a1f;
    background: linear-gradient(135deg, #145214, #2f8b34);
}

.activity-hero-refresh:hover {
    color: #fff;
    border-color: #145214;
    background: linear-gradient(135deg, #103f10, #1f7a1f);
}


/* =========================================================
   STAT CARDS
========================================================= */

.stats-grid {
    display: grid;

    grid-template-columns:
        repeat(3, 1fr);

    gap: 18px;

    margin-bottom: 24px;
}

.stat-card {
    position: relative;

    background: rgba(255,255,255,.95);

    border:
        1px solid
        #dcebdc;

    border-radius: 18px;

    padding: 20px;

    overflow: hidden;

    box-shadow:
        0 7px 22px
        rgba(20,82,20,.07);

    transition:
        transform .22s ease,
        box-shadow .22s ease;
}

.stat-card:hover {
    transform: translateY(-4px);

    box-shadow:
        0 13px 28px
        rgba(20,82,20,.12);
}

.stat-card::after {
    content: "";

    position: absolute;

    width: 90px;
    height: 90px;

    right: -25px;
    bottom: -35px;

    border-radius: 50%;

    background:
        rgba(31,122,31,.06);
}

.stat-icon {
    width: 42px;
    height: 42px;

    display: flex;
    align-items: center;
    justify-content: center;

    border-radius: 12px;

    background: #e9f7e9;

    color: #237423;

    margin-bottom: 12px;
}

.stat-value {
    font-size: 25px;

    font-weight: 800;

    color: #145214;
}

.stat-label {
    margin-top: 4px;

    color: #718371;

    font-size: 12px;
}


/* =========================================================
   ALERTS
========================================================= */

.alert {
    display: flex;
    align-items: center;
    gap: 10px;

    padding: 13px 16px;

    border-radius: 12px;

    margin-bottom: 20px;

    font-size: 13px;

    font-weight: 700;
}

.alert-success {
    background: #e8f7e9;
    color: #17651b;
    border: 1px solid #c9e8ca;
}

.alert-error {
    background: #fff0f0;
    color: #9d2222;
    border: 1px solid #f0cccc;
}


/* =========================================================
   MAIN PANEL
========================================================= */

.panel {
    background: white;

    border:
        1px solid
        #dcebdc;

    border-radius: 20px;

    overflow: hidden;

    box-shadow:
        0 10px 30px
        rgba(20,82,20,.08);
}


/* =========================================================
   PANEL HEADER
========================================================= */

.panel-header {
    display: flex;

    align-items: center;

    justify-content: space-between;

    gap: 20px;

    padding: 21px 24px;

    border-bottom:
        1px solid
        #e8f0e8;
}

.panel-title {
    display: flex;

    align-items: center;

    gap: 10px;

    color: #145214;

    font-size: 17px;

    font-weight: 800;
}

.panel-title i {
    font-size: 18px;
}

.panel-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: 9px;
}


/* =========================================================
   ARCHIVE AND CLEAR BUTTONS
========================================================= */

.archive-btn,
.archive-view-btn {
    height: 40px;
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
    transition: all .2s ease;
}

.archive-btn:hover,
.archive-view-btn:hover {
    border-color: #2f8b34;
    background: #eaf7ea;
    color: #145214;
    box-shadow: 0 7px 16px rgba(20,82,20,.12);
}

.archive-btn:active,
.archive-view-btn:active {
    transform: scale(.96);
}

.archive-btn:focus-visible,
.archive-view-btn:focus-visible {
    outline: 3px solid rgba(47,139,52,.25);
    outline-offset: 2px;
}

.archive-confirm-overlay {
    position: fixed;
    inset: 0;
    z-index: 5000;
    display: grid;
    place-items: center;
    padding: 20px;
    background: rgba(13, 29, 13, .58);
    backdrop-filter: blur(4px);
}

.archive-confirm-overlay[hidden] {
    display: none;
}

.archive-confirm-dialog {
    width: min(100%, 440px);
    padding: 28px;
    border: 1px solid #e1eadf;
    border-radius: 20px;
    background: #fff;
    box-shadow: 0 24px 70px rgba(0, 0, 0, .25);
    animation: archiveDialogIn .2s ease-out;
}

.archive-confirm-icon {
    width: 54px;
    height: 54px;
    display: grid;
    place-items: center;
    margin-bottom: 16px;
    border-radius: 16px;
    color: #a62929;
    background: #fff0f0;
    font-size: 23px;
}

.archive-confirm-dialog h2 {
    margin: 0 0 9px;
    color: #173817;
    font-size: 20px;
}

.archive-confirm-dialog p {
    margin: 0;
    color: #627062;
    font-size: 14px;
    line-height: 1.6;
}

.archive-confirm-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 24px;
}

.archive-confirm-actions button {
    min-height: 42px;
    padding: 0 16px;
    border: 0;
    border-radius: 10px;
    font: inherit;
    font-size: 13px;
    font-weight: 800;
    cursor: pointer;
    transition: transform .2s ease, background .2s ease, box-shadow .2s ease;
}

.archive-cancel-btn {
    color: #435343;
    background: #edf2ed;
}

.archive-cancel-btn:hover {
    background: #e1e9e1;
}

.archive-confirm-btn {
    color: #fff;
    background: linear-gradient(135deg, #145214, #1f7a1f);
}

.archive-confirm-btn:hover {
    background: linear-gradient(135deg, #103f10, #145214);
    box-shadow: 0 6px 14px rgba(20, 82, 20, .2);
}

.archive-confirm-actions button:active {
    transform: scale(.97);
}

@keyframes archiveDialogIn {
    from {
        opacity: 0;
        transform: translateY(8px) scale(.98);
    }
    to {
        opacity: 1;
        transform: translateY(0) scale(1);
    }
}

/* =========================================================
   FILTER AREA
========================================================= */

.filters {
    padding: 18px 24px;
    background: #f8fcf8;
    border-bottom: 1px solid #e6eee6;
}

.monitor-toolbar-inline {
    display: grid;
    grid-template-columns: minmax(180px, 1fr) auto;
    align-items: center;
    gap: 10px;
}

.filter-group {
    position: relative;
    min-width: 0;
}

.filter-group i {
    position: absolute;

    left: 12px;
    top: 50%;

    transform:
        translateY(-50%);

    color: #719171;

    font-size: 12px;

    pointer-events: none;
}

.filter-control {
    width: 100%;

    height: 40px;

    border:
        1px solid
        #d5e4d5;

    border-radius: 10px;

    background: white;

    padding:
        0 12px 0 34px;

    outline: none;

    color: #234323;

    font-size: 12px;

    transition:
        border-color .2s ease,
        box-shadow .2s ease;
}

.filter-control:focus {
    border-color: #4b9b50;

    box-shadow:
        0 0 0 3px
        rgba(47,139,52,.10);
}

.filter-btn {
    height: 40px;

    padding: 0 17px;

    border: 0;

    border-radius: 10px;

    background:
        linear-gradient(
            135deg,
            #145214,
            #2f8b34
        );

    color: white;

    cursor: pointer;

    font-size: 12px;

    font-weight: 800;

    transition:
        all .2s ease;
}

.filter-btn:hover {
    transform: translateY(-2px);

    box-shadow:
        0 8px 17px
        rgba(20,82,20,.18);
}

.monitor-user-filters {
    display: flex;
    align-items: center;
    gap: 5px;
    justify-content: flex-end;
    flex-wrap: nowrap;
    white-space: normal;
}

.monitor-role-filters {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: 8px;
}

.monitor-user-filters .panel-actions {
    justify-content: flex-start;
    flex-wrap: nowrap;
    gap: 5px;
}

.monitor-toolbar-label {
    display: inline;
}

.monitor-filter-button {
    flex: 0 0 auto;
    height: 40px;
    padding: 0 14px;
    border: 1px solid #dcebdc;
    border-radius: 10px;
    background: #fff;
    color: #496349;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
    transition: .18s ease;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
}

.monitor-filter-button:hover,
.monitor-filter-button.active,
.monitor-filter-button[aria-expanded="true"] {
    border-color: #2f8b34;
    background: #eaf7ea;
    color: #145214;
}

.monitor-filter-button:focus-visible,
.monitor-dropdown-option:focus-visible {
    outline: 3px solid rgba(47,139,52,.25);
    outline-offset: 2px;
}

.monitor-dropdown {
    position: relative;
}

.monitor-dropdown-menu {
    position: absolute;
    z-index: 20;
    top: calc(100% + 7px);
    right: 0;
    min-width: 190px;
    padding: 6px;
    border: 1px solid #dcebdc;
    border-radius: 12px;
    background: #fff;
    box-shadow: 0 12px 28px rgba(20,82,20,.16);
    display: grid;
    gap: 4px;
}

.monitor-dropdown-menu[hidden] {
    display: none;
}

.monitor-dropdown-option {
    width: 100%;
    min-height: 38px;
    padding: 8px 10px;
    border: 0;
    border-radius: 8px;
    background: transparent;
    color: #496349;
    text-align: left;
    font: inherit;
    font-size: 12px;
    cursor: pointer;
}

.monitor-dropdown-option:hover,
.monitor-dropdown-option[aria-pressed="true"] {
    background: #eaf7ea;
    color: #145214;
}

.monitor-table-wrap {
    overflow-x: auto;
    padding: 0 24px 22px;
}

.monitor-table {
    width: 100%;
    min-width: 900px;
    table-layout: fixed;
    border-collapse: collapse;
    color: #2b432b;
    font-size: 12px;
}

.monitor-table th,
.monitor-table td {
    padding: 12px 14px;
    border-bottom: 1px solid #e8f0e8;
    text-align: left;
    vertical-align: top;
    overflow-wrap: anywhere;
    word-break: break-word;
}

.monitor-table.is-archived {
    min-width: 1120px;
}

.monitor-table th {
    background: #f4faf4;
    color: #456245;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: .04em;
    text-transform: uppercase;
    white-space: nowrap;
}

.monitor-sort-button {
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

.monitor-sort-button:hover,
.monitor-sort-button:focus-visible {
    color: #145214;
    outline: none;
}

.monitor-sort-indicator {
    color: #1f7a1f;
}

.monitor-table tbody tr:hover {
    background: #f8fcf8;
}

.monitor-table-details {
    line-height: 1.45;
}

.monitor-table-subtext {
    display: block;
    margin-top: 5px;
    color: #718371;
    font-size: 10px;
    font-weight: 600;
}

.monitor-table-empty {
    padding: 24px !important;
    color: #738273;
    text-align: center !important;
}

.monitor-load-warning {
    margin: 0 24px 12px;
    padding: 9px 12px;
    background: #fff8df;
    color: #815f12;
    font-size: 12px;
}

/* =========================================================
   ACTIVITY LIST
========================================================= */

.activity-list {
    padding: 5px 24px 24px;
}


/* =========================================================
   ACTIVITY ITEM
========================================================= */

.activity-item {
    position: relative;

    display: grid;

    grid-template-columns: 48px 1fr;

    gap: 15px;

    padding: 20px 0;

    border-bottom:
        1px solid
        #edf2ed;

    transition:
        opacity .35s ease,
        transform .35s ease,
        background .25s ease;
}

.activity-item:last-child {
    border-bottom: 0;
}


/* =========================================================
   ACTIVITY ICON
========================================================= */

.activity-icon {
    width: 44px;
    height: 44px;

    display: flex;
    align-items: center;
    justify-content: center;

    border-radius: 13px;

    background: #eef8ef;

    color: #26772a;

    font-size: 16px;

    transition:
        transform .25s ease;
}

.activity-item:hover .activity-icon {
    transform:
        rotate(-5deg)
        scale(1.06);
}

.activity-icon.success {
    background: #e8f7e9;
    color: #237a27;
}

.activity-icon.warning {
    background: #fff7df;
    color: #9a7211;
}

.activity-icon.danger {
    background: #fff0f0;
    color: #b52b2b;
}


/* =========================================================
   ACTIVITY CONTENT
========================================================= */

.activity-content {
    min-width: 0;
}

.activity-top {
    display: flex;

    align-items: center;

    justify-content: space-between;

    gap: 15px;
}

.activity-action {
    font-size: 14px;

    font-weight: 800;

    color: #1a3f1a;
}

.activity-description {
    margin-top: 5px;

    color: #687b68;

    font-size: 12px;

    line-height: 1.55;
}

.actor-role {
    display: inline-block;
    margin-left: 6px;
    padding: 2px 7px;
    border-radius: 999px;
    background: #edf6ed;
    color: #28632b;
    font-size: 10px;
    font-weight: 700;
    text-transform: capitalize;
    vertical-align: middle;
}


/* =========================================================
   DATE + UNDO
========================================================= */

.activity-time-wrap {
    display: flex;

    align-items: center;

    justify-content: flex-end;

    gap: 9px;

    flex-wrap: wrap;

    flex-shrink: 0;
}

.activity-time {
    display: inline-flex;

    align-items: center;

    gap: 6px;

    color: #789078;

    font-size: 10px;

    white-space: nowrap;
}

.activity-time i {
    font-size: 9px;
}


/* =========================================================
   INTERACTIVE UNDO BUTTON
========================================================= */

.activity-undo-btn {
    --undo-progress: 100%;

    position: relative;

    overflow: hidden;

    display: inline-flex;

    align-items: center;

    justify-content: center;

    gap: 6px;

    min-width: 76px;

    height: 29px;

    padding: 0 10px;

    border:
        1px solid
        #a9d7ac;

    border-radius: 999px;

    background:
        linear-gradient(
            135deg,
            #f1fbf1,
            #dff3df
        );

    color: #17601b;

    font-size: 10px;

    font-weight: 900;

    cursor: pointer;

    box-shadow:
        0 4px 12px
        rgba(20,82,20,.08);

    transition:
        transform .2s ease,
        box-shadow .2s ease,
        background .2s ease;

    animation:
        undoAppear .3s ease;
}

.activity-undo-btn::after {
    content: "";

    position: absolute;

    left: 0;
    bottom: 0;

    width: var(--undo-progress);

    height: 3px;

    background: #2f8b34;

    border-radius: 0 5px 5px 0;

    transition:
        width .25s linear;
}

.activity-undo-btn:hover {
    transform:
        translateY(-2px)
        scale(1.03);

    background:
        linear-gradient(
            135deg,
            #e7f8e8,
            #cfeccd
        );

    box-shadow:
        0 8px 18px
        rgba(20,82,20,.16);
}

.activity-undo-btn:active {
    transform: scale(.94);
}

.activity-undo-btn i {
    transition:
        transform .25s ease;
}

.activity-undo-btn:hover i {
    transform:
        rotate(-25deg)
        scale(1.12);
}

.activity-undo-btn.hidden {
    display: none;
}

.undo-count {
    min-width: 14px;

    height: 14px;

    display: inline-flex;

    align-items: center;

    justify-content: center;

    border-radius: 50%;

    background: #2f8b34;

    color: white;

    font-size: 8px;
}


/* =========================================================
   PENDING DELETE STATE
========================================================= */

.activity-item.soft-deleted {
    margin:
        7px 0;

    padding:
        14px;

    border:
        1px solid
        #f0d4d4;

    border-radius: 15px;

    background:
        linear-gradient(
            135deg,
            #fffafa,
            #fff5f5
        );

    opacity: .82;

    transform:
        scale(.985);

    box-shadow:
        inset 4px 0 0
        #df6666;
}

.activity-item.soft-deleted .activity-icon {
    filter: grayscale(1);

    opacity: .65;

    transform: scale(.94);
}

.activity-item.soft-deleted .activity-action {
    color: #8f4545;
}

.activity-item.soft-deleted .activity-description {
    color: #9b7777;
}

.activity-item.soft-deleted .activity-time {
    color: #9a7777;
}


/* =========================================================
   DELETE STATUS LABEL
========================================================= */

.delete-status {
    display: none;

    align-items: center;

    gap: 5px;

    margin-top: 8px;

    color: #a14c4c;

    font-size: 10px;

    font-weight: 700;
}

.activity-item.soft-deleted .delete-status {
    display: inline-flex;
}

.delete-status i {
    animation:
        pulseDelete 1s infinite;
}


/* =========================================================
   DELETE BUTTON
========================================================= */

.delete-log-btn {
    width: 30px;
    height: 30px;

    border: 0;

    border-radius: 9px;

    background: #fff2f2;

    color: #b73535;

    cursor: pointer;

    display: inline-flex;

    align-items: center;

    justify-content: center;

    font-size: 11px;

    transition:
        all .2s ease;
}

.restore-log-btn {
    min-height: 30px;
    padding: 0 10px;
    border: 0;
    border-radius: 9px;
    color: #145214;
    background: #e9f7e9;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    font-size: 11px;
    font-weight: 800;
    transition: all .2s ease;
}

.restore-log-btn:hover {
    background: #d5efd5;
    transform: translateY(-2px);
    box-shadow: 0 6px 14px rgba(20,82,20,.13);
}

.delete-log-btn:hover {
    background: #ffe0e0;

    transform:
        translateY(-2px)
        scale(1.04);

    box-shadow:
        0 6px 14px
        rgba(183,53,53,.13);
}

.delete-log-btn:active {
    transform: scale(.92);
}

.activity-item.soft-deleted .delete-log-btn {
    display: none;
}


/* =========================================================
   EMPTY STATE
========================================================= */

.empty-state {
    padding: 65px 20px;

    text-align: center;

    color: #789078;
}

.empty-icon {
    width: 64px;
    height: 64px;

    margin:
        0 auto 15px;

    display: flex;

    align-items: center;

    justify-content: center;

    border-radius: 20px;

    background: #eef7ee;

    color: #5d925d;

    font-size: 24px;
}

.empty-state h3 {
    margin: 0 0 7px;

    color: #315531;

    font-size: 16px;
}

.empty-state p {
    margin: 0;

    font-size: 12px;
}


/* =========================================================
   ANIMATIONS
========================================================= */

@keyframes undoAppear {

    from {
        opacity: 0;

        transform:
            scale(.7)
            translateX(8px);
    }

    to {
        opacity: 1;

        transform:
            scale(1)
            translateX(0);
    }
}


@keyframes pulseDelete {

    0%,
    100% {
        opacity: 1;
    }

    50% {
        opacity: .35;
    }
}


/* =========================================================
   MOBILE
========================================================= */

@media (max-width: 1000px) {

    .main {
        margin-left: 0;

        padding: 20px;
    }

    .stats-grid {
        grid-template-columns:
            repeat(3, 1fr);
    }

    .filters {
        align-items: stretch;
    }

}

@media (max-width: 1300px) {
    .monitor-toolbar-inline {
        grid-template-columns: minmax(120px, 1fr) auto;
    }

    .monitor-user-filters {
        gap: 4px;
    }

    .monitor-user-filters .panel-actions {
        gap: 4px;
    }

    .monitor-toolbar-label {
        display: none;
    }

    .monitor-filter-button,
    .monitor-user-filters .archive-btn,
    .monitor-user-filters .archive-view-btn,
    .monitor-user-filters .activity-hero-button {
        width: 40px;
        min-width: 40px;
        height: 40px;
        min-height: 40px;
        padding: 0;
        gap: 0;
    }
}


@media (max-width: 700px) {

    .page-header {
        align-items: flex-start;
        flex-direction: column;
    }

    .activity-hero {
        padding: 18px;
    }

    .panel-header {
        align-items: flex-start;
        flex-direction: column;
    }

    .panel-actions {
        width: 100%;
        justify-content: flex-start;
    }

    .stats-grid {
        grid-template-columns: 1fr;
    }

    .filters {
        align-items: stretch;
        flex-direction: column;
    }

    .monitor-toolbar-inline {
        grid-template-columns: minmax(0, 1fr);
    }

    .monitor-user-filters {
        justify-content: flex-start;
        flex-wrap: wrap;
    }

    .monitor-user-filters .panel-actions {
        flex-wrap: wrap;
    }

    .monitor-toolbar-label {
        display: inline;
    }

    .activity-item {
        grid-template-columns: 42px 1fr;

        gap: 11px;
    }

    .activity-icon {
        width: 40px;
        height: 40px;
    }

    .activity-top {
        align-items: flex-start;

        flex-direction: column;

        gap: 8px;
    }

    .activity-time-wrap {
        justify-content: flex-start;
    }

    .panel-header {
        align-items: flex-start;

        flex-direction: column;
    }
}

</style>

</head>


<body>


<!-- =====================================================
     EXISTING SUPERADMIN SIDEBAR
===================================================== -->

<?php

if (file_exists(__DIR__ . '/superadmin_sidebar.php')) {

    include __DIR__ . '/superadmin_sidebar.php';

}

?>


<!-- =====================================================
     MAIN
===================================================== -->

<main class="main">


    <!-- =================================================
         HEADER
    ================================================= -->

    <div class="page-header activity-hero">

        <div class="page-title">

            <div class="page-title-icon">

                <i class="fa-solid fa-clock-rotate-left"></i>

            </div>

            <div>

                <h1>
                    Activity Log
                </h1>

                <p>
                    Monitor student, adviser, and coordinator activity
                </p>

            </div>

        </div>

    </div>


    <!-- =================================================
         ALERTS
    ================================================= -->

    <?php if ($successMessage !== ''): ?>

        <div class="alert alert-success">

            <i class="fa-solid fa-circle-check"></i>

            <?= htmlspecialchars($successMessage) ?>

        </div>

    <?php endif; ?>


    <?php if ($errorMessage !== ''): ?>

        <div class="alert alert-error">

            <i class="fa-solid fa-circle-exclamation"></i>

            <?= htmlspecialchars($errorMessage) ?>

        </div>

    <?php endif; ?>


    <!-- =================================================
         PANEL
    ================================================= -->

    <section class="panel" id="activityRecords" tabindex="-1">


        <!-- =============================================
             FILTERS
        ============================================= -->

        <form method="GET" class="filters monitor-toolbar-inline">

            <?php if ($archiveView): ?>
                <input type="hidden" name="view" value="archived">
            <?php endif; ?>

            <div class="filter-group">

                <i class="fa-solid fa-magnifying-glass"></i>

                <input
                    type="text"
                    name="search"
                    class="filter-control"
                    placeholder="Search activities..."
                    value="<?= htmlspecialchars($search) ?>"
                    id="activityMonitorSearch"
                >

            </div>

            <div class="monitor-user-filters">
                <button
                    type="button"
                    class="monitor-filter-button active"
                    id="myActivityButton"
                    aria-pressed="true"
                    aria-label="Show my activity"
                    title="My Activity"
                >
                    <i class="fa-solid fa-user" aria-hidden="true"></i>
                    <span class="monitor-toolbar-label">My Activity</span>
                </button>

                <div class="monitor-dropdown">
                    <button
                        type="button"
                        class="monitor-filter-button"
                        id="otherActivityButton"
                        aria-haspopup="true"
                        aria-expanded="false"
                        aria-pressed="false"
                        aria-controls="otherActivityMenu"
                        aria-label="Filter by other user"
                        title="Other User"
                    >
                        <i class="fa-solid fa-users" aria-hidden="true"></i>
                        <span class="monitor-toolbar-label">Other User</span>
                        <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                    </button>
                    <div
                        class="monitor-dropdown-menu"
                        id="otherActivityMenu"
                        role="group"
                        aria-label="Filter activity by user role"
                        hidden
                    >
                        <button type="button" class="monitor-dropdown-option" data-monitor-role="admin" aria-pressed="false">
                            SIPP Coordinator
                        </button>
                        <button type="button" class="monitor-dropdown-option" data-monitor-role="adviser" aria-pressed="false">
                            Adviser
                        </button>
                        <button type="button" class="monitor-dropdown-option" data-monitor-role="student" aria-pressed="false">
                            Student
                        </button>
                    </div>
                </div>

                <div class="panel-actions">
                    <?php if ($archiveView): ?>
                        <a
                            class="archive-view-btn"
                            href="superadmin_activity_log.php<?= $search !== '' ? '?search=' . rawurlencode($search) : '' ?>"
                            aria-label="View active activity logs"
                            title="Active Logs"
                        >
                            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
                            <span class="monitor-toolbar-label">Active Logs</span>
                        </a>
                    <?php else: ?>
                        <?php if (!empty($activities)): ?>
                            <button
                                type="button"
                                class="archive-btn"
                                onclick="archiveAllLogs()"
                                aria-label="Archive my activity logs"
                                title="Archive My Logs"
                            >
                                <i class="fa-solid fa-box-archive" aria-hidden="true"></i>
                                <span class="monitor-toolbar-label">Archive My Logs</span>
                            </button>
                        <?php endif; ?>
                        <a
                            class="archive-view-btn"
                            href="superadmin_activity_log.php?<?= htmlspecialchars(
                                http_build_query(array_filter([
                                    'view' => 'archived',
                                    'search' => $search !== '' ? $search : null
                                ], static fn($value) => $value !== null)),
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>"
                            aria-label="View archived activity logs"
                            title="View Archive"
                        >
                            <i class="fa-solid fa-box-open" aria-hidden="true"></i>
                            <span class="monitor-toolbar-label">View Archive</span>
                        </a>
                    <?php endif; ?>
                    <a
                        class="activity-hero-button"
                        href="#activityResults"
                        aria-label="Jump to activity results"
                        title="View activity"
                    >
                        <i class="fa-solid fa-list-check" aria-hidden="true"></i>
                        <span class="monitor-toolbar-label">View activity</span>
                    </a>
                    <button
                        class="activity-hero-button activity-hero-refresh"
                        type="button"
                        onclick="window.location.reload()"
                        aria-label="Refresh activity logs"
                        title="Refresh"
                    >
                        <i class="fa-solid fa-rotate" aria-hidden="true"></i>
                        <span class="monitor-toolbar-label">Refresh</span>
                    </button>
                </div>
            </div>

        </form>

        <?php if ($monitorLoadError !== ''): ?>
            <p class="monitor-load-warning">
                <?= htmlspecialchars($monitorLoadError, ENT_QUOTES, 'UTF-8') ?>
            </p>
        <?php endif; ?>

        <?php if ($activityLoadError !== ''): ?>
            <p class="monitor-load-warning">
                <?= htmlspecialchars($activityLoadError, ENT_QUOTES, 'UTF-8') ?>
            </p>
        <?php endif; ?>

        <script type="application/json" id="archiveLogData"><?= json_encode(
            $archiveTableLogs,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        ) ?></script>

        <div class="monitor-table-wrap" id="activityResults">
            <table class="monitor-table<?= $archiveView ? ' is-archived' : '' ?>" id="userMonitorTable" aria-live="polite">
                <thead></thead>
                <tbody></tbody>
            </table>
        </div>


        <!-- =============================================
             ACTIVITY LIST
        ============================================= -->

        <div class="activity-list" hidden>


            <?php if (empty($activities)): ?>

                <div class="empty-state">

                    <div class="empty-icon">

                        <i class="fa-solid fa-clock-rotate-left"></i>

                    </div>

                    <h3>
                        No Activity Logs
                    </h3>

                    <p>
                        No activity records were found.
                    </p>

                </div>


            <?php else: ?>


                <?php foreach ($activities as $activity): ?>

                    <?php

                    $logId = '';

                    if (
                        isset($activity['_id']) &&
                        $activity['_id'] instanceof MongoDB\BSON\ObjectId
                    ) {

                        $logId =
                            (string)$activity['_id'];
                    }


                    $action =
                        getActivityValue(
                            $activity,
                            ['action'],
                            'System Activity'
                        );


                    $description =
                        getActivityValue(
                            $activity,
                            [
                                'activity',
                                'details'
                            ],
                            'Activity recorded in the system.'
                        );

                    $activityRole =
                        getActivityActorRole(
                            $activity,
                            $adminIdentities,
                            $adviserIdentities,
                            $superadminIdentities,
                            $studentIdentities
                        );

                    $actor = getActivityActorName($activity, $activityRole, $activityActorNamesById);
                    $recordAffected = getActivityValue($activity, ['record_affected'], '');

                    $details =
                        getActivityValue(
                            $activity,
                            ['details'],
                            ''
                        );

                    if (is_scalar($action)) {
                        $action = relabelActivityText((string)$action, $activityRole);
                    }
                    if (is_scalar($description)) {
                        $description = relabelActivityText((string)$description, $activityRole);
                    }
                    if (is_scalar($details)) {
                        $details = relabelActivityText((string)$details, $activityRole);
                    }
                    $activityRoleLabel = getActivityRoleLabel($activityRole);

                    $archivedAt =
                        getActivityValue(
                            $activity,
                            ['archived_at'],
                            null
                        );

                    $createdAt =
                        getActivityValue(
                            $activity,
                            ['date', 'created', 'created_at', 'timestamp'],
                            null
                        );


                    $formattedDate =
                        formatActivityDate(
                            $createdAt
                        );


                    $icon =
                        getActivityIcon(
                            $action
                        );


                    $iconClass =
                        getActivityIconClass(
                            $action
                        );

                    ?>

                    <article
                        class="activity-item"
                        data-log-id="<?= htmlspecialchars($logId) ?>"
                    >


                        <!-- =================================
                             ICON
                        ================================= -->

                        <div
                            class="
                                activity-icon
                                <?= htmlspecialchars($iconClass) ?>
                            "
                        >

                            <i
                                class="
                                    fa-solid
                                    <?= htmlspecialchars($icon) ?>
                                "
                            ></i>

                        </div>


                        <!-- =================================
                             CONTENT
                        ================================= -->

                        <div class="activity-content">


                            <div class="activity-top">


                                <div>

                                    <div class="activity-action">

                                        <?= htmlspecialchars($action) ?>

                                    </div>

                                </div>


                                <!-- =============================
                                     DATE + UNDO BUTTON
                                ============================== -->

                                <div class="activity-time-wrap">


                                    <div class="activity-time">

                                        <i class="fa-regular fa-clock"></i>

                                        <?= htmlspecialchars($formattedDate) ?>

                                    </div>


                                    <!-- =================================
                                         UNDO BUTTON
                                         HIDDEN UNTIL DELETE
                                    ================================= -->

                                    <button
                                        type="button"
                                        class="
                                            activity-undo-btn
                                            hidden
                                        "
                                        onclick="undoLogDelete(this)"
                                    >

                                        <i class="fa-solid fa-rotate-left"></i>

                                        <span>
                                            Undo
                                        </span>

                                        <span class="undo-count">
                                            5
                                        </span>

                                    </button>


                                    <!-- =================================
                                         DELETE BUTTON
                                    ================================= -->

                                    <?php if ($logId !== '' && $archiveView): ?>
                                        <form method="POST" class="restore-log-form">
                                            <input type="hidden" name="action" value="restore_log">
                                            <input type="hidden" name="log_id" value="<?= htmlspecialchars($logId, ENT_QUOTES, 'UTF-8') ?>">
                                            <button
                                                type="submit"
                                                class="restore-log-btn"
                                                title="Restore activity to active logs"
                                            >
                                                <i class="fa-solid fa-rotate-left" aria-hidden="true"></i>
                                                Restore
                                            </button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if ($logId !== ''): ?>

                                        <button
                                            type="button"
                                            class="delete-log-btn"
                                            title="Delete activity"
                                            onclick="
                                                deleteLog(
                                                    '<?= htmlspecialchars(
                                                        $logId,
                                                        ENT_QUOTES
                                                    ) ?>'
                                                )
                                            "
                                        >

                                            <i class="fa-solid fa-trash"></i>

                                        </button>

                                    <?php endif; ?>


                                </div>

                            </div>


                            <!-- =================================
                                 DESCRIPTION
                            ================================= -->

                            <div class="activity-description">

                                <?= htmlspecialchars($description) ?>


                                <?php if ($actor !== ''): ?>

                                    <br>

                                    <strong>
                                        User:
                                    </strong>

                                    <?= htmlspecialchars($actor) ?>

                                    <?php if ($activityRole !== ''): ?>
                                        <span class="actor-role">
                                            <?= htmlspecialchars($activityRoleLabel) ?>
                                        </span>
                                    <?php endif; ?>

                                <?php endif; ?>

                                    <?php if ($recordAffected !== '' && (is_scalar($recordAffected) || $recordAffected instanceof MongoDB\BSON\ObjectId)): ?>
                                        <br>
                                        <strong>Record affected:</strong>
                                        <?= htmlspecialchars((string)$recordAffected, ENT_QUOTES, 'UTF-8') ?>
                                    <?php endif; ?>

                                    <?php if ($details !== '' && is_scalar($details)): ?>
                                        <br>
                                        <strong>Details:</strong>
                                        <?= htmlspecialchars((string)$details, ENT_QUOTES, 'UTF-8') ?>
                                    <?php endif; ?>


                                    <?php if ($archiveView && $archivedAt !== null): ?>
                                    <br>
                                    <strong>Archived at:</strong>
                                    <?= htmlspecialchars(formatActivityDate($archivedAt), ENT_QUOTES, 'UTF-8') ?>
                                <?php endif; ?>

                            </div>


                            <!-- =================================
                                 DELETE STATUS
                            ================================= -->

                            <div class="delete-status">

                                <i class="fa-solid fa-hourglass-half"></i>

                                Deleting in
                                <span class="status-count">
                                    5
                                </span>
                                seconds...

                            </div>


                        </div>

                    </article>

                <?php endforeach; ?>


            <?php endif; ?>


        </div>

    </section>


</main>

<div
    class="archive-confirm-overlay"
    id="archiveConfirmOverlay"
    role="presentation"
    hidden
>
    <section
        class="archive-confirm-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="archiveConfirmTitle"
        aria-describedby="archiveConfirmDescription"
        tabindex="-1"
    >
        <div class="archive-confirm-icon" aria-hidden="true">
            <i class="fa-solid fa-box-archive"></i>
        </div>
        <h2 id="archiveConfirmTitle">Archive your activity logs?</h2>
        <p id="archiveConfirmDescription">
            This will move your active activity logs to the archive. You can still view them later using View Archive.
        </p>
        <div class="archive-confirm-actions">
            <button type="button" class="archive-cancel-btn" id="cancelArchiveButton">
                Cancel
            </button>
            <button type="button" class="archive-confirm-btn" id="confirmArchiveButton">
                <i class="fa-solid fa-box-archive" aria-hidden="true"></i>
                Yes, archive my logs
            </button>
        </div>
    </section>
</div>


<!-- =========================================================
     JAVASCRIPT
========================================================= -->

<script>

/* =========================================================
   UNDO SETTINGS
========================================================= */

const UNDO_SECONDS = 5;


/* =========================================================
   PENDING DELETE STORAGE
========================================================= */

const pendingDeletes = new Map();


/* =========================================================
   DELETE LOG
========================================================= */

function deleteLog(id)
{
    /*
     * Prevent duplicate delete timers.
     */
    if (pendingDeletes.has(id)) {

        return;
    }


    /*
     * Confirmation.
     */
    const confirmation = confirm(
        'Delete this activity log?\n\n'
        + 'You will have 5 seconds to undo this action.'
    );


    if (!confirmation) {

        return;
    }


    /*
     * Find the activity row.
     */
    const row =
        document.querySelector(
            '.activity-item[data-log-id="' +
            CSS.escape(id) +
            '"]'
        );


    if (!row) {

        return;
    }


    /*
     * Find controls.
     */
    const undoButton =
        row.querySelector(
            '.activity-undo-btn'
        );


    const deleteButton =
        row.querySelector(
            '.delete-log-btn'
        );


    const statusCount =
        row.querySelector(
            '.status-count'
        );


    if (!undoButton) {

        return;
    }


    /*
     * Mark row as pending deletion.
     */
    row.classList.add(
        'soft-deleted'
    );


    /*
     * Hide delete button.
     */
    if (deleteButton) {

        deleteButton.disabled = true;
    }


    /*
     * Show Undo.
     */
    undoButton.classList.remove(
        'hidden'
    );


    /*
     * Reset button.
     */
    let seconds =
        UNDO_SECONDS;


    undoButton.innerHTML =
        '<i class="fa-solid fa-rotate-left"></i>'
        + '<span>Undo</span>'
        + '<span class="undo-count">'
        + seconds
        + '</span>';


    /*
     * Reset progress.
     */
    undoButton.style.setProperty(
        '--undo-progress',
        '100%'
    );


    /*
     * Update status.
     */
    if (statusCount) {

        statusCount.textContent =
            seconds;
    }


    /*
     * Countdown timer.
     */
    const timer =
        setInterval(
            function () {

                seconds--;


                /*
                 * Update Undo count.
                 */
                const countElement =
                    undoButton.querySelector(
                        '.undo-count'
                    );


                if (countElement) {

                    countElement.textContent =
                        seconds;
                }


                /*
                 * Update deletion message.
                 */
                if (statusCount) {

                    statusCount.textContent =
                        seconds;
                }


                /*
                 * Update progress bar.
                 */
                const progress =
                    Math.max(
                        0,
                        (seconds / UNDO_SECONDS) * 100
                    );


                undoButton.style.setProperty(
                    '--undo-progress',
                    progress + '%'
                );


                /*
                 * Time is finished.
                 */
                if (seconds <= 0) {

                    clearInterval(timer);

                    pendingDeletes.delete(id);

                    finalizeDelete(id);
                }

            },
            1000
        );


    /*
     * Save timer.
     */
    pendingDeletes.set(
        id,
        {
            timer: timer
        }
    );
}


/* =========================================================
   UNDO DELETE
========================================================= */

function undoLogDelete(button)
{
    /*
     * Find row.
     */
    const row =
        button.closest(
            '.activity-item'
        );


    if (!row) {

        return;
    }


    /*
     * Get ID.
     */
    const id =
        row.dataset.logId;


    /*
     * Find pending timer.
     */
    const pending =
        pendingDeletes.get(id);


    /*
     * Stop deletion countdown.
     */
    if (pending) {

        clearInterval(
            pending.timer
        );

        pendingDeletes.delete(id);
    }


    /*
     * Restore row.
     */
    row.classList.remove(
        'soft-deleted'
    );


    /*
     * Hide Undo.
     */
    button.classList.add(
        'hidden'
    );


    /*
     * Reset progress.
     */
    button.style.setProperty(
        '--undo-progress',
        '100%'
    );


    /*
     * Restore delete button.
     */
    const deleteButton =
        row.querySelector(
            '.delete-log-btn'
        );


    if (deleteButton) {

        deleteButton.disabled = false;
    }


    /*
     * Restore original Undo text.
     */
    button.innerHTML =
        '<i class="fa-solid fa-rotate-left"></i>'
        + '<span>Undo</span>'
        + '<span class="undo-count">5</span>';


    /*
     * Visual feedback.
     */
    row.animate(
        [
            {
                opacity: .65,
                transform: 'scale(.985)'
            },
            {
                opacity: 1,
                transform: 'scale(1)'
            }
        ],
        {
            duration: 350,
            easing: 'ease-out'
        }
    );
}


/* =========================================================
   FINALIZE DELETE
========================================================= */

function finalizeDelete(id)
{
    /*
     * Create POST form.
     */
    const form =
        document.createElement(
            'form'
        );


    form.method = 'POST';

    form.action =
        'superadmin_activity_log.php';


    /*
     * Action.
     */
    const action =
        document.createElement(
            'input'
        );

    action.type = 'hidden';

    action.name = 'action';

    action.value =
        'delete_log';


    /*
     * Log ID.
     */
    const logId =
        document.createElement(
            'input'
        );

    logId.type = 'hidden';

    logId.name = 'log_id';

    logId.value = id;


    /*
     * Append.
     */
    form.appendChild(
        action
    );

    form.appendChild(
        logId
    );


    document.body.appendChild(
        form
    );


    /*
     * Submit.
     */
    form.submit();
}


function archiveAllLogs()
{
    const overlay = document.getElementById('archiveConfirmOverlay');
    const dialog = overlay && overlay.querySelector('.archive-confirm-dialog');
    const cancelButton = document.getElementById('cancelArchiveButton');

    if (!overlay || !dialog || !cancelButton) {
        return;
    }

    overlay.hidden = false;
    document.body.style.overflow = 'hidden';
    cancelButton.focus();
}

function closeArchiveConfirmation()
{
    const overlay = document.getElementById('archiveConfirmOverlay');
    const archiveButton = document.querySelector('.archive-btn');

    if (!overlay) {
        return;
    }

    overlay.hidden = true;
    document.body.style.overflow = '';
    if (archiveButton) {
        archiveButton.focus();
    }
}

function confirmArchiveLogs()
{
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = 'superadmin_activity_log.php';

    const action = document.createElement('input');
    action.type = 'hidden';
    action.name = 'action';
    action.value = 'archive_logs';
    form.appendChild(action);

    document.body.appendChild(form);
    form.submit();
}

const archiveConfirmOverlay = document.getElementById('archiveConfirmOverlay');
const cancelArchiveButton = document.getElementById('cancelArchiveButton');
const confirmArchiveButton = document.getElementById('confirmArchiveButton');

if (cancelArchiveButton) {
    cancelArchiveButton.addEventListener('click', closeArchiveConfirmation);
}

if (confirmArchiveButton) {
    confirmArchiveButton.addEventListener('click', confirmArchiveLogs);
}

if (archiveConfirmOverlay) {
    archiveConfirmOverlay.addEventListener('click', function (event) {
        if (event.target === archiveConfirmOverlay) {
            closeArchiveConfirmation();
        }
    });
}

document.addEventListener('keydown', function (event) {
    if (
        event.key === 'Escape' &&
        archiveConfirmOverlay &&
        !archiveConfirmOverlay.hidden
    ) {
        closeArchiveConfirmation();
    }
});


/* =========================================================
   USER ACTIVITY MONITOR
========================================================= */

const archiveLogData =
    JSON.parse(
        document.getElementById('archiveLogData').textContent || '[]'
    );

const archiveView =
    <?= json_encode($archiveView) ?>;

const monitorUserList =
    document.querySelector('#userMonitorTable tbody');

const monitorTableHead =
    document.querySelector('#userMonitorTable thead');

const monitorSearch =
    document.getElementById('activityMonitorSearch');

const myActivityButton =
    document.getElementById('myActivityButton');

const otherActivityButton =
    document.getElementById('otherActivityButton');

const otherActivityMenu =
    document.getElementById('otherActivityMenu');

let selectedMonitorRole = 'superadmin';
let monitorActivitySort = { key: 'date_sort', direction: 'desc' };

function createMonitorElement(tagName, className, text)
{
    const element = document.createElement(tagName);

    if (className) {
        element.className = className;
    }

    if (text !== undefined && text !== null) {
        element.textContent = String(text);
    }

    return element;
}

function renderMonitorUserList()
{
    const query = monitorSearch.value.trim().toLowerCase();
    const filteredLogs = archiveLogData.filter(function (log) {
        const matchesRole = log.role === selectedMonitorRole;
        const matchesSearch = [
            log.action,
            log.details,
            log.record,
            log.date,
            log.archived_at
        ].join(' ').toLowerCase().includes(query);
        return matchesRole && matchesSearch;
    });

    const columns = [
        { key: 'date_sort', label: 'Date' },
        { key: 'action', label: 'Action' },
        { key: 'details', label: 'Details' },
        { key: 'record', label: 'Record Affected' }
    ];
    if (archiveView) {
        columns.push({ key: 'archived_at', label: 'Archived At' });
        columns.push({ key: 'restore', label: 'Action' });
    }

    const headerRow = document.createElement('tr');
    columns.forEach(function (column) {
        const cell = document.createElement('th');
        if (column.key === 'restore') {
            cell.textContent = column.label;
        } else {
            const sortButton = createMonitorElement('button', 'monitor-sort-button', column.label);
            sortButton.type = 'button';
            sortButton.dataset.sortKey = column.key;
            sortButton.setAttribute('aria-label', 'Sort by ' + column.label);
            if (monitorActivitySort.key === column.key) {
                cell.setAttribute(
                    'aria-sort',
                    monitorActivitySort.direction === 'asc' ? 'ascending' : 'descending'
                );
                sortButton.appendChild(createMonitorElement(
                    'span',
                    'monitor-sort-indicator',
                    monitorActivitySort.direction === 'asc' ? ' ▲' : ' ▼'
                ));
            }
            cell.appendChild(sortButton);
        }
        headerRow.appendChild(cell);
    });
    monitorTableHead.replaceChildren(headerRow);
    monitorUserList.replaceChildren();

    monitorTableHead.querySelectorAll('[data-sort-key]').forEach(function (button) {
        button.addEventListener('click', function () {
            const key = button.dataset.sortKey;
            if (!key) return;
            monitorActivitySort = monitorActivitySort.key === key
                ? {
                    key: key,
                    direction: monitorActivitySort.direction === 'asc' ? 'desc' : 'asc'
                }
                : { key: key, direction: 'asc' };
            renderMonitorUserList();
        });
    });

    if (filteredLogs.length === 0) {
        const emptyRow = document.createElement('tr');
        const emptyCell = createMonitorElement(
            'td',
            'monitor-table-empty',
            archiveView
                ? 'No archived activity records match the current filters.'
                : 'No activity records match the current filters.'
        );
        emptyCell.colSpan = columns.length;
        emptyRow.appendChild(emptyCell);
        monitorUserList.appendChild(emptyRow);
        return;
    }

    filteredLogs.sort(function (firstLog, secondLog) {
        if (monitorActivitySort.key === 'date_sort') {
            const firstDate = Number(firstLog.date_sort) || 0;
            const secondDate = Number(secondLog.date_sort) || 0;
            return monitorActivitySort.direction === 'asc'
                ? firstDate - secondDate
                : secondDate - firstDate;
        }
        const firstValue = String(firstLog[monitorActivitySort.key] || '');
        const secondValue = String(secondLog[monitorActivitySort.key] || '');
        const comparison = firstValue.localeCompare(secondValue, undefined, {
            sensitivity: 'base',
            numeric: true
        });
        return monitorActivitySort.direction === 'asc' ? comparison : -comparison;
    });

    filteredLogs.forEach(function (log) {
        const row = document.createElement('tr');
        row.appendChild(createMonitorElement('td', '', log.date || 'Unknown date'));
        row.appendChild(createMonitorElement('td', '', log.action || 'Activity'));
        const details = log.details || 'No details recorded';
        const detailsCell = createMonitorElement('td', 'monitor-table-details', details);
        detailsCell.title = details;
        row.appendChild(detailsCell);
        row.appendChild(createMonitorElement(
            'td',
            'monitor-table-records',
            log.record || 'No affected record recorded'
        ));

        if (archiveView) {
            row.appendChild(createMonitorElement('td', '', log.archived_at || 'Unknown date'));
            const actionCell = document.createElement('td');
            if (log.can_restore) {
                const restoreForm = document.createElement('form');
                restoreForm.method = 'POST';
                restoreForm.action = 'superadmin_activity_log.php?view=archived';
                restoreForm.className = 'restore-log-form';

                const restoreAction = document.createElement('input');
                restoreAction.type = 'hidden';
                restoreAction.name = 'action';
                restoreAction.value = 'restore_log';
                const restoreId = document.createElement('input');
                restoreId.type = 'hidden';
                restoreId.name = 'log_id';
                restoreId.value = log.id;

                const restoreButton = createMonitorElement('button', 'restore-log-btn', 'Restore');
                restoreButton.type = 'submit';
                const restoreIcon = document.createElement('i');
                restoreIcon.className = 'fa-solid fa-rotate-left';
                restoreIcon.setAttribute('aria-hidden', 'true');
                restoreButton.prepend(restoreIcon, document.createTextNode(' '));
                restoreForm.append(restoreAction, restoreId, restoreButton);
                actionCell.appendChild(restoreForm);
            } else {
                actionCell.textContent = 'Monitoring only';
            }
            row.appendChild(actionCell);
        }
        monitorUserList.appendChild(row);
    });
}

function setOtherActivityMenuOpen(isOpen)
{
    otherActivityMenu.hidden = !isOpen;
    otherActivityButton.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
}

myActivityButton.addEventListener('click', function () {
    selectedMonitorRole = 'superadmin';
    myActivityButton.classList.add('active');
    myActivityButton.setAttribute('aria-pressed', 'true');
    otherActivityButton.classList.remove('active');
    otherActivityButton.setAttribute('aria-pressed', 'false');
    document.querySelectorAll('[data-monitor-role]').forEach(function (option) {
        option.setAttribute('aria-pressed', 'false');
    });
    setOtherActivityMenuOpen(false);
    renderMonitorUserList();
});

document.querySelectorAll('[data-monitor-role]').forEach(function (button) {
    button.addEventListener('click', function () {
        selectedMonitorRole = button.dataset.monitorRole || 'superadmin';
        myActivityButton.classList.remove('active');
        myActivityButton.setAttribute('aria-pressed', 'false');
        otherActivityButton.classList.add('active');
        otherActivityButton.setAttribute('aria-pressed', 'true');
        document.querySelectorAll('[data-monitor-role]').forEach(function (item) {
            item.setAttribute('aria-pressed', item === button ? 'true' : 'false');
        });
        setOtherActivityMenuOpen(false);
        renderMonitorUserList();
        otherActivityButton.focus();
    });
});

otherActivityButton.addEventListener('click', function () {
    setOtherActivityMenuOpen(otherActivityMenu.hidden);
});

document.addEventListener('click', function (event) {
    if (!event.target.closest('.monitor-dropdown')) {
        setOtherActivityMenuOpen(false);
    }
});

document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && !otherActivityMenu.hidden) {
        setOtherActivityMenuOpen(false);
        otherActivityButton.focus();
    }
});

monitorSearch.addEventListener('input', renderMonitorUserList);
renderMonitorUserList();


/* =========================================================
   BEFORE PAGE LEAVE
========================================================= */

window.addEventListener(
    'beforeunload',
    function (event) {

        /*
         * If there are pending deletions,
         * warn the user because the countdown
         * will stop when the page leaves.
         */
        if (pendingDeletes.size > 0) {

            event.preventDefault();

            event.returnValue = '';
        }

    }
);

</script>


</body>

</html>