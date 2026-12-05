<?php

/*
|--------------------------------------------------------------------------
| OJTRACK SYSTEM
| MongoDB Atlas Database Connection
|--------------------------------------------------------------------------
|
| Database:
|   ojtrack
|
| Collections:
|   admins
|   advisers
|   deployments
|   documents
|   ojt_companies
|   students
|   superadmin
|
|--------------------------------------------------------------------------
*/


/*
|--------------------------------------------------------------------------
| LOAD COMPOSER AUTOLOAD
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/vendor/autoload.php';

use MongoDB\Client;

function enforceRequiredPasswordChange(): void
{
    if (!filter_var($_SESSION['password_change_required'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
        return;
    }

    $currentPage = basename((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if (in_array($currentPage, [
        'admin_user_profile.php',
        'adviser_user_profile.php',
        'logout.php',
        'adminlogout.php'
    ], true)) {
        return;
    }

    $role = strtolower(trim((string)($_SESSION['password_change_role'] ?? '')));
    $scriptPath = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($role === 'adviser') {
        $profilePath = str_contains($scriptPath, '/adviser/')
            ? 'adviser_user_profile.php'
            : 'adviser/adviser_user_profile.php';
    } elseif ($role === 'admin') {
        $profilePath = str_contains($scriptPath, '/admin/')
            ? 'admin_user_profile.php'
            : 'admin/admin_user_profile.php';
    } else {
        http_response_code(403);
        exit('Your account requires a password change. Please contact support.');
    }

    header('Location: ' . $profilePath, true, 302);
    exit();
}

if (session_status() === PHP_SESSION_ACTIVE) {
    enforceRequiredPasswordChange();
}


/*
|--------------------------------------------------------------------------
| LOAD .ENV FILE
|--------------------------------------------------------------------------
*/

