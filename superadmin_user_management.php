<?php

/* ============================================================
   OJTRACK
   SUPERADMIN - USER MANAGEMENT

   DATABASE:
   MongoDB Atlas

   MANAGED USERS:
   - Students
   - Advisers
   - Admins

   PROTECTED:
   - Superadmin cannot be deleted/deactivated
============================================================ */

session_start();

require_once __DIR__ . "/db_connect.php";
require_once __DIR__ . "/registration_program_options.php";
require_once __DIR__ . "/adviser/adviser_assignment.php";


/* ============================================================
   1. SESSION SECURITY
============================================================ */

if (!isset($_SESSION['superadmin'])) {
    header("Location: superadminlogin.php");
    exit();
}

if (empty($_SESSION['superadmin_user_management_csrf'])) {
    $_SESSION['superadmin_user_management_csrf'] = bin2hex(random_bytes(32));
}


/* ============================================================
   2. MONGODB COLLECTIONS
============================================================ */

$studentsCollection  = getStudentsCollection();
$advisersCollection  = getAdvisersCollection();
$adminsCollection    = getAdminsCollection();
$superadminCollection = getSuperadminCollection();
$programCatalogCollection = $conn->selectCollection('programs');


/* ============================================================
   3. HELPER FUNCTIONS
============================================================ */

/**
 * Safely escape HTML.
 */
function e($value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}


/**
 * Get first available value from an array.
 */
function getValue(array|object $data, array $fields, $default = '')
{
    foreach ($fields as $field) {

        if (is_array($data) && isset($data[$field])) {
            return $data[$field];
        }

        if (is_object($data) && isset($data->$field)) {
            return $data->$field;
        }
    }

    return $default;
}


/**
 * Convert MongoDB ObjectId to string.
 */
function mongoIdToString($id): string
{
    return $id instanceof MongoDB\BSON\ObjectId
        ? (string)$id
        : (string)$id;
}


/**
 * Get user name.
 */
function getDisplayName($user): string
{
    $firstName = getValue(
        $user,
        ['first_name', 'firstname', 'firstName'],
        ''
    );

    $lastName = getValue(
        $user,
        ['last_name', 'lastname', 'lastName'],
        ''
    );

    $fullName = trim($firstName . ' ' . $lastName);

    if ($fullName !== '') {
        return $fullName;
    }

    return getValue(
        $user,
        ['name', 'full_name', 'fullname'],
        'Unknown User'
    );
}


/**
 * Get username / account identifier.
 */
function getUsername($user): string
{
    return getValue(
        $user,
        [
            'username',
            'user_name',
            'student_id',
            'adviser_id',
            'admin_id',
            'email'
        ],
        ''
    );
}


/**
 * Get email.
 */
function getEmail($user): string
{
    return getValue(
        $user,
        [
            'email',
            'email_address'
        ],
        ''
    );
}


/**
 * Get phone.
 */
function getPhone($user): string
{
    return getValue(
        $user,
        [
            'contact_number',
            'phone',
            'phone_number'
        ],
        ''
    );
}

function getAdminDepartment($user): string
{
    $department = strtoupper(trim((string)getValue(
        $user,
        ['department', 'dept'],
        ''
    )));

    return [
        'CCSE' => 'COE',
        'HM' => 'CTHM',
        'BA' => 'CBAM'
    ][$department] ?? $department;
}


/**
 * Get account status.
 */
function getStatus($user): string
{
    $accountStatus = strtolower(trim((string)getValue(
        $user,
        ['account_status'],
        ''
    )));
    if (in_array($accountStatus, ['inactive', 'revoked', 'disabled', 'deactivated'], true)) {
        return 'Inactive';
    }

    $status = getValue(
        $user,
        ['status'],
        'Active'
    );

    return ucfirst(strtolower((string)$status));
}


/**
 * Find a user by MongoDB ObjectId.
 */
function findUserById($collection, string $id)
{
    try {

        if (!preg_match('/^[a-f0-9]{24}$/i', $id)) {
            return null;
        }

        return $collection->findOne([
            '_id' => new MongoDB\BSON\ObjectId($id)
        ]);

    } catch (Throwable $e) {

        return null;
    }
}

/**
 * Load accounts from the configured collection and legacy collection names.
 */
