<?php
/* ============================================================
   OJTRACK - HOMEPAGE
   SELF-CONTAINED LOCATION REQUEST + LIVE TRACKING

   MongoDB collections used:
     students
     deployments
     ojt_companies
     ojt_tracking

   Flow:
     ADMIN -> Request Location
           -> STUDENT HOMEPAGE receives notification
           -> STUDENT Accept / Decline
           -> Accept opens browser GPS permission
           -> GPS is watched during 8:00 AM - 5:00 PM
           -> locations are saved to ojt_tracking
============================================================ */

session_start();
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/document_completion.php';

date_default_timezone_set('Asia/Manila');

const OJT_START = '08:00:00';
const OJT_END   = '17:00:00';
const GEOFENCE_RADIUS_METERS = 50;

function jsonOut(bool $success, string $message = '', array $extra = [], int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode(array_merge([
        'success' => $success, 
        'message' => $message
    ], $extra), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function isTrueValue($value): bool
{
    if ($value === true || $value === 1 || $value === '1') return true;
    return is_string($value) && in_array(strtolower(trim($value)), ['true','yes','granted','accepted','active'], true);
}

function valueFrom($doc, array $fields, $default = '')
{
    foreach ($fields as $field) {
        if (is_array($doc) && array_key_exists($field, $doc) && $doc[$field] !== null && trim((string)$doc[$field]) !== '') {
            return $doc[$field];
        }
        if (is_object($doc) && isset($doc->$field) && trim((string)$doc->$field) !== '') {
            return $doc->$field;
        }
    }
    return $default;
}

function oidString($id): string
{
    if ($id instanceof MongoDB\BSON\ObjectId) return (string)$id;
    return (string)$id;
}

function findStudentBySession($students, string $sessionId)
{
    $or = [];
    if ($sessionId !== '') {
        foreach (['student_number','student_id','studentId','studentID','id_number','school_id'] as $field) {
            $or[] = [$field => $sessionId];
        }
    }
    if ($or) {
        $student = $students->findOne(['$or' => $or]);
        if ($student) return $student;
    }

    if (preg_match('/^[a-f0-9]{24}$/i', $sessionId)) {
        return $students->findOne([
            '_id' => new MongoDB\BSON\ObjectId($sessionId)
        ]);
    }

    return null;
}

function passwordChangeNotification($student): ?array
{
    $passwordUpdatedAt = valueFrom(
        $student,
        ['password_updated_at', 'date_created', 'created_at'],
        null
    );
    $timezone = new DateTimeZone('Asia/Manila');

    if ($passwordUpdatedAt instanceof MongoDB\BSON\UTCDateTime) {
        $passwordUpdatedAt = DateTimeImmutable::createFromInterface(
            $passwordUpdatedAt->toDateTime()
        )->setTimezone($timezone);
    } elseif ($passwordUpdatedAt instanceof DateTimeInterface) {
        $passwordUpdatedAt = DateTimeImmutable::createFromInterface(
            $passwordUpdatedAt
        )->setTimezone($timezone);
    } elseif (is_string($passwordUpdatedAt) && trim($passwordUpdatedAt) !== '') {
        $timestamp = strtotime($passwordUpdatedAt);
        $passwordUpdatedAt = $timestamp !== false
            ? (new DateTimeImmutable('@' . $timestamp))->setTimezone($timezone)
            : null;
    } else {
        $passwordUpdatedAt = null;
    }

    if (!$passwordUpdatedAt instanceof DateTimeImmutable) {
        return null;
    }

    $passwordChangeDueAt = $passwordUpdatedAt->modify('+30 days');
    $now = new DateTimeImmutable('now', $timezone);
    if ($now < $passwordChangeDueAt) {
        return null;
    }

    $title = 'Password change required';
    $message = 'Your password is at least 30 days old. Change it in your profile to help secure your account.';
    $href = 'student_profile.php';
    $passwordChangeDueAtIso = $passwordChangeDueAt->format(DateTimeInterface::ATOM);

    return [
        'key' => hash('sha256', $title . "\0" . $message . "\0" . $href . "\0" . $passwordChangeDueAtIso),
        'icon' => '🔒',
        'title' => $title,
        'message' => $message,
        'href' => $href,
        'notified_at' => $passwordChangeDueAt,
        'notified_at_label' => $passwordChangeDueAt->format('M j, Y, g:i A'),
        'notified_at_title' => $passwordChangeDueAt->format('l, F j, Y - g:i:s A T'),
        'date_label' => 'Due since ' . $passwordChangeDueAt->format('M j, Y, g:i A'),
        'date_title' => 'Password change due since ' . $passwordChangeDueAt->format('l, F j, Y - g:i:s A T')
    ];
}

function findStudentByIdentifiers($students, array $input)
{
    $or = [];
    foreach (['student_number','student_id','studentId','studentID','id_number','school_id'] as $field) {
        $v = trim((string)($input[$field] ?? ''));
        if ($v !== '') $or[] = [$field => $v];
    }
    $mongoId = trim((string)($input['mongo_id'] ?? ''));
    if ($mongoId !== '' && preg_match('/^[a-fA-F0-9]{24}$/', $mongoId)) {
        try { $or[] = ['_id' => new MongoDB\BSON\ObjectId($mongoId)]; } catch (Throwable $e) {}
    }
    if (!$or) return null;
    return $students->findOne(['$or' => $or]);
}

function findDeployment($deployments, string $studentId)
{
    if ($studentId === '') return null;
    $or = [];
    foreach (['student_number','student_id','studentId','studentID','id_number','school_id'] as $field) {
        $or[] = [$field => $studentId];
    }
    return $deployments->findOne(['$or' => $or], ['sort' => ['_id' => -1]]);
}

function companyNameFromDeployment($deployment, $student): string
{
    // OJTRACK accepts the common company field names used by the
    // deployment and student documents. It also handles a company
    // value stored as an array/object.
    $fields = [
        'company_name','companyName','companyNameSelected',
        'assigned_company','assignedCompany',
        'deployment_company','deploymentCompany',
        'ojt_company','ojtCompany',
        'chosen_ojt_company','chosenOjtCompany',
        'chosen_company','chosenCompany',
        'selected_ojt_company','selectedOjtCompany',
        'selected_company','selectedCompany',
        'preferred_company','preferredCompany',
        'company'
    ];

    $extract = function ($value) use (&$extract): string {
        if ($value === null) return '';
        if (is_string($value) || is_numeric($value)) return trim((string)$value);
        if (is_object($value)) {
            $value = json_decode(json_encode($value), true) ?: [];
        }
        if (is_array($value)) {
            foreach ([
                'company_name','companyName','name','title','display_name','displayName',
                'chosen_ojt_company','chosenOjtCompany','chosen_company','chosenCompany',
                'selected_company','selectedCompany','company'
            ] as $nested) {
                if (array_key_exists($nested, $value)) {
                    $result = $extract($value[$nested]);
                    if ($result !== '') return $result;
                }
            }
        }
        return '';
    };

    foreach ([$deployment, $student] as $source) {
        if ($source === null) continue;
        foreach ($fields as $field) {
            $value = null;
            if (is_array($source) && array_key_exists($field, $source)) {
                $value = $source[$field];
            } elseif (is_object($source) && isset($source->$field)) {
                $value = $source->$field;
            }
            $name = $extract($value);
            if ($name !== '') return $name;
        }
    }

    return '';
}

function getCompanyCoordinates($companies, string $companyName): array
{
    if ($companyName === '') return [null, null];
    $company = $companies->findOne(['company_name' => $companyName]);
    if (!$company) {
        $company = $companies->findOne([
            '$or' => [
                ['company' => $companyName],
                ['name' => $companyName]
            ]
        ]);
    }
    if (!$company) return [null, null];

    $lat = valueFrom($company, ['company_latitude','company_lat','latitude','lat'], null);
    $lng = valueFrom($company, ['company_longitude','company_lng','longitude','lng','lon'], null);
    return [is_numeric($lat) ? (float)$lat : null, is_numeric($lng) ? (float)$lng : null];
}

function getTrackingCompanyId($companies, string $companyName, $deployment, $student)
{
    foreach ([$deployment, $student] as $source) {
        $companyId = valueFrom($source, ['company_id', 'companyId'], null);
        if ($companyId instanceof MongoDB\BSON\ObjectId) return $companyId;
        if (is_string($companyId) && trim($companyId) !== '') return trim($companyId);
    }

    if ($companyName === '') return null;
    $company = $companies->findOne([
        '$or' => [
            ['company_name' => $companyName],
            ['company' => $companyName],
            ['name' => $companyName]
        ]
    ]);
    return $company['_id'] ?? null;
}

function distanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $earth = 6371000;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return $earth * (2 * atan2(sqrt($a), sqrt(max(0, 1 - $a))));
}

function inOjtHours(): bool
{
    $now = date('H:i:s');
    return $now >= OJT_START && $now < OJT_END;
}

function normalizeRequest($value): string
{
    $v = strtolower(trim((string)$value));
    if (in_array($v, ['accepted','approved','granted'], true)) return 'Accepted';
    if (in_array($v, ['declined','denied','rejected'], true)) return 'Declined';
    if (in_array($v, ['requested','pending','request','1','true'], true)) return 'Requested';
    return '';
}

function isDeployedStudent($student, $deployment): bool
{
    $studentStatus = strtolower(trim((string)valueFrom(
        $student,
        ['ojt_status','deployment_status'],
        ''
    )));
    $deploymentStatus = strtolower(trim((string)valueFrom(
        $deployment,
        ['status','deployment_status'],
        ''
    )));

    return in_array($studentStatus, ['deployed','ready to ojt','ready'], true) ||
        in_array($deploymentStatus, ['approved','deployed'], true);
}

try {
    $students = getStudentsCollection();
    $deployments = $conn->selectCollection('deployments');
    $companies = $conn->selectCollection('ojt_companies');
    $tracking = $conn->selectCollection('ojt_tracking');
    $documentRecords = getDocumentsCollection();
    $documentRequirements = $conn->selectCollection('document_requirements');
    $announcementsCollection = $conn->selectCollection('announcements');
} catch (Throwable $e) {
    if (isset($_GET['api'])) jsonOut(false, 'MongoDB connection error: ' . $e->getMessage(), [], 500);
    die('MongoDB connection error.');
}

/* ============================================================
   AJAX API - STUDENT
============================================================ */
if (isset($_GET['api'])) {
    $api = strtolower(trim((string)$_GET['api']));

    if (!isset($_SESSION['student_id'])) {
        jsonOut(false, 'Student session not found. Please login again.', [], 401);
    }

    $sessionStudentId = (string)$_SESSION['student_id'];
    $student = findStudentBySession($students, $sessionStudentId);
    if (!$student) jsonOut(false, 'Student record not found.', [], 404);
    if (isset($student['profile_completed']) && $student['profile_completed'] === false) {
        jsonOut(false, 'Complete your student profile before continuing.', ['profile_incomplete' => true], 403);
    }

    $canonicalStudentId = trim((string)valueFrom($student, ['student_number','student_id','studentId','studentID','id_number','school_id'], $sessionStudentId));
    $deployment = findDeployment($deployments, $canonicalStudentId);
    $companyName = companyNameFromDeployment($deployment, $student);

    if ($api === 'password_change_status') {
        $passwordChangeNotification = passwordChangeNotification($student);
        if ($passwordChangeNotification !== null) {
            $passwordChangeNotification['notified_at'] = $passwordChangeNotification['notified_at']
                ->format(DateTimeInterface::ATOM);
        }

        jsonOut(true, '', [
            'password_change_notification' => $passwordChangeNotification
        ]);
    }

    if ($api === 'tracking_status') {
        $request = normalizeRequest(valueFrom($student, ['tracking_request','location_request_status'], ''));
        $permission = isTrueValue(valueFrom($student, ['location_permission'], false));
        $active = isTrueValue(valueFrom($student, ['location_tracking_active','tracking_active'], false));
        $deployed = isDeployedStudent($student, $deployment);
        $withinOjtHours = inOjtHours();
        if ($active && (!$withinOjtHours || !$permission || !$deployed)) {
            $now = new MongoDB\BSON\UTCDateTime();
            $stopMessage = !$withinOjtHours
                ? 'OJT hours ended'
                : (!$permission ? 'Location permission revoked' : 'Deployment inactive');
            $students->updateOne(
                ['_id' => $student['_id']],
                ['$set' => [
                    'location_tracking_active' => false,
                    'tracking_active' => false,
                    'tracking_status' => 'Stopped',
                    'last_tracking_status' => $stopMessage
                ]]
            );
            $latestToClose = $tracking->findOne(
                [
                    '$or' => [
                        ['student_mongo_id' => $student['_id']],
                        ['student_id' => $canonicalStudentId]
                    ]
                ],
                ['sort' => ['timestamp' => -1, '_id' => -1]]
            );
            if ($latestToClose) {
                $tracking->updateOne(
                    ['_id' => $latestToClose['_id']],
                    ['$set' => [
                        'tracking_status' => 'Stopped',
                        'tracking_active' => false,
                        'status' => 'stopped',
                        'time_ended' => $now,
                        'last_updated' => $now
                    ]]
                );
            }
            $active = false;
        } elseif (!$active && $permission && $deployed && $withinOjtHours) {
            $now = new MongoDB\BSON\UTCDateTime();
            $students->updateOne(
                ['_id' => $student['_id']],
                ['$set' => [
                    'location_tracking_active' => true,
                    'tracking_active' => true,
                    'tracking_started_at' => $now,
                    'tracking_status' => 'Tracking',
                    'last_tracking_status' => 'Tracking active'
                ]]
            );
            $active = true;
        }
        try {
            $latest = $tracking->findOne(
                [
                    '$or' => [
                        ['student_mongo_id' => $student['_id']],
                        ['student_id' => $canonicalStudentId]
                    ]
                ],
                ['sort' => ['timestamp' => -1, '_id' => -1]]
            );
        } catch (Throwable $e) {
            error_log('Student tracking status fetch failed: ' . $e->getMessage());
            jsonOut(false, 'Unable to fetch tracking status from the database.', [], 500);
        }

        jsonOut(true, '', [
            'student_id' => $canonicalStudentId,
            'request_status' => strtolower($request),
            'tracking_request' => $request,
            'location_permission' => $permission,
            'tracking_active' => $active,
            'company_name' => $companyName,
            'latest_tracking' => $latest ? [
                'latitude' => isset($latest['latitude']) ? (float)$latest['latitude'] : null,
                'longitude' => isset($latest['longitude']) ? (float)$latest['longitude'] : null,
                'tracking_status' => (string)valueFrom($latest, ['tracking_status', 'status'], ''),
                'geoference_status' => (string)valueFrom($latest, ['geoference_status', 'geofence_status'], ''),
                'distance_from_company' => isset($latest['distance_from_company'])
                    ? (float)$latest['distance_from_company']
                    : (isset($latest['distance_meters']) ? (float)$latest['distance_meters'] : null),
                'last_updated' => $latest['last_updated'] ?? ($latest['timestamp'] ?? null)
            ] : null,
            'within_ojt_hours' => $withinOjtHours,
            'ojt_start' => OJT_START,
            'ojt_end' => OJT_END
        ]);
    }

    if ($api === 'respond_tracking') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonOut(false, 'Invalid request method.', [], 405);
        $action = strtolower(trim((string)($_POST['action'] ?? '')));
        $now = new MongoDB\BSON\UTCDateTime();

        $currentRequest = normalizeRequest(valueFrom($student, ['tracking_request','location_request_status'], ''));
        if ($currentRequest !== 'Requested') {
            jsonOut(false, 'There is no active location request.', [], 400);
        }

        if ($action === 'accept') {
            $students->updateOne(
                ['_id' => $student['_id']],
                ['$set' => [
                    'tracking_request' => 'Accepted',
                    'location_request_status' => 'Accepted',
                    'location_permission' => false,
                    'location_tracking_active' => false,
                    'tracking_active' => false,
                    'tracking_response_at' => $now,
                    'tracking_response' => 'Accepted'
                ]]
            );
            jsonOut(true, 'Location request accepted. Please allow GPS access in your browser.', [
                'response' => 'accepted',
                'permission_pending' => true
            ]);
        }

        if ($action === 'decline') {
            $students->updateOne(
                ['_id' => $student['_id']],
                ['$set' => [
                    'tracking_request' => 'Declined',
                    'location_request_status' => 'Declined',
                    'location_permission' => false,
                    'location_tracking_active' => false,
                    'tracking_active' => false,
                    'tracking_response_at' => $now,
                    'tracking_response' => 'Declined'
                ]]
            );
            jsonOut(true, 'Location tracking request declined.', ['response' => 'declined']);
        }

        jsonOut(false, 'Unknown tracking response.', [], 400);
    }

    if ($api === 'permission') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonOut(false, 'Invalid request method.', [], 405);
        $permission = strtolower(trim((string)($_POST['permission'] ?? '')));
        $now = new MongoDB\BSON\UTCDateTime();

        if ($permission === 'granted') {
            $requestAccepted = normalizeRequest(
                valueFrom($student, ['tracking_request','location_request_status'], '')
            ) === 'Accepted';
            $deployed = isDeployedStudent($student, $deployment);
            if (!$requestAccepted && !$deployed) {
                jsonOut(false, 'The location request has not been accepted.', [], 400);
            }

            $trackingCanStart = $deployed && inOjtHours();
            $trackingStartFields = [];
            if (!isTrueValue(valueFrom($student, ['location_tracking_active','tracking_active'], false))) {
                $trackingStartFields['tracking_started_at'] = $now;
            }

            $students->updateOne(
                ['_id' => $student['_id']],
                ['$set' => [
                    'location_permission' => true,
                    'location_permission_at' => $now,
                    'tracking_request' => 'Accepted',
                    'location_request_status' => 'Accepted',
                    'tracking_response' => 'Accepted',
                    'location_tracking_active' => $trackingCanStart,
                    'tracking_active' => $trackingCanStart,
                    'last_tracking_status' => $trackingCanStart ? 'Tracking active' : 'Waiting for OJT hours'
                ] + $trackingStartFields]
            );

            jsonOut(true, 'Location permission granted.', [
                'permission' => true,
                'tracking_active' => $trackingCanStart
            ]);
        }

        if ($permission === 'denied') {
            $students->updateOne(
                ['_id' => $student['_id']],
                ['$set' => [
                    'location_permission' => false,
                    'location_tracking_active' => false,
                    'tracking_active' => false,
                    'tracking_response' => 'Browser location permission denied',
                    'tracking_response_at' => $now,
                    'last_tracking_status' => 'Permission denied'
                ]]
            );
            jsonOut(true, 'Location permission denied.', ['permission' => false, 'tracking_active' => false]);
        }

        jsonOut(false, 'Invalid permission value.', [], 400);
    }

    if ($api === 'location') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonOut(false, 'Invalid request method.', [], 405);

        if (!inOjtHours()) {
            $now = new MongoDB\BSON\UTCDateTime();
            $students->updateOne(['_id' => $student['_id']], ['$set' => [
                'location_tracking_active' => false,
                'tracking_active' => false,
                'tracking_status' => 'Stopped',
                'last_tracking_status' => 'OJT hours ended'
            ]]);
            $latest = $tracking->findOne(
                [
                    '$or' => [
                        ['student_mongo_id' => $student['_id']],
                        ['student_id' => $canonicalStudentId]
                    ]
                ],
                ['sort' => ['timestamp' => -1, '_id' => -1]]
            );
            if ($latest) {
                $tracking->updateOne(
                    ['_id' => $latest['_id']],
                    ['$set' => [
                        'tracking_status' => 'Stopped',
                        'status' => 'stopped',
                        'time_ended' => $now,
                        'last_updated' => $now
                    ]]
                );
            }
            jsonOut(true, 'Tracking is closed outside OJT hours.', ['tracking' => false, 'stop_tracking' => true]);
        }

        if (!isTrueValue(valueFrom($student, ['location_permission'], false))) {
            jsonOut(false, 'Student has not granted location permission.', ['tracking' => false], 403);
        }

        if (!isDeployedStudent($student, $deployment)) {
            jsonOut(false, 'Student is not currently deployed.', ['tracking' => false], 400);
        }

        $lat = $_POST['latitude'] ?? null;
        $lng = $_POST['longitude'] ?? null;
        $accuracy = $_POST['accuracy'] ?? null;
        $deviceType = $_POST['device_type'] ?? 'unspecified';

        if (!is_numeric($lat) || !is_numeric($lng)) jsonOut(false, 'Invalid latitude or longitude.', [], 400);
        if (!in_array($deviceType, ['computer', 'mobile', 'unspecified'], true)) {
            jsonOut(false, 'Invalid tracking device type.', [], 400);
        }
        $lat = (float)$lat;
        $lng = (float)$lng;
        $accuracy = is_numeric($accuracy) ? (float)$accuracy : null;
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) jsonOut(false, 'Coordinates are out of range.', [], 400);

        [$companyLat, $companyLng] = getCompanyCoordinates($companies, $companyName);
        $distance = null;
        $inside = null;
        if ($companyLat !== null && $companyLng !== null) {
            $distance = distanceMeters($lat, $lng, $companyLat, $companyLng);
            $inside = $distance <= GEOFENCE_RADIUS_METERS;
        }

        $now = new MongoDB\BSON\UTCDateTime();
        $trackingStart = $student['tracking_started_at'] ?? $now;
        $geoferenceStatus = $inside === true ? 'Inside' : ($inside === false ? 'Outside' : 'Unavailable');
        $trackingStatus = $inside === true
            ? 'Inside company area'
            : ($inside === false ? 'Outside company area' : 'Tracking active');
        $companyId = getTrackingCompanyId($companies, $companyName, $deployment, $student);
        $session = $client->startSession();
        $session->startTransaction();
        try {
            $tracking->insertOne([
                'student_id' => $canonicalStudentId,
                'student_mongo_id' => $student['_id'],
                'company_id' => $companyId,
                'latitude' => $lat,
                'longitude' => $lng,
                'permission' => true,
                'location_permission' => true,
                'tracking_status' => $trackingStatus,
                'tracking_active' => true,
                'status' => 'tracking',
                'distance_from_company' => $distance,
                'distance_meters' => $distance,
                'geoference_status' => $geoferenceStatus,
                'geofence_status' => $geoferenceStatus,
                'inside_company' => $inside,
                'inside_company_radius' => $inside,
                'tracking_date' => date('Y-m-d'),
                'time_started' => $trackingStart,
                'time_ended' => null,
                'last_updated' => $now,
                'timestamp' => $now,
                'date' => date('Y-m-d'),
                'accuracy' => $accuracy,
                'tracking_device' => $deviceType,
                'company_name' => $companyName,
                'company_latitude' => $companyLat,
                'company_longitude' => $companyLng
            ], ['session' => $session]);

            $updateResult = $students->updateOne(
                ['_id' => $student['_id']],
                ['$set' => [
                    'latitude' => $lat,
                    'longitude' => $lng,
                    'current_latitude' => $lat,
                    'current_longitude' => $lng,
                    'location_permission' => true,
                    'location_tracking_active' => true,
                    'tracking_started_at' => $trackingStart,
                    'tracking_status' => 'Tracking',
                    'last_location_update' => $now,
                    'last_tracking_status' => $trackingStatus,
                    'last_tracking_message' => $inside === true ? 'Student is within the company geofence.' : ($inside === false ? 'Student is outside the company geofence.' : 'Company coordinates unavailable.'),
                    'distance_from_company_meters' => $distance,
                    'inside_company_radius' => $inside,
                    'tracking_date' => date('Y-m-d'),
                    'tracking_device' => $deviceType
                ]],
                ['session' => $session]
            );
            if ($updateResult->getMatchedCount() !== 1) {
                throw new RuntimeException('The student tracking state could not be updated.');
            }
            $session->commitTransaction();
        } catch (Throwable $e) {
            try {
                $session->abortTransaction();
            } catch (Throwable $abortError) {
                error_log('Unable to abort location update transaction: ' . $abortError->getMessage());
            }
            error_log('Student tracking update failed: ' . $e->getMessage());
            jsonOut(false, 'Unable to save the location to the tracking table and student record.', [], 500);
        }

        jsonOut(true, 'Location saved.', [
            'tracking' => true,
            'latitude' => $lat,
            'longitude' => $lng,
            'accuracy' => $accuracy,
            'distance_meters' => $distance,
            'inside_company' => $inside,
            'server_time' => date('Y-m-d H:i:s')
        ]);
    }

    if ($api === 'document_review_status') {
        $documentsApprovalStatus = strtolower(trim((string)valueFrom(
            $student,
            ['documents_approval_status'],
            'pending'
        )));
        $reviewNotification = null;
        if ($documentsApprovalStatus === 'rejected') {
            $reviewedAt = $student['documents_reviewed_at'] ?? null;
            if ($reviewedAt instanceof MongoDB\BSON\UTCDateTime) {
                $reviewedAt = DateTimeImmutable::createFromInterface(
                    $reviewedAt->toDateTime()
                )->setTimezone(new DateTimeZone('Asia/Manila'));
            } elseif ($reviewedAt instanceof DateTimeInterface) {
                $reviewedAt = DateTimeImmutable::createFromInterface(
                    $reviewedAt
                )->setTimezone(new DateTimeZone('Asia/Manila'));
            } elseif (is_string($reviewedAt) && trim($reviewedAt) !== '') {
                $reviewTimestamp = strtotime($reviewedAt);
                $reviewedAt = $reviewTimestamp !== false
                    ? (new DateTimeImmutable('@' . $reviewTimestamp))
                        ->setTimezone(new DateTimeZone('Asia/Manila'))
                    : null;
            }

            if ($reviewedAt instanceof DateTimeImmutable) {
                $disapprovedDocument = trim((string)valueFrom(
                    $student,
                    ['documents_disapproved_document'],
                    ''
                ));
                $disapprovedRequirementId = trim((string)valueFrom(
                    $student,
                    ['documents_disapproved_requirement_id'],
                    ''
                ));
                $title = $disapprovedDocument !== ''
                    ? 'Document disapproved: ' . $disapprovedDocument
                    : 'Documents need changes';
                $message = trim((string)valueFrom(
                    $student,
                    ['documents_review_note'],
                    ''
                )) ?: 'Please review the feedback and re-upload the disapproved document.';
                $href = 'documents.php';
                if (preg_match('/^[a-f0-9]{24}$/i', $disapprovedRequirementId)) {
                    $href .= '#requirement-card_' . rawurlencode($disapprovedRequirementId);
                }
                $reviewedAtIso = $reviewedAt->format(DateTimeInterface::ATOM);

                $reviewNotification = [
                    'key' => hash(
                        'sha256',
                        $title . "\0" . $message . "\0" . $href . "\0" . $reviewedAtIso
                    ),
                    'title' => $title,
                    'message' => $message,
                    'href' => $href,
                    'notified_at' => $reviewedAtIso,
                    'notified_at_label' => $reviewedAt->format('M j, Y, g:i A'),
                    'notified_at_title' => $reviewedAt->format('l, F j, Y - g:i:s A T')
                ];
            }
        }

        jsonOut(true, '', [
            'documents_approval_status' => $documentsApprovalStatus,
            'document_review_notification' => $reviewNotification
        ]);
    }

    if ($api === 'documents') {
        $complete = hasCompletedRequiredDocuments(
            $canonicalStudentId,
            $documentRecords,
            $documentRequirements
        );
        $documentsApprovalStatus = strtolower(trim((string)valueFrom(
            $student,
            ['documents_approval_status'],
            'pending'
        )));
        jsonOut(true, '', [
            'documents_complete' => $complete,
            'documents_approved' => $documentsApprovalStatus === 'approved',
            'documents_approval_status' => $documentsApprovalStatus
        ]);
    }

    jsonOut(false, 'Unknown API action.', [], 404);
}

