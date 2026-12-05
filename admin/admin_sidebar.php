<?php

require_once __DIR__ . '/../admin_access.php';

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(404);
    exit();
}

$currentPage = basename($_SERVER['PHP_SELF']);
$isDepartmentScopedAdmin = isCurrentSippCoordinator();
$catalogOwnerId = currentAdminCatalogOwnerId();
$sidebarProgramFlash = $_SESSION['program_flash'] ?? null;
unset($_SESSION['program_flash']);
$settingsPages = ['admin_user_profile.php', 'admin_activity_log.php'];
$settingsOpen = in_array($currentPage, $settingsPages, true);
$sidebarReportTypes = [
    'students' => ['title' => 'Student Masterlist', 'icon' => 'fa-users'],
    'companies' => ['title' => 'OJT Company Deployment Report', 'icon' => 'fa-building'],
    'documents' => ['title' => 'Document Compliance Report', 'icon' => 'fa-file-circle-check']
];
$requestedSidebarReportType = $_GET['type'] ?? 'students';
$activeSidebarReportType = is_string($requestedSidebarReportType) && isset($sidebarReportTypes[$requestedSidebarReportType])
    ? $requestedSidebarReportType
    : 'students';
$reportsOpen = $currentPage === 'admin_reports.php';
$programsOpen = $currentPage === 'admin_programs.php'
    || ($currentPage === 'admin_department.php' && trim((string)($_GET['program'] ?? '')) !== '')
    || ($currentPage === 'adminpage.php' && trim((string)($_GET['program'] ?? '')) !== '')
    || ($isDepartmentScopedAdmin && $currentPage === 'studentlistpage.php' && trim((string)($_GET['program'] ?? '')) !== '');
$sidebarNotifications = [];
$sidebarNotificationIds = [];
$sidebarNotificationCount = 0;
$sidebarNotificationError = '';
$sidebarNotificationStorageKey = 'ojtrack-admin-notifications-' .
    hash('sha256', strtolower(trim((string)($_SESSION['admin'] ?? 'admin'))));
$sidebarPrograms = [];