function loadAccountsFromCollections($configuredCollection, array $alternateNames, string $role): array
{
    global $conn;

    $collectionNames = array_values(array_unique(array_merge(
        [$configuredCollection->getCollectionName()],
        $alternateNames
    )));
    $accounts = [];
    $seen = [];

    foreach ($collectionNames as $collectionName) {
        try {
            $cursor = $conn->selectCollection($collectionName)->find(
                [],
                ['sort' => ['_id' => -1]]
            );

            foreach ($cursor as $account) {
                $id = mongoIdToString(getValue($account, ['_id'], ''));
                $username = strtolower(trim((string)getUsername($account)));
                $email = strtolower(trim((string)getEmail($account)));
                $key = $username !== ''
                    ? 'username:' . $username
                    : ($email !== '' ? 'email:' . $email : 'id:' . $id);

                if ($key === 'id:' || isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $accounts[] = [
                    'record' => $account,
                    'id' => $id,
                    'role' => $role
                ];
            }
        } catch (Throwable $e) {
            error_log(
                'Superadmin user management could not load ' .
                $role . ' accounts from ' . $collectionName . ': ' .
                $e->getMessage()
            );
        }
    }

    return $accounts;
}

$departmentScopedAdminDepartments = ['COA', 'COE', 'CCST', 'CAS', 'CTED', 'CTHM', 'CBAM'];
$adviserDepartments = array_keys(registrationDepartmentAliases());
$adviserSections = ['4A', '4B', '4C', '4D', '4E', '4F', '4G'];


/**
 * Redirect with message.
 */
function redirectMessage(string $type, string $message): void
{
    header(
        "Location: superadmin_user_management.php?"
        . http_build_query([
            $type => $message
        ])
    );

    exit();
}


/* ============================================================
   4. DETERMINE CURRENT SUPERADMIN
============================================================ */

$currentSuperadmin = null;

$sessionSuperadmin = $_SESSION['superadmin'] ?? null;


/* ------------------------------------------------------------
   Session may contain:

   $_SESSION['superadmin'] = "username"

   OR

   $_SESSION['superadmin'] = [
       'username' => 'superadmin',
       'email' => 'example@gmail.com'
   ]
------------------------------------------------------------ */

if (is_array($sessionSuperadmin)) {

    $sessionId = $sessionSuperadmin['_id']
        ?? $sessionSuperadmin['id']
        ?? $sessionSuperadmin['superadmin_id']
        ?? null;

    $sessionUsername = $sessionSuperadmin['username']
        ?? $sessionSuperadmin['user_name']
        ?? null;

    $sessionEmail = $sessionSuperadmin['email']
        ?? $sessionSuperadmin['email_address']
        ?? null;

} else {

    $sessionId = null;
    $sessionUsername = (string)$sessionSuperadmin;
    $sessionEmail = null;
}


/* ------------------------------------------------------------
   Search by ObjectId
------------------------------------------------------------ */

if ($sessionId) {

    $currentSuperadmin = findUserById(
        $superadminCollection,
        (string)$sessionId
    );
}


/* ------------------------------------------------------------
   Search by username
------------------------------------------------------------ */

if (!$currentSuperadmin && $sessionUsername) {

    $currentSuperadmin = $superadminCollection->findOne([
        '$or' => [
            ['username' => $sessionUsername],
            ['user_name' => $sessionUsername]
        ]
    ]);
}


/* ------------------------------------------------------------
   Search by email
------------------------------------------------------------ */

if (!$currentSuperadmin && $sessionEmail) {

    $currentSuperadmin = $superadminCollection->findOne([
        '$or' => [
            ['email' => $sessionEmail],
            ['email_address' => $sessionEmail]
        ]
    ]);
}


/* ------------------------------------------------------------
   Last fallback:
   Use first superadmin account.
------------------------------------------------------------ */

if (!$currentSuperadmin) {

    $currentSuperadmin = $superadminCollection->findOne([]);
}


/* ============================================================
   5. CURRENT SUPERADMIN INFORMATION
============================================================ */

$superadminName = $currentSuperadmin
    ? getDisplayName($currentSuperadmin)
    : 'Superadmin';

$superadminUsername = $currentSuperadmin
    ? getUsername($currentSuperadmin)
    : 'superadmin';

$superadminEmail = $currentSuperadmin
    ? getEmail($currentSuperadmin)
    : '';

$superadminId = '';

if ($currentSuperadmin && isset($currentSuperadmin['_id'])) {
    $superadminId = mongoIdToString(
        $currentSuperadmin['_id']
    );
}


/* ============================================================
   6. POST ACTIONS
============================================================ */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = $_POST['action'] ?? '';


    /* ========================================================
       ADD USER
    ======================================================== */

    if ($action === 'add_user') {

        $role = strtolower(trim($_POST['role'] ?? ''));

        $firstName = trim($_POST['first_name'] ?? '');
        $lastName  = trim($_POST['last_name'] ?? '');
        $emailValue = $_POST['email'] ?? '';
        $phoneValue = $_POST['phone'] ?? '';
        if (!is_string($emailValue) || !is_string($phoneValue)) {
            redirectMessage('error', 'Enter a valid email address and contact number.');
        }
        $email = strtolower(trim($emailValue));
        $phone = trim($phoneValue);
        $department = strtoupper(trim($_POST['department'] ?? ''));
        $sectionValue = $_POST['section'] ?? '';
        $programValue = $_POST['program'] ?? '';
        if (!is_string($sectionValue) || !is_string($programValue)) {
            redirectMessage('error', 'Select a valid program and section for the adviser.');
        }
        $section = trim($sectionValue);
        $program = trim($programValue);


        /* ----------------------------------------------------
           Validate
        ---------------------------------------------------- */

        if (
            $firstName === '' ||
            $lastName === '' ||
            $email === ''
        ) {
            redirectMessage(
                'error',
                'Please complete all required fields, including email.'
            );
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            redirectMessage('error', 'Enter a valid email address.');
        }

        if ($phone !== '' && !preg_match('/^[0-9]{11}$/D', $phone)) {
            redirectMessage('error', 'Contact number must contain exactly 11 digits.');
        }


        if (!in_array(
            $role,
            ['adviser', 'admin'],
            true
        )) {
            redirectMessage(
                'error',
                'Invalid user role.'
            );
        }


        if (
            $role === 'adviser' &&
            !in_array($department, $departmentScopedAdminDepartments, true)
        ) {
            redirectMessage(
                'error',
                'Select a valid department for the adviser.'
            );
        }
        if (
            $role === 'adviser' &&
            (
                $section === '' ||
                strlen($section) > 50 ||
                preg_match('/[\x00-\x1F\x7F]/', $section)
            )
        ) {
            redirectMessage('error', 'Enter a valid adviser section (up to 50 characters).');
        }
        if (
            $role === 'adviser' &&
            (
                $program === '' ||
                strlen($program) > 120 ||
                !in_array(
                    $program,
                    registrationProgramOptions(
                        $studentsCollection,
                        $programCatalogCollection,
                        $department
                    ),
                    true
                )
            )
        ) {
            redirectMessage('error', "Select a valid program for the adviser's department.");
        }
        if (
            $role === 'admin' &&
            $department !== '' &&
            !in_array($department, $departmentScopedAdminDepartments, true)
        ) {
            redirectMessage(
                'error',
                'Select a valid department for the SIPP Coordinator account.'
            );
        }


        /* ----------------------------------------------------
           Select collection
        ---------------------------------------------------- */

        if ($role === 'adviser') {
            $collection = $advisersCollection;
        } else {
            $collection = $adminsCollection;
        }

        $usernameSource = $email !== ''
            ? (string)strstr($email, '@', true)
            : strtolower($firstName . '.' . $lastName);
        $usernameBase = strtolower(trim((string)preg_replace(
            '/[^a-zA-Z0-9._-]+/',
            '',
            $usernameSource
        ), '._-'));
        if ($usernameBase === '') {
            $usernameBase = 'user';
        }

        /* ----------------------------------------------------
           Generate a unique internal username
        ---------------------------------------------------- */

        $username = $usernameBase;
        $usernameSuffix = 1;
        while ($collection->findOne([
            '$or' => [
                ['username' => $username],
                ['user_name' => $username]
            ]
        ]) !== null) {
            $usernameSuffix++;
            $username = $usernameBase . $usernameSuffix;
        }


        /* ----------------------------------------------------
           Check duplicate email
        ---------------------------------------------------- */

        $emailPattern = new MongoDB\BSON\Regex(
            '^' . preg_quote($email, '/') . '$',
            'i'
        );
        foreach ([$advisersCollection, $adminsCollection] as $accountCollection) {
            $existingEmail = $accountCollection->findOne([
                '$or' => [
                    ['email' => $emailPattern],
                    ['email_address' => $emailPattern]
                ]
            ]);

            if ($existingEmail !== null) {
                redirectMessage('error', 'That email address already exists.');
            }
        }


        /* ----------------------------------------------------
           Create user
        ---------------------------------------------------- */

        try {
            $temporaryPasswordSuffix = '';
            for ($digitIndex = 0; $digitIndex < 11; $digitIndex++) {
                $temporaryPasswordSuffix .= (string)random_int(0, 9);
            }
            $temporaryPassword = 'CDST-' . $temporaryPasswordSuffix;
            $hashedPassword = password_hash($temporaryPassword, PASSWORD_DEFAULT);
            if (!is_string($hashedPassword)) {
                throw new RuntimeException('Unable to secure the temporary password.');
            }

            $accountCreatedAt = new MongoDB\BSON\UTCDateTime();
            $newUser = [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'username' => $username,
                'email' => $email,
                'contact_number' => $phone,
                'password' => $hashedPassword,
                'password_updated_at' => $accountCreatedAt,
                'password_change_required' => true,
                'role' => $role,
                'status' => 'Active',
                'mfa_enabled' => false,
                'created_at' => $accountCreatedAt
            ];
            if ($role === 'adviser' || ($role === 'admin' && $department !== '')) {
                $newUser['department'] = $department;
            }
            if ($role === 'adviser') {
                $newUser['section'] = $section;
                $newUser['program'] = $program;
            }

            $insertResult = $collection->insertOne($newUser);
            try {
                require_once __DIR__ . '/gmail_otp.php';
                sendGmailTemporaryPassword(
                    $email,
                    $temporaryPassword,
                    $role === 'admin' ? 'SIPP Coordinator' : 'Adviser'
                );
            } catch (Throwable $mailError) {
                error_log('Temporary password email failed: ' . $mailError->getMessage());
                try {
                    $cleanupResult = $collection->deleteOne([
                        '_id' => $insertResult->getInsertedId()
                    ]);
                    if ($cleanupResult->getDeletedCount() !== 1) {
                        throw new RuntimeException('The newly created account could not be removed after email delivery failed.');
                    }
                } catch (Throwable $cleanupError) {
                    error_log('Unable to remove account after temporary password email failed: ' . $cleanupError->getMessage());
                    redirectMessage(
                        'error',
                        'The account was created, but its temporary password email failed and automatic cleanup could not be confirmed. Contact support before retrying.'
                    );
                }

                redirectMessage(
                    'error',
                    str_contains($mailError->getMessage(), 'invalid_grant')
                        ? 'Google rejected the Gmail refresh token (invalid_grant). The new account was removed. Reauthorize Gmail with the same OAuth client, then replace GMAIL_REFRESH_TOKEN in monngodb/.env. If the OAuth consent screen is in Testing, refresh tokens may expire after 7 days.'
                        : 'The temporary password email could not be sent, so the new account was removed. Check the server log for the Gmail API error and try again.'
                );
            }

            redirectMessage(
                'success',
                'User created and temporary password sent. They must change it at first sign-in.'
            );

        } catch (Throwable $e) {
            error_log('Unable to add user: ' . $e->getMessage());
            redirectMessage(
                'error',
                'Unable to add user.'
            );
        }
    }


    /* ========================================================
       EDIT USER
    ======================================================== */

    if ($action === 'edit_user') {

        $userId = trim($_POST['user_id'] ?? '');
        $role   = strtolower(trim($_POST['role'] ?? ''));

        $firstName = trim($_POST['first_name'] ?? '');
        $lastName  = trim($_POST['last_name'] ?? '');
        $username  = trim($_POST['username'] ?? '');
        $email     = trim($_POST['email'] ?? '');
        $phone     = trim($_POST['phone'] ?? '');
        $department = strtoupper(trim($_POST['department'] ?? ''));
        $programValue = $_POST['program'] ?? '';
        if (!is_string($programValue)) {
            redirectMessage('error', 'Select a valid program for the adviser.');
        }
        $program = trim($programValue);


        if (
            $userId === '' ||
            $firstName === '' ||
            $lastName === '' ||
            $username === ''
        ) {
            redirectMessage(
                'error',
                'Please complete all required fields.'
            );
        }


        if (!in_array(
            $role,
            ['student', 'adviser', 'admin'],
            true
        )) {
            redirectMessage(
                'error',
                'Invalid user role.'
            );
        }

        if ($role === 'adviser' && !in_array($department, $adviserDepartments, true)) {
            redirectMessage(
                'error',
                'Select a valid department for the adviser.'
            );
        }
        if (
            $role === 'adviser' &&
            (
                $program === '' ||
                strlen($program) > 120 ||
                !in_array(
                    $program,
                    registrationProgramOptions(
                        $studentsCollection,
                        $programCatalogCollection,
                        $department
                    ),
                    true
                )
            )
        ) {
            redirectMessage('error', "Select a valid program for the adviser's department.");
        }
        if (
            $role === 'admin' &&
            $department !== '' &&
            !in_array($department, $departmentScopedAdminDepartments, true)
        ) {
            redirectMessage(
                'error',
                'Select a valid department for the SIPP Coordinator account.'
            );
        }


        /* ----------------------------------------------------
           Select collection
        ---------------------------------------------------- */

        if ($role === 'student') {
            $collection = $studentsCollection;
        } elseif ($role === 'adviser') {
            $collection = $advisersCollection;
        } else {
            $collection = $adminsCollection;
        }


        $objectId = null;

        try {

            $objectId = new MongoDB\BSON\ObjectId($userId);

        } catch (Throwable $e) {

            redirectMessage(
                'error',
                'Invalid user ID.'
            );
        }


        /* ----------------------------------------------------
           Check duplicate username
        ---------------------------------------------------- */

        $duplicateQueries = [
            ['username' => $username],
            ['user_name' => $username]
        ];

        if ($role === 'student') {

            $duplicateQueries[] = [
                'student_id' => $username
            ];
        }


        $duplicate = $collection->findOne([
            '$and' => [
                [
                    '_id' => [
                        '$ne' => $objectId
                    ]
                ],
                [
                    '$or' => $duplicateQueries
                ]
            ]
        ]);


        if ($duplicate) {

            redirectMessage(
                'error',
                'That username or ID is already being used.'
            );
        }


        /* ----------------------------------------------------
           Update
        ---------------------------------------------------- */

        $updateData = [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'username' => $username,
            'email' => $email,
            'contact_number' => $phone,
            'updated_at' => new MongoDB\BSON\UTCDateTime()
        ];


        if ($role === 'student') {
            $updateData['student_id'] = $username;
        } elseif ($role === 'adviser') {
            $updateData['department'] = $department;
            $updateData['program'] = $program;
            $currentAdviser = $collection->findOne(['_id' => $objectId]);
            if ($currentAdviser === null) {
                redirectMessage('error', 'User was not found.');
            }

            $sections = [];
            foreach (adviserAssignedProgramSections((array)$currentAdviser) as $assignment) {
                $section = trim((string)($assignment['section'] ?? ''));
                if ($section !== '') {
                    $sections[adviserNormalizeAssignmentValue($section)] = $section;
                }
            }
            $updateData['assigned_program_sections'] = [];
            foreach ($sections as $section) {
                $updateData['assigned_program_sections'][] = [
                    'program' => $program,
                    'section' => $section
                ];
            }
        } else {
            $updateData['role'] = 'admin';
            if ($department !== '') {
                $updateData['department'] = $department;
            }
        }


        try {

            $updateOperation = ['$set' => $updateData];
            if ($role === 'admin' && $department === '') {
                $updateOperation['$unset'] = ['department' => '', 'dept' => ''];
            }
            $result = $collection->updateOne(
                ['_id' => $objectId],
                $updateOperation
            );


            if ($result->getMatchedCount() === 0) {

                redirectMessage(
                    'error',
                    'User was not found.'
                );
            }


            redirectMessage(
                'success',
                'User information updated successfully.'
            );

        } catch (Throwable $e) {

            redirectMessage(
                'error',
                'Unable to update user.'
            );
        }
    }


    /* ========================================================
       RESET PASSWORD
    ======================================================== */

    if ($action === 'reset_password') {

        $userId = trim($_POST['user_id'] ?? '');
        $role   = strtolower(trim($_POST['role'] ?? ''));

        $newPassword = $_POST['new_password'] ?? '';


        if (
            $userId === '' ||
            $newPassword === ''
        ) {
            redirectMessage(
                'error',
                'Please enter a new password.'
            );
        }


        if (strlen($newPassword) < 6) {

            redirectMessage(
                'error',
                'Password must contain at least 6 characters.'
            );
        }


        if ($role === 'student') {
            $collection = $studentsCollection;
        } elseif ($role === 'adviser') {
            $collection = $advisersCollection;
        } elseif ($role === 'admin') {
            $collection = $adminsCollection;
        } else {
            redirectMessage(
                'error',
                'Invalid role.'
            );
        }


        try {

            $objectId = new MongoDB\BSON\ObjectId($userId);

        } catch (Throwable $e) {

            redirectMessage(
                'error',
                'Invalid user ID.'
            );
        }


        $hashedPassword = password_hash(
            $newPassword,
            PASSWORD_DEFAULT
        );


        try {

            $passwordUpdatedAt = new MongoDB\BSON\UTCDateTime();
            $passwordFields = [
                'password' => $hashedPassword,
                'updated_at' => $passwordUpdatedAt
            ];
            if (in_array($role, ['student', 'adviser', 'admin'], true)) {
                $passwordFields['password_updated_at'] = $passwordUpdatedAt;
            }

            $collection->updateOne(
                ['_id' => $objectId],
                [
                    '$set' => $passwordFields
                ]
            );


            redirectMessage(
                'success',
                'Password reset successfully.'
            );

        } catch (Throwable $e) {

            redirectMessage(
                'error',
                'Unable to reset password.'
            );
        }
    }

    if (in_array($action, ['revoke_user', 'restore_user'], true)) {
        $postedToken = is_string($_POST['csrf_token'] ?? null)
            ? $_POST['csrf_token']
            : '';
        if (
            $postedToken === '' ||
            !hash_equals((string)$_SESSION['superadmin_user_management_csrf'], $postedToken)
        ) {
            redirectMessage('error', 'Your session expired. Refresh the page and try again.');
        }

        $userId = trim(is_string($_POST['user_id'] ?? null) ? $_POST['user_id'] : '');
        $role = strtolower(trim(is_string($_POST['role'] ?? null) ? $_POST['role'] : ''));
        if (!in_array($role, ['admin', 'adviser'], true)) {
            redirectMessage('error', 'Only admin and adviser access can be revoked here.');
        }
        if (!preg_match('/^[a-f0-9]{24}$/i', $userId)) {
            redirectMessage('error', 'Invalid user ID.');
        }

        try {
            $objectId = new MongoDB\BSON\ObjectId($userId);
            $configuredCollection = $role === 'adviser'
                ? $advisersCollection
                : $adminsCollection;
            $collectionNames = array_values(array_unique(array_merge(
                [$configuredCollection->getCollectionName()],
                $role === 'adviser' ? ['advisers', 'adviser'] : ['admins', 'admin']
            )));
            $collection = null;
            foreach ($collectionNames as $collectionName) {
                $candidateCollection = $conn->selectCollection($collectionName);
                if ($candidateCollection->findOne(['_id' => $objectId], ['projection' => ['_id' => 1]]) !== null) {
                    $collection = $candidateCollection;
                    break;
                }
            }
            if ($collection === null) {
                redirectMessage('error', 'User was not found.');
            }

            $now = new MongoDB\BSON\UTCDateTime();
            $isRevoking = $action === 'revoke_user';
            $newStatus = $isRevoking ? 'Inactive' : 'Active';
            $update = [
                '$set' => [
                    'status' => $newStatus,
                    'account_status' => $newStatus,
                    'updated_at' => $now
                ]
            ];
            if ($isRevoking) {
                $superadminSession = $_SESSION['superadmin'];
                $revokedBy = is_array($superadminSession)
                    ? (string)($superadminSession['username'] ?? $superadminSession['user_name'] ?? 'superadmin')
                    : (string)$superadminSession;
                $update['$set']['revoked_at'] = $now;
                $update['$set']['revoked_by'] = $revokedBy;
            } else {
                $update['$unset'] = [
                    'revoked_at' => '',
                    'revoked_by' => ''
                ];
            }

            $result = $collection->updateOne(['_id' => $objectId], $update);
            if ($result->getMatchedCount() !== 1) {
                redirectMessage('error', 'User was not found or has already changed.');
            }

            redirectMessage(
                'success',
                $isRevoking
                    ? 'Access revoked. This account is now inactive.'
                    : 'Access restored. This account is now active.'
            );
        } catch (Throwable $e) {
            error_log('Superadmin account access update failed: ' . $e->getMessage());
            redirectMessage('error', 'Unable to update account access. Please try again.');
        }
    }


    /* ========================================================
       TOGGLE USER STATUS
    ======================================================== */

    if ($action === 'toggle_status') {

        $userId = trim($_POST['user_id'] ?? '');
        $role   = strtolower(trim($_POST['role'] ?? ''));

        $newStatus = trim($_POST['status'] ?? '');


        if (!in_array(
            $role,
            ['student', 'adviser', 'admin'],
            true
        )) {
            redirectMessage(
                'error',
                'Invalid role.'
            );
        }


        if (!in_array(
            strtolower($newStatus),
            ['active', 'inactive'],
            true
        )) {
            redirectMessage(
                'error',
                'Invalid status.'
            );
        }


        if ($role === 'student') {
            $collection = $studentsCollection;
        } elseif ($role === 'adviser') {
            $collection = $advisersCollection;
        } else {
            $collection = $adminsCollection;
        }


        try {

            $objectId = new MongoDB\BSON\ObjectId($userId);

        } catch (Throwable $e) {

            redirectMessage(
                'error',
                'Invalid user ID.'
            );
        }


        $status = ucfirst(
            strtolower($newStatus)
        );


        try {

            $collection->updateOne(
                ['_id' => $objectId],
                [
                    '$set' => [
                        'status' => $status,
                        'updated_at' => new MongoDB\BSON\UTCDateTime()
                    ]
                ]
            );


            redirectMessage(
                'success',
                "User account set to {$status}."
            );

        } catch (Throwable $e) {

            redirectMessage(
                'error',
                'Unable to change account status.'
            );
        }
    }


    /* ========================================================
       DELETE USER
    ======================================================== */

    if ($action === 'delete_user') {

        $userId = trim($_POST['user_id'] ?? '');
        $role   = strtolower(trim($_POST['role'] ?? ''));


        /* ----------------------------------------------------
           Never allow superadmin deletion.
        ---------------------------------------------------- */

        if ($role === 'superadmin') {

            redirectMessage(
                'error',
                'Superadmin accounts cannot be deleted here.'
            );
        }


        if (!in_array(
            $role,
            ['student', 'adviser', 'admin'],
            true
        )) {
            redirectMessage(
                'error',
                'Invalid role.'
            );
        }


        if ($role === 'student') {
            $collection = $studentsCollection;
        } elseif ($role === 'adviser') {
            $collection = $advisersCollection;
        } else {
            $collection = $adminsCollection;
        }


        try {

            $objectId = new MongoDB\BSON\ObjectId($userId);

        } catch (Throwable $e) {

            redirectMessage(
                'error',
                'Invalid user ID.'
            );
        }


        try {

            $result = $collection->deleteOne([
                '_id' => $objectId
            ]);


            if ($result->getDeletedCount() === 0) {

                redirectMessage(
                    'error',
                    'User was not found.'
                );
            }


            redirectMessage(
                'success',
                'User deleted successfully.'
            );

        } catch (Throwable $e) {

            redirectMessage(
                'error',
                'Unable to delete user.'
            );
        }
    }
}