/* ============================================================
   NORMAL PAGE DATA
============================================================ */
if (!isset($_SESSION['student_id'])) {
    header('Location: ../main_login.php');
    exit();
}

$studentId = (string)$_SESSION['student_id'];
$userDoc = findStudentBySession($students, $studentId);
if (!$userDoc) {
    session_unset();
    session_destroy();
    header('Location: ../main_login.php');
    exit();
}
if (isset($userDoc['profile_completed']) && $userDoc['profile_completed'] === false) {
    header('Location: ../complete_student_profile.php');
    exit();
}

$user = json_decode(json_encode($userDoc), true) ?: [];
$canonicalStudentId = (string)valueFrom($user, ['student_number','student_id','studentId','studentID','id_number','school_id'], $studentId);
$deployment = findDeployment($deployments, $canonicalStudentId);
$deploymentArray = $deployment ? (json_decode(json_encode($deployment), true) ?: []) : [];
$deploymentStatus = (string)valueFrom($deploymentArray, ['status','deployment_status'], valueFrom($user, ['ojt_status','deployment_status'], ''));
$companyName = companyNameFromDeployment($deploymentArray, $user);
if ($companyName === '') $companyName = 'Company name unavailable';
$homepageAnnouncements = [];
$announcementsLoadFailed = false;
$validEventDate = static function (string $value): bool {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Asia/Manila'));
    $errors = DateTimeImmutable::getLastErrors();
    return $date !== false &&
        ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) &&
        $date->format('Y-m-d') === $value;
};
$toManilaDateTime = static function ($value): ?DateTimeImmutable {
    try {
        if ($value instanceof MongoDB\BSON\UTCDateTime) {
            return DateTimeImmutable::createFromMutable($value->toDateTime())
                ->setTimezone(new DateTimeZone('Asia/Manila'));
        }
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)
                ->setTimezone(new DateTimeZone('Asia/Manila'));
        }
        if (is_string($value) && trim($value) !== '') {
            return (new DateTimeImmutable($value, new DateTimeZone('Asia/Manila')))
                ->setTimezone(new DateTimeZone('Asia/Manila'));
        }
    } catch (Throwable $e) {
        return null;
    }

    return null;
};

try {
    $announcementDocuments = iterator_to_array(
        $announcementsCollection->find(
            ['active' => true],
            ['sort' => ['created_at' => -1]]
        ),
        false
    );

    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    foreach ($announcementDocuments as $announcementDocument) {
        $announcementId = (string)($announcementDocument['_id'] ?? '');
        $type = ($announcementDocument['type'] ?? '') === 'event' ? 'event' : 'announcement';
        $legacyEventDate = trim((string)($announcementDocument['event_date'] ?? ''));
        $eventStart = $toManilaDateTime($announcementDocument['event_start'] ?? null);
        $eventEnd = $toManilaDateTime($announcementDocument['event_end'] ?? null);
        $eventDate = $eventStart
            ? $eventStart->format('Y-m-d')
            : ($validEventDate($legacyEventDate) ? $legacyEventDate : '');
        $eventDateLabel = '';
        if ($eventStart) {
            $eventDateLabel = $eventStart->format('M j, Y');
        } elseif ($validEventDate($legacyEventDate)) {
            $legacyDate = DateTimeImmutable::createFromFormat(
                '!Y-m-d',
                $legacyEventDate,
                new DateTimeZone('Asia/Manila')
            );
            $eventDateLabel = $legacyDate ? $legacyDate->format('M j, Y') : '';
        }
        $eventStatus = '';
        if ($type === 'event' && $eventStart && $eventEnd) {
            if ($now < $eventStart) {
                $eventStatus = 'Upcoming';
            } elseif ($now <= $eventEnd) {
                $eventStatus = 'Happening now';
            } else {
                $eventStatus = 'Ended';
            }
        }
        $homepageAnnouncement = [
            'id' => $announcementId,
            'type' => $type,
            'title' => trim((string)($announcementDocument['title'] ?? 'Announcement')),
            'message' => trim((string)($announcementDocument['message'] ?? '')),
            'event_date' => $type === 'event' ? $eventDate : '',
            'event_date_label' => $type === 'event' ? $eventDateLabel : '',
            'event_start' => $type === 'event' && $eventStart ? $eventStart->format(DateTimeInterface::ATOM) : '',
            'event_end' => $type === 'event' && $eventEnd ? $eventEnd->format(DateTimeInterface::ATOM) : '',
            'event_start_label' => $type === 'event' && $eventStart ? $eventStart->format('g:i A') : '',
            'event_end_label' => $type === 'event' && $eventEnd ? $eventEnd->format('g:i A') : '',
            'event_status' => $eventStatus
        ];
        $homepageAnnouncements[] = $homepageAnnouncement;
    }
} catch (Throwable $e) {
    error_log('Student homepage announcement load failed: ' . $e->getMessage());
    $announcementsLoadFailed = true;
}

$assignedCompanyName = $deploymentArray !== [] && $companyName !== 'Company name unavailable'
    ? $companyName
    : '';

$firstName = (string)valueFrom($user, ['first_name','firstname','firstName'], '');
$lastName = (string)valueFrom($user, ['last_name','lastname','lastName'], '');
$displayName = trim($firstName . ' ' . $lastName);
if ($displayName === '') $displayName = (string)valueFrom($user, ['full_name','fullname','name'], 'Student');

$avatar = '';
$hasProfilePicture = false;

$profilePicture = trim((string)valueFrom($user, ['profile', 'profile_picture', 'profile_image'], ''));
if ($profilePicture !== '') {
    $profileFilename = basename(str_replace('\\', '/', $profilePicture));
    $profilePictureDiskPath = dirname(__DIR__) . '/uploads/profile_pictures/' . $profileFilename;
    if (is_file($profilePictureDiskPath)) {
        $avatar = '../uploads/profile_pictures/' . rawurlencode($profileFilename);
        $hasProfilePicture = true;
    }
}

if ($avatar === '' && !empty($user['avatar'])) {
    $file = basename((string)$user['avatar']);
    if (is_file(__DIR__ . '/uploads/avatars/' . $file)) {
        $avatar = 'uploads/avatars/' . rawurlencode($file);
        $hasProfilePicture = true;
    } elseif (is_file(__DIR__ . '/' . $file)) {
        $avatar = rawurlencode($file);
        $hasProfilePicture = true;
    }
}

$trackingRequest = normalizeRequest(valueFrom($user, ['tracking_request','location_request_status'], ''));
$locationPermission = isTrueValue(valueFrom($user, ['location_permission'], false));
$trackingActive = isTrueValue(valueFrom($user, ['location_tracking_active','tracking_active'], false));
$studentIsDeployed = isDeployedStudent($user, $deploymentArray);
$trackingWithinOjtHours = inOjtHours();
$trackingModeActive = $studentIsDeployed &&
    $locationPermission &&
    $trackingActive &&
    $trackingWithinOjtHours;
$trackingModeWaiting = $studentIsDeployed && $locationPermission && !$trackingWithinOjtHours;
$trackingModeStarting = $studentIsDeployed &&
    $locationPermission &&
    $trackingWithinOjtHours &&
    !$trackingModeActive;
$documentsComplete = hasCompletedRequiredDocuments(
    $canonicalStudentId,
    $documentRecords,
    $documentRequirements
);
$documentsApprovalStatus = strtolower(trim((string)valueFrom(
    $user,
    ['documents_approval_status'],
    'pending'
)));
$documentsApproved = $documentsApprovalStatus === 'approved' && $documentsComplete;
$selfMonitoringDocuments = [];
$selfMonitoringDocumentsLoadFailed = false;

try {
        $documentIdentityValues = [];
        foreach ([$studentId, $canonicalStudentId] as $identifier) {
            $identifier = trim((string)$identifier);
            if ($identifier !== '') {
                $documentIdentityValues[$identifier] = true;
            }
        }

        $documentIdentityFields = [
            'student_id',
            'student_number',
            'studentId',
            'studentID',
            'id',
            'id_number',
            'school_id'
        ];
        foreach ($documentIdentityFields as $field) {
            $identifier = trim((string)($user[$field] ?? ''));
            if ($identifier !== '') {
                $documentIdentityValues[$identifier] = true;
            }
        }

        $documentIdentityClauses = [];
        foreach (array_keys($documentIdentityValues) as $identifier) {
            foreach ($documentIdentityFields as $field) {
                $documentIdentityClauses[] = [$field => $identifier];
                if (ctype_digit($identifier)) {
                    $documentIdentityClauses[] = [$field => (int)$identifier];
                }
            }
        }
        if (
            isset($userDoc['_id']) &&
            $userDoc['_id'] instanceof MongoDB\BSON\ObjectId
        ) {
            $documentIdentityClauses[] = ['student_mongo_id' => $userDoc['_id']];
        }

        $documentIdentityQuery = ['$or' => $documentIdentityClauses];
        $submissionRecordsByRequirement = [];
        foreach ($documentRecords->find(
            [
                '$and' => [
                    $documentIdentityQuery,
                    ['record_type' => 'requirement_submission']
                ]
            ],
            ['sort' => ['date_uploaded' => -1]]
        ) as $submission) {
            $requirementId = (string)($submission['requirement_id'] ?? '');
            if ($requirementId !== '' && !isset($submissionRecordsByRequirement[$requirementId])) {
                $submissionRecordsByRequirement[$requirementId] = (array)$submission;
            }
        }

        $legacyDocumentRecord = $documentRecords->findOne([
            '$and' => [
                $documentIdentityQuery,
                ['record_type' => ['$ne' => 'requirement_submission']]
            ]
        ]);
        $legacyRequirementFiles = (array)($legacyDocumentRecord['custom_requirements'] ?? []);
        $legacyRequirementStatuses = (array)($legacyDocumentRecord['custom_requirement_review_status'] ?? []);

        foreach ($documentRequirements->find(
            ['status' => 'active'],
            [
                'projection' => ['requirement_name' => 1],
                'sort' => ['requirement_name' => 1]
            ]
        ) as $requirement) {
            $requirementId = (string)($requirement['_id'] ?? '');
            if ($requirementId === '') {
                continue;
            }

            $submission = $submissionRecordsByRequirement[$requirementId] ?? [];
            if ($submission !== []) {
                if (strtolower(trim((string)($submission['approval_status'] ?? ''))) !== 'approved') {
                    continue;
                }
                $filePath = trim((string)($submission['file_path'] ?? ''));
            } else {
                if (
                    strtolower(trim((string)($legacyRequirementStatuses[$requirementId] ?? '')))
                    !== 'approved'
                ) {
                    continue;
                }
                $filePath = trim((string)($legacyRequirementFiles[$requirementId] ?? ''));
            }
            if ($filePath === '') {
                continue;
            }

            $requirementName = trim((string)($submission['requirement_name'] ?? ''));
            if ($requirementName === '') {
                $requirementName = trim((string)($requirement['requirement_name'] ?? ''));
            }
            $selfMonitoringDocuments[] = [
                'name' => $requirementName !== '' ? $requirementName : 'Uploaded requirement',
                'filename' => basename(str_replace('\\', '/', $filePath)),
                'file_path' => $filePath
            ];
        }
} catch (Throwable $e) {
    error_log('Student homepage self-monitoring document load error: ' . $e->getMessage());
    $selfMonitoringDocumentsLoadFailed = true;
}

$downloadableTemplates = [];
$templateLoadFailed = false;

try {
    foreach ($documentRequirements->find(
        [],
        [
            'projection' => [
                'requirement_name' => 1,
                'template_file' => 1,
                'status' => 1
            ],
            'sort' => ['requirement_name' => 1]
        ]
    ) as $requirement) {
        $status = strtolower(trim((string)($requirement['status'] ?? 'active')));
        $templatePath = str_replace('\\', '/', trim((string)($requirement['template_file'] ?? '')));
        if (
            $status !== 'active' ||
            $templatePath === '' ||
            !str_starts_with($templatePath, 'uploads/document_templates/') ||
            !isset($requirement['_id'])
        ) {
            continue;
        }

        $downloadableTemplates[] = [
            'id' => (string)$requirement['_id'],
            'name' => trim((string)($requirement['requirement_name'] ?? 'Document Template'))
        ];
    }
} catch (Throwable $e) {
    error_log('Student homepage template load error: ' . $e->getMessage());
    $templateLoadFailed = true;
}

$recommendationProgram = trim((string)valueFrom($user, ['academic_program', 'program', 'course'], ''));
$recommendationProgramKey = strtolower(trim((string)preg_replace('/\s+/', ' ', $recommendationProgram)));
$recommendedCompanies = [];
$recommendationLoadFailed = false;

if ($recommendationProgramKey !== '') {
    try {
        $recommendationRecords = iterator_to_array(
            $conn->selectCollection('ojt_company_recommendations')->find(
                ['program_key' => $recommendationProgramKey],
                ['sort' => ['company_name' => 1]]
            ),
            false
        );

        $companyIds = [];
        foreach ($recommendationRecords as $recommendation) {
            $companyId = trim((string)($recommendation['company_id'] ?? ''));
            if (preg_match('/^[a-fA-F0-9]{24}$/', $companyId)) {
                $companyIds[$companyId] = new MongoDB\BSON\ObjectId($companyId);
            }
        }

        $companiesById = [];
        if ($companyIds !== []) {
            foreach ($conn->selectCollection('company')->find([
                '_id' => ['$in' => array_values($companyIds)]
            ]) as $company) {
                if (isset($company['_id'])) {
                    $companiesById[(string)$company['_id']] = $company;
                }
            }
        }

        foreach ($recommendationRecords as $recommendation) {
            $companyId = (string)($recommendation['company_id'] ?? '');
            $company = $companiesById[$companyId] ?? [];
            $companyName = trim((string)(
                $recommendation['company_name']
                ?? $company['name']
                ?? $company['company_name']
                ?? ''
            ));
            if ($companyName === '') {
                continue;
            }
            $recommendedCompanies[] = [
                'name' => $companyName,
                'address' => trim((string)(
                    $recommendation['company_address']
                    ?? $company['address']
                    ?? $company['company_address']
                    ?? $company['location']
                    ?? $company['full_address']
                    ?? ''
                )),
                'contact' => trim((string)(
                    $recommendation['company_contact']
                    ?? $company['contact']
                    ?? $company['contact_number']
                    ?? $company['phone']
                    ?? $company['email']
                    ?? $company['contact_person']
                    ?? ''
                ))
            ];
        }
    } catch (Throwable $e) {
        error_log('Student homepage company recommendation load error: ' . $e->getMessage());
        $recommendationLoadFailed = true;
    }
}

if (
    isset($userDoc['_id']) &&
    isTrueValue(valueFrom($user, ['documents_complete'], false)) !== $documentsComplete
) {
    $students->updateOne(
        ['_id' => $userDoc['_id']],
        ['$set' => ['documents_complete' => $documentsComplete ? 1 : 0]]
    );
}
$deploy = $deployment;
$deploymentPageUrl = 'deployment.php?student_id=' . rawurlencode($canonicalStudentId);
$homepageNotifications = [];
$notificationDateTime = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
$passwordChangeNotification = passwordChangeNotification($userDoc);
if ($passwordChangeNotification !== null) {
    $homepageNotifications[] = $passwordChangeNotification;
}

if ($trackingRequest === 'requested') {
    $homepageNotifications[] = [
        'icon' => '📍',
        'title' => 'Location access requested',
        'message' => 'Review your administrator’s location request.',
        'href' => '#locationRequest'
    ];
}

if ($documentsApprovalStatus === 'rejected') {
    $disapprovedDocument = trim((string)valueFrom(
        $user,
        ['documents_disapproved_document'],
        ''
    ));
    $disapprovedRequirementId = trim((string)valueFrom(
        $user,
        ['documents_disapproved_requirement_id'],
        ''
    ));
    $documentReviewTime = $userDoc['documents_reviewed_at'] ?? null;
    if ($documentReviewTime instanceof MongoDB\BSON\UTCDateTime) {
        $documentReviewTime = DateTimeImmutable::createFromInterface(
            $documentReviewTime->toDateTime()
        )->setTimezone(new DateTimeZone('Asia/Manila'));
    } elseif ($documentReviewTime instanceof DateTimeInterface) {
        $documentReviewTime = DateTimeImmutable::createFromInterface(
            $documentReviewTime
        )->setTimezone(new DateTimeZone('Asia/Manila'));
    } else {
        $documentReviewTime = $notificationDateTime;
    }

    $documentReviewHref = 'documents.php';
    if (preg_match('/^[a-f0-9]{24}$/i', $disapprovedRequirementId)) {
        $documentReviewHref .= '#requirement-card_' . rawurlencode($disapprovedRequirementId);
    }

    $homepageNotifications[] = [
        'icon' => '⚠️',
        'title' => $disapprovedDocument !== ''
            ? 'Document disapproved: ' . $disapprovedDocument
            : 'Documents need changes',
        'message' => trim((string)valueFrom(
            $user,
            ['documents_review_note'],
            ''
        )) ?: 'Please review the feedback and re-upload the disapproved document.',
        'href' => $documentReviewHref,
        'notified_at' => $documentReviewTime
    ];
} elseif ($documentsApproved) {
    $homepageNotifications[] = [
        'icon' => '✅',
        'title' => 'Find OJT Company unlocked',
        'message' => 'The administrator approved your documents. You can now browse OJT companies.',
        'href' => $deploymentPageUrl
    ];
} elseif ($documentsComplete) {
    $homepageNotifications[] = [
        'icon' => '🕒',
        'title' => 'Documents awaiting review',
        'message' => 'Your complete submission is waiting for approval.',
        'href' => 'documents.php'
    ];
} else {
    $homepageNotifications[] = [
        'icon' => '📄',
        'title' => 'Pass your required documents',
        'message' => 'Complete document submission to unlock OJT deployment.',
        'href' => 'documents.php'
    ];
}