try {
    $notificationStudents = getStudentsCollection();
    $notificationTimezone = new DateTimeZone('Asia/Manila');
    $notificationDate = static function ($value) use ($notificationTimezone): ?DateTimeImmutable {
        try {
            if ($value instanceof MongoDB\BSON\UTCDateTime) {
                return DateTimeImmutable::createFromMutable($value->toDateTime())
                    ->setTimezone($notificationTimezone);
            }
            if ($value instanceof MongoDB\BSON\ObjectId) {
                return (new DateTimeImmutable('@' . $value->getTimestamp()))
                    ->setTimezone($notificationTimezone);
            }
            if ($value instanceof DateTimeInterface) {
                return DateTimeImmutable::createFromInterface($value)
                    ->setTimezone($notificationTimezone);
            }
            if (is_scalar($value) && trim((string)$value) !== '') {
                $timestamp = strtotime(trim((string)$value));
                if ($timestamp !== false) {
                    return (new DateTimeImmutable('@' . $timestamp))
                        ->setTimezone($notificationTimezone);
                }
            }
        } catch (Throwable $e) {
            return null;
        }

        return null;
    };
    $sidebarAddNotification = static function (
        array &$notifications,
        string $id,
        string $type,
        string $icon,
        string $title,
        string $message,
        string $href,
        array $dateValues
    ) use ($notificationDate): void {
        $date = null;
        foreach ($dateValues as $dateValue) {
            $date = $notificationDate($dateValue);
            if ($date !== null) {
                break;
            }
        }
        if ($id === '' || $date === null) {
            return;
        }

        $notifications[] = [
            'id' => hash('sha256', $id),
            'type' => $type,
            'icon' => $icon,
            'title' => $title,
            'message' => $message,
            'href' => $href,
            'created_at' => $date->format(DateTimeInterface::ATOM),
            'display_date' => $date->format('M j, Y g:i A'),
            'timestamp' => $date->getTimestamp()
        ];
    };
    $sidebarEventToken = static function ($record, array $fields) use ($notificationDate): string {
        foreach ($fields as $field) {
            $date = $notificationDate($record[$field] ?? null);
            if ($date !== null) {
                return $date->format('U.u');
            }
        }

        $recordId = $record['_id'] ?? null;
        if ($recordId instanceof MongoDB\BSON\ObjectId) {
            return (string)$recordId;
        }
        return is_scalar($recordId) ? trim((string)$recordId) : '';
    };
    $sidebarStudentName = static function ($student): string {
        $name = trim(
            (string)($student['first_name'] ?? '') . ' ' .
            (string)($student['last_name'] ?? '')
        );
        if ($name === '') {
            $name = trim((string)($student['full_name'] ?? $student['name'] ?? ''));
        }
        if ($name === '') {
            $name = trim((string)($student['student_number'] ?? $student['student_id'] ?? ''));
        }
        return $name !== '' ? $name : 'Student';
    };
    $sidebarIsEnabled = static function ($value): bool {
        return $value === true || $value === 1 ||
            (is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'active', 'tracking'], true));
    };
    $sidebarIsComplete = static function ($value): bool {
        return $value === true || $value === 1 ||
            (is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'complete', 'completed'], true));
    };
    if ($isDepartmentScopedAdmin) {
        $notificationAdminAccount = currentAdminAccessAccount();
        if ($notificationAdminAccount === null) {
            throw new RuntimeException('The SIPP Coordinator account could not be verified.');
        }

        $passwordUpdatedAt = null;
        foreach (['password_updated_at', 'created_at', 'date_created'] as $timestampField) {
            $passwordUpdatedAt = $notificationDate(adminAccessValue($notificationAdminAccount, $timestampField, null));
            if ($passwordUpdatedAt !== null) {
                break;
            }
        }

        if ($passwordUpdatedAt !== null) {
            $passwordChangeDueAt = $passwordUpdatedAt->modify('+30 days');
            $now = new DateTimeImmutable('now', $notificationTimezone);
            if ($now >= $passwordChangeDueAt) {
                $sidebarAddNotification(
                    $sidebarNotifications,
                    'password-change-due:' . currentAdminCatalogOwnerId() . ':' . $passwordUpdatedAt->format('U.u'),
                    'password-due',
                    'fa-lock',
                    'Password change required',
                    'Your password is at least 30 days old. Change it in your profile to help secure your account.',
                    'admin_user_profile.php',
                    [$passwordChangeDueAt]
                );
            }
        }
    }

    $passwordChangedNotification = $_SESSION['admin_password_changed_notification'] ?? null;
    if (is_array($passwordChangedNotification)) {
        $notificationId = trim((string)($passwordChangedNotification['id'] ?? ''));
        $notificationDate = $passwordChangedNotification['created_at'] ?? null;
        if ($notificationId !== '' && $notificationDate !== null) {
            $sidebarAddNotification(
                $sidebarNotifications,
                $notificationId,
                'password-changed',
                'fa-lock',
                'Password updated',
                'Your account password was changed successfully.',
                'admin_user_profile.php',
                [$notificationDate]
            );
        }
    }

    $pendingRequestValues = ['Requested', 'requested', 'Pending', 'pending', '1', 'true', 1, true];
    $pendingRequestFilter = [
        '$or' => [
            ['tracking_request' => ['$in' => $pendingRequestValues]],
            ['location_request_status' => ['$in' => $pendingRequestValues]],
            ['tracking_request_status' => ['$in' => $pendingRequestValues]]
        ]
    ];
    $pendingRequestCursor = $notificationStudents->find(
        combineAdminStudentFilter($pendingRequestFilter),
        [
            'projection' => [
                'first_name' => 1,
                'last_name' => 1,
                'full_name' => 1,
                'name' => 1,
                'student_id' => 1,
                'student_number' => 1,
                'location_request_at' => 1,
                'tracking_requested_at' => 1,
                'updated_at' => 1
            ],
            'sort' => ['location_request_at' => -1, 'tracking_requested_at' => -1, '_id' => -1],
            'limit' => 50
        ]
    );
    foreach ($pendingRequestCursor as $notificationStudent) {
        $sidebarAddNotification(
            $sidebarNotifications,
            'location-request:'
                . (string)($notificationStudent['_id'] ?? $notificationStudent['student_id'] ?? $notificationStudent['student_number'] ?? '')
                . ':' . $sidebarEventToken($notificationStudent, [
                    'location_request_at',
                    'tracking_requested_at'
                ]),
            'location-request',
            'fa-location-dot',
            'Location request',
            $sidebarStudentName($notificationStudent) . ' requested location tracking.',
            'admin_ojt_monitoring.php',
            [
                $notificationStudent['location_request_at'] ?? null,
                $notificationStudent['tracking_requested_at'] ?? null,
                $notificationStudent['updated_at'] ?? null,
                $notificationStudent['_id'] ?? null
            ]
        );
    }

    $notificationBooleanValues = [true, 1, '1', 'true', 'yes', 'active', 'tracking'];
    $notificationCompleteValues = [true, 1, '1', 'true', 'complete', 'completed'];
    $notificationStudentFilter = [
        '$or' => [
            [
                'location_permission' => ['$in' => $notificationBooleanValues],
                'tracking_active' => ['$in' => $notificationBooleanValues]
            ],
            [
                'location_permission' => ['$in' => $notificationBooleanValues],
                'location_tracking_active' => ['$in' => $notificationBooleanValues]
            ],
            ['documents_complete' => ['$in' => $notificationCompleteValues]],
            ['ojt_status' => ['$regex' => '^\\s*deployed\\s*$', '$options' => 'i']],
            ['deployment_status' => ['$regex' => '^\\s*deployed\\s*$', '$options' => 'i']]
        ]
    ];
    $notificationStudentCursor = $notificationStudents->find(
        combineAdminStudentFilter($notificationStudentFilter),
        [
            'projection' => [
                'first_name' => 1,
                'last_name' => 1,
                'full_name' => 1,
                'name' => 1,
                'student_id' => 1,
                'student_number' => 1,
                'latitude' => 1,
                'longitude' => 1,
                'student_lat' => 1,
                'student_lng' => 1,
                'location_permission' => 1,
                'tracking_active' => 1,
                'location_tracking_active' => 1,
                'last_location_update' => 1,
                'tracking_started_at' => 1,
                'documents_complete' => 1,
                'documents_completed_at' => 1,
                'documents_uploaded_at' => 1,
                'documents_checked_at' => 1,
                'documents_approval_status' => 1,
                'ojt_status' => 1,
                'deployment_status' => 1,
                'deployment_date' => 1,
                'deployed_at' => 1,
                'updated_at' => 1
            ],
            'sort' => ['last_location_update' => -1, 'deployment_date' => -1, '_id' => -1],
            'limit' => 500
        ]
    );

    foreach ($notificationStudentCursor as $notificationStudent) {
        $studentName = $sidebarStudentName($notificationStudent);
        $studentIdentifier = trim((string)(
            $notificationStudent['student_number']
            ?? $notificationStudent['student_id']
            ?? ''
        ));
        $studentSearchTerm = $studentIdentifier !== '' ? $studentIdentifier : $studentName;
        $studentListHref = 'studentlistpage.php?search=' . rawurlencode($studentSearchTerm);

        $latitude = $notificationStudent['student_lat'] ?? $notificationStudent['latitude'] ?? null;
        $longitude = $notificationStudent['student_lng'] ?? $notificationStudent['longitude'] ?? null;
        $hasValidLocation = is_numeric($latitude) && is_numeric($longitude)
            && (float)$latitude >= -90 && (float)$latitude <= 90
            && (float)$longitude >= -180 && (float)$longitude <= 180;
        if (
            $sidebarIsEnabled($notificationStudent['location_permission'] ?? false)
            && $sidebarIsEnabled(
                $notificationStudent['tracking_active']
                    ?? $notificationStudent['location_tracking_active']
                    ?? false
            )
            && $hasValidLocation
        ) {
            $sidebarAddNotification(
                $sidebarNotifications,
                'live-tracking:'
                    . (string)($notificationStudent['_id'] ?? $notificationStudent['student_id'] ?? $notificationStudent['student_number'] ?? '')
                    . ':' . $sidebarEventToken($notificationStudent, ['tracking_started_at']),
                'live-tracking',
                'fa-location-crosshairs',
                'Live geolocation',
                $studentName . ' is currently sharing live location.',
                'adminpage.php#mapTitle',
                [
                    $notificationStudent['last_location_update'] ?? null,
                    $notificationStudent['tracking_started_at'] ?? null,
                    $notificationStudent['_id'] ?? null
                ]
            );
        }

        if ($sidebarIsComplete($notificationStudent['documents_complete'] ?? false)) {
            $sidebarAddNotification(
                $sidebarNotifications,
                'documents-complete:'
                    . (string)($notificationStudent['_id'] ?? $notificationStudent['student_id'] ?? $notificationStudent['student_number'] ?? '')
                    . ':' . $sidebarEventToken($notificationStudent, [
                        'documents_checked_at',
                        'documents_completed_at',
                        'documents_uploaded_at'
                    ]),
                'documents-complete',
                'fa-file-circle-check',
                'Documents completed',
                $studentName . ' completed the required documents.',
                $studentListHref . '&document_status=complete',
                [
                    $notificationStudent['documents_completed_at'] ?? null,
                    $notificationStudent['documents_uploaded_at'] ?? null,
                    $notificationStudent['documents_checked_at'] ?? null,
                    $notificationStudent['updated_at'] ?? null,
                    $notificationStudent['_id'] ?? null
                ]
            );
        }

        $isDeployed = in_array(
            'deployed',
            [
                strtolower(trim((string)($notificationStudent['ojt_status'] ?? ''))),
                strtolower(trim((string)($notificationStudent['deployment_status'] ?? '')))
            ],
            true
        );
        if ($isDeployed) {
            $sidebarAddNotification(
                $sidebarNotifications,
                'deployed:'
                    . (string)($notificationStudent['_id'] ?? $notificationStudent['student_id'] ?? $notificationStudent['student_number'] ?? '')
                    . ':' . $sidebarEventToken($notificationStudent, [
                        'deployment_date',
                        'deployed_at'
                    ]),
                'deployed',
                'fa-briefcase',
                'Student deployed',
                $studentName . ' has been deployed for OJT.',
                $studentListHref . '&deployment_status=deployed',
                [
                    $notificationStudent['deployment_date'] ?? null,
                    $notificationStudent['deployed_at'] ?? null,
                    $notificationStudent['updated_at'] ?? null,
                    $notificationStudent['_id'] ?? null
                ]
            );
        }
    }

    $sectionRequestFilter = ['status' => 'pending'];
    if ($isDepartmentScopedAdmin) {
        $departmentAliases = sippCoordinatorDepartmentAliases(currentSippCoordinatorDepartment());
        $sectionRequestFilter['department'] = ['$in' => $departmentAliases];
    }
    $sectionRequests = $conn->selectCollection('adviser_section_requests')->find(
        $sectionRequestFilter,
        [
            'projection' => [
                'adviser_name' => 1,
                'department' => 1,
                'program' => 1,
                'section' => 1,
                'created_at' => 1
            ],
            'sort' => ['created_at' => -1, '_id' => -1],
            'limit' => 100
        ]
    );
    foreach ($sectionRequests as $sectionRequest) {
        $adviserName = trim((string)($sectionRequest['adviser_name'] ?? 'An adviser'));
        $program = trim((string)($sectionRequest['program'] ?? ''));
        $section = trim((string)($sectionRequest['section'] ?? ''));
        $requestedAssignment = $program !== '' && $section !== ''
            ? $program . ' — ' . $section
            : ($program !== '' ? $program : $section);
        $sidebarAddNotification(
            $sidebarNotifications,
            'section-request:' . (string)($sectionRequest['_id'] ?? ''),
            'section-request',
            'fa-layer-group',
            'Section request',
            $adviserName . ' requested to add ' . ($requestedAssignment !== '' ? $requestedAssignment : 'a section') . '.',
            'admin_section_requests.php',
            [$sectionRequest['created_at'] ?? null, $sectionRequest['_id'] ?? null]
        );
    }

    usort($sidebarNotifications, static function (array $left, array $right): int {
        $leftPriority = ($left['type'] ?? '') === 'password-due' ? 0 : 1;
        $rightPriority = ($right['type'] ?? '') === 'password-due' ? 0 : 1;
        if ($leftPriority !== $rightPriority) {
            return $leftPriority <=> $rightPriority;
        }

        return $right['timestamp'] <=> $left['timestamp'];
    });
    $sidebarNotificationCount = count($sidebarNotifications);
    $sidebarNotificationIds = array_column($sidebarNotifications, 'id');
    $sidebarNotifications = array_slice($sidebarNotifications, 0, 30);
} catch (Throwable $e) {
    error_log('Admin sidebar notification load error: ' . $e->getMessage());
    $sidebarNotificationError = 'Notifications are temporarily unavailable. Refresh to try again.';
}