/* ============================================================
   7. LOAD USERS
============================================================ */

$users = [];


/* ------------------------------------------------------------
   Students
------------------------------------------------------------ */

$studentCursor = $studentsCollection->find(
    [],
    [
        'sort' => [
            '_id' => -1
        ]
    ]
);


foreach ($studentCursor as $student) {

    $users[] = [
        'id' => mongoIdToString($student['_id']),
        'name' => getDisplayName($student),
        'username' => getUsername($student),
        'email' => getEmail($student),
        'phone' => getPhone($student),
        'role' => 'student',
        'status' => getStatus($student),
        'mfa' => (bool)getValue(
            $student,
            ['mfa_enabled'],
            false
        )
    ];
}


/* ------------------------------------------------------------
   Advisers
------------------------------------------------------------ */

foreach (loadAccountsFromCollections($advisersCollection, ['advisers', 'adviser'], 'adviser') as $account) {
    $adviser = $account['record'];
    $assignedProgramNames = [];
    foreach (adviserAssignedProgramSections((array)$adviser) as $assignment) {
        $assignedProgramNames[adviserNormalizeAssignmentValue($assignment['program'])] = $assignment['program'];
    }
    $program = trim((string)getValue($adviser, ['program', 'academic_program', 'program_name', 'course'], ''));
    if ($program === '' && $assignedProgramNames !== []) {
        $program = reset($assignedProgramNames);
    }

    $users[] = [
        'id' => $account['id'],
        'name' => getDisplayName($adviser),
        'username' => getUsername($adviser),
        'email' => getEmail($adviser),
        'phone' => getPhone($adviser),
        'department' => getValue($adviser, ['department'], ''),
        'section' => getValue($adviser, ['section', 'section_name', 'adviser_section'], ''),
        'program' => $program,
        'program_label' => $assignedProgramNames !== []
            ? implode(', ', array_values($assignedProgramNames))
            : $program,
        'role' => 'adviser',
        'status' => getStatus($adviser),
        'mfa' => (bool)getValue(
            $adviser,
            ['mfa_enabled'],
            false
        )
    ];
}


/* ------------------------------------------------------------
   Admins
------------------------------------------------------------ */

foreach (loadAccountsFromCollections($adminsCollection, ['admins', 'admin'], 'admin') as $account) {
    $admin = $account['record'];

    $users[] = [
        'id' => $account['id'],
        'name' => getDisplayName($admin),
        'username' => getUsername($admin),
        'email' => getEmail($admin),
        'phone' => getPhone($admin),
        'department' => getAdminDepartment($admin),
        'role' => $account['role'],
        'status' => getStatus($admin),
        'mfa' => (bool)getValue(
            $admin,
            ['mfa_enabled'],
            false
        )
    ];
}


/* ============================================================
   8. STATISTICS
============================================================ */

$totalAdvisers = 0;
$totalAdmins = 0;
$totalActive = 0;
$totalInactive = 0;


foreach ($users as $user) {

    switch ($user['role']) {

        case 'adviser':
            $totalAdvisers++;
            break;

        case 'admin':
            $totalAdmins++;
            break;

    }


    if (
        strtolower($user['status']) === 'active'
    ) {
        $totalActive++;
    } else {
        $totalInactive++;
    }
}

$adviserProgramOptionsByDepartment = [];
foreach ($departmentScopedAdminDepartments as $departmentOption) {
    $adviserProgramOptionsByDepartment[$departmentOption] = registrationProgramOptions(
        $studentsCollection,
        $programCatalogCollection,
        $departmentOption
    );
}
$adviserProgramOptionsJson = json_encode(
    $adviserProgramOptionsByDepartment,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
);
if (!is_string($adviserProgramOptionsJson)) {
    throw new RuntimeException('Unable to encode Adviser program options.');
}


/* ============================================================
   9. URL MESSAGES
============================================================ */

