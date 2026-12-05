<?php

session_start();
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/adviser_assignment.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function adviserNotificationResponse(bool $success, array $data, int $statusCode = 200): void
{
    http_response_code($statusCode);
    echo json_encode(
        ['success' => $success] + $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit();
}

$requestMethod = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($requestMethod, ['GET', 'POST'], true)) {
    adviserNotificationResponse(false, ['message' => 'Unsupported request method.'], 405);
}
if ($requestMethod === 'POST') {
    $expectedCsrfToken = (string)($_SESSION['adviser_notification_csrf_token'] ?? '');
    $submittedCsrfToken = is_string($_POST['csrf_token'] ?? null)
        ? $_POST['csrf_token']
        : '';
    if (
        $expectedCsrfToken === '' ||
        $submittedCsrfToken === '' ||
        !hash_equals($expectedCsrfToken, $submittedCsrfToken)
    ) {
        adviserNotificationResponse(false, ['message' => 'Your session expired. Please refresh and try again.'], 403);
    }
    if (($_POST['action'] ?? '') !== 'mark_read') {
        adviserNotificationResponse(false, ['message' => 'Invalid notification action.'], 400);
    }
}

function adviserNotificationStudentName(array $student): string
{
    $name = trim(
        (string)($student['first_name'] ?? $student['firstname'] ?? $student['firstName'] ?? '') . ' ' .
        (string)($student['last_name'] ?? $student['lastname'] ?? $student['lastName'] ?? '')
    );

    return $name !== ''
        ? $name
        : trim((string)($student['full_name'] ?? $student['fullname'] ?? $student['name'] ?? 'Student'));
}

function adviserNotificationTimestamp($value): string
{
    if ($value instanceof MongoDB\BSON\UTCDateTime) {
        return $value->toDateTime()->format(DateTimeInterface::ATOM);
    }

    if ($value instanceof MongoDB\BSON\ObjectId) {
        return gmdate(DateTimeInterface::ATOM, $value->getTimestamp());
    }

    if ($value instanceof DateTimeInterface) {
        return $value->format(DateTimeInterface::ATOM);
    }

    if (!is_scalar($value)) {
        return '';
    }

    $timestamp = strtotime(trim((string)$value));
    return $timestamp === false ? '' : gmdate(DateTimeInterface::ATOM, $timestamp);
}

function adviserNotificationFirstTimestamp(...$values): string
{
    foreach ($values as $value) {
        $timestamp = adviserNotificationTimestamp($value);
        if ($timestamp !== '') {
            return $timestamp;
        }
    }

    return '';
}

function adviserNotificationIdentifier($value): string
{
    if ($value instanceof MongoDB\BSON\ObjectId) {
        return (string)$value;
    }
    if (is_array($value)) {
        $value = $value['$oid'] ?? '';
    }

    return is_scalar($value) ? trim((string)$value) : '';
}

function adviserNotificationIsComplete($value): bool
{
    if ($value === true || $value === 1) {
        return true;
    }

    return is_string($value) &&
        in_array(strtolower(trim($value)), ['1', 'true', 'complete', 'completed'], true);
}

function adviserNotificationIsActive($value): bool
{
    if ($value === true || $value === 1) {
        return true;
    }

    return is_string($value) &&
        in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'active', 'tracking'], true);
}

function adviserAppendNotification(
    array &$notifications,
    string $id,
    string $type,
    string $title,
    string $message,
    string $href,
    string $createdAt
): void {
    if ($id === '' || $createdAt === '') {
        return;
    }

    $notifications[] = [
        'id' => $id,
        'type' => $type,
        'title' => $title,
        'message' => $message,
        'href' => $href,
        'created_at' => $createdAt
    ];
}

$department = trim((string)($_SESSION['department'] ?? ''));
if (!isset($_SESSION['adviser']) || $department === '') {
    adviserNotificationResponse(false, ['message' => 'Your adviser session has expired.'], 403);
}