if (trim($deploymentStatus) !== '') {
    $isDeploymentRejected = strtolower(trim($deploymentStatus)) === 'rejected';
    if ($isDeploymentRejected) {
        $rejectionReason = trim((string)valueFrom(
            $deploymentArray,
            ['rejection_reason', 'ojt_rejection_reason'],
            ''
        ));
        $rejectionMessage = 'Your request for ' . $companyName . ' was disapproved.';
        if ($rejectionReason !== '') {
            $rejectionMessage .= ' Reason: ' . $rejectionReason . '.';
        }
        $rejectionMessage .= ' Please choose another OJT company.';

        $deploymentNotificationTime = $notificationDateTime;
        $deploymentRejectedAt = $deployment['rejected_at'] ?? $deployment['updated_at'] ?? null;
        if ($deploymentRejectedAt instanceof MongoDB\BSON\UTCDateTime) {
            $deploymentNotificationTime = DateTimeImmutable::createFromInterface(
                $deploymentRejectedAt->toDateTime()
            )->setTimezone(new DateTimeZone('Asia/Manila'));
        } elseif ($deploymentRejectedAt instanceof DateTimeInterface) {
            $deploymentNotificationTime = DateTimeImmutable::createFromInterface(
                $deploymentRejectedAt
            )->setTimezone(new DateTimeZone('Asia/Manila'));
        }

        $homepageNotifications[] = [
            'icon' => '⚠️',
            'title' => 'OJT company request disapproved',
            'message' => $rejectionMessage,
            'href' => $deploymentPageUrl,
            'notified_at' => $deploymentNotificationTime
        ];
    } else {
        $homepageNotifications[] = [
            'icon' => '🏢',
            'title' => 'OJT deployment: ' . trim($deploymentStatus),
            'message' => $companyName,
            'href' => $documentsApproved ? $deploymentPageUrl : 'documents.php'
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>OJTRACK Homepage</title>
<style>

/* =========================================================
   ROOT
========================================================= */

:root {

    --primary: #145214;
    --primary-light: #1f7a1f;
    --primary-dark: #0d3b0d;
    --primary-soft: #eaf7ea;
    --dark: #102510;
    --text: #253525;
    --muted: #6d7c6d;
    --white: #ffffff;
    --bg: #f7fbf7;
    --border: rgba(20, 82, 20, 0.10);
    --shadow: 0 20px 50px rgba(20, 82, 20, 0.10);
    --radius: 24px;

    --green-dark: var(--primary-dark);
    --green: var(--primary);
    --green-main: var(--primary-light);
    --green-light: var(--primary-light);
    --green-soft: var(--primary-soft);
    --text-dark: var(--dark);
    --text-gray: var(--muted);

    --sidebar-width: 300px;
    --sidebar-peek: 72px;

    --header-height: 76px;

}


/* =========================================================
   RESET
========================================================= */

* {

    margin: 0;

    padding: 0;

    box-sizing: border-box;

    font-family:
        Arial,
        Helvetica,
        sans-serif;

}


html {

    scroll-behavior: smooth;

}


body {

    min-height: 100vh;

    overflow-x: hidden;

    background: var(--bg);
    color: var(--text);
    font-family: Inter, "Segoe UI", Arial, sans-serif;

}


/* =========================================================
   MAIN CONTAINER
========================================================= */

.container {

    min-height: 100vh;

    padding-top:
        var(--header-height);

    position: relative;

}


/* =========================================================
   HEADER
========================================================= */

.header {

    position: fixed;

    top: 0;

    left: 0;

    width: 100%;

    height:
        var(--header-height);

    z-index: 900;

    display: flex;

    align-items: center;

    padding:
        10px 24px;

    color: white;

    background:

        linear-gradient(
            135deg,
            var(--primary-dark),
            var(--primary),
            var(--primary-light)
        );

    box-shadow:

        0 8px 25px
        rgba(20,82,20,0.18);

    overflow: visible;

}


/* Header decorative glow */

.header::before {

    content: "";

    position: absolute;

    width: 250px;

    height: 250px;

    right: -120px;

    top: -160px;

    border-radius: 50%;

    background:
        rgba(255,255,255,0.09);

}


.header::after {

    content: "";

    position: absolute;

    width: 120px;

    height: 120px;

    left: 42%;

    bottom: -90px;

    border-radius: 50%;

    background:
        rgba(255,255,255,0.05);

}


.header-content {

    position: relative;

    z-index: 2;

    display: flex;
    align-items: center;
    justify-content: space-between;
    width: 100%;
    gap: 16px;

}

.header-brand {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
}

.header-brand-logo {

    position: relative;
    flex: 0 0 auto;
    width: 46px;
    height: 46px;
    display: grid;
    place-items: center;
    border: 1px solid rgba(255,255,255,.65);
    border-radius: 50%;
    background: linear-gradient(145deg, #fff, #eaf7ea);
    box-shadow:
        0 8px 20px rgba(0,0,0,.2),
        inset 0 1px 0 rgba(255,255,255,.9);
    transition:
        transform .25s ease,
        box-shadow .25s ease;

}

.header-brand-logo::after {

    content: "";
    position: absolute;
    inset: -5px;
    border: 1px solid rgba(255,255,255,.38);
    border-radius: 50%;
    transition: inset .25s ease, border-color .25s ease;

}

.header-brand-logo img {

    width: 100%;
    height: 100%;
    padding: 3px;
    object-fit: contain;
    border-radius: 50%;

}

.header-brand-logo:hover {

    transform: translateY(-3px) rotate(-5deg) scale(1.06);
    box-shadow:
        0 12px 25px rgba(0,0,0,.25),
        0 0 18px rgba(255,255,255,.2);

}

.header-brand-logo:hover::after {

    inset: -8px;
    border-color: rgba(255,255,255,.7);

}

.header-brand-text {

    transition:
        transform .22s ease,
        filter .22s ease;

}

.header-brand-text h1 {

    margin: 0;
    line-height: 1.12;
    transition: text-shadow .22s ease;

}

.header-brand-text p {

    margin-top: 3px;
    line-height: 1.3;
    transition:
        opacity .22s ease,
        transform .22s ease;

}

.header h1 {

    font-size: 23px;

    font-weight: 800;

    letter-spacing: .5px;

    text-shadow:
        0 3px 7px
        rgba(0,0,0,0.25);

}


.header p {

    margin-top: 3px;

    font-size: 11px;

    opacity: 0.88;

}

.header-actions {
    display: flex;
    align-items: center;
    gap: 9px;
    flex: 0 0 auto;
}

.header-profile-link {
    display: flex;
    align-items: center;
    gap: 9px;
    min-width: 0;
    max-width: 220px;
    padding: 4px 8px 4px 4px;
    border: 1px solid rgba(255,255,255,.2);
    border-radius: 999px;
    color: #fff;
    text-decoration: none;
    transition: background .2s ease, border-color .2s ease;
}

.header-profile-link:hover,
.header-profile-link:focus-visible {
    border-color: rgba(255,255,255,.55);
    background: rgba(255,255,255,.12);
}

.header-profile-link:focus-visible,
.header-action-button:focus-visible,
.header-settings-menu a:focus-visible,
.header-settings-menu button:focus-visible {
    outline: 2px solid #d9fdd9;
    outline-offset: 3px;
}

.header-profile-photo {
    display: block;
    width: 36px;
    height: 36px;
    flex: 0 0 36px;
    border: 2px solid rgba(255,255,255,.8);
    border-radius: 50%;
    object-fit: cover;
    background: #eaf7ea;
    transition: transform .22s ease, box-shadow .22s ease;
}

.header-profile-placeholder {
    display: grid;
    place-items: center;
    overflow: hidden;
    color: #145214;
    background: linear-gradient(145deg, #ffffff, #eaf7ea 65%, #d7efd7);
}

.header-profile-placeholder[hidden] {
    display: none;
}

.header-profile-photo[hidden] {
    display: none;
}

.header-profile-placeholder svg {
    width: 21px;
    height: 21px;
    transition: transform .22s ease;
}

.header-profile-link:hover .header-profile-photo,
.header-profile-link:focus-visible .header-profile-photo {
    transform: scale(1.08);
    box-shadow: 0 0 0 3px rgba(217, 253, 217, .28);
}

.header-profile-link:hover .header-profile-placeholder svg,
.header-profile-link:focus-visible .header-profile-placeholder svg {
    transform: translateY(-1px) scale(1.1);
}

@media (prefers-reduced-motion: reduce) {
    .header-profile-photo,
    .header-profile-placeholder svg {
        transition: none;
    }
}

.header-profile-name {
    overflow: hidden;
    color: #fff;
    font-size: 12px;
    font-weight: 700;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.header-settings-dropdown {
    position: relative;
}

.header-notifications {
    position: relative;
}

.header-notification-badge {
    position: absolute;
    top: -4px;
    right: -4px;
    display: grid;
    place-items: center;
    min-width: 17px;
    height: 17px;
    padding: 0 4px;
    border: 2px solid #145214;
    border-radius: 20px;
    color: #fff;
    background: #d64242;
    font-size: 9px;
    font-weight: 800;
    line-height: 1;
}

.header-notification-badge[hidden] {
    display: none !important;
}

.header-notification-panel {
    position: fixed;
    top: 76px;
    left: 12px;
    z-index: 1500;
    display: none;
    width: 310px;
    max-width: calc(100vw - 24px);
    max-height: calc(100vh - 24px);
    box-sizing: border-box;
    padding: 12px;
    overflow-y: auto;
    border: 1px solid rgba(20,82,20,.14);
    border-radius: 13px;
    color: #173117;
    background: #fff;
    box-shadow: 0 14px 35px rgba(0,0,0,.2);
}

.header-notification-panel[hidden] {
    display: none !important;
}

.header-notifications.active .header-notification-panel {
    display: block;
    animation: headerMenuIn .16s ease-out;
}

.header-notification-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    padding: 2px 2px 10px;
    border-bottom: 1px solid #e8f0e8;
    font-size: 13px;
    font-weight: 800;
}

.header-notification-list {
    display: grid;
    gap: 6px;
    max-height: 300px;
    margin-top: 8px;
    overflow-y: auto;
}

.header-notification-item {
    display: flex;
    align-items: flex-start;
    gap: 9px;
    padding: 9px;
    border-radius: 8px;
    color: #254225;
    background: #f4f9f4;
    text-decoration: none;
    transition: background .2s ease, transform .2s ease;
}

.header-notification-item:hover,
.header-notification-item:focus-visible {
    background: #e8f5e8;
    transform: translateX(2px);
}

.header-notification-item:focus-visible {
    outline: 2px solid #1f7a1f;
    outline-offset: 2px;
}

.header-notification-icon {
    flex: 0 0 18px;
    font-size: 14px;
    line-height: 1.4;
}

.header-notification-copy {
    min-width: 0;
    font-size: 11px;
    font-weight: 800;
    line-height: 1.45;
}

.header-notification-copy small {
    display: block;
    margin-top: 3px;
    color: #64748b;
    font-size: 10px;
    font-weight: 500;
    line-height: 1.4;
}

.header-notification-date {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    margin-top: 6px;
    padding: 3px 7px;
    border-radius: 999px;
    color: #526052;
    background: #e8f0e8;
    font-size: 9px;
    font-weight: 700;
    line-height: 1.4;
    transition: color .2s ease, background .2s ease;
}

.header-notification-date::before {
    content: "◷";
    font-size: 11px;
}

.header-notification-item:hover .header-notification-date,
.header-notification-item:focus-visible .header-notification-date {
    color: #145214;
    background: #dcfce7;
}

.header-notification-empty {
    padding: 10px 4px;
    color: #64748b;
    font-size: 11px;
    font-weight: 500;
}

.header-action-button {
    display: grid;
    place-items: center;
    width: 38px;
    height: 38px;
    padding: 0;
    border: 1px solid rgba(255,255,255,.22);
    border-radius: 11px;
    color: #fff;
    background: rgba(255,255,255,.08);
    cursor: pointer;
    transition: background .2s ease, transform .2s ease, border-color .2s ease;
}

.header-action-button svg {
    width: 17px;
    height: 17px;
    fill: currentColor;
}

.header-action-button:hover,
.header-settings-dropdown.active .header-action-button {
    border-color: rgba(255,255,255,.5);
    background: rgba(255,255,255,.18);
    transform: translateY(-1px);
}

.header-settings-menu {
    position: absolute;
    top: calc(100% + 10px);
    right: 0;
    z-index: 950;
    display: none;
    width: 250px;
    padding: 6px;
    border: 1px solid rgba(20,82,20,.12);
    border-radius: 12px;
    background: #fff;
    box-shadow: 0 14px 32px rgba(0,0,0,.2);
}

.header-settings-dropdown.active .header-settings-menu {
    display: block;
    animation: headerMenuIn .16s ease-out;
}

.header-settings-menu a {
    display: flex;
    align-items: center;
    gap: 10px;
    min-height: 40px;
    padding: 9px 11px;
    border-radius: 8px;
    color: #254225;
    font-size: 13px;
    font-weight: 700;
    text-decoration: none;
    transition: background .18s ease, color .18s ease;
}

.header-settings-menu a:hover {
    color: #145214;
    background: #eaf7ea;
}

.header-settings-menu a small {
    display: block;
    margin-top: 2px;
    color: #647564;
    font-size: 10px;
    font-weight: 500;
    line-height: 1.35;
}

.header-settings-menu svg {
    width: 15px;
    height: 15px;
    fill: currentColor;
}

.header-settings-device {
    display: grid;
    gap: 6px;
    margin: 4px 5px 2px;
    padding: 11px;
    border: 1px solid #e2eee2;
    border-radius: 10px;
    background: linear-gradient(145deg, #f8fff8, #fff);
    color: #254225;
    transition: border-color .2s ease, box-shadow .2s ease, transform .2s ease;
}

.header-settings-device:hover,
.header-settings-device:focus-within {
    border-color: #a9d2a9;
    box-shadow: 0 5px 14px rgba(20,82,20,.1);
    transform: translateY(-1px);
}

.header-settings-device label {
    color: #254225;
    font-size: 13px;
    font-weight: 700;
    transition: color .2s ease;
}

.header-settings-device:hover label,
.header-settings-device:focus-within label {
    color: #145214;
}

.header-settings-device select {
    width: 100%;
    min-height: 39px;
    padding: 8px 34px 8px 10px;
    appearance: none;
    border: 1px solid #cbd9cb;
    border-radius: 8px;
    background-color: #fff;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%23145214' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: right 10px center;
    background-size: 14px;
    color: #254225;
    cursor: pointer;
    font: inherit;
    font-size: 12px;
    transition: border-color .18s ease, background-color .18s ease, box-shadow .18s ease, transform .12s ease;
}

.header-settings-device select:hover {
    border-color: #72ad72;
    background-color: #f7fff7;
    box-shadow: 0 2px 7px rgba(20,82,20,.1);
}

.header-settings-device select:active {
    transform: scale(.99);
}

.header-settings-device select:focus-visible {
    border-color: #287528;
    outline: 3px solid rgba(40,117,40,.2);
    outline-offset: 1px;
    box-shadow: 0 0 0 1px #287528;
}

.header-settings-device small {
    color: #647564;
    font-size: 11px;
    line-height: 1.4;
}

@media (prefers-reduced-motion: reduce) {
    .header-settings-device,
    .header-settings-device label,
    .header-settings-device select {
        transition: none;
    }
}

@keyframes headerMenuIn {
    from { opacity: 0; transform: translateY(-4px); }
    to { opacity: 1; transform: translateY(0); }
}


/* =========================================================
   SIDEBAR
========================================================= */

.sidebar {

    position: fixed;

    top:
        var(--header-height);

    left: 0;

    height:
        calc(
            100vh -
            var(--header-height)
        );

    width: var(--sidebar-peek);

    padding: 68px 8px 22px;

    z-index: 1000;

    color: white;

    display: flex;

    flex-direction: column;

    overflow-y: auto;

    overflow-x: hidden;

    background:

        linear-gradient(
            180deg,
            rgba(31,122,31,0.98),
            rgba(20,82,20,0.98)
        );

    box-shadow:

        8px 0 30px
        rgba(0,0,0,0.20);

    backdrop-filter:
        blur(12px);

    transition:
        width 360ms cubic-bezier(.2,.9,.2,1),
        padding 360ms cubic-bezier(.2,.9,.2,1);

}


/* =========================================================
   SIDEBAR ACTIVE
========================================================= */

.sidebar.active {

    width: var(--sidebar-width);

    padding: 68px 20px 22px;

}


/* =========================================================
   SIDEBAR DECORATION
========================================================= */

.sidebar::before {

    content: "";

    position: absolute;

    width: 180px;

    height: 180px;

    right: -100px;

    top: 100px;

    border-radius: 50%;

    background:
        rgba(255,255,255,0.05);

    pointer-events: none;

}


.sidebar::after {

    content: "";

    position: absolute;

    width: 140px;

    height: 140px;

    left: -80px;

    bottom: 120px;

    border-radius: 50%;

    background:
        rgba(0,0,0,0.07);

    pointer-events: none;

}


/* =========================================================
   SIDEBAR SCROLLBAR
========================================================= */

.sidebar::-webkit-scrollbar {

    width: 5px;

}


.sidebar::-webkit-scrollbar-track {

    background:
        rgba(255,255,255,0.04);

}


.sidebar::-webkit-scrollbar-thumb {

    background:
        rgba(255,255,255,0.30);

    border-radius: 20px;

}


.sidebar::-webkit-scrollbar-thumb:hover {

    background:
        rgba(255,255,255,0.55);

}


/* =========================================================
   SIDEBAR TOGGLE BUTTON
========================================================= */

.sidebar-top-row {

    position: absolute;

    top: 14px;

    left: 8px;

    right: 8px;

    z-index: 3;

    display: flex;

    align-items: center;

    justify-content: space-between;

    gap: 8px;

}

.sidebar.active .sidebar-top-row {

    left: 20px;

    right: 20px;

}

.sidebar-heading-row {

    display: flex;

    align-items: center;

    flex: 1;

    min-width: 0;

    min-height: 42px;

    padding: 6px;

    border: 1px solid rgba(255,255,255,.12);

    border-radius: 14px;

    background: rgba(255,255,255,.07);

    box-shadow: inset 0 1px rgba(255,255,255,.08);

    transition:
        background .2s ease,
        border-color .2s ease;

}

.sidebar-heading-row:hover {

    border-color: rgba(255,255,255,.24);

    background: rgba(255,255,255,.1);

}

.sidebar-title-group {

    display: flex;

    align-items: center;

    gap: 8px;

    min-width: 0;

}

.sidebar-title-icon {

    display: grid;

    place-items: center;

    width: 22px;

    flex: 0 0 22px;

    color: #fff;

}

.sidebar-title-icon svg,
.student-sidebar-icon svg,
.student-home-footer-icon svg {
    display: block;
    width: 18px;
    height: 18px;
    fill: none;
    stroke: currentColor;
    stroke-width: 1.8;
    stroke-linecap: round;
    stroke-linejoin: round;
    transition: transform .2s ease, filter .2s ease;
}

.sidebar-title {

    margin: 0;

    color: #fff;

    font-size: 13px;

    font-weight: 800;

    line-height: 1.3;

    white-space: nowrap;

}

.sidebar-toggle {

    position: relative;

    width: 48px;

    height: 48px;

    min-height: 48px;

    flex: 0 0 48px;

    display: grid;

    place-items: center;

    padding: 0;

    border: 1px solid rgba(255,255,255,.1);

    border-radius: 12px;

    color: #fff;

    background: rgba(255,255,255,.045);

    cursor: pointer;

    transition:
        background .2s ease,
        border-color .2s ease,
        transform .2s ease;

}

.sidebar-toggle-icon {

    display: grid;

    place-items: center;

    width: 22px;

    flex: 0 0 22px;

    color: #fff;

    font-size: 19px;

    font-weight: 900;

    line-height: 1;

}

.sidebar-toggle:hover,
.sidebar-toggle:focus-visible {

    background: rgba(255,255,255,.14);

    border-color: rgba(255,255,255,.32);

    transform: translateY(-1px);

    outline: none;

}

.sidebar-toggle:active {

    transform: scale(.98);

}

.sidebar:not(.active) .sidebar-heading-row {

    display: none;

}

.sidebar:not(.active) .sidebar-top-row {

    justify-content: center;

}

.sidebar:not(.active) .sidebar-toggle {

    padding: 0;

}

/* =========================================================
   PROFILE
========================================================= */

.profile {

    position: relative;

    z-index: 2;

    text-align: center;

    padding:
        10px
        0
        18px;

}


/* Avatar ring */

.avatar-wrapper {

    width: 104px;

    height: 104px;

    margin:
        0 auto
        12px;

    padding: 5px;

    border-radius: 50%;

    background:

        linear-gradient(
            135deg,
            #ffffff,
            #8be68b,
            #ffffff
        );

    box-shadow:

        0 8px 25px
        rgba(0,0,0,0.25);

    animation:
        avatarFloat 4s
        ease-in-out infinite;

}

.avatar-wrapper.has-profile-picture {

    background:
        linear-gradient(
            135deg,
            #ffffff,
            #37a83b,
            #145214,
            #baffba,
            #ffffff
        );

    background-size: 240% 240%;

    animation:
        avatarFloat 4s ease-in-out infinite,
        profileRingGlow 7s ease infinite;

    transition:
        box-shadow 0.25s ease,
        transform 0.25s ease;

}

.avatar-wrapper.has-profile-picture:hover {

    animation-play-state: paused;

    transform: translateY(-4px) scale(1.06);

    box-shadow:
        0 0 0 5px rgba(76,175,80,0.22),
        0 12px 32px rgba(20,82,20,0.45);

}

.avatar-profile-link {

    display: block;

    width: 104px;

    height: 104px;

    margin: 0 auto 12px;

    border-radius: 50%;

    text-decoration: none;

}

.avatar-profile-link .avatar-wrapper {

    margin: 0;

}

.avatar-profile-link:focus-visible .avatar-wrapper {

    outline: 3px solid #145214;

    outline-offset: 5px;

}

@keyframes profileRingGlow {

    0%, 100% {
        background-position: 0% 50%;
    }

    50% {
        background-position: 100% 50%;
    }

}


@keyframes avatarFloat {

    0%,
    100% {

        transform:
            translateY(0);

    }

    50% {

        transform:
            translateY(-5px);

    }

}


.avatar {

    width: 100%;

    height: 100%;

    border-radius: 50%;

    object-fit: cover;

    border:
        3px solid
        #145214;

    background:
        #ffffff;

    transition: transform 0.25s ease;

}

.avatar-wrapper.has-profile-picture:hover .avatar {

    transform: scale(1.035);

}


.profile h3 {

    font-size: 19px;

    margin-top: 5px;

    font-weight: 800;

}


.role {

    margin-top: 4px;

    font-size: 12px;

    opacity: 0.78;

}


.student-id {

    display: inline-block;

    margin-top: 8px;

    padding:
        6px 12px;

    border-radius: 20px;

    background:
        rgba(255,255,255,0.14);

    border:
        1px solid
        rgba(255,255,255,0.14);

    font-size: 12px;

}


/* =========================================================
   SEPARATOR
========================================================= */

hr {

    border: none;

    height: 1px;

    margin:
        4px 0
        12px;

    background:
        rgba(255,255,255,0.18);

}


/* =========================================================
   SIDEBAR OJT DEPLOYMENT STATUS
   Static card - NO dropdown
========================================================= */
.deployment-notification{
    position:relative; z-index:2; width:100%; min-height:190px;
    margin:10px 0 18px; padding:22px 18px 20px; border-radius:18px;
    color:#fff; text-align:center; overflow:visible;
    box-shadow:0 10px 24px rgba(0,0,0,.20);
    animation:notificationAppear .55s ease both, deploymentFloat 4s ease-in-out .7s infinite;
    transition:transform .25s ease,box-shadow .25s ease,filter .25s ease;
    cursor:default; display:flex; flex-direction:column; align-items:center; justify-content:center;
}
.deployment-notification::before{content:"";position:absolute;width:120px;height:120px;right:-55px;top:-60px;border-radius:50%;background:rgba(255,255,255,.12);pointer-events:none}
.deployment-notification::after{content:"";position:absolute;left:-80px;bottom:-85px;width:150px;height:150px;border-radius:50%;background:rgba(0,0,0,.08);pointer-events:none}
.deployment-notification.pending{background:linear-gradient(135deg,#ffb300,#ff8c00)}
.deployment-notification.approved,.deployment-notification.deployed{background:linear-gradient(135deg,#28a745,#168c35)}
.deployment-notification.rejected,.deployment-notification.denied{background:linear-gradient(135deg,#d11a2a,#a80f1f)}
.deployment-notification:hover{transform:translateY(-4px) scale(1.015);box-shadow:0 16px 32px rgba(0,0,0,.28);filter:saturate(1.08)}
.deployment-status-icon{position:relative;z-index:2;width:50px;height:50px;margin:0 auto 9px;display:flex;align-items:center;justify-content:center;flex-shrink:0;border-radius:50%;background:rgba(255,255,255,.17);border:1px solid rgba(255,255,255,.28);font-size:26px;line-height:1;box-shadow:0 5px 14px rgba(0,0,0,.12);animation:pendingPulse 2s ease-in-out infinite}
.deployment-status-title{position:relative;z-index:2;display:block;width:100%;font-size:17px;font-weight:900;line-height:1.4;letter-spacing:.2px;text-shadow:0 2px 5px rgba(0,0,0,.16);margin-bottom:8px}
.deployment-company{position:relative;z-index:2;display:flex;align-items:center;justify-content:center;gap:8px;width:100%;min-height:58px;margin-top:4px;padding:13px 14px;border-radius:13px;background:rgba(255,255,255,.16);border:1px solid rgba(255,255,255,.25);color:#fff;font-size:14px;font-weight:900;line-height:1.5;text-align:center;overflow-wrap:anywhere;word-break:break-word;white-space:normal;box-shadow:inset 0 1px 0 rgba(255,255,255,.10),0 6px 15px rgba(0,0,0,.08);transition:background .25s ease,transform .25s ease}
.deployment-company:hover{background:rgba(255,255,255,.23);transform:scale(1.02)}
.deployment-company strong{display:none}
.deployment-company-icon{flex:0 0 auto;font-size:19px;line-height:1}
.deployment-hint{position:relative;z-index:2;display:block;width:100%;margin-top:10px;padding:0 5px;font-size:10px;font-weight:700;line-height:1.5;letter-spacing:.35px;opacity:.88;text-align:center;overflow-wrap:anywhere;word-break:break-word}
@keyframes notificationAppear{from{opacity:0;transform:translateY(-15px) scale(.96)}to{opacity:1;transform:translateY(0) scale(1)}}
@keyframes pendingPulse{0%,100%{transform:scale(1);box-shadow:0 5px 14px rgba(0,0,0,.12)}50%{transform:scale(1.08);box-shadow:0 0 0 7px rgba(255,255,255,.10),0 7px 18px rgba(0,0,0,.14)}}
@keyframes deploymentFloat{0%,100%{margin-top:10px}50%{margin-top:7px}}
@media(max-width:420px){.deployment-notification{width:100%;min-height:175px;margin:10px 0 16px;padding:18px 12px 17px}.deployment-status-icon{width:44px;height:44px;font-size:23px;margin-bottom:7px}.deployment-status-title{font-size:15px}.deployment-company{min-height:52px;padding:11px 10px;font-size:12px;line-height:1.45}.deployment-company-icon{font-size:17px}.deployment-hint{font-size:9px;line-height:1.45;margin-top:8px}}

   INFORMATION
========================================================= */

.info {

    position: relative;

    z-index: 2;

    margin-top: 5px;

}


.info-box {

    margin-bottom: 10px;

    padding:
        11px 12px;

    border-radius: 12px;

    background:
        rgba(255,255,255,0.09);

    border:
        1px solid
        rgba(255,255,255,0.07);

    transition:
        0.3s ease;

}


.info-box:hover {

    background:
        rgba(255,255,255,0.17);

    transform:
        translateX(5px);

    box-shadow:
        0 5px 15px
        rgba(0,0,0,0.08);

}


.info-box label {

    display: block;

    margin-bottom: 3px;

    font-size: 10px;

    opacity: 0.72;

    text-transform: uppercase;

    letter-spacing: 0.5px;

}


.info-box p {

    font-size: 13px;

    font-weight: 700;

    line-height: 1.4;

    overflow-wrap: anywhere;

    word-break: break-word;

}


/* =========================================================
   LOGOUT
========================================================= */

.sidebar-logout {

    position: relative;

    z-index: 2;

    margin-top: auto;

    padding-top: 17px;

    border-top:
        1px solid
        rgba(255,255,255,0.17);

}


.logout-btn {

    position: relative;

    width: 100%;

    height: 53px;

    border:
        1px solid
        rgba(255,255,255,0.20);

    border-radius: 14px;

    background:
        rgba(0,0,0,0.20);

    color: white;

    display: flex;

    align-items: center;

    gap: 12px;

    padding:
        0 14px;

    cursor: pointer;

    overflow: hidden;

    font-size: 14px;

    font-weight: bold;

    transition:
        0.3s ease;

}


.logout-btn::before {

    content: "";

    position: absolute;

    top: 0;

    left: -120%;

    width: 100%;

    height: 100%;

    background:

        linear-gradient(
            90deg,
            transparent,
            rgba(255,255,255,0.16),
            transparent
        );

    transition:
        left 0.6s ease;

}


.logout-btn:hover::before {

    left: 120%;

}


.logout-btn:hover {

    background:

        linear-gradient(
            135deg,
            #111111,
            #292929
        );

    border-color:
        rgba(255,255,255,0.75);

    transform:
        translateY(-3px);

    box-shadow:
        0 10px 22px
        rgba(0,0,0,0.30);

}


.logout-btn:active {

    transform:
        scale(0.97);

}


.logout-icon {

    width: 33px;

    height: 33px;

    display: flex;

    align-items: center;

    justify-content: center;

    border-radius: 9px;

    background:
        rgba(255,255,255,0.12);

    font-size: 19px;

}


.logout-text {

    flex: 1;

    text-align: left;

}


.logout-arrow {

    font-size: 20px;

    opacity: 0.6;

    transition:
        0.3s ease;

}


.logout-btn:hover
.logout-arrow {

    opacity: 1;

    transform:
        translateX(5px);

}


/* =========================================================
   MAIN CONTENT
========================================================= */

.main-content {

    position: relative;

    width: 100%;

    min-height:
        calc(
            100vh -
            var(--header-height)
        );

    padding:
        45px 35px 60px;

    overflow: hidden;

    transition:
        margin-left 360ms cubic-bezier(.2,.9,.2,1),
        width 360ms cubic-bezier(.2,.9,.2,1);

}

@media(min-width:769px) {

    .main-content {
        width: calc(100% - var(--sidebar-peek));
        margin-left: var(--sidebar-peek);
    }

    body.student-sidebar-open .main-content {

        width: calc(100% - var(--sidebar-width));
        margin-left: var(--sidebar-width);

    }

}


/* Floating circles */

.main-content::before {

    content: "";

    position: absolute;

    width: 330px;

    height: 330px;

    left: -150px;

    top: 80px;

    border-radius: 50%;

    background:
        rgba(31,122,31,0.06);

    animation:
        floatingCircle 9s
        ease-in-out infinite;

}


.main-content::after {

    content: "";

    position: absolute;

    width: 280px;

    height: 280px;

    right: -120px;

    bottom: 30px;

    border-radius: 50%;

    background:
        rgba(20,82,20,0.04);

    animation:
        floatingCircle 11s
        ease-in-out infinite
        reverse;

}


@keyframes floatingCircle {

    0%,
    100% {

        transform:
            translateY(0);

    }

    50% {

        transform:
            translateY(-25px);

    }

}


/* =========================================================
   WELCOME SECTION
========================================================= */

.hero {

    position: relative;

    z-index: 2;

    max-width: 850px;

    margin:
        0 auto
        35px;

    padding:
        38px 30px;

    border-radius: 26px;

    text-align: center;

    background:
        rgba(255,255,255,0.95);

    border:
        1px solid
        rgba(255,255,255,0.8);

    box-shadow:

        0 20px 50px
        rgba(20,82,20,0.10);

    backdrop-filter:
        blur(10px);

    animation:
        cardAppear
        0.7s ease;

}


@keyframes cardAppear {

    from {

        opacity: 0;

        transform:
            translateY(25px)
            scale(0.97);

    }

    to {

        opacity: 1;

        transform:
            translateY(0)
            scale(1);

    }

}


.hero::before {

    content: "";

    position: absolute;

    top: 0;

    left: 50%;

    transform:
        translateX(-50%);

    width: 90px;

    height: 5px;

    border-radius:
        0 0 10px 10px;

    background:

        linear-gradient(
            90deg,
            #145214,
            #1f7a1f
        );

}


.hero-icon {

    width: 70px;

    height: 70px;

    margin:
        0 auto
        15px;

    display: flex;

    align-items: center;

    justify-content: center;

    border-radius: 20px;

    background:

        linear-gradient(
            135deg,
            #eaf7ea,
            #ffffff
        );

    border:
        1px solid
        #d7efd7;

    font-size: 34px;

    box-shadow:
        0 8px 20px
        rgba(31,122,31,0.12);

    animation:
        iconFloat 3s
        ease-in-out infinite;

}


@keyframes iconFloat {

    0%,
    100% {

        transform:
            translateY(0);

    }

    50% {

        transform:
            translateY(-5px);

    }

}


.hero h2 {

    color:
        #145214;

    font-size:
        clamp(
            28px,
            5vw,
            42px
        );

    font-weight:
        800;

    margin-bottom:
        14px;

}


.hero p {

    max-width:
        720px;

    margin:
        auto;

    color:
        #666;

    font-size:
        16px;

    line-height:
        1.7;

}

.home-overview {
    max-width: 900px;
    margin: 0 auto 30px;
}

.tracking-mode-card,
.home-announcements {
    max-width: 850px;
    margin: 0 auto 14px;
    border: 1px solid rgba(255,255,255,.82);
    border-radius: 18px;
    background: rgba(255,255,255,.96);
    box-shadow: 0 12px 30px rgba(0,0,0,.12);
}

.tracking-mode-card {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 18px;
    padding: 18px 22px;
}

.tracking-mode-copy {
    display: flex;
    align-items: center;
    gap: 14px;
    min-width: 0;
}

.tracking-mode-icon,
.home-announcement-icon {
    display: grid;
    place-items: center;
    width: 44px;
    height: 44px;
    flex: 0 0 44px;
    border-radius: 14px;
    background: #eaf6eb;
    color: #145214;
    font-size: 21px;
}

.tracking-mode-copy h3 {
    margin: 0 0 5px;
    color: #174b20;
    font-size: 17px;
    font-weight: 800;
}

.tracking-mode-copy p {
    margin: 0;
    color: #667366;
    font-size: 13px;
    line-height: 1.5;
}

.tracking-mode-status {
    flex: 0 0 auto;
    padding: 9px 14px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 900;
    letter-spacing: .5px;
}

.tracking-mode-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 10px;
    flex-wrap: wrap;
}

.tracking-mode-action {
    min-height: 40px;
    padding: 0 14px;
    border: 1px solid #1f7a1f;
    border-radius: 11px;
    color: #fff;
    background: #1f7a1f;
    font: inherit;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
    transition: transform .2s ease, box-shadow .2s ease, background .2s ease;
}

.tracking-mode-action:hover:not(:disabled),
.tracking-mode-action:focus-visible {
    transform: translateY(-1px);
    background: #145214;
    box-shadow: 0 6px 15px rgba(20,82,20,.2);
}

.tracking-mode-action:disabled {
    cursor: not-allowed;
    color: #667366;
    border-color: #d7e1d7;
    background: #eef3ee;
    box-shadow: none;
}

.tracking-mode-status.active {
    background: #dcfce7;
    color: #166534;
}

.tracking-mode-status.waiting {
    background: #fef3c7;
    color: #92400e;
}

.tracking-mode-status.inactive {
    background: #f1f5f9;
    color: #475569;
}

.home-announcements {
    overflow: hidden;
}

.home-announcements-heading {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 16px 20px;
    color: #174b20;
    border-bottom: 1px solid rgba(20,82,20,.1);
}

.home-announcements-copy {
    display: grid;
    gap: 4px;
    flex: 1;
    min-width: 0;
}

.home-announcements-copy strong {
    font-size: 14px;
    font-weight: 800;
}

.home-announcements-copy small {
    color: #667366;
    font-size: 12px;
    line-height: 1.45;
}

.announcement-refresh-button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    min-height: 36px;
    padding: 8px 11px;
    border: 1px solid #cfe2cf;
    border-radius: 9px;
    color: #145214;
    background: #f5fbf5;
    font: inherit;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
    transition: background .18s ease, box-shadow .18s ease, transform .18s ease;
}

.announcement-refresh-button:hover,
.announcement-refresh-button:focus-visible {
    background: #e8f5e8;
    box-shadow: 0 4px 10px rgba(20,82,20,.12);
    transform: translateY(-1px);
}

.announcement-list {
    display: grid;
    gap: 10px;
    max-height: 420px;
    padding: 14px 18px 18px;
    overflow-y: auto;
}

.announcement-list-item {
    padding: 14px 15px;
    border: 1px solid #e3ece3;
    border-radius: 12px;
    background: linear-gradient(135deg, #fff, #fbfefb);
    transition: border-color .18s ease, box-shadow .18s ease, transform .18s ease;
}

.announcement-list-item:hover {
    border-color: #b7d8b7;
    box-shadow: 0 6px 16px rgba(20,82,20,.08);
    transform: translateY(-1px);
}

.announcement-list-item.event {
    border-left: 4px solid #e0a72e;
}

.announcement-list-item h4 {
    margin: 8px 0 5px;
    color: #193719;
    font-size: 14px;
    line-height: 1.4;
}

.announcement-list-item p {
    margin: 0;
    color: #5b695b;
    font-size: 12px;
    line-height: 1.55;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.announcement-list-meta {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 7px;
}

.announcement-kind,
.announcement-event-date,
.announcement-event-status {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 4px 8px;
    border-radius: 20px;
    color: #286128;
    background: #e9f6e9;
    font-size: 10px;
    font-weight: 800;
}

.announcement-kind.event {
    color: #80530e;
    background: #fff3d8;
}

.announcement-event-status.upcoming {
    color: #80530e;
    background: #fff3d8;
}

.announcement-event-status.active {
    color: #166534;
    background: #dcfce7;
}

.announcement-event-status.ended {
    color: #526252;
    background: #f1f5f1;
}

.announcement-empty,
.announcement-load-error {
    margin: 14px 18px 18px;
    padding: 16px;
    border: 1px dashed #cbd9cb;
    border-radius: 11px;
    color: #697969;
    background: #fbfdfb;
    font-size: 12px;
    line-height: 1.5;
    text-align: center;
}

.announcement-load-error {
    border-style: solid;
    border-color: #f1b6b6;
    color: #8a2020;
    background: #fff6f6;
}

@media(max-width:600px) {
    .tracking-mode-card {
        align-items: flex-start;
        gap: 12px;
        padding: 16px;
    }

    .tracking-mode-copy {
        align-items: flex-start;
        gap: 10px;
    }

    .tracking-mode-icon,
    .home-announcement-icon {
        width: 38px;
        height: 38px;
        flex-basis: 38px;
        border-radius: 12px;
        font-size: 18px;
    }

    .tracking-mode-status {
        padding: 8px 10px;
        font-size: 10px;
    }

    .tracking-mode-actions {
        align-items: flex-start;
        flex-direction: column-reverse;
    }

    .home-announcements-heading {
        gap: 10px;
        padding: 14px;
    }

    .announcement-list {
        max-height: 360px;
        padding: 12px;
    }

    .announcement-refresh-button {
        width: 36px;
        padding: 0;
        font-size: 0;
    }

    .announcement-refresh-button i {
        font-size: 13px;
    }

}

@media(prefers-reduced-motion:reduce) {
    .announcement-refresh-button,
    .announcement-list-item {
        transition: none;
    }
}

/* =========================================================
   DASHBOARD CARDS
========================================================= */

.card-container {

    position: relative;

    z-index: 2;

    max-width: 900px;

    margin:
        0 auto;

    display:
        grid;

    grid-template-columns:
        repeat(
            auto-fit,
            minmax(
                280px,
                1fr
            )
        );

    gap: 25px;

}

.resource-area {
    position: relative;
    z-index: 2;
    max-width: 900px;
    margin: 0 auto;
}

.resource-sections {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
    gap: 25px;
}

.resource-panel {
    scroll-margin-top: calc(var(--header-height) + 18px);
}

.self-monitoring-panel {
    grid-column: 1 / -1;
}

.self-monitoring-grid {
    display: grid;
    grid-template-columns: minmax(0, .85fr) minmax(0, 1.15fr);
    gap: 16px;
    margin-top: 20px;
    text-align: left;
}

.card .self-monitoring-grid p {
    max-width: none;
    min-height: 0;
    margin: 0;
    font-size: 12px;
    line-height: 1.55;
    text-align: left;
}

.card .self-monitoring-grid .self-monitoring-company-name {
    margin: 0 0 12px;
    color: #145214;
    font-size: 19px;
    line-height: 1.35;
}

.card .self-monitoring-grid .self-monitoring-helper,
.card .self-monitoring-grid .self-monitoring-empty {
    margin-top: 8px;
}

.card .self-monitoring-grid .self-monitoring-empty-title {
    margin: 0;
    font-size: 14px;
}

.self-monitoring-card {
    min-width: 0;
    padding: 18px;
    border: 1px solid #dce9dc;
    border-radius: 16px;
    background: linear-gradient(145deg, #fbfffb, #f1f8f1);
    transition: transform .22s ease, box-shadow .22s ease, border-color .22s ease;
}

.self-monitoring-card:hover {
    transform: translateY(-3px);
    border-color: #9dc99d;
    box-shadow: 0 12px 24px rgba(31, 122, 31, .12);
}

.self-monitoring-card-heading,
.self-monitoring-section-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}

.self-monitoring-card-heading {
    justify-content: flex-start;
    margin-bottom: 12px;
}

.self-monitoring-card-icon {
    display: grid;
    place-items: center;
    width: 34px;
    height: 34px;
    border-radius: 11px;
    background: #e6f4e6;
    font-size: 17px;
    transition: transform .22s ease, background .22s ease;
}

.self-monitoring-card:hover .self-monitoring-card-icon {
    transform: translateY(-2px) rotate(-5deg);
    background: #d7edd7;
}

.self-monitoring-eyebrow {
    color: #607560;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: .8px;
}

.self-monitoring-card h4 {
    margin: 0 0 10px;
    color: #244524;
    font-size: 14px;
}

.self-monitoring-company-name {
    margin: 0 0 12px;
    color: #145214;
    font-size: 19px;
    font-weight: 800;
    line-height: 1.35;
    overflow-wrap: anywhere;
}

.self-monitoring-status-pill,
.self-monitoring-approved-label {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
    padding: 6px 9px;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 800;
    white-space: nowrap;
}

.self-monitoring-status-pill.assigned,
.self-monitoring-approved-label {
    color: #176117;
    background: #e6f6e6;
}

.self-monitoring-status-pill.pending {
    color: #8a4b08;
    background: #fff3d8;
}

.self-monitoring-helper,
.self-monitoring-empty {
    margin: 8px 0 0;
    color: #687568;
    font-size: 12px;
    line-height: 1.55;
}

.self-monitoring-empty-title {
    margin: 0;
    color: #4a5a4a;
    font-size: 14px;
    font-weight: 800;
}

.self-monitoring-section-heading {
    margin-bottom: 12px;
}

.self-monitoring-section-heading h4 {
    margin: 0;
}

.self-monitoring-document-list {
    display: grid;
    gap: 8px;
    max-height: 260px;
    margin: 0;
    padding: 0 3px 0 0;
    overflow-y: auto;
    list-style: none;
}

.self-monitoring-document-item {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
    padding: 10px;
    border: 1px solid #e1ece1;
    border-radius: 12px;
    background: #fff;
    transition: transform .2s ease, border-color .2s ease, background .2s ease;
}

.self-monitoring-document-item:hover {
    transform: translateX(3px);
    border-color: #b6d9b6;
    background: #f8fff8;
}

.self-monitoring-document-icon {
    display: grid;
    place-items: center;
    flex: 0 0 32px;
    width: 32px;
    height: 32px;
    border-radius: 10px;
    background: #f0f7f0;
    font-size: 16px;
}

.self-monitoring-document-copy {
    display: grid;
    flex: 1 1 auto;
    gap: 3px;
    min-width: 0;
}

.self-monitoring-document-copy strong,
.self-monitoring-document-copy small {
    overflow-wrap: anywhere;
}

.self-monitoring-document-copy strong {
    color: #304b30;
    font-size: 12px;
}

.self-monitoring-document-copy small {
    color: #718071;
    font-size: 10px;
}

.self-monitoring-document-actions {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    gap: 5px;
}

.self-monitoring-document-action {
    display: inline-grid;
    place-items: center;
    width: 31px;
    height: 31px;
    flex: 0 0 31px;
    border: 1px solid #cfe2cf;
    border-radius: 9px;
    color: #145214;
    background: #f7fbf7;
    text-decoration: none;
    transition: color .2s ease, background .2s ease, border-color .2s ease, transform .2s ease, box-shadow .2s ease;
}

.self-monitoring-document-action svg {
    width: 16px;
    height: 16px;
    fill: none;
    stroke: currentColor;
    stroke-width: 1.9;
    stroke-linecap: round;
    stroke-linejoin: round;
    transition: transform .2s ease;
}

.self-monitoring-document-action:hover,
.self-monitoring-document-action:focus-visible {
    border-color: #145214;
    color: #fff;
    background: #145214;
    box-shadow: 0 5px 12px rgba(20,82,20,.18);
    transform: translateY(-2px);
}

.self-monitoring-document-action:hover svg,
.self-monitoring-document-action:focus-visible svg {
    transform: scale(1.08);
}

.self-monitoring-document-action:active {
    transform: translateY(0) scale(.95);
}

.self-monitoring-document-action:focus-visible {
    outline: 3px solid rgba(31,122,31,.2);
    outline-offset: 2px;
}

.self-monitoring-approved-label {
    flex: 0 0 auto;
}

#home,
#locationRequest {
    scroll-margin-top: calc(var(--header-height) + 18px);
}


/* =========================================================
   CARD
========================================================= */

.card {

    position: relative;

    padding:
        30px 25px;

    border-radius:
        22px;

    text-align:
        center;

    background:
        rgba(255,255,255,0.96);

    border:
        1px solid
        rgba(255,255,255,0.8);

    box-shadow:

        0 15px 35px
        rgba(20,82,20,0.10);

    overflow:
        hidden;

    transition:
        transform 0.35s ease,
        box-shadow 0.35s ease,
        border-color 0.35s ease;

    animation:
        cardAppear
        0.6s ease both;

}


.card:nth-child(2) {

    animation-delay:
        0.12s;

}


.card::before {

    content: "";

    position: absolute;

    width: 150px;

    height: 150px;

    right: -80px;

    top: -80px;

    border-radius: 50%;

    background:
        rgba(76,175,80,0.09);

    transition:
        transform 0.5s ease;

}


.card:hover::before {

    transform:
        scale(1.8);

}


.card:hover {

    transform:
        translateY(-9px);

    border-color:
        rgba(31,122,31,0.45);

    box-shadow:

        0 22px 45px
        rgba(31,122,31,0.20);

}


.card-icon {

    position: relative;

    z-index: 2;

    width: 70px;

    height: 70px;

    margin:
        0 auto
        18px;

    display:
        flex;

    align-items:
        center;

    justify-content:
        center;

    border-radius:
        20px;

    background:

        linear-gradient(
            135deg,
            #eaf7ea,
            #ffffff
        );

    border:
        1px solid
        #d8efd8;

    font-size:
        32px;

    transition:
        transform 0.3s ease;

}


.card:hover
.card-icon {

    transform:
        translateY(-5px)
        rotate(-3deg);

}


.card h3 {

    position: relative;

    z-index: 2;

    color:
        #1f7a1f;

    font-size:
        23px;

    margin-bottom:
        12px;

}


.card p {

    position: relative;

    z-index: 2;

    color:
        #666;

    line-height:
        1.6;

    font-size:
        14px;

    min-height:
        70px;

    margin-bottom:
        22px;

}


/* =========================================================
   DOCUMENT TEMPLATE DOWNLOADS
========================================================= */

.document-template-list {
    position: relative;
    z-index: 2;
    display: grid;
    gap: 9px;
    max-height: 260px;
    margin: 18px 0 0;
    padding: 0 3px 0 0;
    overflow-y: auto;
    list-style: none;
    text-align: left;
}

.document-template-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 10px;
    border: 1px solid #dceadc;
    border-radius: 12px;
    background: #f8fcf8;
}

.document-template-name {
    min-width: 0;
    color: #234523;
    font-size: 12px;
    font-weight: 700;
    overflow-wrap: anywhere;
}

.document-template-download {
    display: inline-flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    gap: 6px;
    min-height: 36px;
    padding: 8px 11px;
    border: 1px solid #cfe2cf;
    border-radius: 9px;
    color: #145214;
    background: #eaf7ea;
    font-size: 12px;
    font-weight: 800;
    text-decoration: none;
    transition: background .2s ease, color .2s ease, transform .2s ease, box-shadow .2s ease;
}

.document-template-download:hover,
.document-template-download:focus-visible {
    border-color: #1f7a1f;
    color: #fff;
    background: #1f7a1f;
    box-shadow: 0 5px 12px rgba(20,82,20,.16);
    transform: translateY(-1px);
}

.document-template-empty {
    position: relative;
    z-index: 2;
    margin: 12px 0 0;
    color: #64748b;
    font-size: 13px;
    line-height: 1.5;
}

.company-recommendation-tools {
    display: flex;
    gap: 7px;
    margin: 14px 0 10px;
}

.company-recommendation-search {
    flex: 1;
    min-width: 0;
    min-height: 38px;
    padding: 8px 10px;
    border: 1px solid #d5e4d5;
    border-radius: 9px;
    color: #173117;
    background: #fbfdfb;
    font: inherit;
    font-size: 12px;
    outline: none;
}

.company-recommendation-search:focus {
    border-color: #1f7a1f;
    box-shadow: 0 0 0 3px rgba(31,122,31,.12);
}

.company-recommendation-search-button,
.company-recommendation-sort-button {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    gap: 7px;
    min-height: 38px;
    padding: 8px 10px;
    border: 1px solid #cfe2cf;
    border-radius: 9px;
    color: #145214;
    background: #eaf7ea;
    font: inherit;
    font-size: 12px;
    font-weight: 700;
    white-space: nowrap;
    cursor: pointer;
    transition: color .2s ease, background .2s ease, transform .2s ease, box-shadow .2s ease;
}

.company-recommendation-sort-button:hover,
.company-recommendation-sort-button:focus-visible,
.company-recommendation-search-button:hover,
.company-recommendation-search-button:focus-visible {
    color: #fff;
    background: #1f7a1f;
    transform: translateY(-1px);
}

.company-recommendation-search-button:active,
.company-recommendation-sort-button:active {
    transform: translateY(0) scale(.97);
}

.company-recommendation-search-button:focus-visible,
.company-recommendation-sort-button:focus-visible {
    outline: 3px solid rgba(31,122,31,.22);
    outline-offset: 2px;
}

.company-recommendation-search-button svg,
.company-recommendation-sort-button svg {
    width: 16px;
    height: 16px;
    flex: 0 0 16px;
    fill: none;
    stroke: currentColor;
    stroke-width: 2;
    stroke-linecap: round;
    stroke-linejoin: round;
    transition: transform .22s ease, filter .22s ease;
}

.company-recommendation-search-button:hover svg,
.company-recommendation-search-button:focus-visible svg {
    transform: scale(1.12);
}

.company-recommendation-sort-button.is-descending svg {
    transform: rotate(180deg);
}

.company-recommendation-sort-button:hover svg,
.company-recommendation-sort-button:focus-visible svg {
    filter: drop-shadow(0 1px 2px rgba(255,255,255,.45));
}

.company-recommendation-list {
    position: relative;
    z-index: 2;
    display: grid;
    gap: 9px;
    max-height: 270px;
    margin: 0;
    padding: 0 3px 0 0;
    overflow-y: auto;
    list-style: none;
    text-align: left;
}

.company-recommendation-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 11px;
    border: 1px solid #dceadc;
    border-radius: 12px;
    background: #f8fcf8;
    transition: border-color .2s ease, background .2s ease, box-shadow .2s ease, transform .2s ease;
}

.company-recommendation-item[hidden] { display: none; }

.company-recommendation-item:hover {
    border-color: #9ac99a;
    background: #f0f9f0;
    box-shadow: 0 5px 12px rgba(20,82,20,.1);
    transform: translateY(-1px);
}

.company-recommendation-copy { min-width: 0; }
.company-recommendation-name { display: block; color: #234523; font-size: 12px; font-weight: 800; overflow-wrap: anywhere; }
.company-recommendation-detail { display: flex; align-items: flex-start; gap: 6px; margin-top: 4px; color: #64748b; font-size: 11px; line-height: 1.4; overflow-wrap: anywhere; }
.company-recommendation-detail i { flex: 0 0 12px; margin-top: 2px; color: #1f7a1f; text-align: center; }
.company-recommendation-field-label { color: #475569; font-weight: 700; }
.company-recommendation-name .company-recommendation-field-label { color: #1f7a1f; }

.company-recommendation-map {
    display: inline-flex;
    flex: 0 0 auto;
    align-items: center;
    gap: 5px;
    padding: 8px 10px;
    border: 1px solid #cfe2cf;
    border-radius: 9px;
    color: #166534;
    background: #eaf7ea;
    font: inherit;
    font-size: 11px;
    font-weight: 800;
    cursor: pointer;
    transition: color .2s ease, background .2s ease, transform .2s ease;
}

.company-recommendation-map:hover,
.company-recommendation-map:focus-visible {
    border-color: #1f7a1f;
    color: #fff;
    background: #1f7a1f;
    transform: translateY(-1px);
}

.company-recommendation-no-match { margin: 8px 0 0; color: #64748b; font-size: 12px; }


/* =========================================================
   CARD BUTTON
========================================================= */

.card-btn {

    position: relative;

    z-index: 2;

    width: 100%;

    min-height:
        50px;

    padding:
        13px 18px;

    border: none;

    border-radius:
        13px;

    background:

        linear-gradient(
            135deg,
            #1f7a1f,
            #2f9630
        );

    color:
        white;

    font-size:
        14px;

    font-weight:
        bold;

    cursor:
        pointer;

    overflow:
        hidden;

    box-shadow:

        0 7px 18px
        rgba(31,122,31,0.22);

    transition:
        transform 0.25s ease,
        box-shadow 0.25s ease,
        background 0.25s ease;

}


.card-btn::before {

    content: "";

    position: absolute;

    top: 0;

    left: -120%;

    width: 80%;

    height: 100%;

    background:

        linear-gradient(
            90deg,
            transparent,
            rgba(255,255,255,0.30),
            transparent
        );

    transform:
        skewX(-20deg);

    transition:
        left 0.6s ease;

}


.card-btn:not(:disabled):hover::before {

    left: 140%;

}


.card-btn:not(:disabled):hover {

    background:

        linear-gradient(
            135deg,
            #145214,
            #238423
        );

    transform:
        translateY(-3px);

    box-shadow:

        0 12px 25px
        rgba(31,122,31,0.30);

}


.card-btn:not(:disabled):active {

    transform:
        scale(0.97);

}


/* =========================================================
   LOCKED BUTTON
========================================================= */

.card-btn:disabled {

    background:

        linear-gradient(
            135deg,
            #686868,
            #929292
        );

    color:
        #eeeeee;

    cursor:
        not-allowed;

    opacity:
        0.75;

    box-shadow:
        none;

}


.deployment-lock-hint {

    position: relative;

    z-index: 2;

    margin: 10px 0 0;

    padding: 10px 12px;

    border-left: 3px solid #1f7a1f;

    border-radius: 8px;

    background: #eff8ef;

    color: #145214;

    font-size: 12px;

    line-height: 1.45;

}


/* =========================================================
   TRACKING BOX
========================================================= */

.tracking-box {

    position: relative;

    z-index: 30;

    max-width:
        900px;

    margin:
        25px auto;

    padding:
        28px;

    border-radius:
        22px;

    background:
        rgba(255,255,255,0.96);

    border:
        1px solid
        rgba(255,255,255,0.8);

    border-left:
        7px solid
        #1f7a1f;

    box-shadow:

        0 15px 35px
        rgba(0,0,0,0.14);

    animation:
        trackingAppear
        0.6s ease;

    transition:
        transform 0.2s ease,
        box-shadow 0.2s ease;

}

.tracking-box:hover {
    transform: translateY(-1px);
    box-shadow: 0 18px 38px rgba(0,0,0,0.16);
}

.tracking-box.denied {
    border-left-color: #dc2626;
    box-shadow: 0 18px 40px rgba(220, 38, 38, 0.16);
}

.location-warning {
    display: flex;
    align-items: center;
    gap: 12px;
    margin: 0 0 18px;
    padding: 14px 16px;
    border-radius: 14px;
    border: 1px solid #fecaca;
    background: linear-gradient(135deg, #fff5f5, #fee2e2);
    color: #7f1d1d;
    box-shadow: 0 10px 24px rgba(239, 68, 68, 0.12);
    animation: locationWarningPulse 1.4s ease-in-out infinite alternate;
}

.location-warning-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 38px;
    height: 38px;
    border-radius: 12px;
    background: rgba(239, 68, 68, 0.12);
    font-size: 20px;
    flex-shrink: 0;
}

.location-warning-text {
    flex: 1;
    min-width: 0;
}

.location-warning-text strong {
    display: block;
    font-size: 15px;
    font-weight: 900;
    color: #991b1b;
}

.location-warning-text p {
    margin: 6px 0 0;
    font-size: 12px;
    line-height: 1.5;
    color: #7f1d1d;
}

.location-warning-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    margin-left: auto;
}

.location-warning-btn {
    border: none;
    border-radius: 10px;
    padding: 10px 14px;
    background: linear-gradient(135deg, #b91c1c, #ef4444);
    color: #fff;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
    transition: transform 0.2s ease, box-shadow 0.2s ease, filter 0.2s ease;
    box-shadow: 0 10px 18px rgba(185, 28, 28, 0.22);
}

.location-warning-btn:hover {
    transform: translateY(-1px);
    filter: brightness(1.04);
    box-shadow: 0 14px 22px rgba(185, 28, 28, 0.26);
}

.location-warning-btn:active {
    transform: translateY(0);
}

@keyframes locationWarningPulse {
    from {
        transform: translateY(0);
        box-shadow: 0 8px 18px rgba(239, 68, 68, 0.10);
    }
    to {
        transform: translateY(-1px);
        box-shadow: 0 16px 28px rgba(239, 68, 68, 0.18);
    }
}

@keyframes trackingAppear {

    from {

        opacity: 0;

        transform:
            translateY(-20px);

    }

    to {

        opacity: 1;

        transform:
            translateY(0);

    }

}


.tracking-content h2 {

    color:
        #145214;

    font-size:
        25px;

    margin-bottom:
        12px;

}


.tracking-content p {

    color:
        #666;

    line-height:
        1.7;

    font-size:
        14px;

    margin-bottom:
        20px;

}


.allow-btn {

    padding:
        13px 22px;

    border:
        none;

    border-radius:
        12px;

    background:

        linear-gradient(
            135deg,
            #1f7a1f,
            #2f9630
        );

    color:
        white;

    font-size:
        14px;

    font-weight:
        bold;

    cursor:
        pointer;

    transition:
        0.3s ease;

    box-shadow:

        0 7px 18px
        rgba(31,122,31,0.20);

}


.allow-btn:hover {

    background:

        linear-gradient(
            135deg,
            #145214,
            #238423
        );

    transform:
        translateY(-3px);

    box-shadow:

        0 12px 24px
        rgba(31,122,31,0.28);

}


/* =========================================================
   FOOTER
========================================================= */

.footer {

    position: relative;

    z-index: 2;

    margin-top:
        40px;

    padding:
        20px;

    text-align:
        center;

    color:
        var(--muted);

    font-size:
        12px;

}


/* =========================================================
   MOBILE
========================================================= */

@media(max-width:768px) {


    :root {

        --header-height:
            72px;

    }


    .header {

        height:
            var(--header-height);

        padding:
            8px 14px;

    }

    .header-content {

        gap: 10px;

    }

    .header-brand-logo {

        width: 38px;
        height: 38px;

    }


    .header h1 {

        font-size:
            18px;

    }


    .header p {

        display: none;

    }

    .header-profile-name {
        display: none;
    }

    .header-profile-link {
        padding-right: 4px;
    }

    .header-profile-photo {
        width: 32px;
        height: 32px;
        flex-basis: 32px;
    }

    .header-actions {
        gap: 6px;
    }

    .header-action-button {
        width: 34px;
        height: 34px;
        border-radius: 10px;
    }


    .sidebar { width: var(--sidebar-peek); }

    .sidebar.active { width: min(var(--sidebar-width), 88vw); }


    .toggle-btn {

        top:
            calc(
                var(--header-height)
                +
                12px
            );

        width:
            48px;

        height:
            42px;

    }


    .toggle-btn.sidebar-open {

        left:
            calc(
                min(
                    var(--sidebar-width),
                    88vw
                )
                -
                44px
            );

    }


    .main-content {

        padding:
            35px 15px 45px;

    }


    .hero {

        padding:
            32px 20px;

        border-radius:
            22px;

    }


    .hero h2 {

        font-size:
            28px;

    }


    .hero p {

        font-size:
            14px;

    }


    .card-container {

        grid-template-columns:
            1fr;

        gap:
            18px;

    }


    .card {

        padding:
            25px 20px;

    }


    .tracking-box {

        padding:
            22px 18px;

    }

}


/* =========================================================
   SMALL MOBILE
========================================================= */

@media(max-width:420px) {

    :root {
        --header-height: 64px;
    }

    .header h1 {

        font-size: 15px;

    }

    .header-brand {
        gap: 8px;
    }

    .header-content {

        gap: 12px;

    }

    .header-brand-logo {

        width: 32px;
        height: 32px;

    }


    .header p {

        display: none;

    }

    .header-actions {
        gap: 4px;
    }

    .header-profile-photo {
        width: 30px;
        height: 30px;
        flex-basis: 30px;
    }

    .header-action-button {
        width: 32px;
        height: 32px;
    }


    .hero {

        margin-bottom:
            25px;

    }


    .hero-icon {

        width:
            60px;

        height:
            60px;

        font-size:
            28px;

    }


    .hero h2 {

        font-size:
            24px;

    }


    .hero p {

        font-size:
            13px;

    }


    .card h3 {

        font-size:
            20px;

    }


    .card p {

        font-size:
            13px;

    }


}


/* =========================================================
   ACCESSIBILITY
========================================================= */

button:focus-visible {

    outline:
        3px solid
        rgba(255,255,255,0.75);

    outline-offset:
        3px;

}


/* =========================================================
   REDUCED MOTION
========================================================= */

@media(prefers-reduced-motion: reduce) {

    *,
    *::before,
    *::after {

        animation-duration:
            0.01ms !important;

        animation-iteration-count:
            1 !important;

        transition-duration:
            0.01ms !important;

    }

}




/* =========================================================
   INTERACTIVE OJTRACK TOAST NOTIFICATION
========================================================= */
.toast {
    position: fixed;
    left: 50%;
    bottom: 25px;
    width: min(560px, calc(100% - 32px));
    min-height: 58px;
    transform: translate(-50%, 25px) scale(0.96);
    display: flex !important;
    align-items: center;
    gap: 12px;
    padding: 15px 20px;
    background: rgba(255, 255, 255, 0.98);
    color: #145214;
    border: 1px solid rgba(255, 255, 255, 0.9);
    border-left: 6px solid #1f7a1f;
    border-radius: 16px;
    box-shadow: 0 15px 35px rgba(0,0,0,.20), 0 5px 15px rgba(20,82,20,.15);
    font-size: 14px;
    font-weight: 700;
    line-height: 1.5;
    z-index: 99999;
    opacity: 0;
    visibility: hidden;
    pointer-events: none;
    transition: opacity .28s ease, transform .28s ease, visibility .28s ease;
}
.toast.show {
    opacity: 1;
    visibility: visible;
    pointer-events: auto;
    transform: translate(-50%, 0) scale(1);
    cursor: pointer;
}
.toast.show:hover {
    transform: translate(-50%, -4px) scale(1.01);
    box-shadow: 0 20px 45px rgba(0,0,0,.25), 0 8px 20px rgba(20,82,20,.18);
}
.toast.error {
    color: #7f1d1d;
    border-left-color: #dc2626;
}
.toast.error:hover {
    box-shadow: 0 20px 45px rgba(0,0,0,.25), 0 8px 20px rgba(220,38,38,.15);
}
@media(max-width:600px) {
    .toast {
        bottom: 18px;
        width: calc(100% - 24px);
        min-height: 55px;
        padding: 13px 16px;
        font-size: 13px;
        border-radius: 14px;
    }
}

/* =========================================================
   LOCATION TRACKING ADDITIONS - MATCH OLD DESIGN
========================================================= */
.tracking-actions{display:flex;gap:12px;flex-wrap:wrap;align-items:center;justify-content:flex-start}
.decline-btn{display:inline-flex;align-items:center;justify-content:center;min-height:52px;min-width:160px;padding:15px 24px;border:1px solid #d7dfd7;border-radius:12px;background:#f4f6f4;color:#333;font-size:15px;font-weight:800;cursor:pointer;transition:.25s ease;-webkit-tap-highlight-color:transparent;touch-action:manipulation}
.decline-btn:hover{background:#e9eeee;transform:translateY(-2px);box-shadow:0 8px 18px rgba(0,0,0,.10)}
.decline-btn:active{transform:translateY(0) scale(0.99)}
.tracking-note{margin-top:12px;font-size:11px;color:#777;line-height:1.5}
.tracking-status-panel{position:relative;z-index:5;max-width:900px;margin:0 auto 25px;padding:18px 22px;border-radius:18px;background:rgba(255,255,255,.96);border:1px solid rgba(255,255,255,.8);box-shadow:0 12px 30px rgba(0,0,0,.12);display:flex;align-items:center;justify-content:space-between;gap:15px}
.tracking-status-left{display:flex;align-items:center;gap:12px}.tracking-status-left strong{color:#145214;font-size:15px}.tracking-status-left p{margin-top:4px;color:#707870;font-size:12px}
.status-dot{width:13px;height:13px;border-radius:50%;background:#777;flex:none}.status-dot.live{background:#16a34a;box-shadow:0 0 0 6px rgba(22,163,74,.13)}
.tracking-badge{padding:8px 12px;border-radius:999px;font-size:11px;font-weight:800;white-space:nowrap}.tracking-badge.live{background:#dcfce7;color:#166534}.tracking-badge.wait{background:#fff7ed;color:#9a3412;margin-bottom:8px}.tracking-badge.off{background:#f1f5f9;color:#475569}
.student-sidebar-nav{position:relative;z-index:2;display:grid;gap:12px;width:100%;margin:12px 0 16px}
.student-sidebar-link{display:flex;align-items:center;gap:12px;min-height:48px;padding:10px 11px;border:1px solid rgba(255,255,255,.1);border-radius:12px;color:#fff;background:rgba(255,255,255,.045);font-size:13px;font-weight:700;text-decoration:none;white-space:nowrap;transition:background .2s ease,transform .2s ease,border-color .2s ease,box-shadow .2s ease}
.student-sidebar-link:hover{border-color:rgba(255,255,255,.32);background:rgba(255,255,255,.14);transform:translateY(-2px);box-shadow:0 7px 16px rgba(0,0,0,.12)}
.student-sidebar-link:focus-visible{border-color:rgba(255,255,255,.55);outline:2px solid rgba(255,255,255,.75);outline-offset:2px}
.student-sidebar-link:active{transform:scale(.98)}
.student-sidebar-home-link{border-color:rgba(255,255,255,.2);background:rgba(255,255,255,.1);box-shadow:0 4px 12px rgba(0,0,0,.08)}
.student-sidebar-home-link:hover,.student-sidebar-home-link:focus-visible{background:rgba(255,255,255,.19);box-shadow:0 7px 16px rgba(0,0,0,.14)}
.student-sidebar-logout-link{width:100%;font-family:inherit;text-align:left;cursor:pointer}
.student-sidebar-logout-link:hover,.student-sidebar-logout-link:focus-visible{border-color:rgba(255,255,255,.42);background:rgba(220,38,38,.22);box-shadow:0 7px 16px rgba(0,0,0,.14)}
.student-sidebar-link.is-locked{width:100%;background:rgba(0,0,0,.1);font-family:inherit;text-align:left;cursor:not-allowed;opacity:.72}
.student-sidebar-link.is-locked:hover{border-color:rgba(255,255,255,.1);background:rgba(0,0,0,.1);transform:none;box-shadow:none}
.student-sidebar-icon{display:grid;place-items:center;width:22px;flex:0 0 22px}
.student-sidebar-link:not(.is-locked):hover .student-sidebar-icon svg,
.student-sidebar-link:not(.is-locked):focus-visible .student-sidebar-icon svg{transform:translateY(-1px) scale(1.1);filter:drop-shadow(0 2px 3px rgba(255,255,255,.35))}
.student-sidebar-link:not(.is-locked):active .student-sidebar-icon svg{transform:scale(.92)}
.student-sidebar-link-copy{display:grid;gap:2px;min-width:0}
.student-sidebar-link-copy small{color:rgba(255,255,255,.7);font-size:10px;font-weight:500;line-height:1.35}
.sidebar:not(.active) .student-sidebar-link{justify-content:center;padding:9px 0}
.sidebar:not(.active) .student-sidebar-link-label,.sidebar:not(.active) .student-sidebar-link-copy{display:none}
.student-sidebar-footer{position:relative;z-index:2;margin-top:auto;padding-top:14px;border-top:1px solid rgba(255,255,255,.14)}
.student-home-footer-card{display:flex;align-items:center;gap:12px;min-height:48px;padding:10px 11px;border:1px solid rgba(255,255,255,.14);border-radius:12px;color:#fff;background:rgba(255,255,255,.07);font-size:13px;font-weight:700}
.student-home-footer-icon{display:grid;place-items:center;width:22px;flex:0 0 22px}
.sidebar:not(.active) .student-home-footer-card{justify-content:center;padding:9px 0}
.sidebar:not(.active) .student-home-footer-label{display:none}
@media(max-width:768px){.tracking-status-panel{align-items:flex-start;flex-direction:column}.tracking-badge.wait{align-self:flex-end;margin-bottom:10px}.tracking-actions{flex-direction:column;align-items:stretch}.allow-btn,.decline-btn{width:100%}.self-monitoring-grid{grid-template-columns:1fr}}

</style>
</head>
<body>

<!-- =========================================================
     SIDEBAR
========================================================= -->
<aside class="sidebar" id="sidebar">

    <div class="sidebar-top-row">
        <div class="sidebar-heading-row">
            <div class="sidebar-title-group">
                <span class="sidebar-title-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24">
                        <path d="M4 6h16M4 12h16M4 18h16"></path>
                    </svg>
                </span>
                <h2 class="sidebar-title" id="studentSidebarTitle">Student Sidebar Menu</h2>
            </div>
        </div>
        <button id="toggleBtn" class="sidebar-toggle" type="button" aria-expanded="false" aria-controls="studentSidebarNavigation" aria-label="Expand sidebar" title="Expand sidebar">
            <span class="sidebar-toggle-icon" aria-hidden="true">›</span>
        </button>
    </div>

    <nav class="student-sidebar-nav" id="studentSidebarNavigation" aria-label="Student navigation">
        <a class="student-sidebar-link student-sidebar-home-link" href="Homepage.php#home" aria-current="page" aria-label="Home" title="Home">
            <span class="student-sidebar-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="m3 10 9-7 9 7M5.5 9v11h13V9M9.5 20v-6h5v6"></path></svg>
            </span>
            <span class="student-sidebar-link-label">Home</span>
        </a>
        <a class="student-sidebar-link" href="documents.php" aria-label="Uploading Requirements" title="Uploading Requirements">
            <span class="student-sidebar-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="M3 6.5h7l2 2H21v11H3zM12 16v-5m0 0-2 2m2-2 2 2"></path></svg>
            </span>
            <span class="student-sidebar-link-label">Uploading Requirements</span>
        </a>
        <a class="student-sidebar-link" href="Homepage.php#selfMonitoring" aria-label="Self Monitoring" title="Self Monitoring">
            <span class="student-sidebar-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="M4 20V4m0 16h17M8 16v-4m4 4V8m4 8V5m4 11V10"></path></svg>
            </span>
            <span class="student-sidebar-link-label">Self Monitoring</span>
        </a>
        <a class="student-sidebar-link" href="Homepage.php#documentTemplates" aria-label="Documents Template" title="Documents Template">
            <span class="student-sidebar-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="M6 3.5h8l4 4V20a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V4.5a1 1 0 0 1 1-1ZM14 3.5v5h5M9 13h6M9 17h6"></path></svg>
            </span>
            <span class="student-sidebar-link-label">Documents Template</span>
        </a>
        <a class="student-sidebar-link" href="Homepage.php#companyRecommendations" aria-label="OJT Company Recommendation" title="OJT Company Recommendation">
            <span class="student-sidebar-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="M4 21V5l8-2 8 2v16M4 8h16M8 11v2m4-2v2m4-2v2m-8 3v2m4-2v2m4-2v2M10 21v-4h4v4"></path></svg>
            </span>
            <span class="student-sidebar-link-label">OJT Company Recommendation</span>
        </a>
        <?php if ($documentsApproved): ?>
            <a class="student-sidebar-link" href="<?= htmlspecialchars($deploymentPageUrl, ENT_QUOTES, 'UTF-8') ?>" aria-label="Find OJT Company" title="Find OJT Company">
                <span class="student-sidebar-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24"><circle cx="10.8" cy="10.8" r="6.3"></circle><path d="m15.5 15.5 4 4"></path></svg>
                </span>
                <span class="student-sidebar-link-label">Find OJT Company</span>
            </a>
        <?php else: ?>
            <button class="student-sidebar-link is-locked" type="button" aria-disabled="true" aria-label="Find OJT Company, locked until documents are approved" title="Unlocked after the administrator approves your documents">
                <span class="student-sidebar-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24"><path d="M6.5 10V7a5.5 5.5 0 0 1 11 0v3M5 10h14v11H5zM12 14v3"></path></svg>
                </span>
                <span class="student-sidebar-link-label">Find OJT Company</span>
            </button>
        <?php endif; ?>
        <button class="student-sidebar-link student-sidebar-logout-link" type="button" onclick="logoutUser()" aria-label="Log out" title="Log out">
            <span class="student-sidebar-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="m10 17 5-5-5-5m5 5H3M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"></path></svg>
            </span>
            <span class="student-sidebar-link-label">Log Out</span>
        </button>
    </nav>
    <div class="student-sidebar-footer">
        <div class="student-home-footer-card" role="note" aria-label="Student Home Page" title="Student Home Page">
            <span class="student-home-footer-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="m3 10 9-7 9 7M5.5 9v11h13V9M9.5 20v-6h5v6"></path></svg>
            </span>
            <span class="student-home-footer-label">Student Home Page</span>
        </div>
    </div>
</aside>

<!-- =========================================================
     MAIN
========================================================= -->
<div class="container">

    <div class="header">
        <div class="header-content">
            <div class="header-brand">
                <div class="header-brand-logo">
                    <img src="../OJTRACK Student Tracking Logo.png" alt="OJTRACK Student Tracking">
                </div>
                <div class="header-brand-text">
                    <h1>OJTRACK SYSTEM</h1>
                    <p>Online OJT Monitoring and Deployment System</p>
                </div>
            </div>
            <div class="header-actions" aria-label="Student account actions">
                <a class="header-profile-link" href="student_profile.php" aria-label="Open student profile">
                    <?php if ($hasProfilePicture): ?>
                        <img
                            class="header-profile-photo"
                            src="<?= htmlspecialchars($avatar, ENT_QUOTES) ?>"
                            alt=""
                            onerror="this.hidden=true;this.nextElementSibling.hidden=false"
                        >
                        <span class="header-profile-photo header-profile-placeholder" aria-hidden="true" hidden>
                            <svg viewBox="0 0 24 24" fill="none" focusable="false">
                                <circle cx="12" cy="8" r="3.5" fill="currentColor"></circle>
                                <path d="M5 20c.7-3.4 3.3-5.2 7-5.2s6.3 1.8 7 5.2" stroke="currentColor" stroke-width="2" stroke-linecap="round"></path>
                            </svg>
                        </span>
                    <?php else: ?>
                        <span class="header-profile-photo header-profile-placeholder" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" focusable="false">
                                <circle cx="12" cy="8" r="3.5" fill="currentColor"></circle>
                                <path d="M5 20c.7-3.4 3.3-5.2 7-5.2s6.3 1.8 7 5.2" stroke="currentColor" stroke-width="2" stroke-linecap="round"></path>
                            </svg>
                        </span>
                    <?php endif; ?>
                    <span class="header-profile-name"><?= htmlspecialchars($displayName, ENT_QUOTES) ?></span>
                </a>
                    <div class="header-notifications" id="headerNotificationDropdown">
                        <button
                            class="header-action-button"
                            id="headerNotificationButton"
                            type="button"
                            aria-label="Notifications: <?= count($homepageNotifications) ?>"
                            aria-haspopup="true"
                            aria-expanded="false"
                            aria-controls="headerNotificationPanel"
                            title="Notifications"
                        >
                            <svg viewBox="0 0 24 24" aria-hidden="true">
                                <path d="M12 22a2.25 2.25 0 0 0 2.24-2h-4.48A2.25 2.25 0 0 0 12 22Zm7-6v-5a7 7 0 0 0-5.5-6.84V3a1.5 1.5 0 0 0-3 0v1.16A7 7 0 0 0 5 11v5l-2 2v1h18v-1l-2-2Z"/>
                            </svg>
                            <?php if ($homepageNotifications !== []): ?>
                                <span class="header-notification-badge" id="headerNotificationBadge" aria-hidden="true"><?= count($homepageNotifications) > 9 ? '9+' : count($homepageNotifications) ?></span>
                            <?php endif; ?>
                        </button>
                        <div class="header-notification-panel" id="headerNotificationPanel" role="region" aria-label="Student notifications" hidden>
                            <div class="header-notification-heading">
                                <span>Notifications</span>
                                <span id="headerNotificationCount"><?= count($homepageNotifications) ?> unread</span>
                            </div>
                            <div class="header-notification-list">
                                <?php if ($homepageNotifications !== []): ?>
                                    <?php foreach ($homepageNotifications as $notification): ?>
                                        <?php
                                        $notificationKey = hash(
                                            'sha256',
                                            $notification['title'] . "\0" .
                                            $notification['message'] . "\0" .
                                            $notification['href'] . "\0" .
                                            (isset($notification['notified_at'])
                                                ? $notification['notified_at']->format(DateTimeInterface::ATOM)
                                                : '')
                                        );
                                        $notificationTime = $notification['notified_at'] ?? $notificationDateTime;
                                        $notificationTimeIso = $notificationTime->format(DateTimeInterface::ATOM);
                                        $notificationTimeLabel = $notificationTime->format('M j, Y, g:i A');
                                        $notificationTimeTitle = $notificationTime->format('l, F j, Y - g:i:s A T');
                                        $notificationDateLabel = $notification['date_label'] ?? 'Notified ' . $notificationTimeLabel;
                                        $notificationDateTitle = $notification['date_title'] ?? 'Notified: ' . $notificationTimeTitle;
                                        ?>
                                        <a
                                            class="header-notification-item"
                                            href="<?= htmlspecialchars($notification['href'], ENT_QUOTES, 'UTF-8') ?>"
                                            data-notification-key="<?= htmlspecialchars($notificationKey, ENT_QUOTES, 'UTF-8') ?>"
                                        >
                                            <span class="header-notification-icon" aria-hidden="true"><?= htmlspecialchars($notification['icon'], ENT_QUOTES, 'UTF-8') ?></span>
                                            <span class="header-notification-copy">
                                                <?= htmlspecialchars($notification['title'], ENT_QUOTES, 'UTF-8') ?>
                                                <small><?= htmlspecialchars($notification['message'], ENT_QUOTES, 'UTF-8') ?></small>
                                                <time
                                                    class="header-notification-date"
                                                    datetime="<?= htmlspecialchars($notificationTimeIso, ENT_QUOTES, 'UTF-8') ?>"
                                                    title="<?= htmlspecialchars($notificationDateTitle, ENT_QUOTES, 'UTF-8') ?>"
                                                ><?= htmlspecialchars($notificationDateLabel, ENT_QUOTES, 'UTF-8') ?></time>
                                            </span>
                                        </a>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="header-notification-empty">You’re all caught up.</div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <div class="header-settings-dropdown" id="headerSettingsDropdown">
                    <button
                        class="header-action-button"
                        id="headerSettingsButton"
                        type="button"
                        aria-label="Settings"
                        aria-haspopup="true"
                        aria-expanded="false"
                        aria-controls="headerSettingsMenu"
                        title="Settings"
                    >
                        <svg viewBox="0 0 24 24" aria-hidden="true">
                            <path d="M19.14 12.94c.04-.31.06-.62.06-.94s-.02-.63-.07-.94l2.03-1.58a.5.5 0 0 0 .12-.64l-1.92-3.32a.5.5 0 0 0-.61-.22l-2.39.96a7.3 7.3 0 0 0-1.63-.94l-.36-2.54A.49.49 0 0 0 13.88 2h-3.76a.49.49 0 0 0-.49.42L9.27 4.96c-.59.23-1.14.55-1.63.94l-2.39-.96a.5.5 0 0 0-.61.22L2.72 8.48a.5.5 0 0 0 .12.64l2.03 1.58c-.05.31-.07.63-.07.95s.02.63.07.94l-2.03 1.58a.5.5 0 0 0-.12.64l1.92 3.32c.12.21.37.3.61.22l2.39-.96c.49.39 1.04.71 1.63.94l.36 2.54c.04.24.25.42.49.42h3.76c.24 0 .45-.18.49-.42l.36-2.54c.59-.23 1.14-.55 1.63-.94l2.39.96c.23.09.49-.01.61-.22l1.92-3.32a.5.5 0 0 0-.12-.64l-2.02-1.58ZM12 15.5a3.5 3.5 0 1 1 0-7 3.5 3.5 0 0 1 0 7Z"/>
                        </svg>
                    </button>
                    <div class="header-settings-menu" id="headerSettingsMenu">
                        <a href="student_profile.php">
                            <svg viewBox="0 0 24 24" aria-hidden="true">
                                <path d="M12 12a5 5 0 1 0 0-10 5 5 0 0 0 0 10Zm0 2c-4.42 0-8 2.24-8 5v3h16v-3c0-2.76-3.58-5-8-5Z"/>
                            </svg>
                            <span>User Profile</span>
                        </a>
                        <a href="student_biometric_settings.php">
                            <svg viewBox="0 0 24 24" aria-hidden="true">
                                <path d="M12 2a8 8 0 0 0-8 8v2a1 1 0 0 0 2 0v-2a6 6 0 0 1 12 0v2a1 1 0 0 0 2 0v-2a8 8 0 0 0-8-8Zm-4 9a1 1 0 0 0-1 1v1c0 3.2-.8 5.2-2.1 6.7a1 1 0 1 0 1.5 1.3C8.1 19 9 16.4 9 13v-1a1 1 0 0 0-1-1Zm4 0a1 1 0 0 0-1 1v2c0 2.2-.4 3.8-1.3 5.2a1 1 0 1 0 1.7 1.1C11.5 18.5 12 16.5 12 14v-2a1 1 0 0 0-1-1Zm4 0a1 1 0 0 0-1 1v2c0 1.9.4 3.5 1.3 4.8a1 1 0 1 0 1.7-1.1c-.7-1-1-2.2-1-3.7v-2a1 1 0 0 0-1-1Z"/>
                            </svg>
                            <span>
                                Fingerprint &amp; PIN
                                <small>Manage your passkey and device unlock</small>
                            </span>
                        </a>
                        <div class="header-settings-device">
                            <label for="trackingDeviceSelect">Switching Device</label>
                            <select id="trackingDeviceSelect" aria-describedby="trackingDeviceNote">
                                <option value="computer">Laptop / Personal Computer</option>
                                <option value="mobile">Mobile Device</option>
                            </select>
                            <small id="trackingDeviceNote">GPS comes from the device currently running this page.</small>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <main class="main-content">

        <!-- LOCATION REQUEST: same old homepage design, now interactive -->
        <div id="locationRequest"></div>
        <div class="tracking-box" id="trackingBox" style="display:none;">
            <div class="tracking-content">
                <h2>📍 Location Access Request</h2>
                <p>
                    The OJT Monitoring Admin wants permission to track your location during your OJT deployment.
                    Your location will only be used for OJT monitoring and verification of your assigned company location.
                </p>

                <div class="location-warning" id="locationWarning" role="alert" aria-live="assertive" style="display:none;">
                    <div class="location-warning-icon">⚠️</div>
                    <div class="location-warning-text">
                        <strong>Location access is blocked</strong>
                        <p id="locationWarningMessage">Location access was denied. Please allow location access in your browser settings.</p>
                    </div>
                    <div class="location-warning-actions">
                        <button type="button" class="location-warning-btn" id="locationWarningRetryBtn">Retry Access</button>
                    </div>
                </div>

                <div class="tracking-actions">
                    <button class="allow-btn" id="allowLocationBtn" type="button">📍 Allow Location Access</button>
                    <button class="decline-btn" id="declineLocationBtn" type="button">✕ Decline</button>
                </div>
                <div class="tracking-note">After you click Allow, your browser may display its own location permission prompt. You must allow it for live tracking to work.</div>
            </div>
        </div>

        <!-- LIVE STATUS -->
        <div class="tracking-status-panel" id="trackingStatusPanel" style="display:none;">
            <div class="tracking-status-left">
                <span class="status-dot" id="statusDot"></span>
                <div>
                    <strong id="trackingTitle">Location Tracking</strong>
                    <p id="trackingSub">OJT hours: 8:00 AM – 5:00 PM • Company: <?= htmlspecialchars($companyName, ENT_QUOTES) ?></p>
                </div>
            </div>
            <span class="tracking-badge off" id="trackingBadge">NOT ACTIVE</span>
        </div>

        <div class="home-overview" id="homeOverview">
            <!-- WELCOME -->
            <section class="hero" id="home">
                <div class="hero-icon">🎓</div>
                <h2>Welcome to OJTRACK</h2>
                <p>
                    Manage your internship journey easily through document submission,
                    OJT deployment tracking, and academic monitoring — all in one secure system.
                </p>
            </section>

            <section class="tracking-mode-card" aria-labelledby="trackingModeTitle">
                <div class="tracking-mode-copy">
                    <span class="tracking-mode-icon" aria-hidden="true">📡</span>
                    <div>
                        <h3 id="trackingModeTitle">Tracking Mode</h3>
                        <p id="trackingModeDescription">
                            <?php if ($trackingModeActive): ?>
                                You are deployed and geolocation tracking is active.
                            <?php elseif (!$studentIsDeployed): ?>
                                Tracking will remain inactive until your OJT deployment is recorded.
                            <?php elseif (!$locationPermission): ?>
                                Your deployment is approved. Enable location access to start tracking during OJT hours.
                            <?php elseif ($trackingModeWaiting): ?>
                                Location access is saved. Tracking will automatically start during OJT hours (8:00 AM–5:00 PM).
                            <?php else: ?>
                                Your saved location access is ready. Live tracking is starting automatically.
                            <?php endif; ?>
                        </p>
                    </div>
                </div>
                <div class="tracking-mode-actions">
                    <button
                        class="tracking-mode-action"
                        type="button"
                        id="enableLocationTrackingButton"
                        <?= (!$studentIsDeployed || $locationPermission) ? 'hidden' : '' ?>
                        <?= !$trackingWithinOjtHours ? 'disabled' : '' ?>
                    ><?= $trackingWithinOjtHours ? 'Enable Location Tracking' : 'Available during OJT hours' ?></button>
                    <span
                        class="tracking-mode-status <?= $trackingModeActive ? 'active' : (($trackingModeWaiting || $trackingModeStarting) ? 'waiting' : 'inactive') ?>"
                        id="trackingModeStatus"
                        role="status"
                        aria-live="polite"
                    ><?= $trackingModeActive ? 'ACTIVE' : ($trackingModeWaiting ? 'WAITING' : ($trackingModeStarting ? 'STARTING' : 'INACTIVE')) ?></span>
                </div>
            </section>

            <section class="home-announcements" aria-labelledby="homeAnnouncementsTitle">
                <div class="home-announcements-heading">
                    <span class="home-announcement-icon" aria-hidden="true">📢</span>
                    <span class="home-announcements-copy">
                        <strong id="homeAnnouncementsTitle">Announcements</strong>
                        <small>Updates and events from the Super Admin</small>
                    </span>
                    <button class="announcement-refresh-button" id="refreshAnnouncementsButton" type="button" title="Refresh announcements">
                        <i class="fa-solid fa-rotate" aria-hidden="true"></i> Refresh
                    </button>
                </div>
                <?php if ($announcementsLoadFailed): ?>
                    <p class="announcement-load-error" role="alert">Announcements could not be loaded. Refresh this page to try again.</p>
                <?php elseif ($homepageAnnouncements === []): ?>
                    <p class="announcement-empty">There are no announcements at this time.</p>
                <?php else: ?>
                    <div class="announcement-list">
                        <?php foreach ($homepageAnnouncements as $announcement): ?>
                            <?php
                            $isEventAnnouncement = $announcement['type'] === 'event';
                            $eventDate = $announcement['event_date'];
                            $eventDateLabel = $announcement['event_date_label'];
                            $eventStartLabel = $announcement['event_start_label'];
                            $eventEndLabel = $announcement['event_end_label'];
                            $eventStatusClass = $announcement['event_status'] === 'Happening now'
                                ? 'active'
                                : strtolower(str_replace(' ', '-', $announcement['event_status']));
                            ?>
                            <article class="announcement-list-item <?= $isEventAnnouncement ? 'event' : '' ?>">
                                <div class="announcement-list-meta">
                                    <span class="announcement-kind <?= $isEventAnnouncement ? 'event' : '' ?>">
                                        <?= $isEventAnnouncement ? '📅 Event' : 'Announcement' ?>
                                    </span>
                                    <?php if ($isEventAnnouncement && $eventDateLabel !== ''): ?>
                                        <time class="announcement-event-date" datetime="<?= htmlspecialchars($eventDate, ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-regular fa-calendar" aria-hidden="true"></i> Date: <?= htmlspecialchars($eventDateLabel, ENT_QUOTES, 'UTF-8') ?>
                                        </time>
                                    <?php endif; ?>
                                    <?php if ($isEventAnnouncement && $eventStartLabel !== ''): ?>
                                        <time class="announcement-event-date" datetime="<?= htmlspecialchars($announcement['event_start'], ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-regular fa-clock" aria-hidden="true"></i> Starts: <?= htmlspecialchars($eventStartLabel, ENT_QUOTES, 'UTF-8') ?> PHT
                                        </time>
                                    <?php endif; ?>
                                    <?php if ($isEventAnnouncement && $eventEndLabel !== ''): ?>
                                        <time class="announcement-event-date" datetime="<?= htmlspecialchars($announcement['event_end'], ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="fa-solid fa-flag-checkered" aria-hidden="true"></i> Ends: <?= htmlspecialchars($eventEndLabel, ENT_QUOTES, 'UTF-8') ?> PHT
                                        </time>
                                    <?php endif; ?>
                                    <?php if ($isEventAnnouncement && $announcement['event_status'] !== ''): ?>
                                        <span class="announcement-event-status <?= htmlspecialchars($eventStatusClass, ENT_QUOTES, 'UTF-8') ?>">
                                            <?= htmlspecialchars($announcement['event_status'], ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <h4><?= htmlspecialchars($announcement['title'], ENT_QUOTES, 'UTF-8') ?></h4>
                                <p><?= htmlspecialchars($announcement['message'], ENT_QUOTES, 'UTF-8') ?></p>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>

        <section class="resource-area" id="studentResources" aria-label="Student resources" hidden>
            <div class="resource-sections">
            <section class="card resource-panel self-monitoring-panel" id="selfMonitoring" aria-labelledby="selfMonitoringTitle">
                <div class="card-icon" aria-hidden="true">📊</div>
                <h3 id="selfMonitoringTitle">Self Monitoring</h3>
                <p>Review documents approved by the administrator and check your OJT company assignment.</p>

                <div class="self-monitoring-grid">
                    <section class="self-monitoring-card self-monitoring-company-card" aria-labelledby="selfMonitoringCompanyTitle">
                        <div class="self-monitoring-card-heading">
                            <span class="self-monitoring-card-icon" aria-hidden="true">🏢</span>
                            <span class="self-monitoring-eyebrow">Deployment</span>
                        </div>
                        <h4 id="selfMonitoringCompanyTitle">Assigned OJT Company</h4>
                        <?php if ($assignedCompanyName !== ''): ?>
                            <p class="self-monitoring-company-name"><?= htmlspecialchars($assignedCompanyName, ENT_QUOTES, 'UTF-8') ?></p>
                            <span class="self-monitoring-status-pill assigned">
                                <?= htmlspecialchars($deploymentStatus !== '' ? ucfirst($deploymentStatus) : 'Assigned', ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        <?php else: ?>
                            <p class="self-monitoring-empty-title">No company assignment yet</p>
                            <p class="self-monitoring-helper">Your assigned company will appear here when the deployment is recorded.</p>
                        <?php endif; ?>
                    </section>

                    <section class="self-monitoring-card self-monitoring-documents-card" aria-labelledby="selfMonitoringDocumentsTitle">
                        <div class="self-monitoring-section-heading">
                            <h4 id="selfMonitoringDocumentsTitle">Documents approved by admin</h4>
                            <?php if (!$selfMonitoringDocumentsLoadFailed && $selfMonitoringDocuments !== []): ?>
                                <span class="self-monitoring-status-pill assigned">
                                    <?= count($selfMonitoringDocuments) ?> approved
                                </span>
                            <?php elseif ($documentsApprovalStatus === 'approved'): ?>
                                <span class="self-monitoring-status-pill assigned">Approved</span>
                            <?php else: ?>
                                <span class="self-monitoring-status-pill pending">
                                    <?= htmlspecialchars(ucfirst($documentsApprovalStatus !== '' ? $documentsApprovalStatus : 'pending'), ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            <?php endif; ?>
                        </div>

                        <?php if ($selfMonitoringDocumentsLoadFailed): ?>
                            <p class="self-monitoring-empty" role="status">Approved documents could not be loaded. Please refresh the page.</p>
                        <?php elseif ($selfMonitoringDocuments !== []): ?>
                            <ul class="self-monitoring-document-list" aria-label="Documents approved by the administrator">
                                <?php foreach ($selfMonitoringDocuments as $approvedDocument): ?>
                                    <?php
                                    $approvedDocumentUrl = '../view_document.php?file=' .
                                        rawurlencode($approvedDocument['file_path']);
                                    ?>
                                    <li class="self-monitoring-document-item">
                                        <span class="self-monitoring-document-icon" aria-hidden="true">📄</span>
                                        <span class="self-monitoring-document-copy">
                                            <strong><?= htmlspecialchars($approvedDocument['name'], ENT_QUOTES, 'UTF-8') ?></strong>
                                            <small><?= htmlspecialchars($approvedDocument['filename'], ENT_QUOTES, 'UTF-8') ?></small>
                                        </span>
                                        <span class="self-monitoring-document-actions">
                                            <a
                                                class="self-monitoring-document-action"
                                                href="<?= htmlspecialchars($approvedDocumentUrl, ENT_QUOTES, 'UTF-8') ?>"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                aria-label="View <?= htmlspecialchars($approvedDocument['name'], ENT_QUOTES, 'UTF-8') ?>"
                                                title="View document"
                                            >
                                                <svg viewBox="0 0 24 24" aria-hidden="true">
                                                    <path d="M2.5 12s3.4-6.5 9.5-6.5 9.5 6.5 9.5 6.5-3.4 6.5-9.5 6.5S2.5 12 2.5 12Z"></path>
                                                    <circle cx="12" cy="12" r="2.7"></circle>
                                                </svg>
                                            </a>
                                            <a
                                                class="self-monitoring-document-action"
                                                href="<?= htmlspecialchars($approvedDocumentUrl . '&download=1', ENT_QUOTES, 'UTF-8') ?>"
                                                download="<?= htmlspecialchars($approvedDocument['filename'], ENT_QUOTES, 'UTF-8') ?>"
                                                aria-label="Download <?= htmlspecialchars($approvedDocument['name'], ENT_QUOTES, 'UTF-8') ?>"
                                                title="Download document"
                                            >
                                                <svg viewBox="0 0 24 24" aria-hidden="true">
                                                    <path d="M12 3v11m0 0 4-4m-4 4-4-4M5 17v3h14v-3"></path>
                                                </svg>
                                            </a>
                                        </span>
                                        <span class="self-monitoring-approved-label">✓ Approved</span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                            <?php if (in_array($documentsApprovalStatus, ['rejected', 'disapproved'], true)): ?>
                                <p class="self-monitoring-empty" role="status">Other requirements need updates. Check Uploading Requirements for the administrator’s feedback.</p>
                            <?php endif; ?>
                        <?php elseif ($documentsApprovalStatus === 'approved'): ?>
                            <p class="self-monitoring-empty" role="status">No uploaded requirement files were found for this approved submission.</p>
                        <?php elseif (in_array($documentsApprovalStatus, ['rejected', 'disapproved'], true)): ?>
                            <p class="self-monitoring-empty" role="status">The administrator requested updates. Check Uploading Requirements for the review status.</p>
                        <?php elseif ($documentsComplete): ?>
                            <p class="self-monitoring-empty" role="status">Your documents are waiting for administrator review.</p>
                        <?php else: ?>
                            <p class="self-monitoring-empty" role="status">Approved documents will appear here after you submit the requirements and the administrator approves them.</p>
                        <?php endif; ?>
                    </section>
                </div>
            </section>

            <section class="card resource-panel" id="documentTemplates" aria-labelledby="documentTemplatesTitle">
                <div class="card-icon">📄</div>
                <h3 id="documentTemplatesTitle">Documents Template</h3>
                <p>Download available document templates as often as you need.</p>
                <?php if ($templateLoadFailed): ?>
                    <p class="document-template-empty" role="status">Templates could not be loaded. Please refresh the page.</p>
                <?php elseif ($downloadableTemplates === []): ?>
                    <p class="document-template-empty">No document templates are currently available.</p>
                <?php else: ?>
                    <ul class="document-template-list" aria-label="Available document templates">
                        <?php foreach ($downloadableTemplates as $template): ?>
                            <?php
                            $templateName = htmlspecialchars($template['name'], ENT_QUOTES, 'UTF-8');
                            $templateUrl = 'download_template.php?id=' . rawurlencode($template['id']);
                            ?>
                            <li class="document-template-item">
                                <span class="document-template-name"><?= $templateName ?></span>
                                <a
                                    class="document-template-download"
                                    href="<?= htmlspecialchars($templateUrl, ENT_QUOTES, 'UTF-8') ?>"
                                    aria-label="Download <?= $templateName ?>"
                                >
                                    <i class="fa-solid fa-download" aria-hidden="true"></i>
                                    Download
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>

            <section class="card resource-panel" id="companyRecommendations" aria-labelledby="companyRecommendationsTitle">
                <div class="card-icon">🏢</div>
                <h3 id="companyRecommendationsTitle">OJT Company Recommendation</h3>
                <p>
                    <?php if ($recommendationProgram !== ''): ?>
                        Suggested companies for <?= htmlspecialchars($recommendationProgram, ENT_QUOTES, 'UTF-8') ?>.
                    <?php else: ?>
                        Suggested companies based on your academic program.
                    <?php endif; ?>
                </p>
                <?php if ($recommendationLoadFailed): ?>
                    <p class="document-template-empty" role="status">Company recommendations could not be loaded. Please refresh the page.</p>
                <?php elseif ($recommendationProgram === ''): ?>
                    <p class="document-template-empty">Add your academic program to your student profile to see relevant companies.</p>
                <?php elseif ($recommendedCompanies === []): ?>
                    <p class="document-template-empty">There are no company recommendations for your program yet.</p>
                <?php else: ?>
                    <div class="company-recommendation-tools">
                        <input
                            id="companyRecommendationSearch"
                            class="company-recommendation-search"
                            type="search"
                            placeholder="Search recommended companies..."
                            aria-label="Search recommended companies"
                        >
                        <button
                            id="companyRecommendationSearchButton"
                            class="company-recommendation-search-button"
                            type="button"
                            aria-label="Search recommendations"
                            title="Search recommendations"
                        >
                            <svg viewBox="0 0 24 24" aria-hidden="true">
                                <circle cx="10.8" cy="10.8" r="6.3"></circle>
                                <path d="m15.5 15.5 4 4"></path>
                            </svg>
                            <span>Search</span>
                        </button>
                        <button
                            id="companyRecommendationSortButton"
                            class="company-recommendation-sort-button"
                            type="button"
                            aria-label="Sort companies by name from Z to A"
                            title="Sort companies by name from Z to A"
                        >
                            <svg viewBox="0 0 24 24" aria-hidden="true">
                                <path d="M4 6h8M4 11h6M4 16h4M18 5v14m0 0-3-3m3 3 3-3"></path>
                            </svg>
                            <span>Sort</span>
                        </button>
                    </div>
                    <ul class="company-recommendation-list" id="companyRecommendationList" aria-label="Recommended OJT companies">
                        <?php foreach ($recommendedCompanies as $recommendedCompany): ?>
                            <?php
                            $recommendedName = htmlspecialchars($recommendedCompany['name'], ENT_QUOTES, 'UTF-8');
                            $recommendedAddress = trim($recommendedCompany['address']);
                            $recommendedContact = trim($recommendedCompany['contact']);
                            $mapSearch = $recommendedAddress !== ''
                                ? $recommendedAddress
                                : $recommendedCompany['name'];
                            $mapUrl = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($mapSearch);
                            ?>
                            <li
                                class="company-recommendation-item"
                                data-company-search="<?= htmlspecialchars(strtolower($recommendedCompany['name'] . ' ' . $recommendedAddress . ' ' . $recommendedContact), ENT_QUOTES, 'UTF-8') ?>"
                                data-company-name="<?= htmlspecialchars($recommendedCompany['name'], ENT_QUOTES, 'UTF-8') ?>"
                            >
                                <div class="company-recommendation-copy">
                                    <span class="company-recommendation-name">
                                        <span class="company-recommendation-field-label">Company Name:</span>
                                        <?= $recommendedName ?>
                                    </span>
                                    <span class="company-recommendation-detail">
                                        <i class="fa-solid fa-location-dot" aria-hidden="true"></i>
                                        <span>
                                            <span class="company-recommendation-field-label">Address:</span>
                                            <?= htmlspecialchars($recommendedAddress !== '' ? $recommendedAddress : 'Address not provided', ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    </span>
                                    <span class="company-recommendation-detail">
                                        <i class="fa-solid fa-address-book" aria-hidden="true"></i>
                                        <span>
                                            <span class="company-recommendation-field-label">Contact:</span>
                                            <?= htmlspecialchars($recommendedContact !== '' ? $recommendedContact : 'Contact not provided', ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    </span>
                                </div>
                                <button
                                    class="company-recommendation-map"
                                    type="button"
                                    data-map-url="<?= htmlspecialchars($mapUrl, ENT_QUOTES, 'UTF-8') ?>"
                                    aria-label="View <?= $recommendedName ?> on Google Maps"
                                    title="View on Google Maps"
                                >
                                    <i class="fa-solid fa-map-location-dot" aria-hidden="true"></i> View Map
                                </button>
                            </li>
                        <?php endforeach; ?>
                        <li id="companyRecommendationNoResults" class="document-template-empty" hidden>No matching companies.</li>
                    </ul>
                <?php endif; ?>
            </section>
            </div>
        </section>

        <div class="footer">OJTRACK • OJT Monitoring and Deployment System</div>
    </main>
</div>

<div class="toast" id="toast"></div>

<script>

const STUDENT_ID = <?= json_encode($canonicalStudentId) ?>;
const INITIAL_REQUEST = <?= json_encode(strtolower($trackingRequest)) ?>;
const INITIAL_PERMISSION = <?= $locationPermission ? 'true' : 'false' ?>;
const INITIAL_TRACKING = <?= $trackingActive ? 'true' : 'false' ?>;
const IS_DEPLOYED = <?= $studentIsDeployed ? 'true' : 'false' ?>;
let watchId = null;
let trackingStarted = false;
let locationHeartbeatTimer = null;
let locationHeartbeatInProgress = false;
let lastLocationSentAt = 0;
let requestModalShown = false;
let pollingBusy = false;

const $ = id => document.getElementById(id);
function showToast(message, error = false){
    const toast = document.getElementById('toast');
    if(!toast) return;

    toast.textContent = message;
    toast.className = 'toast' + (error ? ' error' : '');
    toast.setAttribute('role', error ? 'alert' : 'status');
    toast.setAttribute('aria-live', error ? 'assertive' : 'polite');
    toast.setAttribute('tabindex', '0');

    clearTimeout(window.__toastTimer);

    requestAnimationFrame(() => {
        toast.classList.add('show');
    });

    window.__toastTimer = setTimeout(() => {
        toast.classList.remove('show');
    }, 4500);

    toast.onclick = () => {
        toast.classList.remove('show');
    };

    toast.onkeydown = (event) => {
        if(event.key === 'Enter' || event.key === ' ' || event.key === 'Escape'){
            event.preventDefault();
            toast.classList.remove('show');
        }
    };
}
function showLocationWarning(message='Location access was denied. Please allow location access in your browser settings.'){
    const warning=$('locationWarning');
    const box=$('trackingBox');
    const text=$('locationWarningMessage');
    if(text) text.textContent=message;
    if(warning) warning.style.display='flex';
    if(box) box.classList.add('denied');
}
function hideLocationWarning(){
    const warning=$('locationWarning');
    const box=$('trackingBox');
    if(warning) warning.style.display='none';
    if(box) box.classList.remove('denied');
}
function isOJTHours(){const p=new Intl.DateTimeFormat('en-US',{timeZone:'Asia/Manila',hour:'2-digit',minute:'2-digit',second:'2-digit',hour12:false}).formatToParts(new Date());let h=0,m=0,s=0;p.forEach(x=>{if(x.type==='hour')h=+x.value;if(x.type==='minute')m=+x.value;if(x.type==='second')s=+x.value});const n=h*3600+m*60+s;return n>=28800&&n<61200}
function updateTrackingUI(active, permission, requestStatus=''){
    const dot=$('statusDot'); const title=$('trackingTitle'); const badge=$('trackingBadge');
    if(dot) dot.classList.toggle('live',active);
    if(title) title.textContent=active?'Location Tracking Active':(permission?'Location Permission Granted':'Location Tracking');
    if(badge){ badge.className='tracking-badge '+(active?'live':(permission?'wait':'off')); badge.textContent=active?'LIVE':(permission?'AUTHORIZED':'NOT ACTIVE'); }
    const panel=$('trackingStatusPanel');
    if(panel) panel.style.display=(active||permission)?'block':'none';
    const withinOjtHours=isOJTHours();
    const trackingModeActive=IS_DEPLOYED&&active&&permission&&withinOjtHours;
    const waitingForHours=IS_DEPLOYED&&permission&&!withinOjtHours;
    const starting=IS_DEPLOYED&&permission&&withinOjtHours&&!trackingModeActive;
    const modeStatus=$('trackingModeStatus');
    const modeDescription=$('trackingModeDescription');
    const enableTrackingButton=$('enableLocationTrackingButton');
    if(modeStatus){
        modeStatus.className='tracking-mode-status '+(trackingModeActive?'active':((waitingForHours||starting)?'waiting':'inactive'));
        modeStatus.textContent=trackingModeActive?'ACTIVE':(waitingForHours?'WAITING':(starting?'STARTING':'INACTIVE'));
    }
    if(modeDescription){
        modeDescription.textContent=trackingModeActive
            ?'You are deployed and geolocation tracking is active.'
            :IS_DEPLOYED
                ?!permission
                    ?'Your deployment is approved. Enable location access to start tracking during OJT hours.'
                    :waitingForHours
                        ?'Location access is saved. Tracking will automatically start during OJT hours (8:00 AM–5:00 PM).'
                        :'Your saved location access is ready. Live tracking is starting automatically.'
                :'Tracking will remain inactive until your OJT deployment is recorded.';
    }
    if(enableTrackingButton){
        const requestIsPending=requestStatus==='requested';
        enableTrackingButton.hidden=!IS_DEPLOYED||permission||requestIsPending;
        enableTrackingButton.disabled=!withinOjtHours;
        enableTrackingButton.textContent=withinOjtHours
            ?'Enable Location Tracking'
            :'Available during OJT hours';
    }
}
function showRequest(){
    if(requestModalShown) return;
    const box=$('trackingBox');
    if(box){
        box.style.display='block';
        requestModalShown=true;
        setTimeout(()=>{
            box.scrollIntoView({behavior:'smooth', block:'center'});
        }, 50);
    }
}
function hideRequest(){const box=$('trackingBox');if(box)box.style.display='none';requestModalShown=false}

async function api(url, options={}){const r=await fetch(url,{credentials:'same-origin',cache:'no-store',...options});const text=await r.text();let data;try{data=JSON.parse(text)}catch(e){throw new Error('Server returned an invalid response.');}if(!r.ok||!data.success)throw new Error(data.message||'Request failed.');return data}

const trackingDeviceSelect=$('trackingDeviceSelect');
const trackingDeviceStorageKey='ojtrack.trackingDevice.'+STUDENT_ID;
const detectedTrackingDevice=/android|iphone|ipad|ipod|mobile/i.test(navigator.userAgent)?'mobile':'computer';
let trackingDevice=detectedTrackingDevice;
try{
    const savedTrackingDevice=localStorage.getItem(trackingDeviceStorageKey);
    if(savedTrackingDevice==='computer'||savedTrackingDevice==='mobile')trackingDevice=savedTrackingDevice;
}catch(error){
    console.warn('Unable to load tracking device preference:',error.message);
}
if(trackingDeviceSelect){
    trackingDeviceSelect.value=trackingDevice;
    trackingDeviceSelect.addEventListener('change',()=>{
        const selectedDevice=trackingDeviceSelect.value;
        if(selectedDevice!=='computer'&&selectedDevice!=='mobile')return;
        trackingDevice=selectedDevice;
        try{
            localStorage.setItem(trackingDeviceStorageKey,trackingDevice);
            showToast('Tracking device preference saved. GPS still comes from the device running this page.');
        }catch(error){
            console.warn('Unable to save tracking device preference:',error.message);
            showToast('Preference applies on this page only; browser storage is unavailable.',true);
        }
    });
}

async function checkTrackingStatus(){
    if(pollingBusy)return;pollingBusy=true;
    try{
        const data=await api('Homepage.php?api=tracking_status&_='+Date.now());
        const req=(data.request_status||'').toLowerCase();
        const permission=!!data.location_permission;
        const active=!!data.tracking_active;
        updateTrackingUI(active,permission,req);
        if((!active||!data.within_ojt_hours)&&trackingStarted)stopTracking();
        if(req==='requested'&&!permission&&!active)showRequest();
        else if(req!=='requested')hideRequest();
        if(active&&permission&&IS_DEPLOYED&&!trackingStarted&&isOJTHours())startTracking(false);
    }catch(e){console.warn('Tracking status:',e.message)}finally{pollingBusy=false}
}

async function respond(action){
    const allow=$('allowLocationBtn'), decline=$('declineLocationBtn');
    if (!allow || !decline) return;

    hideLocationWarning();
    allow.disabled = true;
    decline.disabled = true;

    try {
        const fd = new FormData();
        fd.append('action', action);

        const response = fetch('Homepage.php?api=respond_tracking', {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
            cache: 'no-store'
        }).then(async r => {
            const text = await r.text();
            let data;
            try { data = JSON.parse(text); } catch (e) { throw new Error('Server returned an invalid response.'); }
            if (!r.ok || !data.success) throw new Error(data.message || 'Unable to process the tracking response.');
            return data;
        });

        if (action === 'decline') {
            const data = await response;
            hideRequest();
            updateTrackingUI(false, false, 'declined');
            showToast(data.message || 'Location tracking request declined.');
            return;
        }

        hideRequest();
        requestBrowserLocation();
    } catch (e) {
        showToast(e.message || 'Unable to continue with location access.', true);
        allow.disabled = false;
        decline.disabled = false;
    }
}

async function requestBrowserLocation(){
    const allow=$('allowLocationBtn');
    const decline=$('declineLocationBtn');

    if(!navigator.geolocation){
        showLocationWarning('Your browser does not support geolocation. Please use a browser with location access enabled.');
        showToast('Your browser does not support geolocation.',true);
        updateTrackingUI(false,false);
        if(allow) allow.disabled = false;
        if(decline) decline.disabled = false;
        return;
    }

    if(!isOJTHours()){
        showLocationWarning('Tracking is available only from 8:00 AM to 5:00 PM. Please try again during OJT hours.');
        showToast('Tracking is available only from 8:00 AM to 5:00 PM. Please try again during OJT hours.', true);
        updateTrackingUI(false,INITIAL_PERMISSION);
        if(allow) allow.disabled = false;
        if(decline) decline.disabled = false;
        return;
    }

    hideLocationWarning();

    navigator.geolocation.getCurrentPosition(async position=>{
        try{
            const fd=new FormData();fd.append('permission','granted');
            const result=await api('Homepage.php?api=permission',{method:'POST',body:fd});
            hideLocationWarning();
            updateTrackingUI(!!result.tracking_active,true,'accepted');
            if(result.tracking_active){
                showToast('Location permission granted. Live tracking started.');
                await sendLocation(position);
                startTracking(false);
            }else{
                showToast('Location access is saved. Tracking will start after your deployment is approved.');
            }
        }catch(e){
            showToast(e.message,true);
            updateTrackingUI(false,false);
            if(allow) allow.disabled = false;
            if(decline) decline.disabled = false;
        }
    },async error=>{
        const permissionDenied=error.code===error.PERMISSION_DENIED;
        const message=permissionDenied
            ?'Location access was denied. Please allow location access in your browser settings.'
            :'Unable to determine your location. Check your device settings and try again.';
        if(permissionDenied){
            const fd=new FormData();fd.append('permission','denied');
            try{await api('Homepage.php?api=permission',{method:'POST',body:fd})}
            catch(e){console.warn('Unable to update denied location permission:',e.message)}
        }
        updateTrackingUI(false,false,'accepted');
        showLocationWarning(message);
        showToast(message,true);
        if(allow) allow.disabled = false;
        if(decline) decline.disabled = false;
    },{enableHighAccuracy:true,maximumAge:0,timeout:15000});
}

function handleTrackingLocationError(err){
    console.warn('GPS:',err);
    if(err.code===1){
        stopTracking();
        const fd=new FormData();fd.append('permission','denied');
        api('Homepage.php?api=permission',{method:'POST',body:fd})
            .then(()=>updateTrackingUI(false,false,'accepted'))
            .catch(error=>console.warn('Unable to update location permission:',error.message));
        showLocationWarning('Location access was denied. Please allow location access in your browser settings.');
        showToast('Browser location permission was denied.',true);
    }
}

function startTracking(fromReload=false){
    if(trackingStarted||!navigator.geolocation||!isOJTHours())return;
    trackingStarted=true;
    lastLocationSentAt=0;
    watchId=navigator.geolocation.watchPosition(async pos=>{
        if(!isOJTHours()){stopTracking();return}
        await sendLocation(pos);
    },handleTrackingLocationError,{enableHighAccuracy:true,maximumAge:5000,timeout:15000});
    locationHeartbeatTimer=window.setInterval(()=>{
        if(
            !trackingStarted||
            !isOJTHours()||
            locationHeartbeatInProgress||
            Date.now()-lastLocationSentAt<30000
        )return;

        locationHeartbeatInProgress=true;
        navigator.geolocation.getCurrentPosition(async pos=>{
            try{
                await sendLocation(pos);
            }finally{
                locationHeartbeatInProgress=false;
            }
        },err=>{
            locationHeartbeatInProgress=false;
            handleTrackingLocationError(err);
        },{enableHighAccuracy:true,maximumAge:0,timeout:15000});
    },30000);
}
function stopTracking(){
    if(watchId!==null){navigator.geolocation.clearWatch(watchId);watchId=null}
    if(locationHeartbeatTimer!==null){window.clearInterval(locationHeartbeatTimer);locationHeartbeatTimer=null}
    locationHeartbeatInProgress=false;
    trackingStarted=false;
    updateTrackingUI(false,true)
}
async function sendLocation(pos){
    if(!isOJTHours())return;
    const fd=new FormData();fd.append('latitude',pos.coords.latitude);fd.append('longitude',pos.coords.longitude);fd.append('accuracy',pos.coords.accuracy??'');fd.append('device_type',trackingDevice);
    try{
        const data=await api('Homepage.php?api=location',{method:'POST',body:fd});
        if(data.stop_tracking){stopTracking();return}
        lastLocationSentAt=Date.now();
        updateTrackingUI(true,true)
    }catch(e){console.warn('Location save:',e.message)}
}

const refreshAnnouncementsButton=$('refreshAnnouncementsButton');
if(refreshAnnouncementsButton){
    refreshAnnouncementsButton.addEventListener('click',()=>window.location.reload());
}

const allowBtn=$('allowLocationBtn');
const declineBtn=$('declineLocationBtn');
const locationWarningRetryBtn=$('locationWarningRetryBtn');
const enableTrackingBtn=$('enableLocationTrackingButton');

const companyRecommendationSearch=$('companyRecommendationSearch');
if(companyRecommendationSearch){
    const companyRecommendationList=$('companyRecommendationList');
    const companyRecommendationRows=[...document.querySelectorAll('.company-recommendation-item')];
    const companyRecommendationNoResults=$('companyRecommendationNoResults');
    const companyRecommendationSortButton=$('companyRecommendationSortButton');
    let companyRecommendationsAscending=true;
    const filterCompanyRecommendations=()=>{
        const query=companyRecommendationSearch.value.trim().toLowerCase();
        let visibleCount=0;
        companyRecommendationRows.forEach(row=>{
            const matches=(row.dataset.companySearch||'').includes(query);
            row.hidden=!matches;
            if(matches) visibleCount++;
        });
        if(companyRecommendationNoResults) companyRecommendationNoResults.hidden=visibleCount>0;
    };
    const sortCompanyRecommendations=()=>{
        companyRecommendationRows.sort((first,second)=>{
            const comparison=(first.dataset.companyName||'').localeCompare(
                second.dataset.companyName||'',
                undefined,
                {sensitivity:'base'}
            );
            return companyRecommendationsAscending?comparison:-comparison;
        });
        companyRecommendationRows.forEach(row=>companyRecommendationList.insertBefore(row,companyRecommendationNoResults));
        const nextDirection=companyRecommendationsAscending?'Z to A':'A to Z';
        companyRecommendationSortButton.setAttribute('aria-label',`Sort companies by name from ${nextDirection}`);
        companyRecommendationSortButton.setAttribute('title',`Sort companies by name from ${nextDirection}`);
        companyRecommendationSortButton.classList.toggle('is-descending',!companyRecommendationsAscending);
    };
    companyRecommendationSearch.addEventListener('input',filterCompanyRecommendations);
    $('companyRecommendationSearchButton').addEventListener('click',filterCompanyRecommendations);
    companyRecommendationSortButton.addEventListener('click',()=>{
        companyRecommendationsAscending=!companyRecommendationsAscending;
        sortCompanyRecommendations();
    });
    companyRecommendationList.addEventListener('click',event=>{
        if(!(event.target instanceof Element)) return;
        const mapButton=event.target.closest('button.company-recommendation-map');
        if(!mapButton) return;
        const mapUrl=mapButton.dataset.mapUrl;
        if(mapUrl) window.open(mapUrl,'_blank','noopener,noreferrer');
    });
    companyRecommendationSearch.addEventListener('keydown',event=>{
        if(event.key==='Enter'){
            event.preventDefault();
            filterCompanyRecommendations();
        }
    });
    sortCompanyRecommendations();
}

if(locationWarningRetryBtn){
    locationWarningRetryBtn.addEventListener('click',()=>{
        hideLocationWarning();
        if(allowBtn) allowBtn.disabled = false;
        if(declineBtn) declineBtn.disabled = false;
        requestBrowserLocation();
    });
}

if(enableTrackingBtn){
    enableTrackingBtn.addEventListener('click',()=>{
        enableTrackingBtn.disabled=true;
        enableTrackingBtn.textContent='Requesting location access...';
        requestBrowserLocation();
    });
}

if(allowBtn){
    allowBtn.addEventListener('click',()=>{
        allowBtn.disabled = true;
        declineBtn && (declineBtn.disabled = true);
        respond('accept');
    });
}

if(declineBtn){
    declineBtn.addEventListener('click',()=>{
        allowBtn && (allowBtn.disabled = true);
        declineBtn.disabled = true;
        respond('decline');
    });
}

if(INITIAL_REQUEST==='requested'&&!INITIAL_PERMISSION&&!INITIAL_TRACKING)showRequest();
if(INITIAL_TRACKING&&INITIAL_PERMISSION&&IS_DEPLOYED&&isOJTHours())startTracking(true);updateTrackingUI(INITIAL_TRACKING,INITIAL_PERMISSION,INITIAL_REQUEST);
checkTrackingStatus();setInterval(checkTrackingStatus,5000);
setInterval(()=>{if(trackingStarted&&!isOJTHours())stopTracking()},30000);

const headerSettingsDropdown=$('headerSettingsDropdown');
const headerSettingsButton=$('headerSettingsButton');
const headerSettingsMenu=$('headerSettingsMenu');
const closeHeaderSettings=function(){
    headerSettingsDropdown.classList.remove('active');
    headerSettingsButton.setAttribute('aria-expanded','false');
};
const headerNotificationDropdown=$('headerNotificationDropdown');
const headerNotificationButton=$('headerNotificationButton');
const headerNotificationPanel=$('headerNotificationPanel');
let notificationItems=[...headerNotificationPanel.querySelectorAll('.header-notification-item')];
let notificationKeys=notificationItems.map(item=>item.dataset.notificationKey).filter(Boolean);
const notificationStorageKey='ojtrack.readNotifications.'+STUDENT_ID;
let notificationBadge=$('headerNotificationBadge');
const notificationCount=$('headerNotificationCount');
let readNotificationKeys=[];
try{
    const storedNotificationKeys=JSON.parse(sessionStorage.getItem(notificationStorageKey)||'[]');
    if(Array.isArray(storedNotificationKeys)){
        readNotificationKeys=storedNotificationKeys.filter(key=>typeof key==='string'&&notificationKeys.includes(key));
    }
}catch(error){
    console.warn('Unable to load notification read state:',error);
}
const updateUnreadNotificationCount=function(){
    const unreadCount=notificationKeys.filter(key=>!readNotificationKeys.includes(key)).length;
    if(!notificationBadge&&unreadCount>0){
        notificationBadge=document.createElement('span');
        notificationBadge.className='header-notification-badge';
        notificationBadge.id='headerNotificationBadge';
        notificationBadge.setAttribute('aria-hidden','true');
        headerNotificationButton.appendChild(notificationBadge);
    }
    if(notificationBadge){
        notificationBadge.hidden=unreadCount===0;
        notificationBadge.textContent=unreadCount>9?'9+':String(unreadCount);
    }
    if(notificationCount)notificationCount.textContent=unreadCount+' unread';
    headerNotificationButton.setAttribute('aria-label','Notifications: '+unreadCount+' unread');
};
const markNotificationRead=function(item){
    const notificationKey=item.dataset.notificationKey;
    if(!notificationKey||readNotificationKeys.includes(notificationKey))return;
    readNotificationKeys.push(notificationKey);
    updateUnreadNotificationCount();
    try{
        sessionStorage.setItem(notificationStorageKey,JSON.stringify(readNotificationKeys));
    }catch(error){
        console.warn('Unable to save notification read state:',error);
    }
};
notificationItems.forEach(item=>item.addEventListener('click',()=>markNotificationRead(item)));
const addHeaderNotification=function(notification,iconText){
    if(!notification||!notification.key||notificationKeys.includes(notification.key))return;
    const notificationList=headerNotificationPanel.querySelector('.header-notification-list');
    const emptyMessage=notificationList.querySelector('.header-notification-empty');
    if(emptyMessage)emptyMessage.remove();

    const item=document.createElement('a');
    item.className='header-notification-item';
    item.href=notification.href;
    item.dataset.notificationKey=notification.key;

    const icon=document.createElement('span');
    icon.className='header-notification-icon';
    icon.setAttribute('aria-hidden','true');
    icon.textContent=iconText;

    const copy=document.createElement('span');
    copy.className='header-notification-copy';
    copy.append(document.createTextNode(notification.title));

    const message=document.createElement('small');
    message.textContent=notification.message;
    copy.appendChild(message);

    const date=document.createElement('time');
    date.className='header-notification-date';
    date.dateTime=notification.notified_at;
    date.title=notification.date_title||'Notified: '+notification.notified_at_title;
    date.textContent=notification.date_label||'Notified '+notification.notified_at_label;
    copy.appendChild(date);

    item.append(icon,copy);
    item.addEventListener('click',()=>markNotificationRead(item));
    notificationList.appendChild(item);
    notificationItems.push(item);
    notificationKeys.push(notification.key);
    updateUnreadNotificationCount();
    positionHeaderNotificationPanel();
};
updateUnreadNotificationCount();
let documentReviewStatusCheckBusy=false;
const checkDocumentReviewStatus=async()=>{
    if(documentReviewStatusCheckBusy)return;
    documentReviewStatusCheckBusy=true;
    try{
        const data=await api('Homepage.php?api=document_review_status&_='+Date.now());
        if(data.documents_approval_status==='rejected'){
            addHeaderNotification(data.document_review_notification,'⚠️');
        }
    }catch(error){
        console.warn('Unable to check document review status:',error.message);
    }finally{
        documentReviewStatusCheckBusy=false;
    }
};
checkDocumentReviewStatus();
window.setInterval(checkDocumentReviewStatus,15000);
document.addEventListener('visibilitychange',()=>{
    if(!document.hidden)checkDocumentReviewStatus();
});
let passwordChangeStatusCheckBusy=false;
const checkPasswordChangeStatus=async()=>{
    if(passwordChangeStatusCheckBusy)return;
    passwordChangeStatusCheckBusy=true;
    try{
        const data=await api('Homepage.php?api=password_change_status&_='+Date.now());
        addHeaderNotification(data.password_change_notification,'🔒');
    }catch(error){
        console.warn('Unable to check password change status:',error.message);
    }finally{
        passwordChangeStatusCheckBusy=false;
    }
};
checkPasswordChangeStatus();
window.setInterval(checkPasswordChangeStatus,15000);
document.addEventListener('visibilitychange',()=>{
    if(!document.hidden)checkPasswordChangeStatus();
});
const closeHeaderNotifications=function(){
    headerNotificationDropdown.classList.remove('active');
    headerNotificationButton.setAttribute('aria-expanded','false');
    headerNotificationPanel.hidden=true;
};
const positionHeaderNotificationPanel=function(){
    if(headerNotificationPanel.hidden)return;
    const buttonRect=headerNotificationButton.getBoundingClientRect();
    const maxLeft=window.innerWidth-headerNotificationPanel.offsetWidth-12;
    const maxTop=window.innerHeight-headerNotificationPanel.offsetHeight-12;
    headerNotificationPanel.style.left=Math.max(12,Math.min(buttonRect.left,maxLeft))+'px';
    headerNotificationPanel.style.top=Math.max(12,Math.min(buttonRect.bottom+8,maxTop))+'px';
};
window.addEventListener('resize',positionHeaderNotificationPanel);
headerNotificationButton.addEventListener('click',e=>{
    e.stopPropagation();
    const open=!headerNotificationDropdown.classList.contains('active');
    closeHeaderSettings();
    headerNotificationDropdown.classList.toggle('active',open);
    headerNotificationButton.setAttribute('aria-expanded',open?'true':'false');
    headerNotificationPanel.hidden=!open;
    positionHeaderNotificationPanel();
});
headerNotificationButton.addEventListener('keydown',e=>{
    if(e.key==='ArrowDown'){
        e.preventDefault();
        headerNotificationDropdown.classList.add('active');
        headerNotificationButton.setAttribute('aria-expanded','true');
        headerNotificationPanel.hidden=false;
        closeHeaderSettings();
        positionHeaderNotificationPanel();
        const firstNotification=headerNotificationPanel.querySelector('a');
        if(firstNotification)firstNotification.focus();
    }
});
headerNotificationDropdown.addEventListener('keydown',e=>{
    if(e.key==='Escape'){
        closeHeaderNotifications();
        headerNotificationButton.focus();
    }
});
headerNotificationPanel.addEventListener('click',e=>{
    if(e.target.closest('a'))closeHeaderNotifications();
});
headerSettingsButton.addEventListener('click',e=>{
    e.stopPropagation();
    const open=headerSettingsDropdown.classList.toggle('active');
    if(open)closeHeaderNotifications();
    headerSettingsButton.setAttribute('aria-expanded',open?'true':'false');
});
headerSettingsButton.addEventListener('keydown',e=>{
    if(e.key==='ArrowDown'){
        e.preventDefault();
        headerSettingsDropdown.classList.add('active');
        headerSettingsButton.setAttribute('aria-expanded','true');
        headerSettingsMenu.querySelector('a').focus();
    }
});
headerSettingsDropdown.addEventListener('keydown',e=>{
    if(e.key==='Escape'){
        closeHeaderSettings();
        headerSettingsButton.focus();
    }
});
document.addEventListener('click',e=>{
    if(!headerSettingsDropdown.contains(e.target))closeHeaderSettings();
    if(!headerNotificationDropdown.contains(e.target))closeHeaderNotifications();
});

const sidebar=$('sidebar'),toggle=$('toggleBtn');
function setSidebar(open){
    sidebar.classList.toggle('active',open);
    document.body.classList.toggle('student-sidebar-open',open);
    toggle.setAttribute('aria-expanded',open?'true':'false');
    toggle.setAttribute('aria-label',open?'Collapse sidebar':'Expand sidebar');
    toggle.setAttribute('title',open?'Collapse sidebar':'Expand sidebar');
    toggle.querySelector('.sidebar-toggle-icon').textContent=open?'‹':'›';
}
const studentResourceArea=$('studentResources');
const resourceSectionIds=new Set(['selfMonitoring','documentTemplates','companyRecommendations']);
const studentSidebarLinks=[...document.querySelectorAll('.student-sidebar-link')];
function showStudentContent(sectionId){
    const isResourceView=resourceSectionIds.has(sectionId);
    studentResourceArea.hidden=!isResourceView;
    $('homeOverview').hidden=isResourceView;
    resourceSectionIds.forEach(id=>{
        const section=$(id);
        if(section)section.hidden=!isResourceView||id!==sectionId;
    });
    studentSidebarLinks.forEach(link=>{
        const linkTarget=link.tagName==='A'?link.hash.slice(1):'';
        const isCurrent=linkTarget===sectionId;
        if(isCurrent)link.setAttribute('aria-current','page');
        else link.removeAttribute('aria-current');
    });
}
const initialSection=window.location.hash.slice(1);
const initialView=resourceSectionIds.has(initialSection)?initialSection:'home';
showStudentContent(initialView);
if(resourceSectionIds.has(initialView))requestAnimationFrame(()=>$(initialView).scrollIntoView({block:'start'}));
setSidebar(false);
toggle.addEventListener('click',e=>{e.stopPropagation();setSidebar(!sidebar.classList.contains('active'))});
if(window.matchMedia('(hover: hover) and (pointer: fine)').matches){
    sidebar.addEventListener('mouseenter',()=>setSidebar(true));
    sidebar.addEventListener('mouseleave',()=>setSidebar(false));
}
document.querySelectorAll('.student-sidebar-link').forEach(link=>link.addEventListener('click',e=>{
    if(link.tagName!=='A'){
        e.preventDefault();
        showToast('Find OJT Company unlocks after the administrator approves your required documents.');
        if(sidebar.classList.contains('active'))setSidebar(false);
        return;
    }
    const targetId=link.hash.slice(1);
    let targetToScroll=null;
    if(targetId==='home'||resourceSectionIds.has(targetId)){
        e.preventDefault();
        showStudentContent(targetId);
        targetToScroll=$(targetId);
        history.replaceState(null,'','#'+targetId);
    }
    if(sidebar.classList.contains('active'))setSidebar(false);
    if(targetToScroll)requestAnimationFrame(()=>targetToScroll.scrollIntoView({behavior:'smooth',block:'start'}));
}));
document.addEventListener('click',e=>{if(sidebar.classList.contains('active')&&!sidebar.contains(e.target))setSidebar(false)});
document.addEventListener('keydown',e=>{if(e.key==='Escape')setSidebar(false)});

window.logoutUser=function(){location.href='../logout.php?redirect=student'};

</script>
</body>
</html>