try {
    $normalizeMenuValue = static function ($value): string {
        return strtolower(trim((string)preg_replace('/\s+/', ' ', (string)$value)));
    };
    $ensureProgram = static function (string $name) use (&$sidebarPrograms, $normalizeMenuValue): ?string {
        $name = trim($name);
        $key = $normalizeMenuValue($name);
        if ($name === '' || $key === 'engineering') {
            return null;
        }
        if (!isset($sidebarPrograms[$key])) {
            $sidebarPrograms[$key] = ['name' => $name, 'count' => 0];
        }

        return $key;
    };

    $programCatalog = $conn->selectCollection('programs');
    foreach ($programCatalog->find(
        ['owner_id' => $catalogOwnerId],
        ['projection' => ['name' => 1, 'program_name' => 1]]
    ) as $programRecord) {
        $programName = trim((string)($programRecord['name'] ?? $programRecord['program_name'] ?? ''));
        $ensureProgram($programName);
    }

    if ($currentPage === 'admin_reports.php' && isset($programOptions) && is_array($programOptions)) {
        foreach ($programOptions as $programName) {
            if (is_string($programName) && strcasecmp(trim($programName), 'Not recorded') !== 0) {
                $ensureProgram($programName);
            }
        }
    }

    $studentCursor = $notificationStudents->find(
        currentAdminStudentScopeFilter(),
        [
            'projection' => [
                'program' => 1,
                'academic_program' => 1,
                'course' => 1
            ]
        ]
    );

    foreach ($studentCursor as $studentRecord) {
        $programName = '';
        foreach (['academic_program', 'program', 'course'] as $programField) {
            $programName = trim((string)($studentRecord[$programField] ?? ''));
            if ($programName !== '') {
                break;
            }
        }
        if ($programName === '') {
            continue;
        }

        $programKey = $ensureProgram($programName);
        if ($programKey === null) {
            continue;
        }
        $sidebarPrograms[$programKey]['count']++;
    }

    uasort($sidebarPrograms, static function ($left, $right) {
        return strnatcasecmp($left['name'], $right['name']);
    });
} catch (Throwable $e) {
    error_log('Admin sidebar menu load error: ' . $e->getMessage());
}