try {
    $adviserAccount = adviserFindCurrentAssignmentAccount($conn);
    if ($adviserAccount === null) {
        adviserNotificationResponse(false, [
            'message' => 'Your adviser account could not be verified.'
        ], 503);
    }

    $adviserProfile = $adviserAccount['document'];
    $adviserId = adviserAssignmentAccountId($adviserProfile);
    if ($adviserId === '') {
        adviserNotificationResponse(false, [
            'message' => 'Your adviser account could not be verified.'
        ], 503);
    }

    $assignedProgramSections = adviserAssignedProgramSections($adviserProfile);
    $identifierFields = [
        'student_number',
        'student_id',
        'studentId',
        'studentID',
        'id_number',
        'school_id',
        'id'
    ];
    $studentByIdentifier = [];
    $notifications = [];

    $passwordUpdatedAt = adviserNotificationFirstTimestamp(
        $adviserProfile['password_updated_at'] ?? null,
        $adviserProfile['created_at'] ?? null,
        $adviserProfile['date_created'] ?? null
    );
    if ($passwordUpdatedAt !== '') {
        $passwordChangeDueAt = (new DateTimeImmutable($passwordUpdatedAt))
            ->modify('+30 days');
        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
        if ($now >= $passwordChangeDueAt) {
            $passwordChangeDueAtIso = $passwordChangeDueAt->format(DateTimeInterface::ATOM);
            adviserAppendNotification(
                $notifications,
                'password-change-due-' . hash('sha256', $passwordUpdatedAt),
                'password_due',
                'Password change required',
                'Your password is at least 30 days old. Change it in your profile to help secure your account.',
                'adviser_user_profile.php',
                $passwordChangeDueAtIso
            );
        }
    }

    $passwordChangedAt = adviserNotificationTimestamp(
        $adviserProfile['password_updated_at'] ?? null
    );
    if ($passwordChangedAt !== '') {
        adviserAppendNotification(
            $notifications,
            'password-changed-' . hash('sha256', $passwordChangedAt),
            'password_changed',
            'Password changed',
            'Your Adviser account password was changed successfully.',
            'adviser_user_profile.php',
            $passwordChangedAt
        );
    }

    if ($assignedProgramSections !== []) {
        $departmentPattern = new MongoDB\BSON\Regex(
            '^' . preg_quote($department, '/') . '$',
            'i'
        );
        $studentQuery = [
            '$and' => [
                ['$or' => [
                    ['department' => $departmentPattern],
                    ['dept' => $departmentPattern]
                ]],
                adviserStudentProgramSectionQuery($assignedProgramSections)
            ]
        ];
        $studentCursor = getStudentsCollection()->find(
            $studentQuery,
            [
                'projection' => [
                    'first_name' => 1,
                    'firstname' => 1,
                    'firstName' => 1,
                    'last_name' => 1,
                    'lastname' => 1,
                    'lastName' => 1,
                    'full_name' => 1,
                    'fullname' => 1,
                    'name' => 1,
                    'student_number' => 1,
                    'student_id' => 1,
                    'studentId' => 1,
                    'studentID' => 1,
                    'id_number' => 1,
                    'school_id' => 1,
                    'id' => 1,
                    'department' => 1,
                    'dept' => 1,
                    'program' => 1,
                    'academic_program' => 1,
                    'academicProgram' => 1,
                    'course' => 1,
                    'section' => 1,
                    'section_name' => 1,
                    'class_section' => 1,
                    'year_section' => 1,
                    'documents_complete' => 1,
                    'documents_approval_status' => 1,
                    'documents_uploaded_at' => 1,
                    'documents_reviewed_at' => 1,
                    'documents_reviewed_by' => 1,
                    'updated_at' => 1,
                    'location_tracking_active' => 1,
                    'tracking_active' => 1,
                    'location_shared_with_adviser' => 1,
                    'location_shared_department' => 1,
                    'tracking_started_at' => 1,
                    'last_location_update' => 1,
                    'location_updated_at' => 1
                ],
                'sort' => ['_id' => -1]
            ]
        );

        foreach ($studentCursor as $studentDocument) {
            $student = json_decode(
                json_encode($studentDocument, JSON_INVALID_UTF8_SUBSTITUTE),
                true
            );
            if (
                !is_array($student) ||
                !adviserStudentMatchesProgramSection($student, $assignedProgramSections)
            ) {
                continue;
            }

            $studentName = adviserNotificationStudentName($student);
            $studentId = '';
            foreach ($identifierFields as $field) {
                $identifier = adviserNotificationIdentifier($student[$field] ?? '');
                if ($identifier === '') {
                    continue;
                }

                $studentByIdentifier[strtolower($identifier)] = [
                    'name' => $studentName,
                    'student_id' => $identifier
                ];
                if ($studentId === '') {
                    $studentId = $identifier;
                }
            }

            $studentHref = $studentId !== ''
                ? 'adviser_student_documents.php?student_id=' . rawurlencode($studentId)
                : 'adviser_documents.php';
            $documentsComplete = adviserNotificationIsComplete(
                $student['documents_complete'] ?? false
            );
            $documentsUploadedAt = adviserNotificationFirstTimestamp(
                $studentDocument['documents_uploaded_at'] ?? null,
                $studentDocument['updated_at'] ?? null
            );
            if ($documentsComplete && $documentsUploadedAt !== '') {
                $completionEventKey = adviserNotificationTimestamp(
                    $studentDocument['documents_uploaded_at'] ?? null
                );
                adviserAppendNotification(
                    $notifications,
                    'documents-complete-'
                        . ($studentId !== '' ? $studentId : (string)$studentDocument['_id'])
                        . ($completionEventKey !== '' ? '-' . $completionEventKey : ''),
                    'documents_complete',
                    'Documents completed',
                    $studentName . ' completed the required document uploads.',
                    $studentHref,
                    $documentsUploadedAt
                );
            }

            $approvalStatus = strtolower(trim((string)($student['documents_approval_status'] ?? '')));
            $documentsReviewedAt = adviserNotificationTimestamp(
                $studentDocument['documents_reviewed_at'] ?? null
            );
            if ($approvalStatus === 'approved' && $documentsReviewedAt !== '') {
                $reviewedBy = trim((string)($student['documents_reviewed_by'] ?? ''));
                $approver = $reviewedBy !== '' ? $reviewedBy : 'an administrator';
                adviserAppendNotification(
                    $notifications,
                    'documents-approved-' . ($studentId !== '' ? $studentId : (string)$studentDocument['_id'])
                        . '-' . $documentsReviewedAt,
                    'documents_approved',
                    'Documents approved',
                    $studentName . '\'s documents were approved by ' . $approver . '.',
                    $studentHref,
                    $documentsReviewedAt
                );
            }

            $locationIsShared = adviserNotificationIsActive(
                $student['location_shared_with_adviser'] ?? false
            ) && strcasecmp(
                trim((string)($student['location_shared_department'] ?? '')),
                $department
            ) === 0;
            $trackingIsActive = adviserNotificationIsActive(
                $student['location_tracking_active'] ?? $student['tracking_active'] ?? false
            );
            $trackingEventKey = adviserNotificationTimestamp(
                $studentDocument['tracking_started_at'] ?? null
            );
            $trackingStartedAt = adviserNotificationFirstTimestamp(
                $studentDocument['tracking_started_at'] ?? null,
                $studentDocument['last_location_update'] ?? null,
                $studentDocument['location_updated_at'] ?? null
            );
            if (
                $trackingIsActive &&
                $locationIsShared &&
                $trackingStartedAt !== ''
            ) {
                $trackingIdentifier = $studentId !== ''
                    ? $studentId
                    : adviserNotificationIdentifier($studentDocument['_id'] ?? '');
                adviserAppendNotification(
                    $notifications,
                    'live-tracking-' . $trackingIdentifier
                        . ($trackingEventKey !== '' ? '-' . $trackingEventKey : ''),
                    'live_tracking',
                    'Student is live tracking',
                    $studentName . ' is currently sharing live location with you.',
                    'adviserpage.php#trackingStudentsTitle',
                    $trackingStartedAt
                );
            }
        }

        $deploymentsCollection = $conn->selectCollection('deployments');
        $pendingRequests = $deploymentsCollection->find(
            ['status' => new MongoDB\BSON\Regex('^\\s*pending\\s*$', 'i')],
            ['sort' => ['created_at' => -1, '_id' => -1], 'limit' => 200]
        );

        foreach ($pendingRequests as $request) {
            $studentId = adviserNotificationIdentifier(
                $request['student_id']
                ?? $request['student_number']
                ?? $request['studentId']
                ?? $request['studentID']
                ?? ''
            );
            if ($studentId === '') {
                continue;
            }

            $student = $studentByIdentifier[strtolower($studentId)] ?? null;
            if ($student === null) {
                continue;
            }

            $companyName = trim((string)(
                $request['company_name']
                ?? $request['company']
                ?? $request['ojt_company']
                ?? 'OJT Company'
            ));
            adviserAppendNotification(
                $notifications,
                'company-' . adviserNotificationIdentifier($request['_id'] ?? $studentId),
                'company',
                'Student requested an OJT company',
                $student['name'] . ' requested approval for ' . $companyName . '.',
                'adviser_documents.php#company-requests',
                adviserNotificationFirstTimestamp(
                    $request['created_at'] ?? null,
                    $request['_id'] ?? null
                )
            );
        }
    }

    $sectionRequests = $conn->selectCollection('adviser_section_requests')->find(
        ['adviser_id' => $adviserId, 'status' => 'approved'],
        ['sort' => ['reviewed_at' => -1, '_id' => -1], 'limit' => 100]
    );
    foreach ($sectionRequests as $request) {
        $reviewedAt = adviserNotificationTimestamp($request['reviewed_at'] ?? null);
        $program = trim((string)($request['program'] ?? ''));
        $section = trim((string)($request['section'] ?? ''));
        if ($reviewedAt === '' || $program === '' || $section === '') {
            continue;
        }

        $reviewedBy = trim((string)($request['reviewed_by'] ?? ''));
        $approver = $reviewedBy !== '' ? $reviewedBy : 'an administrator';
        $assignmentKey = adviserProgramSectionKey([
            'program' => $program,
            'section' => $section
        ]);
        adviserAppendNotification(
            $notifications,
            'section-approved-' . adviserNotificationIdentifier($request['_id'] ?? ''),
            'section_approved',
            'Program and section approved',
            $approver . ' approved your ' . $program . ' — ' . $section . ' assignment.',
            'adviser_documents.php?assignment=' . rawurlencode($assignmentKey),
            $reviewedAt
        );
    }

    usort($notifications, static function (array $left, array $right): int {
        $leftPriority = ($left['type'] ?? '') === 'password_due' ? 0 : 1;
        $rightPriority = ($right['type'] ?? '') === 'password_due' ? 0 : 1;
        if ($leftPriority !== $rightPriority) {
            return $leftPriority <=> $rightPriority;
        }

        $leftTime = strtotime($left['created_at']) ?: 0;
        $rightTime = strtotime($right['created_at']) ?: 0;
        return $rightTime <=> $leftTime;
    });

    $readCollection = $conn->selectCollection('adviser_notification_reads');
    if ($requestMethod === 'POST') {
        $notificationId = trim((string)($_POST['notification_id'] ?? ''));
        if ($notificationId === '' || strlen($notificationId) > 512) {
            adviserNotificationResponse(false, ['message' => 'Invalid notification.'], 400);
        }

        $isCurrentNotification = false;
        foreach ($notifications as $notification) {
            if (hash_equals($notification['id'], $notificationId)) {
                $isCurrentNotification = true;
                break;
            }
        }

        if ($isCurrentNotification) {
            $readCollection->updateOne(
                ['_id' => hash('sha256', $adviserId . "\0" . $notificationId)],
                [
                    '$set' => [
                        'adviser_id' => $adviserId,
                        'notification_id' => $notificationId,
                        'read_at' => gmdate(DateTimeInterface::ATOM)
                    ]
                ],
                ['upsert' => true]
            );
        }
    }

    $notificationIds = array_column($notifications, 'id');
    $readNotificationIds = [];
    if ($notificationIds !== []) {
        $readNotifications = $readCollection->find(
            [
                'adviser_id' => $adviserId,
                'notification_id' => ['$in' => $notificationIds]
            ],
            ['projection' => ['notification_id' => 1]]
        );
        foreach ($readNotifications as $readNotification) {
            $readNotificationId = (string)($readNotification['notification_id'] ?? '');
            if ($readNotificationId !== '') {
                $readNotificationIds[$readNotificationId] = true;
            }
        }
    }

    $notificationCount = 0;
    foreach ($notifications as &$notification) {
        $notification['is_read'] = isset($readNotificationIds[$notification['id']]);
        if (!$notification['is_read']) {
            $notificationCount++;
        }
    }
    unset($notification);

    if ($requestMethod === 'POST') {
        adviserNotificationResponse(true, ['count' => $notificationCount]);
    }

    adviserNotificationResponse(true, [
        'count' => $notificationCount,
        'notifications' => array_slice($notifications, 0, 20)
    ]);
} catch (Throwable $e) {
    error_log('Adviser notification load error: ' . $e->getMessage());
    adviserNotificationResponse(
        false,
        ['message' => 'Unable to load adviser notifications. Please try again.'],
        500
    );
}
