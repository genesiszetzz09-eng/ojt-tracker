<?php

function currentAdminAccessAccount()
{
    static $resolved = false;
    static $account = null;

    if ($resolved) {
        return $account;
    }

    $resolved = true;
    if (!isset($_SESSION['admin'])) {
        return null;
    }

    $username = is_string($_SESSION['admin'])
        ? trim($_SESSION['admin'])
        : '';
    if ($username === '') {
        throw new RuntimeException('The admin session has no usable username.');
    }

    $identity = [
        '$or' => [
            ['username' => $username],
            ['user_name' => $username],
            ['admin_id' => $username],
            ['email' => $username],
            ['email_address' => $username]
        ]
    ];

    try {
        $account = getAdminsCollection()->findOne($identity);
        if ($account === null && isset($GLOBALS['conn'])) {
            $collectionName = getAdminsCollection()->getCollectionName();
            if ($collectionName !== 'admin') {
                $account = $GLOBALS['conn']->selectCollection('admin')->findOne($identity);
            }
        }
    } catch (Throwable $e) {
        error_log('Unable to verify admin access: ' . $e->getMessage());
        http_response_code(503);
        exit('Unable to verify admin permissions. Please try again.');
    }

    if ($account !== null) {
        $accountStatuses = [
            strtolower(trim((string)adminAccessValue($account, 'status', ''))),
            strtolower(trim((string)adminAccessValue($account, 'account_status', '')))
        ];
        if (array_intersect($accountStatuses, ['inactive', 'revoked', 'disabled', 'deactivated']) !== []) {
            unset($_SESSION['admin'], $_SESSION['department']);
            $scriptDirectory = basename(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '')));
            $loginPath = $scriptDirectory === 'admin'
                ? '../main_login.php?account=inactive'
                : 'main_login.php?account=inactive';
            header('Location: ' . $loginPath);
            exit();
        }
    }

    return $account;
}

function currentAdminCatalogOwnerId(): string
{
    $account = currentAdminAccessAccount();
    if ($account === null) {
        http_response_code(403);
        exit('The admin account could not be verified.');
    }

    $accountId = adminAccessValue($account, '_id', null);
    if ($accountId !== null && trim((string)$accountId) !== '') {
        return 'admin:' . (string)$accountId;
    }

    $username = trim((string)($_SESSION['admin'] ?? ''));
    if ($username === '') {
        http_response_code(403);
        exit('The admin account could not be verified.');
    }

    return 'admin-username:' . strtolower($username);
}

function adminAccessValue($record, string $field, $default = '')
{
    if (is_array($record) && array_key_exists($field, $record)) {
        return $record[$field];
    }
    if ($record instanceof ArrayAccess && isset($record[$field])) {
        return $record[$field];
    }
    if (is_object($record) && isset($record->$field)) {
        return $record->$field;
    }

    return $default;
}

function currentAdminAccountRole(): string
{
    $account = currentAdminAccessAccount();
    if ($account === null) {
        http_response_code(403);
        exit('The admin account could not be verified.');
    }

    $role = strtolower(trim((string)adminAccessValue(
        $account,
        'role',
        adminAccessValue($account, 'account_role', 'admin')
    )));
    $role = str_replace([' ', '-'], '_', $role);

    return $role === 'sipp_coordinator' ? $role : 'admin';
}

function currentSippCoordinatorDepartment(): string
{
    $account = currentAdminAccessAccount();
    $department = trim((string)adminAccessValue($account, 'department', ''));
    if ($department === '') {
        $department = trim((string)adminAccessValue($account, 'dept', ''));
    }

    return strtoupper($department);
}

function sippCoordinatorDepartmentAliases(string $department): array
{
    $department = [
        'CCSE' => 'COE',
        'HM' => 'CTHM',
        'BA' => 'CBAM'
    ][$department] ?? $department;

    $aliases = [
        'COA' => ['COA'],
        'COE' => ['COE', 'CCSE'],
        'CCST' => ['CCST'],
        'CAS' => ['CAS'],
        'CTED' => ['CTED'],
        'CTHM' => ['CTHM', 'HM'],
        'CBAM' => ['CBAM', 'BA']
    ];

    return $aliases[$department] ?? [];
}

function isCurrentSippCoordinator(): bool
{
    if (!isset($_SESSION['admin'])) {
        return false;
    }

    return currentAdminAccountRole() === 'sipp_coordinator'
        || currentSippCoordinatorDepartment() !== '';
}

function currentAdminStudentScopeFilter(): array
{
    if (!isCurrentSippCoordinator()) {
        return [];
    }

    $aliases = sippCoordinatorDepartmentAliases(currentSippCoordinatorDepartment());
    if ($aliases === []) {
        http_response_code(403);
        exit('This department-assigned Admin account has no valid department assignment.');
    }

    return [
        '$or' => [
            ['department' => ['$in' => $aliases]],
            ['dept' => ['$in' => $aliases]]
        ]
    ];
}

function combineAdminStudentFilter(array $filter): array
{
    $scope = currentAdminStudentScopeFilter();
    if ($scope === []) {
        return $filter;
    }
    if ($filter === []) {
        return $scope;
    }

    return ['$and' => [$scope, $filter]];
}

function currentAdminCanAccessStudent($student): bool
{
    if (!isCurrentSippCoordinator()) {
        return true;
    }

    $allowedDepartments = sippCoordinatorDepartmentAliases(currentSippCoordinatorDepartment());
    $department = trim((string)adminAccessValue($student, 'department', ''));
    if ($department === '') {
        $department = trim((string)adminAccessValue($student, 'dept', ''));
    }

    return in_array(strtoupper($department), $allowedDepartments, true);
}

function enforceSippCoordinatorPageAccess(): void
{
    if (!isCurrentSippCoordinator()) {
        return;
    }

    $allowedPages = [
        'adminpage.php',
        'admin_reports.php',
        'admin_user_profile.php',
        'admin_activity_log.php',
        'admin_programs.php',
        'admin_section_requests.php',
        'studentlistpage.php',
        'admin_ojt_monitoring.php',
        'admin_intern_history.php',
        'admin_location_status.php',
        'request_student_location.php',
        'request_location_tracking.php',
        'adminlogout.php'
    ];

    if (!in_array(basename((string)($_SERVER['PHP_SELF'] ?? '')), $allowedPages, true)) {
        http_response_code(403);
        exit('This page is not available to department-assigned Admin accounts.');
    }

    currentAdminStudentScopeFilter();
}