?>

<style>
/* Shared admin sidebar theme */
.sidebar{
    width:260px !important;
    height:100vh !important;
    position:fixed !important;
    inset:0 auto 0 0 !important;
    z-index:1000 !important;
    padding:22px 18px !important;
    overflow-y:auto !important;
    color:#fff !important;
    background:linear-gradient(180deg,#145214 0%,#1f7a1f 100%) !important;
    box-shadow:5px 0 20px rgba(0,0,0,.12) !important;
    transition:none !important;
}
.sidebar::-webkit-scrollbar{width:7px}
.sidebar::-webkit-scrollbar-thumb{background:rgba(255,255,255,.25);border-radius:10px}
.logo{display:flex !important;align-items:center;gap:12px;padding:4px 8px 24px !important;border:0 !important;margin:0 0 18px !important;color:#fff !important;text-decoration:none !important;border-radius:12px;transition:background .2s ease,transform .2s ease}
.logo:focus-visible{outline:2px solid #d9fdd9;outline-offset:3px}
.logo-image{width:54px;height:54px;flex:0 0 54px;object-fit:contain;padding:4px;border:1px solid rgba(255,255,255,.75);border-radius:13px;background:#fff;box-shadow:0 3px 10px rgba(0,0,0,.16);transition:transform .2s ease,box-shadow .2s ease}
.logo:hover .logo-image{transform:translateY(-2px) rotate(-3deg);box-shadow:0 7px 16px rgba(0,0,0,.2)}
.sidebar-brand{display:flex;align-items:flex-start;gap:5px;margin:0 0 18px;padding:4px 4px 18px;border-bottom:1px solid rgba(255,255,255,.16)}
.sidebar-brand .logo{flex:1;min-width:0;padding:0 !important;margin:0 !important}
.sidebar-notifications{position:relative;flex:0 0 auto;padding-top:6px}
.notification-toggle{position:relative;display:grid;place-items:center;width:38px;height:38px;border:1px solid rgba(255,255,255,.25);border-radius:10px;color:#fff;background:rgba(255,255,255,.1);font:inherit;cursor:pointer;transition:background .2s ease,transform .2s ease}
.notification-toggle:hover,.notification-toggle[aria-expanded="true"]{background:rgba(255,255,255,.22);transform:translateY(-1px)}
.notification-toggle:focus-visible{outline:2px solid #d9fdd9;outline-offset:3px}
.notification-badge{position:absolute;top:-5px;right:-5px;display:grid;place-items:center;min-width:18px;height:18px;padding:0 4px;border:2px solid #145214;border-radius:20px;color:#fff;background:#d64242;font-size:10px;font-weight:800;line-height:1}
.notification-panel{position:absolute;top:50px;right:0;z-index:1200;width:240px;max-width:calc(100vw - 24px);padding:12px;border:1px solid rgba(20,82,20,.14);border-radius:12px;color:#173117;background:#fff;box-shadow:0 14px 35px rgba(0,0,0,.2)}
.notification-panel[hidden]{display:none !important}
.notification-heading{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:2px 2px 10px;border-bottom:1px solid #e8f0e8;font-size:13px;font-weight:800}
.notification-count{color:#64748b;font-size:10px;font-weight:700}
.notification-list{display:grid;gap:6px;max-height:360px;margin-top:8px;overflow-y:auto}
.notification-item{display:flex;align-items:flex-start;gap:9px;padding:9px;border-radius:8px;color:#254225;background:#f4f9f4;text-decoration:none;transition:background .2s ease,transform .2s ease}
.notification-item:hover{background:#e8f5e8;transform:translateX(2px)}
.notification-item:focus-visible{outline:2px solid #1f7a1f;outline-offset:2px}
.notification-item>i{flex:0 0 14px;margin-top:2px;color:#1f7a1f;font-size:12px}
.notification-copy{display:grid;gap:3px;min-width:0}
.notification-copy strong{font-size:11px;line-height:1.4}
.notification-copy>span{font-size:10px;font-weight:500;line-height:1.4}
.notification-copy time{color:#64748b;font-size:9px;font-weight:600;line-height:1.35}
.notification-empty{padding:14px 4px 8px;color:#64748b;font-size:11px;line-height:1.5}
.notification-error{padding:12px 4px 5px;color:#b42318;font-size:11px;line-height:1.5}
.logo-text,.logo-sub{transition:color .2s ease,letter-spacing .2s ease}
.logo-text{font-size:18px !important;font-weight:800 !important;letter-spacing:.8px !important}
.logo-sub{margin-top:3px;color:rgba(255,255,255,.7);font-size:10px;font-weight:700;letter-spacing:.6px}
.logo:hover .logo-sub{color:#d9fdd9;letter-spacing:.8px}
.nav{display:flex !important;flex-direction:column !important;gap:6px !important}
.nav>a,.settings-toggle,.reports-toggle{
    display:flex;
    align-items:center;
    gap:12px;
    width:100%;
    min-height:44px;
    padding:11px 14px;
    border:0;
    border-left:3px solid transparent;
    border-radius:10px;
    color:#fff;
    background:transparent;
    font:inherit;
    font-size:14px;
    font-weight:700;
    text-align:left;
    text-decoration:none;
    cursor:pointer;
    transition:background .2s ease,transform .2s ease,border-color .2s ease;
}
.nav>a:hover,.nav>a.active,.settings-toggle:hover,.sidebar-settings.open>.settings-toggle,.reports-toggle:hover,.sidebar-reports.open>.reports-toggle{
    background:rgba(144,238,144,.14);
    border-left-color:#d9fdd9;
    transform:translateX(4px);
}
.nav>a i,.settings-toggle i,.reports-toggle i{width:18px !important;text-align:center;font-size:15px !important}
.sidebar-settings{position:relative;margin-top:0}
.settings-toggle .settings-arrow{margin-left:auto;font-size:16px;line-height:1;transition:transform .25s ease}
.sidebar-settings.open .settings-arrow{transform:rotate(180deg)}
.settings-menu{
    display:flex;
    flex-direction:column;
    gap:4px;
    max-height:0;
    margin:0 0 0 16px;
    padding:0 0 0 14px;
    overflow:hidden;
    border-left:1px solid rgba(220,255,220,.35);
    opacity:0;
    transform:translateY(-5px);
    transition:max-height .28s ease,opacity .2s ease,transform .28s ease,padding .28s ease;
}
.sidebar-settings.open .settings-menu{
    max-height:120px;
    padding-top:6px;
    padding-bottom:6px;
    opacity:1;
    transform:translateY(0);
}
.settings-menu a{
    display:flex;
    align-items:center;
    gap:10px;
    min-height:38px;
    padding:9px 12px;
    border:1px solid transparent;
    border-radius:8px;
    color:rgba(255,255,255,.82);
    font-size:13px;
    font-weight:700;
    text-decoration:none;
    transition:background .2s ease,color .2s ease,transform .2s ease,border-color .2s ease;
}
.settings-menu a:hover{
    color:#fff;
    background:rgba(255,255,255,.12);
    border-color:rgba(220,255,220,.2);
    transform:translateX(3px);
}
.settings-menu a.active{
    color:#145214;
    background:#d9fdd9;
    border-color:#d9fdd9;
    box-shadow:0 4px 12px rgba(0,0,0,.12);
}
.settings-menu a i{font-size:13px !important}
.sidebar-reports{position:relative;margin-top:0}
.reports-toggle .settings-arrow{margin-left:auto;font-size:16px;line-height:1;transition:transform .25s ease}
.sidebar-reports.open .reports-toggle .settings-arrow{transform:rotate(180deg)}
.reports-menu{visibility:hidden;transition:max-height .28s ease,opacity .2s ease,transform .28s ease,padding .28s ease,visibility 0s linear .28s}
.sidebar-reports.open .reports-menu{max-height:170px;padding-top:6px;padding-bottom:6px;overflow-y:auto;opacity:1;transform:translateY(0);visibility:visible;transition-delay:0s}
.program-toggle{display:flex;align-items:center;gap:12px;width:100%;min-height:44px;padding:11px 14px;border:0;border-left:3px solid transparent;border-radius:10px;color:#fff;background:transparent;font:inherit;font-size:14px;font-weight:700;text-align:left;cursor:pointer;transition:background .2s ease,transform .2s ease,border-color .2s ease}
.program-toggle:hover,.sidebar-programs.open>.program-toggle{background:rgba(144,238,144,.14);border-left-color:#d9fdd9;transform:translateX(4px)}
.program-toggle:focus-visible{outline:2px solid #d9fdd9;outline-offset:2px}
.program-toggle i{width:18px;text-align:center;font-size:15px}
.program-toggle .settings-arrow{margin-left:auto;font-size:16px;line-height:1;transition:transform .25s ease}
.sidebar-programs.open .program-toggle .settings-arrow{transform:rotate(180deg)}
.program-menu{display:flex;flex-direction:column;gap:4px;max-height:0;margin:0 0 0 16px;padding:0 0 0 14px;overflow:hidden;border-left:1px solid rgba(220,255,220,.35);opacity:0;transform:translateY(-5px);visibility:hidden;transition:max-height .28s ease,opacity .2s ease,transform .28s ease,padding .28s ease,visibility 0s linear .28s}
.sidebar-programs.open .program-menu{max-height:70vh;padding-top:6px;padding-bottom:6px;overflow-y:auto;opacity:1;transform:translateY(0);visibility:visible;transition-delay:0s}
.program-menu a{display:flex;align-items:center;gap:8px;min-height:36px;padding:8px 10px;border:1px solid transparent;border-radius:8px;color:rgba(255,255,255,.82);font-size:12px;font-weight:700;text-decoration:none;transition:background .2s ease,color .2s ease,transform .2s ease,border-color .2s ease}
.program-menu a:hover{color:#fff;background:rgba(255,255,255,.12);border-color:rgba(220,255,220,.2);transform:translateX(3px)}
.program-menu a.active{color:#145214;background:#d9fdd9;border-color:#d9fdd9;box-shadow:0 4px 12px rgba(0,0,0,.12)}
.program-menu a .program-count{margin-left:auto;color:rgba(255,255,255,.72);font-size:10px}
.program-menu a.active .program-count{color:#145214}
.sidebar-program-flash{margin:0 0 8px;padding:9px 10px;border-radius:8px;color:#143d16;background:#d9fdd9;font-size:11px;font-weight:700;line-height:1.4}
.sidebar-program-flash.error{color:#7f1d1d;background:#fee2e2}
@media (max-width:900px){
    .sidebar{width:230px !important;padding:18px 14px !important}
}
<?php readfile(__DIR__ . '/../responsive.css'); ?>
</style>

<aside
    class="sidebar"
    id="sidebar"
>
    <div class="sidebar-brand">
        <a class="logo" href="adminpage.php" aria-label="OJTRACK SIPP Dashboard">
            <img class="logo-image" src="../OJTRACK%20Student%20Tracking%20Logo.png" alt="OJTRACK Student Tracking Logo">
            <div>
                <div class="logo-text">OJTRACK</div>
                <div class="logo-sub">SIPP Coordinator</div>
            </div>
        </a>

        <div class="sidebar-notifications">
            <button
                class="notification-toggle"
                id="adminNotificationToggle"
                type="button"
                aria-label="Notifications: <?= (int)$sidebarNotificationCount ?> updates"
                data-notification-ids="<?= htmlspecialchars(json_encode($sidebarNotificationIds, JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8') ?>"
                data-notification-storage-key="<?= htmlspecialchars($sidebarNotificationStorageKey, ENT_QUOTES, 'UTF-8') ?>"
                aria-expanded="false"
                aria-controls="adminNotificationPanel"
                title="Notifications"
            >
                <i class="fa-regular fa-bell" aria-hidden="true"></i>
                <?php if ($sidebarNotificationCount > 0): ?>
                    <span class="notification-badge" aria-hidden="true"><?= $sidebarNotificationCount > 9 ? '9+' : (int)$sidebarNotificationCount ?></span>
                <?php endif; ?>
            </button>

            <div class="notification-panel" id="adminNotificationPanel" hidden>
                <div class="notification-heading">
                    <span>Notifications</span>
                    <span class="notification-count">
                        <?= (int)$sidebarNotificationCount ?> update<?= $sidebarNotificationCount === 1 ? '' : 's' ?>
                    </span>
                </div>
                <div class="notification-list" aria-live="polite">
                    <?php if ($sidebarNotificationError !== ''): ?>
                        <div class="notification-error" role="alert"><?= htmlspecialchars($sidebarNotificationError, ENT_QUOTES, 'UTF-8') ?></div>
                    <?php elseif ($sidebarNotificationCount > 0): ?>
                        <?php foreach ($sidebarNotifications as $notification): ?>
                            <a class="notification-item" href="<?= htmlspecialchars($notification['href'], ENT_QUOTES, 'UTF-8') ?>" data-notification-type="<?= htmlspecialchars($notification['type'], ENT_QUOTES, 'UTF-8') ?>">
                                <i class="fa-solid <?= htmlspecialchars($notification['icon'], ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true"></i>
                                <span class="notification-copy">
                                    <strong><?= htmlspecialchars($notification['title'], ENT_QUOTES, 'UTF-8') ?></strong>
                                    <span><?= htmlspecialchars($notification['message'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <time datetime="<?= htmlspecialchars($notification['created_at'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($notification['display_date'], ENT_QUOTES, 'UTF-8') ?></time>
                                </span>
                            </a>
                        <?php endforeach; ?>
                        <?php if ($sidebarNotificationCount > count($sidebarNotifications)): ?>
                            <div class="notification-empty">Showing the latest <?= count($sidebarNotifications) ?> of <?= (int)$sidebarNotificationCount ?> notifications.</div>
                        <?php endif; ?>
                    <?php else: ?>
                        <div class="notification-empty">No recent notifications.</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <nav class="nav">
        <a href="adminpage.php" class="<?= $currentPage === 'adminpage.php' ? 'active' : '' ?>">
            <i class="fa-solid fa-chart-line"></i>
            <span>SIPP Dashboard</span>
        </a>
        <?php if (is_array($sidebarProgramFlash)): ?>
            <?php $flashType = ($sidebarProgramFlash['type'] ?? '') === 'error' ? 'error' : 'success'; ?>
            <div class="sidebar-program-flash <?= $flashType ?>" role="status">
                <?= htmlspecialchars((string)($sidebarProgramFlash['message'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <?php if ($currentPage !== 'manage_departments.php'): ?>
            <div class="sidebar-programs <?= $programsOpen ? 'open' : '' ?>">
                <button
                    class="program-toggle"
                    type="button"
                    aria-expanded="<?= $programsOpen ? 'true' : 'false' ?>"
                    aria-controls="programMenu"
                >
                    <i class="fa-solid fa-graduation-cap"></i>
                    <span>Program</span>
                    <span class="settings-arrow" aria-hidden="true">▾</span>
                </button>
                <div class="program-menu" id="programMenu">
                    <?php foreach ($sidebarPrograms as $program): ?>
                        <?php
                        $programIsActive = (
                            $currentPage === 'admin_department.php' ||
                            $currentPage === 'adminpage.php' ||
                            ($isDepartmentScopedAdmin && $currentPage === 'studentlistpage.php')
                        )
                            && trim((string)($_GET['program'] ?? '')) === $program['name'];
                        $programUrl = ($isDepartmentScopedAdmin ? 'studentlistpage.php?' : 'admin_department.php?')
                            . http_build_query(['program' => $program['name']], '', '&', PHP_QUERY_RFC3986);
                        ?>
                        <a href="<?= htmlspecialchars($programUrl, ENT_QUOTES, 'UTF-8') ?>" class="<?= $programIsActive ? 'active' : '' ?>">
                            <span><?= htmlspecialchars($program['name'], ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="program-count"><?= (int)$program['count'] ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="sidebar-reports <?= $reportsOpen ? 'open' : '' ?>">
            <button
                class="reports-toggle"
                id="reportsToggle"
                type="button"
                aria-expanded="<?= $reportsOpen ? 'true' : 'false' ?>"
                aria-controls="reportsMenu"
            >
                <i class="fa-solid fa-chart-pie" aria-hidden="true"></i>
                <span>Reports</span>
                <span class="settings-arrow" aria-hidden="true">▾</span>
            </button>
            <div class="settings-menu reports-menu" id="reportsMenu">
                <?php foreach ($sidebarReportTypes as $sidebarReportType => $sidebarReport): ?>
                    <?php $isActiveSidebarReport = $reportsOpen && $activeSidebarReportType === $sidebarReportType; ?>
                    <a
                        href="admin_reports.php?type=<?= rawurlencode($sidebarReportType) ?>"
                        class="<?= $isActiveSidebarReport ? 'active' : '' ?>"
                        <?= $isActiveSidebarReport ? 'aria-current="page"' : '' ?>
                    >
                        <i class="fa-solid <?= htmlspecialchars($sidebarReport['icon'], ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true"></i>
                        <span><?= htmlspecialchars($sidebarReport['title'], ENT_QUOTES, 'UTF-8') ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>

        <a href="admin_section_requests.php" class="<?= $currentPage === 'admin_section_requests.php' ? 'active' : '' ?>">
            <i class="fa-solid fa-layer-group" aria-hidden="true"></i>
            <span>Adviser Section Requests</span>
        </a>

        <div class="sidebar-settings <?= $settingsOpen ? 'open' : '' ?>">
            <button class="settings-toggle" type="button" aria-expanded="<?= $settingsOpen ? 'true' : 'false' ?>">
                <i class="fa-solid fa-gear"></i>
                <span>Settings</span>
                <span class="settings-arrow">▾</span>
            </button>
            <div class="settings-menu">
                <a href="admin_user_profile.php" class="<?= $currentPage === 'admin_user_profile.php' ? 'active' : '' ?>">
                    <i class="fa-solid fa-user"></i>
                    <span>Profile</span>
                </a>
                <a href="admin_activity_log.php" class="<?= $currentPage === 'admin_activity_log.php' ? 'active' : '' ?>">
                    <i class="fa-solid fa-clock-rotate-left"></i>
                    <span>Activity Log</span>
                </a>
            </div>
        </div>

        <a href="adminlogout.php">
            <i class="fa-solid fa-right-from-bracket"></i>
            <span>Log out</span>
        </a>
    </nav>
</aside>

<script>
(function () {
    const programToggle = document.querySelector('.program-toggle');
    const programContainer = document.querySelector('.sidebar-programs');

    if (programToggle && programContainer) {
        programToggle.addEventListener('click', function () {
            const isOpen = programContainer.classList.toggle('open');
            programToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        });

        document.addEventListener('click', function (event) {
            if (!programContainer.contains(event.target)) {
                programContainer.classList.remove('open');
                programToggle.setAttribute('aria-expanded', 'false');
            }
        });

        programToggle.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                programContainer.classList.remove('open');
                programToggle.setAttribute('aria-expanded', 'false');
                programToggle.focus();
            }
        });
    }

    const notificationToggle = document.getElementById('adminNotificationToggle');
    const notificationPanel = document.getElementById('adminNotificationPanel');

    if (notificationToggle && notificationPanel) {
        let notificationIds = [];
        try {
            const parsedNotificationIds = JSON.parse(notificationToggle.dataset.notificationIds || '[]');
            if (Array.isArray(parsedNotificationIds)) {
                notificationIds = parsedNotificationIds.filter(id => typeof id === 'string');
            }
        } catch (error) {
            console.error('Unable to read notification identifiers:', error);
        }

        const notificationStorageKey = notificationToggle.dataset.notificationStorageKey;
        const notificationIdSet = new Set(notificationIds);
        let readNotificationIds = new Set();
        try {
            const storedReadIds = JSON.parse(localStorage.getItem(notificationStorageKey) || '[]');
            if (Array.isArray(storedReadIds)) {
                readNotificationIds = new Set(
                    storedReadIds.filter(id => typeof id === 'string' && notificationIdSet.has(id))
                );
            }
            localStorage.setItem(notificationStorageKey, JSON.stringify([...readNotificationIds]));
        } catch (error) {
            console.error('Unable to restore notification read state:', error);
        }

        const updateNotificationBadge = unreadCount => {
            let badge = notificationToggle.querySelector('.notification-badge');
            if (unreadCount > 0) {
                if (!badge) {
                    badge = document.createElement('span');
                    badge.className = 'notification-badge';
                    badge.setAttribute('aria-hidden', 'true');
                    notificationToggle.appendChild(badge);
                }
                badge.textContent = unreadCount > 9 ? '9+' : String(unreadCount);
            } else if (badge) {
                badge.remove();
            }
            notificationToggle.setAttribute('aria-label', 'Notifications: ' + unreadCount + ' unread');
        };
        const markCurrentNotificationsRead = () => {
            notificationIds.forEach(id => readNotificationIds.add(id));
            try {
                localStorage.setItem(
                    notificationStorageKey,
                    JSON.stringify([...readNotificationIds])
                );
            } catch (error) {
                console.error('Unable to save notification read state:', error);
            }
            updateNotificationBadge(0);
        };
        updateNotificationBadge(
            notificationIds.filter(id => !readNotificationIds.has(id)).length
        );

        notificationToggle.addEventListener('click', function () {
            const isOpen = notificationToggle.getAttribute('aria-expanded') === 'true';
            notificationToggle.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
            notificationPanel.hidden = isOpen;
        });

        document.addEventListener('click', function (event) {
            if (!notificationToggle.contains(event.target) && !notificationPanel.contains(event.target)) {
                notificationToggle.setAttribute('aria-expanded', 'false');
                notificationPanel.hidden = true;
            }
        });

        notificationToggle.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                notificationToggle.setAttribute('aria-expanded', 'false');
                notificationPanel.hidden = true;
                notificationToggle.focus();
            }
        });

        notificationPanel.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                notificationToggle.setAttribute('aria-expanded', 'false');
                notificationPanel.hidden = true;
                notificationToggle.focus();
            }
        });

        notificationPanel.addEventListener('click', function (event) {
            if (event.target.closest('.notification-item')) {
                markCurrentNotificationsRead();
                notificationToggle.setAttribute('aria-expanded', 'false');
                notificationPanel.hidden = true;
            }
        });
    }

    const reportsToggle = document.getElementById('reportsToggle');
    const reportsContainer = document.querySelector('.sidebar-reports');
    const reportsMenu = document.getElementById('reportsMenu');
    if (reportsToggle && reportsContainer && reportsMenu) {
        reportsToggle.addEventListener('click', function () {
            const isOpen = reportsContainer.classList.toggle('open');
            reportsToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        });

        document.addEventListener('click', function (event) {
            if (!reportsContainer.contains(event.target)) {
                reportsContainer.classList.remove('open');
                reportsToggle.setAttribute('aria-expanded', 'false');
            }
        });

        reportsToggle.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                reportsContainer.classList.add('open');
                reportsToggle.setAttribute('aria-expanded', 'true');
                const firstReportLink = reportsMenu.querySelector('a');
                if (firstReportLink) {
                    firstReportLink.focus();
                }
            } else if (event.key === 'Escape') {
                reportsContainer.classList.remove('open');
                reportsToggle.setAttribute('aria-expanded', 'false');
                reportsToggle.focus();
            }
        });
    }

    const toggle = document.querySelector('.settings-toggle');
    const container = document.querySelector('.sidebar-settings');
    if (!toggle || !container) return;

    toggle.addEventListener('click', function () {
        const isOpen = container.classList.toggle('open');
        toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    });

    document.addEventListener('click', function (event) {
        if (!container.contains(event.target)) {
            container.classList.remove('open');
            toggle.setAttribute('aria-expanded', 'false');
        }
    });

    toggle.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            toggle.click();
        }
        if (event.key === 'Escape') {
            container.classList.remove('open');
            toggle.setAttribute('aria-expanded', 'false');
            toggle.focus();
        }
    });
})();
</script>
<script>
<?php readfile(__DIR__ . '/../responsive.js'); ?>
</script>