$successMessage = $_GET['success'] ?? '';
$errorMessage   = $_GET['error'] ?? '';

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
        OJTRACK | Superadmin User Management
    </title>


    <!-- =====================================================
         FONT AWESOME
    ====================================================== -->

    <link
        rel="stylesheet"
        href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"
    >


    <style>

        /* =====================================================
           GLOBAL
        ====================================================== */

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
                #f3f7f3;

            color:
                #202820;

            min-height: 100vh;
        }


        button,
        input,
        select {

            font-family: inherit;
        }


        /* =====================================================
           SIDEBAR
        ====================================================== */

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
                    #0d3d0d 100%
                );

            color: white;

            padding: 25px 15px;

            z-index: 1000;

            box-shadow:
                5px 0 20px rgba(
                    0,
                    0,
                    0,
                    0.10
                );
        }


        .brand {

            display: flex;

            align-items: center;

            gap: 12px;

            padding:
                5px 12px 30px;
        }


        .brand-icon {

            width: 45px;
            height: 45px;

            display: flex;

            align-items: center;
            justify-content: center;

            background:
                rgba(
                    255,
                    255,
                    255,
                    0.15
                );

            border-radius: 12px;

            font-size: 21px;
        }


        .brand-text h2 {

            font-size: 18px;

            letter-spacing: 0.5px;
        }


        .brand-text span {

            display: block;

            margin-top: 3px;

            font-size: 11px;

            opacity: 0.7;

            text-transform: uppercase;
        }


        .nav-title {

            padding:
                10px 13px;

            font-size: 10px;

            font-weight: bold;

            letter-spacing: 1px;

            opacity: 0.55;
        }


        .nav-link {

            display: flex;

            align-items: center;

            gap: 13px;

            color: white;

            text-decoration: none;

            padding:
                13px 14px;

            border-radius: 10px;

            margin-bottom: 5px;

            font-size: 14px;

            transition: 0.2s;
        }


        .nav-link i {

            width: 20px;

            text-align: center;
        }


        .nav-link:hover,
        .nav-link.active {

            background:
                rgba(
                    255,
                    255,
                    255,
                    0.14
                );
        }


        /* =====================================================
           MAIN CONTENT
        ====================================================== */

        .main {

            margin-left: 250px;

            min-height: 100vh;

            padding: 30px;
        }


        /* =====================================================
           TOPBAR
        ====================================================== */

        .topbar {

            display: flex;

            justify-content: space-between;

            align-items: center;

            margin-bottom: 25px;
        }

        .page-title {

            position: relative;

            display: flex;

            align-items: center;

            gap: 16px;

            flex: 1;

            min-width: 0;

            overflow: hidden;

            padding: 20px 24px;

            border: 1px solid #dfeadf;

            border-left: 5px solid #1f7a1f;

            border-radius: 18px;

            background:
                linear-gradient(120deg, #ffffff 0%, #f5fbf5 100%);

            box-shadow:
                0 6px 20px rgba(20, 82, 20, 0.08);

            transition:
                transform 0.22s ease,
                box-shadow 0.22s ease,
                border-color 0.22s ease;
        }

        .page-title:hover {

            transform: translateY(-2px);

            border-color: #9ac99a;

            box-shadow:
                0 11px 26px rgba(20, 82, 20, 0.13);
        }

        .page-title-icon {

            position: relative;

            z-index: 1;

            width: 52px;
            height: 52px;

            flex: 0 0 52px;

            display: flex;

            align-items: center;
            justify-content: center;

            border: 1px solid #cfe5cf;

            border-radius: 16px;

            color: #ffffff;

            background:
                linear-gradient(145deg, #145214, #38a438);

            box-shadow:
                0 6px 14px rgba(20, 82, 20, 0.18);

            transition:
                transform 0.22s ease,
                box-shadow 0.22s ease;
        }

        .page-title-icon i {

            font-size: 21px;
        }

        .page-title:hover .page-title-icon {

            transform:
                translateY(-2px)
                rotate(-5deg);

            box-shadow:
                0 9px 18px rgba(20, 82, 20, 0.24);
        }

        .page-title-copy {

            position: relative;

            z-index: 1;

            min-width: 0;
        }

        .page-title h1 {

            font-size: 27px;

            color:
                #145214;

            margin-bottom: 5px;
        }


        .page-title p {

            color:
                #728072;

            font-size: 13px;
        }


        /* =====================================================
           ALERT
        ====================================================== */

        .alert {

            padding:
                13px 17px;

            border-radius: 10px;

            margin-bottom: 20px;

            font-size: 13px;

            display: flex;

            align-items: center;

            gap: 10px;
        }


        .alert.success {

            background:
                #e8f7e8;

            color:
                #176117;

            border:
                1px solid #c8e8c8;
        }


        .alert.error {

            background:
                #fff0f0;

            color:
                #a51f1f;

            border:
                1px solid #f2cccc;
        }


        /* =====================================================
           STATISTICS
        ====================================================== */

        .stats-grid {

            display: grid;

            grid-template-columns:
                repeat(3, minmax(0, 1fr));

            gap: 16px;

            margin-bottom: 25px;
        }


        .stat-card {

            display: block;
            width: 100%;
            min-height: 132px;
            text-align: left;
            font: inherit;
            appearance: none;
            cursor: pointer;
            transition:
                transform 0.18s ease,
                box-shadow 0.18s ease,
                border-color 0.18s ease,
                background-color 0.18s ease;

            background: white;

            border-radius: 16px;

            padding: 20px;

            box-shadow:
                0 5px 20px rgba(
                    0,
                    0,
                    0,
                    0.06
                );

            border:
                1px solid #e9eee9;
        }

        .stat-card:hover,
        .stat-card:focus-visible {
            transform: translateY(-2px);
            border-color: #8dbc8d;
            box-shadow: 0 8px 22px rgba(20, 82, 20, 0.12);
            outline: none;
        }

        .stat-card.is-selected {
            background: #f2f8f2;
            border-color: #4c9c4c;
            box-shadow: 0 0 0 2px rgba(76, 156, 76, 0.15);
        }


        .stat-top {

            display: flex;

            justify-content: space-between;

            align-items: center;

            margin-bottom: 15px;
        }


        .stat-icon {

            width: 42px;
            height: 42px;

            border-radius: 11px;

            display: flex;

            align-items: center;
            justify-content: center;

            background:
                #e8f4e8;

            color:
                #145214;
        }


        .stat-label {

            font-size: 12px;

            color:
                #778177;
        }


        .stat-value {

            font-size: 25px;

            font-weight: 700;

            color:
                #193b19;
        }


        /* =====================================================
           USER PANEL
        ====================================================== */

        .content-card {

            background: white;

            border-radius: 18px;

            padding: 23px;

            box-shadow:
                0 5px 25px rgba(
                    0,
                    0,
                    0,
                    0.06
                );

            border:
                1px solid #e7ece7;
        }


        .panel-header {

            display: flex;

            justify-content: space-between;

            align-items: center;

            gap: 15px;

            margin-bottom: 20px;
        }


        .panel-header h2 {

            font-size: 19px;

            color:
                #173d17;
        }


        .panel-header p {

            color:
                #7b867b;

            font-size: 12px;

            margin-top: 4px;
        }


        .add-btn {

            border: none;

            background:
                linear-gradient(
                    135deg,
                    #145214,
                    #1f7a1f
                );

            color: white;

            padding:
                11px 17px;

            border-radius: 10px;

            cursor: pointer;

            font-weight: 600;

            font-size: 13px;

            display: flex;

            align-items: center;

            gap: 8px;

            transition: 0.2s;
        }


        .add-btn:hover {

            transform:
                translateY(-1px);

            box-shadow:
                0 6px 15px rgba(
                    20,
                    82,
                    20,
                    0.20
                );
        }


        /* =====================================================
           FILTER BAR
        ====================================================== */

        .filter-bar {

            display: grid;

            grid-template-columns:
                minmax(220px, 1fr) auto;

            gap: 12px;

            margin-bottom: 20px;
            align-items: center;
        }

        .system-user-actions {
            display: flex;
            align-items: center;
            gap: 10px;
            color: #536053;
            font-size: 12px;
            font-weight: 700;
        }

        .system-user-toolbar-actions {
            display: flex;
            justify-content: flex-end;
        }


        .search-box {

            position: relative;
        }


        .search-box i {

            position: absolute;

            left: 14px;

            top: 50%;

            transform:
                translateY(-50%);

            color:
                #8b968b;
        }


        .search-box input,
        .filter-bar select {

            width: 100%;

            border:
                1px solid #dce4dc;

            border-radius: 10px;

            padding:
                12px 14px 12px 40px;

            outline: none;

            font-size: 13px;

            background: #fbfdfb;
        }


        .filter-bar select {

            padding-left: 14px;
        }


        .search-box input:focus,
        .filter-bar select:focus {

            border-color:
                #4c9c4c;

            box-shadow:
                0 0 0 3px
                rgba(
                    76,
                    156,
                    76,
                    0.10
                );
        }


        /* =====================================================
           TABLE
        ====================================================== */

        .table-wrapper {

            overflow-x: auto;
        }

        .system-user-section {
            margin-top: 22px;
        }

        .system-user-section h3 {
            margin: 0 0 10px;
            color: #173d17;
            font-size: 16px;
        }

        .system-user-table-wrap {
            overflow-x: auto;
        }

        .system-user-table {
            width: 100%;
            min-width: 680px;
            border-collapse: collapse;
            table-layout: auto;
        }

        .system-user-table th,
        .system-user-table td {
            padding: 13px 14px;
            border-bottom: 1px solid #edf1ed;
            text-align: left;
            vertical-align: middle;
            overflow-wrap: anywhere;
        }

        .system-user-table th {
            color: #647064;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: .4px;
            background: #f8fbf8;
        }

        .system-user-table td:last-child,
        .system-user-table th:last-child {
            width: 180px;
        }

        .system-user-table .user-row {
            cursor: default;
        }

        .system-user-table .user-row:focus-visible {
            outline: 2px solid #4c9c4c;
            outline-offset: -2px;
        }

        .role-empty-row td {
            color: #849084;
            text-align: center;
        }


        table {

            width: 100%;

            border-collapse:
                collapse;

            min-width: 850px;
        }


        thead th {

            text-align: left;

            padding:
                13px 12px;

            background:
                #f4f8f4;

            color:
                #647064;

            font-size: 11px;

            text-transform:
                uppercase;

            letter-spacing:
                0.4px;

            border-bottom:
                1px solid #e1e8e1;
        }


        tbody td {

            padding:
                14px 12px;

            border-bottom:
                1px solid #edf1ed;

            font-size: 13px;

            vertical-align: middle;
        }


        tbody tr:hover {

            background:
                #fafcfa;
        }

        tbody tr td {

            transition:
                background-color .22s ease,
                border-color .22s ease,
                box-shadow .22s ease;
        }


        .user-cell {

            display: flex;

            align-items: center;

            gap: 11px;
        }


        .user-avatar {

            width: 38px;
            height: 38px;

            min-width: 38px;

            border-radius: 50%;

            background:
                #e4f2e4;

            color:
                #145214;

            display: flex;

            align-items: center;
            justify-content: center;

            font-weight: bold;

            font-size: 13px;
        }


        .user-name {

            font-weight: 600;

            color:
                #263426;
        }


        .user-email {

            font-size: 11px;

            color:
                #859085;

            margin-top: 3px;
        }


        /* =====================================================
           BADGES
        ====================================================== */

        .badge {

            display: inline-flex;

            align-items: center;

            gap: 5px;

            padding:
                6px 9px;

            border-radius: 20px;

            font-size: 10px;

            font-weight: 700;

            text-transform:
                uppercase;
        }


        .badge.student {

            background:
                #e9f3ff;

            color:
                #24629c;
        }


        .badge.adviser {

            background:
                #fff3dd;

            color:
                #996516;
        }


        .badge.admin {

            background:
                #f0e7ff;

            color:
                #7040a8;
        }


        .badge.active {

            background:
                #e5f6e5;

            color:
                #217021;
        }


        .badge.inactive {

            background:
                #ffe8e8;

            color:
                #a52a2a;
        }

        .badge.status-neutral {

            background:
                #eef1ee;

            color:
                #657065;
        }


        /* =====================================================
           ACTION BUTTONS
        ====================================================== */

        .actions {

            display: flex;

            gap: 6px;
        }

        .actions-heading {

            display: flex;
            align-items: center;
            gap: 8px;
        }

        .actions-menu {

            position: relative;
            display: inline-flex;
        }

        .actions-menu-toggle {

            width: 30px;
            height: 30px;
            border: 0;
            border-radius: 8px;
            background: #eaf3ea;
            color: #145214;
            cursor: pointer;
        }

        .actions-menu-toggle:hover,
        .actions-menu-toggle[aria-expanded="true"] {

            background: #d7ecd8;
        }

        .actions-menu-popover {

            position: absolute;
            z-index: 20;
            top: calc(100% + 7px);
            right: 0;
            display: none;
            min-width: 150px;
            padding: 6px;
            border: 1px solid #e1e8e1;
            border-radius: 10px;
            background: #fff;
            box-shadow: 0 12px 28px rgba(20, 82, 20, .16);
        }

        .actions-menu.open .actions-menu-popover {

            display: grid;
            gap: 4px;
        }

        .actions-menu-popover button {

            display: flex;
            align-items: center;
            gap: 9px;
            padding: 9px 10px;
            border: 0;
            border-radius: 7px;
            background: transparent;
            color: #263426;
            text-align: left;
            cursor: pointer;
        }

        .actions-menu-popover button:hover {

            background: #eef7ef;
            color: #145214;
        }

        .actions-menu-popover button.action-menu-danger {

            color: #b42318;
        }

        .actions-menu-popover button.action-menu-danger:hover {

            background: #fff0f0;
            color: #8f1d14;
        }

        .action-mode-hint {

            display: none;
            margin-top: 5px;
            font-size: 10px;
            font-weight: 600;
        }

        .table-wrapper.action-mode-edit .action-mode-hint {

            display: block;
            color: #267326;
        }

        .table-wrapper.action-mode-delete .action-mode-hint {

            display: block;
            color: #b42318;
        }

        .table-wrapper.action-mode-revoke .action-mode-hint {

            display: block;
            color: #b42318;
        }

        .table-wrapper.action-mode-restore .action-mode-hint {

            display: block;
            color: #267326;
        }

        .table-wrapper.action-mode-edit .user-row:not(.editing-row),
        .table-wrapper.action-mode-delete .user-row:not(.deleting-row),
        .table-wrapper.action-mode-revoke .user-row:not(.revoking-row),
        .table-wrapper.action-mode-restore .user-row:not(.restoring-row) {

            cursor: pointer;
        }

        .table-wrapper.action-mode-edit .user-row:not(.editing-row):hover td {

            background: #f0f9f1;
        }

        .table-wrapper.action-mode-delete .user-row:not(.deleting-row):hover td {

            background: #fff6f6;
        }

        .table-wrapper.action-mode-revoke .user-row:not(.revoking-row):hover td {

            background: #fff6f6;
        }

        .table-wrapper.action-mode-restore .user-row:not(.restoring-row):hover td {

            background: #f0f9f1;
        }

        .row-action-placeholder {

            color: #879287;
            font-size: 11px;
        }

        .user-row.editing-row td {

            background: linear-gradient(90deg, #e7f7e9, #f3fbf4) !important;
            border-top: 1px solid #74bd7a;
            border-bottom: 1px solid #74bd7a;
            box-shadow: 0 3px 12px rgba(31, 122, 31, .08);
        }

        .user-row.editing-row td:first-child {

            border-left: 3px solid #39a64a;
        }

        .user-row.editing-row td:last-child {

            border-right: 1px solid #74bd7a;
        }

        .user-row.deleting-row td {

            background: linear-gradient(90deg, #ffebeb, #fff6f6) !important;
            border-top: 1px solid #e58b8b;
            border-bottom: 1px solid #e58b8b;
            box-shadow: 0 3px 12px rgba(180, 35, 24, .09);
        }

        .user-row.deleting-row td:first-child {

            border-left: 3px solid #d94343;
        }

        .user-row.deleting-row td:last-child {

            border-right: 1px solid #e58b8b;
        }

        .user-row.revoking-row td {

            background: linear-gradient(90deg, #ffebeb, #fff6f6) !important;
            border-top: 1px solid #e58b8b;
            border-bottom: 1px solid #e58b8b;
        }

        .user-row.revoking-row td:first-child {

            border-left: 3px solid #d94343;
        }

        .user-row.restoring-row td {

            background: linear-gradient(90deg, #e7f7e9, #f3fbf4) !important;
            border-top: 1px solid #74bd7a;
            border-bottom: 1px solid #74bd7a;
        }

        .user-row.restoring-row td:first-child {

            border-left: 3px solid #39a64a;
        }

        .inline-editor {

            display: grid;
            gap: 6px;
            min-width: 160px;
        }

        .inline-editor input,
        .inline-editor select {

            width: 100%;
            min-width: 0;
            padding: 7px 8px;
            border: 1px solid #b9d8bc;
            border-radius: 7px;
            background: #fff;
            font-size: 12px;
            transition: border-color .18s ease, box-shadow .18s ease;
        }

        .inline-editor input:focus,
        .inline-editor select:focus {

            outline: none;
            border-color: #39a64a;
            box-shadow: 0 0 0 3px rgba(57, 166, 74, .15);
        }

        .inline-edit-controls {

            display: flex;
            justify-content: flex-end;
            gap: 6px;
        }

        .inline-edit-controls button {

            padding: 7px 10px;
            border: 0;
            border-radius: 7px;
            cursor: pointer;
            font-size: 11px;
            font-weight: 700;
        }

        .inline-save {

            background: #1f7a1f;
            color: #fff;
            transition: background .18s ease, transform .18s ease, box-shadow .18s ease;
        }

        .inline-save:hover {

            background: #145214;
            box-shadow: 0 4px 10px rgba(20, 82, 20, .2);
            transform: translateY(-1px);
        }

        .inline-cancel {

            background: #e9eee9;
            color: #384338;
            transition: background .18s ease;
        }

        .inline-cancel:hover {

            background: #dce5dc;
        }

        .table-action-notice {

            display: none;
            margin-bottom: 12px;
            padding: 10px 13px;
            border-radius: 9px;
            background: #eef7ef;
            color: #145214;
            font-size: 12px;
        }

        .table-wrapper.action-mode-edit .table-action-notice,
        .table-wrapper.action-mode-delete .table-action-notice,
        .table-wrapper.action-mode-revoke .table-action-notice,
        .table-wrapper.action-mode-restore .table-action-notice {

            display: block;
        }

        .table-wrapper.action-mode-edit .table-action-notice {

            border: 1px solid #cde8cf;
            background: linear-gradient(90deg, #eaf7eb, #f4fbf4);
            color: #145214;
        }

        .table-wrapper.action-mode-delete .table-action-notice {

            border: 1px solid #f0caca;
            background: linear-gradient(90deg, #fff0f0, #fff8f8);
            color: #a52a2a;
        }

        .table-wrapper.action-mode-revoke .table-action-notice {

            border: 1px solid #f0caca;
            background: linear-gradient(90deg, #fff0f0, #fff8f8);
            color: #a52a2a;
        }

        .table-wrapper.action-mode-restore .table-action-notice {

            border: 1px solid #cde8cf;
            background: linear-gradient(90deg, #eaf7eb, #f4fbf4);
            color: #145214;
        }
        .action-btn {

            width: 33px;
            height: 33px;

            border: none;

            border-radius: 8px;

            cursor: pointer;

            display: flex;

            align-items: center;
            justify-content: center;

            transition: 0.2s;
        }


        .action-btn:hover {

            transform:
                translateY(-1px);
        }


        .edit-btn {

            background:
                #e9f2ff;

            color:
                #2567a5;
        }


        .delete-btn {

            background:
                #ffeaea;

            color:
                #ad3030;
        }


        /* =====================================================
           EMPTY STATE
        ====================================================== */

        .empty-state {

            text-align: center;

            padding:
                60px 20px;

            color:
                #7b877b;
        }


        .empty-state i {

            font-size: 40px;

            margin-bottom: 13px;

            color:
                #9eab9e;
        }


        /* =====================================================
           MODAL
        ====================================================== */

        .modal {

            position: fixed;

            inset: 0;

            background:
                rgba(
                    0,
                    0,
                    0,
                    0.50
                );

            display: none;

            align-items: center;
            justify-content: center;

            padding: 20px;

            z-index: 2000;
        }


        .modal.show {

            display: flex;
        }


        .modal-box {

            background: white;

            width: 100%;

            max-width: 520px;

            max-height: 90vh;

            overflow-y: auto;

            border-radius: 18px;

            box-shadow:
                0 20px 60px rgba(
                    0,
                    0,
                    0,
                    0.20
                );

            animation:
                modalIn 0.2s ease;
        }


        @keyframes modalIn {

            from {
                opacity: 0;
                transform:
                    translateY(10px)
                    scale(0.98);
            }

            to {
                opacity: 1;
                transform:
                    translateY(0)
                    scale(1);
            }
        }


        .modal-header {

            display: flex;

            justify-content: space-between;

            align-items: center;

            padding:
                20px 22px;

            border-bottom:
                1px solid #edf0ed;
        }


        .modal-header h3 {

            color:
                #173d17;

            font-size: 18px;
        }


        .close-btn {

            border: none;

            background:
                #f0f3f0;

            width: 32px;
            height: 32px;

            border-radius: 8px;

            cursor: pointer;

            color:
                #617061;
        }


        .modal-body {

            padding:
                22px;
        }


        .form-grid {

            display: grid;

            grid-template-columns:
                1fr 1fr;

            gap: 14px;
        }


        .form-group {

            margin-bottom: 14px;
        }

        .form-group[hidden] {

            display: none;
        }


        .form-group.full {

            grid-column:
                1 / -1;
        }


        .form-group label {

            display: block;

            font-size: 12px;

            font-weight: 600;

            color:
                #536053;

            margin-bottom: 6px;
        }


        .form-group input,
        .form-group select {

            width: 100%;

            padding:
                11px 12px;

            border:
                1px solid #dce4dc;

            border-radius: 9px;

            outline: none;

            font-size: 13px;
        }


        .form-group input:focus,
        .form-group select:focus {

            border-color:
                #4d984d;

            box-shadow:
                0 0 0 3px
                rgba(
                    77,
                    152,
                    77,
                    0.10
                );
        }

        .department-select-wrap {

            position: relative;
        }

        #addUserDepartment,
        #addUserProgram,
        #addUserSection {

            appearance: none;

            padding-right: 42px;

            color: #273c27;

            background:
                linear-gradient(135deg, #ffffff, #f8fcf8);

            cursor: pointer;

            transition:
                border-color 0.2s ease,
                box-shadow 0.2s ease,
                background 0.2s ease;
        }

        #addUserDepartment:hover,
        #addUserProgram:hover,
        #addUserSection:hover {

            border-color: #8fbd8f;

            background: #fbfffb;
        }

        #addUserDepartment:focus-visible,
        #addUserProgram:focus-visible,
        #addUserSection:focus-visible {

            outline: 3px solid rgba(77, 152, 77, 0.16);

            outline-offset: 2px;
        }

        .department-select-chevron {

            position: absolute;

            top: 50%;
            right: 14px;

            color: #287528;

            pointer-events: none;

            transform: translateY(-50%);

            transition:
                color 0.2s ease,
                transform 0.2s ease;
        }

        .department-select-wrap:focus-within .department-select-chevron {

            color: #145214;

            transform:
                translateY(-50%)
                rotate(180deg);
        }

        .department-hint {

            display: block;

            min-height: 30px;

            margin-top: 7px;

            color: #718071;

            font-size: 11px;

            line-height: 1.45;

            transition: color 0.2s ease;
        }

        .department-hint.is-required {

            color: #266d26;

            font-weight: 700;
        }


        .modal-footer {

            padding:
                16px 22px;

            border-top:
                1px solid #edf0ed;

            display: flex;

            justify-content: flex-end;

            gap: 9px;
        }


        .cancel-btn,
        .save-btn {

            padding:
                10px 16px;

            border-radius: 9px;

            cursor: pointer;

            font-size: 13px;

            font-weight: 600;
        }


        .cancel-btn {

            border:
                1px solid #dce2dc;

            background: white;

            color:
                #586358;
        }


        .save-btn {

            border: none;

            background:
                #145214;

            color: white;
        }

        .save-btn.danger-action {

            background: #b42318;
        }

        .save-btn.danger-action:hover {

            background: #8f1d14;
        }


        /* =====================================================
           MOBILE
        ====================================================== */

        @media (max-width: 1200px) {

            .stats-grid {

                grid-template-columns:
                    repeat(3, 1fr);
            }
        }


        @media (max-width: 850px) {

            .sidebar {

                width: 70px;

                padding:
                    20px 8px;
            }


            .brand {

                justify-content: center;

                padding:
                    5px 0 25px;
            }


            .brand-text,
            .nav-title,
            .nav-link span {

                display: none;
            }


            .nav-link {

                justify-content: center;

                padding:
                    13px 5px;
            }


            .main {

                margin-left: 70px;

                padding: 20px;
            }


            .stats-grid {

                grid-template-columns:
                    repeat(2, 1fr);
            }


            .topbar {

                align-items:
                    flex-start;

                gap: 15px;
            }


        }


        @media (max-width: 600px) {

            .main {

                padding: 15px;
            }


            .topbar {

                flex-direction:
                    column;
            }


            .stats-grid {

                grid-template-columns:
                    1fr;
            }


            .filter-bar {

                grid-template-columns:
                    1fr;
            }


            .panel-header {

                flex-direction:
                    column;

                align-items:
                    flex-start;
            }


            .add-btn {

                width: 100%;

                justify-content:
                    center;
            }


            .form-grid {

                grid-template-columns:
                    1fr;
            }


            .form-group.full {

                grid-column:
                    auto;
            }
        }

    </style>

</head>


<body>


<!-- ==========================================================
     SIDEBAR
=========================================================== -->

<?php include __DIR__ . '/superadmin_sidebar.php'; ?>
<aside class="sidebar">

    <div class="brand">

        <div class="brand-icon">

            <i class="fa-solid fa-shield-halved"></i>

        </div>

        <div class="brand-text">

            <h2>OJTRACK</h2>

            <span>Superadmin</span>

        </div>

    </div>


    <div class="nav-title">
        MANAGEMENT
    </div>


    <a
        href="superadmin.php"
        class="nav-link"
    >

        <i class="fa-solid fa-chart-line"></i>

        <span>Dashboard</span>

    </a>


    <a
        href="superadmin_user_management.php"
        class="nav-link active"
    >

        <i class="fa-solid fa-users"></i>

        <span>User Management</span>

    </a>


    <a
        href="superadmin_profile.php"
        class="nav-link"
    >

        <i class="fa-solid fa-user-shield"></i>

        <span>My Profile</span>

    </a>


    <div class="nav-title" style="margin-top:20px;">
        ACCOUNT
    </div>


    <a
        href="logout.php"
        class="nav-link"
    >

        <i class="fa-solid fa-right-from-bracket"></i>

        <span>Logout</span>

    </a>

</aside>


<!-- ==========================================================
     MAIN
=========================================================== -->

<main class="main">


    <!-- ======================================================
         TOPBAR
    ======================================================= -->

    <div class="topbar">

        <div class="page-title">

            <div class="page-title-icon" aria-hidden="true">
                <i class="fa-solid fa-users-gear"></i>
            </div>

            <div class="page-title-copy">
                <h1>User Management</h1>

                <p>
                    Manage OJTRACK system accounts and access.
                </p>
            </div>

        </div>

    </div>


    <!-- ======================================================
         ALERTS
    ======================================================= -->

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


    <!-- ======================================================
         STATISTICS
    ======================================================= -->

    <div class="stats-grid">


        <button
            type="button"
            class="stat-card"
            data-stat-filter="adviser"
            aria-label="Filter user list by advisers"
            aria-pressed="false"
            onclick="filterByStat(this)"
        >

            <div class="stat-top">

                <div class="stat-label">
                    Advisers
                </div>

                <div class="stat-icon">

                    <i class="fa-solid fa-user-tie"></i>

                </div>

            </div>

            <div class="stat-value">
                <?= $totalAdvisers ?>
            </div>

        </button>


        <button
            type="button"
            class="stat-card"
            data-stat-filter="admin"
            aria-label="Filter user list by SIPP coordinators"
            aria-pressed="false"
            onclick="filterByStat(this)"
        >

            <div class="stat-top">

                <div class="stat-label">
                    SIPP Coordinators
                </div>

                <div class="stat-icon">

                    <i class="fa-solid fa-user-gear"></i>

                </div>

            </div>

            <div class="stat-value">
                <?= $totalAdmins ?>
            </div>

        </button>


        <button
            type="button"
            class="stat-card"
            data-stat-filter="active"
            aria-label="Filter user list by active accounts"
            aria-pressed="false"
            onclick="filterByStat(this)"
        >

            <div class="stat-top">

                <div class="stat-label">
                    Active Accounts
                </div>

                <div class="stat-icon">

                    <i class="fa-solid fa-user-check"></i>

                </div>

            </div>

            <div class="stat-value">
                <?= $totalActive ?>
            </div>

        </button>

    </div>


    <!-- ======================================================
         USER MANAGEMENT PANEL
    ======================================================= -->

    <section class="content-card">


        <div class="panel-header">
            <div>
                <h2>System Users</h2>
                <p>SIPP Coordinators and advisers</p>
            </div>
        </div>

        <div class="filter-bar">
            <div class="search-box">
                <i class="fa-solid fa-magnifying-glass"></i>
                <input
                    type="text"
                    id="searchInput"
                    placeholder="Search email, fullname or contact number..."
                    oninput="filterUsers()"
                >
            </div>
            <div class="system-user-toolbar-actions">
                <button type="button" class="add-btn" onclick="openAddModal()">
                    <i class="fa-solid fa-plus"></i>
                    Add User
                </button>
            </div>
        </div>

        <div
            class="table-wrapper"
            data-csrf-token="<?= e($_SESSION['superadmin_user_management_csrf']) ?>"
        >
            <div class="table-action-notice" id="tableActionNotice" role="status"></div>
            <p class="action-mode-hint" id="actionModeHint"></p>

            <?php foreach (['admin' => 'SIPP Coordinators', 'adviser' => 'Advisers'] as $tableRole => $tableTitle): ?>
                <?php
                $roleUsers = array_values(array_filter(
                    $users,
                    static fn(array $user): bool => $user['role'] === $tableRole
                ));
                ?>
                <section class="system-user-section" aria-labelledby="<?= e($tableRole) ?>TableTitle">
                    <h3 id="<?= e($tableRole) ?>TableTitle"><?= e($tableTitle) ?></h3>
                    <div class="system-user-table-wrap">
                        <table class="system-user-table">
                            <thead>
                                <tr>
                                    <th>Email</th>
                                    <th>Fullname</th>
                                    <th>Contact Number</th>
                                    <th>
                                        <div class="actions-heading system-user-actions">
                                            <span>Action</span>
                                            <div class="actions-menu">
                                                <button
                                                    type="button"
                                                    class="actions-menu-toggle"
                                                    aria-label="Open <?= e(strtolower($tableTitle)) ?> actions"
                                                    aria-expanded="false"
                                                    aria-haspopup="true"
                                                >
                                                    <i class="fa-solid fa-ellipsis-vertical"></i>
                                                </button>
                                                <div class="actions-menu-popover" role="menu">
                                                    <button type="button" role="menuitem" onclick="beginTableAction('edit')">
                                                        <i class="fa-solid fa-pen"></i>
                                                        Edit User
                                                    </button>
                                                    <button type="button" role="menuitem" onclick="beginTableAction('delete')">
                                                        <i class="fa-solid fa-trash"></i>
                                                        Delete User
                                                    </button>
                                                    <button type="button" role="menuitem" class="action-menu-danger" onclick="beginTableAction('revoke')">
                                                        <i class="fa-solid fa-user-slash"></i>
                                                        Revoke Access
                                                    </button>
                                                    <button type="button" role="menuitem" onclick="beginTableAction('restore')">
                                                        <i class="fa-solid fa-user-check"></i>
                                                        Restore Access
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($roleUsers as $user): ?>
                                    <tr
                                        class="user-row"
                                        data-user="<?= e(json_encode($user, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>"
                                        data-name="<?= e(strtolower($user['name'])) ?>"
                                        data-username="<?= e(strtolower($user['username'])) ?>"
                                        data-email="<?= e(strtolower($user['email'])) ?>"
                                        data-phone="<?= e(strtolower($user['phone'])) ?>"
                                        data-role="<?= e($user['role']) ?>"
                                        data-status="<?= e(strtolower($user['status'])) ?>"
                                        tabindex="0"
                                        aria-label="<?= e($tableTitle . ': ' . $user['name']) ?>"
                                    >
                                        <td><?= e($user['email'] !== '' ? $user['email'] : '—') ?></td>
                                        <td><?= e($user['name']) ?></td>
                                        <td>
                                            <?= e($user['phone'] !== '' ? $user['phone'] : '—') ?>
                                            <?php if ($user['role'] === 'admin' && $user['department'] !== ''): ?>
                                                <br><small><?= e($user['department']) ?></small>
                                            <?php endif; ?>
                                            <?php if ($user['role'] === 'adviser' && $user['department'] !== ''): ?>
                                                <br><small><?= e($user['department']) ?></small>
                                            <?php endif; ?>
                                            <?php if ($user['role'] === 'adviser' && $user['section'] !== ''): ?>
                                                <br><small>Section <?= e($user['section']) ?></small>
                                            <?php endif; ?>
                                            <?php if ($user['role'] === 'adviser' && $user['program_label'] !== ''): ?>
                                                <br><small>Program: <?= e($user['program_label']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td><span class="row-action-placeholder">Use the Actions menu</span></td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if ($roleUsers === []): ?>
                                    <tr class="role-empty-row">
                                        <td colspan="4">No <?= e(strtolower($tableTitle)) ?> found.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endforeach; ?>

            <div id="noResults" class="empty-state" style="display:none;">
                <i class="fa-solid fa-magnifying-glass"></i>
                <p>No users match your search.</p>
            </div>
        </div>

    </section>

</main>


<!-- ==========================================================
     ADD USER MODAL
=========================================================== -->

<div
    class="modal"
    id="addModal"
>

    <div class="modal-box">


        <div class="modal-header">

            <h3>
                Add New User
            </h3>

            <button
                type="button"
                class="close-btn"
                onclick="closeModal('addModal')"
            >

                <i class="fa-solid fa-xmark"></i>

            </button>

        </div>


        <form
            method="POST"
            autocomplete="off"
        >

            <input
                type="hidden"
                name="action"
                value="add_user"
            >


            <div class="modal-body">


                <div class="form-grid">


                    <!-- ROLE -->

                    <div class="form-group full">

                        <label>
                            User Role *
                        </label>

                        <select
                            name="role"
                            id="addUserRole"
                            required
                        >

                            <option value="">
                                Select Role
                            </option>

                            <option value="adviser">
                                Adviser
                            </option>

                            <option value="admin">
                                SIPP Coordinator
                            </option>

                        </select>

                    </div>

                    <div class="form-group">

                        <label>
                            Department
                        </label>

                        <div class="department-select-wrap">
                            <select
                                name="department"
                                id="addUserDepartment"
                                aria-label="Select Department"
                                aria-describedby="addUserDepartmentHelp"
                                disabled
                            >
                                <option value="">Select Department</option>
                                <option value="COA">COA</option>
                                <option value="COE">COE</option>
                                <option value="CCST">CCST</option>
                                <option value="CAS">CAS</option>
                                <option value="CTED">CTED</option>
                                <option value="CTHM">CTHM</option>
                                <option value="CBAM">CBAM</option>
                            </select>
                            <i class="fa-solid fa-chevron-down department-select-chevron" aria-hidden="true"></i>
                        </div>
                        <small class="department-hint" id="addUserDepartmentHelp" aria-live="polite">
                            Select a user role first to see the department requirement.
                        </small>

                    </div>

                    <div class="form-group" id="addUserProgramField" hidden>

                        <label for="addUserProgram">
                            Adviser Program *
                        </label>

                        <div class="department-select-wrap">
                            <select
                                name="program"
                                id="addUserProgram"
                                aria-label="Adviser Program"
                                aria-describedby="addUserProgramHelp"
                                required
                                disabled
                            >
                                <option value="">Select a department first</option>
                            </select>
                            <i class="fa-solid fa-chevron-down department-select-chevron" aria-hidden="true"></i>
                        </div>
                        <small class="department-hint" id="addUserProgramHelp" aria-live="polite">
                            Select a department to load its programs.
                        </small>

                    </div>

                    <div class="form-group" id="addUserSectionField" hidden>

                        <label for="addUserSection">
                            Adviser Section *
                        </label>

                        <div class="department-select-wrap">
                            <input
                                type="text"
                                name="section"
                                id="addUserSection"
                                list="addUserSectionOptions"
                                aria-label="Adviser Section"
                                aria-describedby="addUserSectionHelp"
                                placeholder="Select or type a section"
                                maxlength="50"
                                autocomplete="off"
                                disabled
                            >
                            <datalist id="addUserSectionOptions">
                                <?php foreach ($adviserSections as $adviserSection): ?>
                                    <option value="<?= e($adviserSection) ?>">
                                <?php endforeach; ?>
                            </datalist>
                            <i class="fa-solid fa-chevron-down department-select-chevron" aria-hidden="true"></i>
                        </div>
                        <small class="department-hint" id="addUserSectionHelp" aria-live="polite">
                            Required: choose 4A–4G or type a custom section.
                        </small>

                    </div>


                    <!-- FIRST NAME -->

                    <div class="form-group">

                        <label>
                            First Name *
                        </label>

                        <input
                            type="text"
                            name="first_name"
                            required
                        >

                    </div>


                    <!-- LAST NAME -->

                    <div class="form-group">

                        <label>
                            Last Name *
                        </label>

                        <input
                            type="text"
                            name="last_name"
                            required
                        >

                    </div>

                    <!-- EMAIL -->

                    <div class="form-group">

                        <label>
                            Email *
                        </label>

                        <input
                            type="email"
                            name="email"
                            autocomplete="email"
                            required
                        >

                    </div>

                    <!-- PHONE -->

                    <div class="form-group">

                        <label>
                            Contact Number
                        </label>

                        <input
                            type="tel"
                            id="addUserPhone"
                            name="phone"
                            inputmode="numeric"
                            pattern="[0-9]{11}"
                            maxlength="11"
                            title="Enter exactly 11 digits."
                        >

                    </div>


                    <div class="form-group full">
                        <small>
                            A unique CDST- password with a random 11-digit suffix will be emailed to this address.
                            The user must change it at first sign-in.
                        </small>
                    </div>


                </div>

            </div>


            <div class="modal-footer">

                <button
                    type="button"
                    class="cancel-btn"
                    onclick="closeModal('addModal')"
                >
                    Cancel
                </button>


                <button
                    type="submit"
                    class="save-btn"
                >

                    <i class="fa-solid fa-user-plus"></i>

                    Create User

                </button>

            </div>

        </form>

    </div>

</div>


<div class="modal" id="decisionModal" role="dialog" aria-modal="true" aria-labelledby="decisionTitle">
    <div class="modal-box decision-box">
        <div class="modal-header">
            <h3 id="decisionTitle">Confirm action</h3>
            <button type="button" class="close-btn" aria-label="Close" onclick="closeDecision(false)">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="modal-body">
            <p id="decisionMessage"></p>
        </div>
        <div class="modal-footer">
            <button type="button" class="cancel-btn" id="decisionCancel">Cancel</button>
            <button type="button" class="save-btn" id="decisionConfirm">Agree</button>
        </div>
    </div>
</div>


<!-- ==========================================================
     JAVASCRIPT
=========================================================== -->

<script>


/* ============================================================
   OPEN ADD MODAL
============================================================ */

function openAddModal()
{
    document
        .getElementById('addModal')
        .classList
        .add('show');
}


let selectedTableAction = '';
let editingRow = null;
let originalRowCells = [];
let pendingDecision = null;

const departmentScopedAdminDepartments = ['COA', 'COE', 'CCST', 'CAS', 'CTED', 'CTHM', 'CBAM'];
const adviserDepartmentAliases = {CCSE: 'COE', HM: 'CTHM', BA: 'CBAM'};
const adviserProgramOptionsByDepartment = <?= $adviserProgramOptionsJson ?>;
const addUserRole = document.getElementById('addUserRole');
const addUserDepartment = document.getElementById('addUserDepartment');
const addUserProgram = document.getElementById('addUserProgram');
const addUserSection = document.getElementById('addUserSection');
const addUserPhone = document.getElementById('addUserPhone');

if (addUserPhone) {
    addUserPhone.addEventListener('input', function() {
        addUserPhone.value = addUserPhone.value.replace(/[^0-9]/g, '').slice(0, 11);
    });
}

function configureDepartmentSelect(select, role)
{
    select.required = role === 'adviser';
    select.disabled = !['adviser', 'admin'].includes(role);
    select.setAttribute('aria-required', role === 'adviser' ? 'true' : 'false');
    const help = document.getElementById('addUserDepartmentHelp');
    if (help) {
        help.classList.toggle('is-required', role === 'adviser');
        help.textContent = role === 'adviser'
            ? 'Required: select the department this adviser supports.'
            : role === 'admin'
                ? 'Optional: select a department to limit this SIPP Coordinator’s access.'
                : 'Select a user role first to see the department requirement.';
    }
    Array.from(select.options).forEach(function(option) {
        if (option.value === '') {
            return;
        }
        option.hidden = role === 'admin'
            && !departmentScopedAdminDepartments.includes(option.value);
    });
    if (select.selectedOptions[0] && select.selectedOptions[0].hidden) {
        select.value = '';
    }
}

function configureAdviserSection(select, role)
{
    if (!select) {
        return;
    }

    const adviserSelected = role === 'adviser';
    const field = document.getElementById('addUserSectionField');
    if (field) {
        field.hidden = !adviserSelected;
    }
    select.required = adviserSelected;
    select.disabled = !adviserSelected;
    select.setAttribute('aria-required', adviserSelected ? 'true' : 'false');
    if (!adviserSelected) {
        select.value = '';
    }
}

function loadProgramOptions(select, department, selectedProgram, status)
{
    const programs = department
        ? adviserProgramOptionsByDepartment[department] || []
        : [];
    select.disabled = programs.length === 0;
    select.replaceChildren(new Option(
        department ? (programs.length ? 'Select program' : 'No programs available') : 'Select a department first',
        ''
    ));
    if (status) {
        status.textContent = department && programs.length === 0
            ? 'No programs are currently available for this department.'
            : (department ? '' : 'Select a department to load its programs.');
        status.classList.remove('is-required', 'error');
        status.classList.toggle('error', department !== '' && programs.length === 0);
    }

    if (!department) {
        return;
    }

    programs.forEach(function(program) {
        select.add(new Option(program, program, false, program === selectedProgram));
    });
    if (
        status &&
        selectedProgram &&
        !programs.includes(selectedProgram)
    ) {
        status.textContent = 'The saved program is unavailable for this department. Choose another program.';
        status.classList.add('error');
    }
}

function configureAdviserProgram(select, role)
{
    if (!select) {
        return;
    }

    const adviserSelected = role === 'adviser';
    const field = document.getElementById('addUserProgramField');
    const help = document.getElementById('addUserProgramHelp');
    if (field) {
        field.hidden = !adviserSelected;
    }
    select.required = adviserSelected;
    select.setAttribute('aria-required', adviserSelected ? 'true' : 'false');
    if (!adviserSelected) {
        select.disabled = true;
        select.value = '';
        select.replaceChildren(new Option('Select a department first', ''));
        if (help) {
            help.textContent = 'Select a department to load its programs.';
            help.classList.remove('error');
        }
        return;
    }

    loadProgramOptions(
        select,
        addUserDepartment ? addUserDepartment.value : '',
        '',
        help
    );
}

if (addUserRole && addUserDepartment) {
    addUserRole.addEventListener('change', function() {
        configureDepartmentSelect(addUserDepartment, addUserRole.value);
        configureAdviserProgram(addUserProgram, addUserRole.value);
        configureAdviserSection(addUserSection, addUserRole.value);
    });
    addUserDepartment.addEventListener('change', function() {
        if (addUserRole.value === 'adviser') {
            loadProgramOptions(
                addUserProgram,
                addUserDepartment.value,
                '',
                document.getElementById('addUserProgramHelp')
            );
        }
    });
    configureDepartmentSelect(addUserDepartment, addUserRole.value);
    configureAdviserProgram(addUserProgram, addUserRole.value);
    configureAdviserSection(addUserSection, addUserRole.value);
}

function beginTableAction(action)
{
    selectedTableAction = action;
    document.querySelectorAll('.actions-menu').forEach(function(menu) {
        menu.classList.remove('open');
        const toggle = menu.querySelector('.actions-menu-toggle');
        if (toggle) {
            toggle.setAttribute('aria-expanded', 'false');
            toggle.blur();
        }
    });

    const wrapper = document.querySelector('.table-wrapper');
    const hint = document.getElementById('actionModeHint');
    wrapper.classList.remove(
        'action-mode-edit',
        'action-mode-delete',
        'action-mode-revoke',
        'action-mode-restore'
    );
    wrapper.classList.add('action-mode-' + action);
    document.querySelectorAll('.system-user-section').forEach(function(section) {
        section.classList.add('action-mode-active');
    });
    const actionCopy = {
        edit: {
            hint: 'Select a user row to edit.',
            notice: 'Edit mode: choose a user row. The selected row will be highlighted green.'
        },
        delete: {
            hint: 'Select a user row to delete.',
            notice: 'Delete mode: choose a user row. The selected row will be highlighted red before confirmation.'
        },
        revoke: {
            hint: 'Select an admin or adviser account to revoke.',
            notice: 'Revoke mode: selecting an account will make it inactive and prevent future sign-in.'
        },
        restore: {
            hint: 'Select an inactive admin or adviser account to restore.',
            notice: 'Restore mode: selecting an inactive account will allow it to sign in again.'
        }
    }[action];
    hint.textContent = actionCopy.hint;
    document.getElementById('tableActionNotice').textContent = actionCopy.notice;
}

document.querySelectorAll('.actions-menu-toggle').forEach(function(toggle) {
    toggle.addEventListener('click', function() {
        const menu = toggle.closest('.actions-menu');
        const isOpen = menu.classList.toggle('open');
        toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        document.querySelectorAll('.actions-menu').forEach(function(otherMenu) {
            if (otherMenu !== menu) {
                otherMenu.classList.remove('open');
                otherMenu.querySelector('.actions-menu-toggle').setAttribute('aria-expanded', 'false');
            }
        });
    });
});

document.addEventListener('click', function(event) {
    if (event.target.closest('.actions-menu')) {
        return;
    }
    document.querySelectorAll('.actions-menu.open').forEach(function(menu) {
        menu.classList.remove('open');
        menu.querySelector('.actions-menu-toggle').setAttribute('aria-expanded', 'false');
    });
});

document.querySelectorAll('.user-row').forEach(function(row) {
    row.addEventListener('click', function(event) {
        if (!selectedTableAction || event.target.closest('input, select, button, a')) {
            return;
        }

        const user = JSON.parse(row.dataset.user || '{}');
        if (selectedTableAction === 'edit') {
            startInlineEdit(row, user);
        } else if (selectedTableAction === 'delete') {
            document.querySelectorAll('.user-row.deleting-row').forEach(function(selectedRow) {
                selectedRow.classList.remove('deleting-row');
                selectedRow.removeAttribute('aria-selected');
            });
            row.classList.add('deleting-row');
            row.setAttribute('aria-selected', 'true');
            openDecision(
                'Delete user?',
                'Are you sure you want to delete ' + user.name + '? This action cannot be undone.',
                'Agree',
                function() {
                    submitAction('delete_user', user.id, user.role, '');
                },
                function() {
                    row.classList.remove('deleting-row');
                    row.removeAttribute('aria-selected');
                    endTableAction();
                }
            );
        } else if (selectedTableAction === 'revoke' || selectedTableAction === 'restore') {
            const isRevoking = selectedTableAction === 'revoke';
            const isInactive = String(user.status || '').toLowerCase() === 'inactive';
            if (isRevoking === isInactive) {
                document.getElementById('tableActionNotice').textContent = isRevoking
                    ? user.name + ' is already inactive.'
                    : user.name + ' is already active.';
                return;
            }

            const rowStateClass = isRevoking ? 'revoking-row' : 'restoring-row';
            document.querySelectorAll('.user-row.revoking-row, .user-row.restoring-row').forEach(function(selectedRow) {
                selectedRow.classList.remove('revoking-row', 'restoring-row');
                selectedRow.removeAttribute('aria-selected');
            });
            row.classList.add(rowStateClass);
            row.setAttribute('aria-selected', 'true');
            openDecision(
                isRevoking ? 'Revoke account access?' : 'Restore account access?',
                isRevoking
                    ? 'Revoke ' + user.name + '\'s access? The account will be marked inactive and cannot sign in until restored.'
                    : 'Restore ' + user.name + '\'s access? The account will be marked active and can sign in again.',
                isRevoking ? 'Revoke Access' : 'Restore Access',
                function() {
                    submitAction(
                        isRevoking ? 'revoke_user' : 'restore_user',
                        user.id,
                        user.role,
                        ''
                    );
                },
                function() {
                    row.classList.remove(rowStateClass);
                    row.removeAttribute('aria-selected');
                    endTableAction();
                }
            );
        }
    });

    row.addEventListener('keydown', function(event) {
        if (
            selectedTableAction &&
            (event.key === 'Enter' || event.key === ' ') &&
            !event.target.closest('input, select, button, a')
        ) {
            event.preventDefault();
            row.click();
        }
    });
});

function startInlineEdit(row, user)
{
    if (editingRow) {
        restoreInlineEdit();
    }

    editingRow = row;
    row.setAttribute('aria-selected', 'true');
    originalRowCells = Array.from(row.cells).map(function(cell) {
        return cell.innerHTML;
    });
    row.classList.add('editing-row');

    const cells = row.cells;
    const firstName = getFirstName(user.name);
    const lastName = getLastName(user.name);

    cells[0].replaceChildren();
    cells[0].appendChild(createInput('email', user.email || '', 'Email', false, 'email'));

    cells[1].replaceChildren();
    const nameEditor = createEditor();
    nameEditor.append(
        createInput('first_name', firstName, 'First name', true),
        createInput('last_name', lastName, 'Last name', true)
    );
    cells[1].appendChild(nameEditor);

    cells[2].replaceChildren();
    const phoneEditor = createEditor();
    phoneEditor.appendChild(createInput('phone', user.phone || '', 'Contact number'));
    cells[2].appendChild(phoneEditor);

    if (['adviser', 'admin'].includes(user.role)) {
        const departmentEditor = createEditor();
        const select = document.createElement('select');
        select.name = 'department';
        select.setAttribute('aria-label', 'Department');
        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = 'Select Department';
        select.appendChild(placeholder);
        departmentScopedAdminDepartments.forEach(function(department) {
            const option = document.createElement('option');
            option.value = department;
            option.textContent = department;
            select.appendChild(option);
        });
        const savedDepartment = String(user.department || '').trim().toUpperCase();
        select.value = adviserDepartmentAliases[savedDepartment] || savedDepartment;
        select.required = user.role === 'adviser';
        select.setAttribute('aria-required', user.role === 'adviser' ? 'true' : 'false');
        departmentEditor.appendChild(select);

        cells[2].appendChild(departmentEditor);

        if (user.role === 'adviser') {
            const programEditor = createEditor();
            const programSelect = document.createElement('select');
            programSelect.name = 'program';
            programSelect.setAttribute('aria-label', 'Program');
            programSelect.required = true;
            programSelect.setAttribute('aria-required', 'true');
            const programStatus = document.createElement('small');
            programStatus.className = 'department-hint';
            programEditor.append(programSelect, programStatus);
            cells[2].appendChild(programEditor);

            select.addEventListener('change', function() {
                loadProgramOptions(programSelect, select.value, '', programStatus);
            });
            loadProgramOptions(
                programSelect,
                select.value,
                user.program || '',
                programStatus
            );
        }
    }

    cells[cells.length - 1].replaceChildren();
    const controls = document.createElement('div');
    controls.className = 'inline-edit-controls';
    const cancelButton = document.createElement('button');
    cancelButton.type = 'button';
    cancelButton.className = 'inline-cancel';
    cancelButton.textContent = 'Cancel';
    cancelButton.addEventListener('click', function() {
        restoreInlineEdit();
        endTableAction();
    });
    const saveButton = document.createElement('button');
    saveButton.type = 'button';
    saveButton.className = 'inline-save';
    saveButton.textContent = 'Save';
    saveButton.addEventListener('click', function() {
        const requiredInputs = row.querySelectorAll('input[required]');
        for (const input of requiredInputs) {
            if (!input.value.trim()) {
                input.focus();
                input.reportValidity();
                return;
            }
        }

        const emailInput = row.querySelector('input[name="email"]');
        if (emailInput && !emailInput.checkValidity()) {
            emailInput.focus();
            emailInput.reportValidity();
            return;
        }

        const roleSelect = row.querySelector('select[name="role"]');
        const editedRole = roleSelect ? roleSelect.value : user.role;
        const department = row.querySelector('select[name="department"]');
        if (
            department &&
            editedRole === 'adviser' &&
            department.value === ''
        ) {
            department.focus();
            department.reportValidity();
            return;
        }

        const program = row.querySelector('select[name="program"]');
        if (
            editedRole === 'adviser' &&
            (!program || program.disabled || program.value === '')
        ) {
            if (program && !program.disabled) {
                program.focus();
                program.reportValidity();
            }
            return;
        }

        openDecision(
            'Save user changes?',
            'Are you sure you want to proceed with these changes for ' +
                row.querySelector('input[name="first_name"]').value.trim() + ' ' +
                row.querySelector('input[name="last_name"]').value.trim() + '?',
            'Save',
            function() {
                submitUserEdit(row, user);
            },
            function() {}
        );
    });
    controls.append(saveButton, cancelButton);
    cells[cells.length - 1].appendChild(controls);

    row.querySelector('input[name="first_name"]').focus();
}

function createEditor()
{
    const editor = document.createElement('div');
    editor.className = 'inline-editor';
    return editor;
}

function createInput(name, value, label, required, type)
{
    const input = document.createElement('input');
    input.type = type || 'text';
    input.name = name;
    input.value = value;
    input.placeholder = label;
    input.setAttribute('aria-label', label);
    if (required) {
        input.required = true;
    }
    return input;
}

function submitUserEdit(row, user)
{
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = 'superadmin_user_management.php';
    form.style.display = 'none';

    const values = {
        action: 'edit_user',
        user_id: user.id,
        role: row.querySelector('select[name="role"]')
            ? row.querySelector('select[name="role"]').value
            : user.role,
        first_name: row.querySelector('input[name="first_name"]').value.trim(),
        last_name: row.querySelector('input[name="last_name"]').value.trim(),
        username: row.querySelector('input[name="username"]')
            ? row.querySelector('input[name="username"]').value.trim()
            : user.username,
        email: row.querySelector('input[name="email"]').value.trim(),
        phone: row.querySelector('input[name="phone"]').value.trim()
    };
    const department = row.querySelector('select[name="department"]');
    if (department) {
        values.department = department.value;
    }
    const program = row.querySelector('select[name="program"]');
    if (program) {
        values.program = program.value;
    }
    Object.keys(values).forEach(function(name) {
        addHiddenInput(form, name, values[name]);
    });

    document.body.appendChild(form);
    form.submit();
}

function restoreInlineEdit()
{
    if (!editingRow) {
        return;
    }
    Array.from(editingRow.cells).forEach(function(cell, index) {
        cell.innerHTML = originalRowCells[index];
    });
    editingRow.classList.remove('editing-row');
    editingRow.removeAttribute('aria-selected');
    editingRow = null;
    originalRowCells = [];
}

function endTableAction()
{
    selectedTableAction = '';
    document.querySelector('.table-wrapper').classList.remove(
        'action-mode-edit',
        'action-mode-delete',
        'action-mode-revoke',
        'action-mode-restore'
    );
    document.querySelectorAll('.system-user-section').forEach(function(section) {
        section.classList.remove('action-mode-active');
    });
    document.getElementById('actionModeHint').textContent = '';
    document.getElementById('tableActionNotice').textContent = '';
}

function openDecision(title, message, confirmLabel, onConfirm, onCancel)
{
    document.getElementById('decisionTitle').textContent = title;
    document.getElementById('decisionMessage').textContent = message;
    const confirmButton = document.getElementById('decisionConfirm');
    confirmButton.textContent = confirmLabel;
    confirmButton.classList.toggle('danger-action', confirmLabel === 'Revoke Access');
    document.getElementById('decisionCancel').textContent =
        confirmLabel === 'Agree' ? 'Disagree' : 'Cancel';
    pendingDecision = { onConfirm: onConfirm, onCancel: onCancel };
    document.getElementById('decisionModal').classList.add('show');
}

function closeDecision(agreed)
{
    const decision = pendingDecision;
    pendingDecision = null;
    document.getElementById('decisionModal').classList.remove('show');
    if (!decision) {
        return;
    }
    if (agreed) {
        decision.onConfirm();
    } else if (decision.onCancel) {
        decision.onCancel();
    }
}

document.getElementById('decisionConfirm').addEventListener('click', function() {
    closeDecision(true);
});
document.getElementById('decisionCancel').addEventListener('click', function() {
    closeDecision(false);
});


/* ============================================================
   NAME HELPERS
============================================================ */

function getFirstName(fullName)
{
    const parts =
        String(fullName)
        .trim()
        .split(/\s+/);

    return parts[0] || '';
}


function getLastName(fullName)
{
    const parts =
        String(fullName)
        .trim()
        .split(/\s+/);

    if (parts.length <= 1) {
        return '';
    }

    return parts.slice(1).join(' ');
}


/* ============================================================
   SUBMIT ACTION
============================================================ */

function submitAction(
    action,
    userId,
    role,
    status
)
{

    const form =
        document.createElement('form');


    form.method = 'POST';

    form.action =
        'superadmin_user_management.php';


    form.style.display = 'none';


    addHiddenInput(
        form,
        'action',
        action
    );


    addHiddenInput(
        form,
        'user_id',
        userId
    );


    addHiddenInput(
        form,
        'role',
        role
    );


    if (status !== '') {

        addHiddenInput(
            form,
            'status',
            status
        );
    }

    if (action === 'revoke_user' || action === 'restore_user') {
        const userTable = document.querySelector('.table-wrapper');
        addHiddenInput(
            form,
            'csrf_token',
            userTable ? userTable.dataset.csrfToken : ''
        );
    }


    document
        .body
        .appendChild(form);


    form.submit();
}


/* ============================================================
   CREATE HIDDEN INPUT
============================================================ */

function addHiddenInput(
    form,
    name,
    value
)
{

    const input =
        document.createElement('input');


    input.type = 'hidden';

    input.name = name;

    input.value = value;


    form.appendChild(input);
}


/* ============================================================
   CLOSE MODAL
============================================================ */

function closeModal(id)
{

    document
        .getElementById(id)
        .classList
        .remove('show');
}


/* ============================================================
   CLICK OUTSIDE MODAL
============================================================ */

document
    .querySelectorAll('.modal')
    .forEach(function(modal)
    {

        modal.addEventListener(
            'click',
            function(event)
            {

                if (
                    event.target === modal
                ) {
                    if (modal.id === 'decisionModal') {
                        closeDecision(false);
                    } else {
                        modal.classList.remove('show');
                    }
                }

            }
        );

    });


/* ============================================================
   ESC KEY
============================================================ */

document.addEventListener(
    'keydown',
    function(event)
    {

        if (event.key !== 'Escape') {
            return;
        }


        document
            .querySelectorAll('.modal')
            .forEach(function(modal)
            {
                if (modal.id === 'decisionModal' && modal.classList.contains('show')) {
                    closeDecision(false);
                } else {
                    modal.classList.remove('show');
                }

            });

    }
);


/* ============================================================
   SEARCH + FILTER
============================================================ */

let activeStatFilter = '';

function filterByStat(button)
{
    const nextFilter = button.dataset.statFilter;
    activeStatFilter = activeStatFilter === nextFilter ? '' : nextFilter;

    document.querySelectorAll('.stat-card').forEach(function(card) {
        const isSelected = card.dataset.statFilter === activeStatFilter;
        card.classList.toggle('is-selected', isSelected);
        card.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
    });

    filterUsers();
}

function filterUsers()
{
    const search = document
        .getElementById('searchInput')
        .value
        .toLowerCase()
        .trim();
    const rows = document.querySelectorAll('.user-row');
    let visibleCount = 0;

    rows.forEach(function(row) {
        const matchesSearch = [
            row.dataset.name,
            row.dataset.username,
            row.dataset.email,
            row.dataset.phone
        ].some(function(value) {
            return (value || '').includes(search);
        });
        const matchesStatFilter =
            !activeStatFilter ||
            (activeStatFilter === 'active'
                ? row.dataset.status === 'active'
                : row.dataset.role === activeStatFilter);
        const isVisible = matchesSearch && matchesStatFilter;
        row.style.display = isVisible ? '' : 'none';
        if (isVisible) {
            visibleCount++;
        }
    });

    document.querySelectorAll('.system-user-section').forEach(function(section) {
        const hasVisibleRows = Array.from(section.querySelectorAll('.user-row'))
            .some(function(row) {
                return row.style.display !== 'none';
            });
        section.style.display = hasVisibleRows ? '' : 'none';
    });

    const noResults = document.getElementById('noResults');
    if (noResults) {
        noResults.style.display = visibleCount === 0 ? 'block' : 'none';
    }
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

            alert.style.transition =
                'opacity 0.4s';

            alert.style.opacity = '0';


            setTimeout(function()
            {

                alert.remove();

            }, 400);

        });

}, 5000);


</script>


</body>

</html>