function loadMongoEnvFile()
{
    /*
    |--------------------------------------------------------------------------
    | .ENV FILE LOCATION
    |--------------------------------------------------------------------------
    |
    | Expected structure:
    |
    | OJTRACK SYSTEM/
    | |
    | |-- db_connect.php
    | |
    | |-- vendor/
    | |   |-- autoload.php
    | |
    | |-- monngodb/   (or mongodb/)
    |     |-- .env
    |
    */

    $envFile = __DIR__ . '/monngodb/.env';
    if (!is_file($envFile)) {
        $envFile = __DIR__ . '/mongodb/.env';
    }


    /*
    |--------------------------------------------------------------------------
    | CHECK IF .ENV FILE EXISTS
    |--------------------------------------------------------------------------
    */

    if (!is_file($envFile)) {

        die(
            '<!DOCTYPE html>
            <html>
            <head>
                <title>MongoDB Configuration Error</title>

                <style>

                    body {
                        font-family: Arial, sans-serif;
                        background: #f4f6f8;
                        padding: 40px;
                    }

                    .error-box {
                        max-width: 700px;
                        margin: 50px auto;
                        background: white;
                        padding: 30px;
                        border-radius: 12px;
                        box-shadow: 0 5px 20px rgba(0,0,0,0.1);
                    }

                    h1 {
                        color: #dc3545;
                    }

                    pre {
                        background: #f1f1f1;
                        padding: 15px;
                        border-radius: 6px;
                        word-break: break-word;
                    }

                </style>

            </head>

            <body>

                <div class="error-box">

                    <h1>
                        MongoDB Configuration Error
                    </h1>

                    <p>
                        The .env file was not found.
                    </p>

                    <p>
                        PHP is looking for:
                    </p>

                    <pre>' .
                    htmlspecialchars($envFile) .
                    '</pre>

                    <p>
                        Make sure your folder structure is:
                    </p>

                    <pre>
OJTRACK SYSTEM/
|
|-- db_connect.php
|
|-- vendor/
|   |-- autoload.php
|
|-- mongodb/
    |-- .env
                    </pre>

                </div>

            </body>
            </html>'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | READ .ENV FILE
    |--------------------------------------------------------------------------
    */

    $lines = file(
        $envFile,
        FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES
    );


    /*
    |--------------------------------------------------------------------------
    | PROCESS EACH LINE
    |--------------------------------------------------------------------------
    */

    foreach ($lines as $line) {

        /*
        |--------------------------------------------------------------------------
        | REMOVE WHITESPACE
        |--------------------------------------------------------------------------
        */

        $line = trim($line);


        /*
        |--------------------------------------------------------------------------
        | IGNORE EMPTY LINES
        |--------------------------------------------------------------------------
        */

        if ($line === '') {
            continue;
        }


        /*
        |--------------------------------------------------------------------------
        | IGNORE COMMENTS
        |--------------------------------------------------------------------------
        */

        if (str_starts_with($line, '#')) {
            continue;
        }


        /*
        |--------------------------------------------------------------------------
        | SPLIT VARIABLE AND VALUE
        |--------------------------------------------------------------------------
        */

        $parts = explode('=', $line, 2);


        /*
        |--------------------------------------------------------------------------
        | INVALID LINE
        |--------------------------------------------------------------------------
        */

        if (count($parts) !== 2) {
            continue;
        }


        /*
        |--------------------------------------------------------------------------
        | GET VARIABLE NAME
        |--------------------------------------------------------------------------
        */

        $name = trim($parts[0]);


        /*
        |--------------------------------------------------------------------------
        | GET VARIABLE VALUE
        |--------------------------------------------------------------------------
        */

        $value = trim($parts[1]);


        /*
        |--------------------------------------------------------------------------
        | SKIP EMPTY VARIABLE NAME
        |--------------------------------------------------------------------------
        */

        if ($name === '') {
            continue;
        }


        /*
        |--------------------------------------------------------------------------
        | REMOVE SURROUNDING QUOTES
        |--------------------------------------------------------------------------
        */

        if (
            (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
            (str_starts_with($value, "'") && str_ends_with($value, "'"))
        ) {

            $value = substr(
                $value,
                1,
                -1
            );
        }


        /*
        |--------------------------------------------------------------------------
        | SAVE ENVIRONMENT VARIABLE
        |--------------------------------------------------------------------------
        */

        $_ENV[$name] = $value;

        putenv(
            $name . '=' . $value
        );
    }
}


/*
|--------------------------------------------------------------------------
| LOAD .ENV
|--------------------------------------------------------------------------
*/

loadMongoEnvFile();


/*
|--------------------------------------------------------------------------
| GET MONGODB URI
|--------------------------------------------------------------------------
*/

$mongoUri = getenv('MONGODB_URI');


/*
|--------------------------------------------------------------------------
| GET DATABASE NAME
|--------------------------------------------------------------------------
*/

$mongoDbName = getenv(
    'MONGODB_DB_NAME'
) ?: 'ojt_track';


/*
|--------------------------------------------------------------------------
| GET COLLECTION NAMES
|--------------------------------------------------------------------------
*/

$adminsCollection = getenv(
    'MONGODB_ADMINS_COLLECTION'
) ?: 'admin';


$advisersCollection = getenv(
    'MONGODB_ADVISERS_COLLECTION'
) ?: 'adviser';


$deploymentsCollection = getenv(
    'MONGODB_DEPLOYMENTS_COLLECTION'
) ?: 'deployments';


$documentsCollection = getenv(
    'MONGODB_DOCUMENTS_COLLECTION'
) ?: 'documents';


$ojtCompaniesCollection = getenv(
    'MONGODB_OJT_COMPANIES_COLLECTION'
) ?: 'ojt_companies';


$studentsCollection = getenv(
    'MONGODB_STUDENTS_COLLECTION'
) ?: 'students';


$superadminCollection = getenv(
    'MONGODB_SUPERADMIN_COLLECTION'
) ?: 'super_admin';

$activityLogsCollection = getenv(
    'MONGODB_ACTIVITY_LOGS_COLLECTION'
) ?: 'activity_log';

$activityLogArchiveCollection = getenv(
    'MONGODB_ACTIVITY_LOG_ARCHIVE_COLLECTION'
) ?: 'activity_log_archive';


/*
|--------------------------------------------------------------------------
| CHECK MONGODB URI
|--------------------------------------------------------------------------
*/

if (!$mongoUri) {

    die(
        '<!DOCTYPE html>
        <html>
        <head>

            <title>MongoDB Configuration Error</title>

            <style>

                body {
                    font-family: Arial, sans-serif;
                    background: #f4f6f8;
                    padding: 40px;
                }

                .error-box {
                    max-width: 700px;
                    margin: 50px auto;
                    background: white;
                    padding: 30px;
                    border-radius: 12px;
                    box-shadow: 0 5px 20px rgba(0,0,0,0.1);
                }

                h1 {
                    color: #dc3545;
                }

            </style>

        </head>

        <body>

            <div class="error-box">

                <h1>
                    MongoDB URI Missing
                </h1>

                <p>
                    MONGODB_URI was not found in your .env file.
                </p>

            </div>

        </body>
        </html>'
    );
}


/*
|--------------------------------------------------------------------------
| INITIALIZE CONNECTION
|--------------------------------------------------------------------------
*/

$conn = null;


/*
|--------------------------------------------------------------------------
| CONNECT TO MONGODB ATLAS
|--------------------------------------------------------------------------
*/

try {

    /*
    |--------------------------------------------------------------------------
    | CREATE MONGODB CLIENT
    |--------------------------------------------------------------------------
    */

    $client = new Client(
        $mongoUri,
        [],
        [
            'serverSelectionTryOnce' => false,
            'serverSelectionTimeoutMS' => 30000,
            'connectTimeoutMS' => 10000,
            'tls' => true
        ]
    );


    /*
    |--------------------------------------------------------------------------
    | SELECT OJTRACK DATABASE
    |--------------------------------------------------------------------------
    */

    $conn = $client->selectDatabase(
        $mongoDbName
    );


    /*
    |--------------------------------------------------------------------------
    | TEST CONNECTION
    |--------------------------------------------------------------------------
    */

    $conn->command([
        'ping' => 1
    ]);


    /*
    |--------------------------------------------------------------------------
    | CONNECTION SUCCESS
    |--------------------------------------------------------------------------
    */

    error_log(
        'MongoDB connection successful. Database: ' .
        $mongoDbName
    );


} catch (Throwable $e) {

    /*
    |--------------------------------------------------------------------------
    | LOG CONNECTION ERROR
    |--------------------------------------------------------------------------
    */

    error_log(
        'MongoDB connection failed: ' .
        $e->getMessage()
    );

    $authHint = '';
    $message = $e->getMessage();
    if (
        str_contains($message, 'bad auth') ||
        str_contains(strtolower($message), 'authentication failed') ||
        str_contains($message, 'AuthenticationException')
    ) {
        $authHint = '<p><strong>Possible cause:</strong> the MongoDB username or password in your .env file is not accepted by Atlas Database Access.</p><p>Please open your Atlas project, go to <em>Database Access</em>, create or update the database user, and make sure the same username/password is used in <code>monngodb/.env</code>.</p>';
    } else {
        $authHint = '<p><strong>Possible cause:</strong> Atlas is rejecting the TLS connection before authentication. In Atlas, open <em>Network Access</em> and add this computer&apos;s current public IP address, then try again. Also verify that the cluster is running.</p>';
    }

    $sanitizedUri = preg_replace('/\/\/([^:\/]+):([^@]+)@/', '//\1:***@', $mongoUri);

    /*
    |--------------------------------------------------------------------------
    | DISPLAY ERROR
    |--------------------------------------------------------------------------
    */

    die(
        '<!DOCTYPE html>
        <html>
        <head>

            <title>MongoDB Connection Failed</title>

            <style>

                body {
                    font-family: Arial, sans-serif;
                    background: #f4f6f8;
                    padding: 40px;
                }

                .error-box {
                    max-width: 800px;
                    margin: 50px auto;
                    background: white;
                    padding: 30px;
                    border-radius: 12px;
                    box-shadow: 0 5px 20px rgba(0,0,0,0.1);
                }

                h1 {
                    color: #dc3545;
                }

                pre {
                    background: #f1f1f1;
                    padding: 20px;
                    border-radius: 8px;
                    white-space: pre-wrap;
                    word-break: break-word;
                }

            </style>

        </head>

        <body>

            <div class="error-box">

                <h1>
                    MongoDB Connection Failed
                </h1>

                <p>
                    Your PHP application could not connect
                    to MongoDB Atlas.
                </p>

                <h3>
                    Error Details:
                </h3>

                <pre>' .
                htmlspecialchars(
                    $e->getMessage()
                ) .
                '</pre>

                <p><strong>Connection URI:</strong> ' .
                htmlspecialchars($sanitizedUri) .
                '</p>

                ' . $authHint . '

            </div>

        </body>
        </html>'
    );
}


/*
|--------------------------------------------------------------------------
| GET DATABASE CONNECTION
|--------------------------------------------------------------------------
*/

function getMongoDbConnection()
{
    global $conn;

    return $conn;
}


/*
|--------------------------------------------------------------------------
| GET ANY MONGODB COLLECTION
|--------------------------------------------------------------------------
*/

function getMongoCollection($collectionName)
{
    global $conn;

    return $conn->selectCollection(
        $collectionName
    );
}


/*
|--------------------------------------------------------------------------
| OJTRACK COLLECTION FUNCTIONS
|--------------------------------------------------------------------------
*/


function getAdminsCollection()
{
    global $adminsCollection;

    return getMongoCollection(
        $adminsCollection
    );
}


function getAdvisersCollection()
{
    global $advisersCollection;

    return getMongoCollection(
        $advisersCollection
    );
}


function getDeploymentsCollection()
{
    return getMongoCollection(
        'deployments'
    );
}


function getDocumentsCollection()
{
    return getMongoCollection(
        'documents'
    );
}


function getOjtCompaniesCollection()
{
    return getMongoCollection(
        'ojt_companies'
    );
}


function getStudentsCollection()
{
    global $studentsCollection;

    return getMongoCollection(
        $studentsCollection
    );
}


function getSuperadminCollection()
{
    global $superadminCollection;

    return getMongoCollection(
        $superadminCollection
    );
}

function getActivityLogsCollection()
{
    global $conn, $activityLogsCollection;

    return $conn->selectCollection($activityLogsCollection);
}

function getActivityLogArchiveCollection()
{
    global $conn, $activityLogArchiveCollection;

    global $activityLogsCollection;
    if ($activityLogArchiveCollection === $activityLogsCollection) {
        throw new RuntimeException('The activity log archive must use a separate MongoDB collection.');
    }

    return $conn->selectCollection($activityLogArchiveCollection);
}

function normalizeActivityLogDocument($activity): array
{
    $activity = is_array($activity) ? $activity : (array)$activity;
    $adminId = $activity['admin_id'] ?? $activity['admin_Id'] ?? null;
    $adviserId = $activity['adviser_id'] ?? $activity['adviser_Id'] ?? null;
    $actionBy = '';

    foreach ([
        'action_by',
        'actor_name',
        'created_by',
        'user_name',
        'username',
        'admin_name',
        'adviser_name',
        'superadmin_name',
        'performed_by',
        'actor',
        'user',
        'admin',
    ] as $field) {
        if (isset($activity[$field]) && is_scalar($activity[$field])) {
            $actionBy = trim((string)$activity[$field]);
            if ($actionBy !== '') {
                break;
            }
        }
    }

    if ($actionBy === '') {
        foreach ([
            ['admin', $adminId],
            ['adviser', $adviserId],
            ['superadmin', $activity['superadmin_id'] ?? $activity['superadmin_Id'] ?? null],
        ] as [$role, $actorId]) {
            if ($actorId === null) {
                continue;
            }

            $collection = $role === 'admin'
                ? getAdminsCollection()
                : ($role === 'adviser' ? getAdvisersCollection() : getSuperadminCollection());
            $actor = $collection->findOne(
                ['_id' => $actorId],
                ['projection' => ['username' => 1, 'name' => 1, 'full_name' => 1, 'fullname' => 1, 'adviser_name' => 1]]
            );
            if ($actor !== null) {
                $actionBy = trim((string)(
                    $actor['username']
                    ?? $actor['name']
                    ?? $actor['full_name']
                    ?? $actor['fullname']
                    ?? $actor['adviser_name']
                    ?? ''
                ));
            }

            if ($actionBy !== '') {
                break;
            }
        }
    }

    $date = $activity['date']
        ?? $activity['created']
        ?? $activity['created_at']
        ?? $activity['timestamp']
        ?? new MongoDB\BSON\UTCDateTime();
    $action = $activity['action'] ?? $activity['activity'] ?? 'Activity';
    $details = $activity['details'] ?? $activity['description'] ?? '';
    $recordAffected = $activity['record_affected'] ?? null;

    $normalized = [
        'admin_id' => $adminId,
        'adviser_id' => $adviserId,
        'date' => $date,
        'action' => is_scalar($action) ? trim((string)$action) : 'Activity',
        'details' => is_scalar($details) ? trim((string)$details) : '',
        'action_by' => $actionBy !== '' ? $actionBy : 'Unknown',
        'record_affected' => is_scalar($recordAffected) && trim((string)$recordAffected) !== ''
            ? trim((string)$recordAffected)
            : null,
    ];

    if (isset($activity['_id'])) {
        $normalized['_id'] = $activity['_id'];
    }

    return $normalized;
}

function archiveActivityLogs(array $ownerFilter): int
{
    $activityCollection = getActivityLogsCollection();
    $archiveCollection = getActivityLogArchiveCollection();
    $archivedCount = 0;

    foreach ($activityCollection->find($ownerFilter) as $activity) {
        $document = (array)$activity;
        if (!isset($document['_id'])) {
            throw new RuntimeException('An activity log cannot be archived without its MongoDB ID.');
        }

        $document['archived_at'] = new MongoDB\BSON\UTCDateTime();
        $archiveCollection->replaceOne(
            ['_id' => $document['_id']],
            $document,
            ['upsert' => true]
        );
        $activityCollection->deleteOne(['_id' => $document['_id']]);
        $archivedCount++;
    }

    return $archivedCount;
}

function restoreActivityLog(string $logId, array $ownerFilter): bool
{
    $objectId = new MongoDB\BSON\ObjectId($logId);
    $archiveCollection = getActivityLogArchiveCollection();
    $activityCollection = getActivityLogsCollection();
    $archiveQuery = ['$and' => [['_id' => $objectId], $ownerFilter]];
    $archivedLog = $archiveCollection->findOne($archiveQuery);

    if ($archivedLog !== null) {
        $activityCollection->replaceOne(
            ['_id' => $objectId],
            normalizeActivityLogDocument($archivedLog),
            ['upsert' => true]
        );
        $archiveCollection->deleteOne(['_id' => $objectId]);
        return true;
    }

    $legacyQuery = [
        '$and' => [
            ['_id' => $objectId],
            $ownerFilter,
            [
                '$or' => [
                    ['archived_at' => ['$ne' => null]],
                    ['archived' => true],
                ],
            ],
        ],
    ];
    $legacyLog = $activityCollection->findOne($legacyQuery);
    if ($legacyLog === null) {
        return false;
    }

    $activityCollection->replaceOne(
        ['_id' => $objectId],
        normalizeActivityLogDocument($legacyLog)
    );

    return true;
}


function resolveActivityActorId(string $role, string $userName)
{
    $normalizedRole = strtolower(trim($role));
    $sessionActor = $_SESSION[$normalizedRole] ?? null;
    $sessionId = null;

    if (is_array($sessionActor)) {
        $sessionId = $sessionActor[$normalizedRole . '_id']
            ?? $sessionActor['id']
            ?? $sessionActor['_id']
            ?? null;
    } elseif (is_scalar($sessionActor)) {
        $sessionId = $sessionActor;
    }

    if ($normalizedRole === 'adviser') {
        $sessionId = $_SESSION['adviser_id'] ?? $sessionId;
    }

    if ($sessionId instanceof MongoDB\BSON\ObjectId) {
        return $sessionId;
    }

    if (is_scalar($sessionId) && trim((string)$sessionId) !== '') {
        $sessionId = trim((string)$sessionId);

        try {
            $objectId = new MongoDB\BSON\ObjectId($sessionId);
            $collection = $normalizedRole === 'admin'
                ? getAdminsCollection()
                : ($normalizedRole === 'adviser'
                    ? getAdvisersCollection()
                    : getSuperadminCollection());
            $account = $collection->findOne(['_id' => $objectId], ['projection' => ['_id' => 1]]);
            if ($account !== null) {
                return $account['_id'];
            }
        } catch (MongoDB\BSON\Exception\InvalidArgumentException $e) {
            // Non-ObjectId identifiers are resolved using account names below.
        } catch (Throwable $e) {
            error_log('Unable to resolve activity actor ID from session: ' . $e->getMessage());
        }
    }

    try {
        if ($normalizedRole === 'admin') {
            $collection = getAdminsCollection();
            $identityFields = ['username', 'name', 'full_name', 'email'];
        } elseif ($normalizedRole === 'adviser') {
            $collection = getAdvisersCollection();
            $identityFields = ['adviser_name', 'fullname', 'full_name', 'name', 'username', 'email', 'adviser_id'];
        } else {
            $collection = getSuperadminCollection();
            $identityFields = ['username', 'name', 'full_name', 'email', 'superadmin_id', 'id'];
        }

        $identityQuery = [];
        foreach ($identityFields as $field) {
            $identityQuery[] = [$field => $userName];
        }

        $account = $collection->findOne(
            ['$or' => $identityQuery],
            ['projection' => ['_id' => 1]]
        );

        return $account['_id'] ?? null;
    } catch (Throwable $e) {
        error_log('Unable to resolve activity actor ID: ' . $e->getMessage());
        return null;
    }
}

function resolveActivityActorName(string $role, string $userName, $actorId): string
{
    if ($actorId === null) {
        return trim($userName);
    }

    if ($role === 'admin') {
        $collection = getAdminsCollection();
    } elseif ($role === 'adviser') {
        $collection = getAdvisersCollection();
    } elseif ($role === 'superadmin') {
        $collection = getSuperadminCollection();
    } else {
        return trim($userName);
    }

    try {
        $account = $collection->findOne(
            ['_id' => $actorId],
            ['projection' => [
                'fullname' => 1,
                'full_name' => 1,
                'adviser_name' => 1,
                'name' => 1,
                'username' => 1,
                'email' => 1,
            ]]
        );

        foreach (['fullname', 'full_name', 'adviser_name', 'name', 'username', 'email'] as $field) {
            if (
                isset($account[$field]) &&
                is_scalar($account[$field]) &&
                trim((string)$account[$field]) !== ''
            ) {
                return trim((string)$account[$field]);
            }
        }
    } catch (Throwable $e) {
        error_log('Unable to resolve activity actor display name: ' . $e->getMessage());
    }

    return trim($userName);
}

function logAccountActivity(
    string $role,
    string $userName,
    string $action,
    string $details = '',
    $recordAffected = null,
    array $metadata = []
): bool
{
    $normalizedRole = strtolower(trim($role));
    $actorName = trim($userName);
    $action = trim($action);
    $actorRole = null;
    if (array_key_exists('actor_role', $metadata)) {
        if (!is_scalar($metadata['actor_role'])) {
            error_log('Account activity log not written because the actor role is invalid.');
            return false;
        }

        $actorRole = strtolower(trim((string)$metadata['actor_role']));
        $actorRole = str_replace([' ', '-'], '_', $actorRole);
        if (!in_array($actorRole, ['admin', 'sipp_coordinator', 'adviser', 'superadmin'], true)) {
            error_log('Account activity log not written because the actor role is invalid.');
            return false;
        }
    }

    if (
        $actorName === '' ||
        $action === '' ||
        !in_array($normalizedRole, ['student', 'admin', 'adviser', 'superadmin'], true)
    ) {
        error_log('Account activity log not written because the role, actor name, or action is invalid.');
        return false;
    }

    $providedActorId = $metadata['actor_id'] ?? null;
    $actorId = $normalizedRole === 'student'
        ? null
        : (
            $providedActorId instanceof MongoDB\BSON\ObjectId
                ? $providedActorId
                : resolveActivityActorId($normalizedRole, $actorName)
        );
    if (in_array($normalizedRole, ['admin', 'adviser'], true) && $actorId === null) {
        error_log('Account activity log not written because the ' . $normalizedRole . ' account ID could not be resolved.');
        return false;
    }
    $actorDisplayName = $normalizedRole === 'student'
        ? $actorName
        : resolveActivityActorName($normalizedRole, $actorName, $actorId);

    $recordAffected = is_scalar($recordAffected) && trim((string)$recordAffected) !== ''
        ? trim((string)$recordAffected)
        : null;
    if ($normalizedRole === 'student' && $recordAffected === null) {
        error_log('Student activity log not written because the student identifier is missing.');
        return false;
    }
    $details = isset($metadata['details']) && is_scalar($metadata['details'])
        ? trim((string)$metadata['details'])
        : trim($details);
    $activityDate = new MongoDB\BSON\UTCDateTime();
    $activityDocument = [
        'admin_id' => $normalizedRole === 'admin' ? $actorId : null,
        'adviser_id' => $normalizedRole === 'adviser' ? $actorId : null,
        'date' => $activityDate,
        'action' => $action,
        'details' => $details,
        'action_by' => $actorDisplayName,
        'record_affected' => $recordAffected,
    ];
    if ($normalizedRole === 'student') {
        $activityDocument['student_id'] = $recordAffected;
        $activityDocument['created_at'] = $activityDate;
    }
    if ($actorRole !== null) {
        $activityDocument['actor_role'] = $actorRole;
    }

    try {
        $insertOptions = [];
        if (($metadata['session'] ?? null) instanceof MongoDB\Driver\Session) {
            $insertOptions['session'] = $metadata['session'];
        }

        $result = getActivityLogsCollection()->insertOne($activityDocument, $insertOptions);
        return $result->getInsertedCount() === 1;
    } catch (Throwable $e) {
        error_log('Account activity log write failed: ' . $e->getMessage());
        return false;
    }
}

?>
