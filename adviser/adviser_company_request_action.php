<?php

session_start();
require_once __DIR__ . '/../db_connect.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function respondToCompanyRequest(bool $success, string $message, int $statusCode = 200): void
{
    http_response_code($statusCode);
    echo json_encode(
        ['success' => $success, 'message' => $message],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respondToCompanyRequest(false, 'Use POST to update a company request.', 405);
}

$department = trim((string)($_SESSION['department'] ?? ''));
if (!isset($_SESSION['adviser']) || $department === '') {
    respondToCompanyRequest(false, 'Your adviser session has expired. Please sign in again.', 403);
}

$sessionToken = (string)($_SESSION['adviser_company_request_csrf_token'] ?? '');
$submittedToken = (string)($_POST['csrf_token'] ?? '');
if ($sessionToken === '' || $submittedToken === '' || !hash_equals($sessionToken, $submittedToken)) {
    respondToCompanyRequest(false, 'The request could not be verified. Refresh the page and try again.', 403);
}

$requestId = trim((string)($_POST['request_id'] ?? ''));
$action = strtolower(trim((string)($_POST['action'] ?? '')));
$reason = trim((string)($_POST['reason'] ?? ''));
$reasonCharacters = [];
$reasonLength = function_exists('mb_strlen')
    ? mb_strlen($reason, 'UTF-8')
    : preg_match_all('/./us', $reason, $reasonCharacters);
if (!preg_match('/^[a-fA-F0-9]{24}$/', $requestId) || !in_array($action, ['approve', 'reject'], true)) {
    respondToCompanyRequest(false, 'The company request details are invalid.', 400);
}
if ($action === 'reject' && ($reason === '' || $reasonLength === false || $reasonLength > 2000)) {
    respondToCompanyRequest(false, 'Enter a disapproval reason of no more than 2,000 characters.', 422);
}

try {
    $objectId = new MongoDB\BSON\ObjectId($requestId);
    $deploymentsColl = $conn->selectCollection('deployments');
    $studentsColl = getStudentsCollection();
    $companiesColl = $conn->selectCollection('company');

    $pendingRequest = $deploymentsColl->findOne([
        '_id' => $objectId,
        'status' => new MongoDB\BSON\Regex('^\\s*pending\\s*$', 'i')
    ]);
    if ($pendingRequest === null) {
        respondToCompanyRequest(false, 'This request is no longer pending. Refresh the page to see the latest status.', 409);
    }

    $studentId = trim((string)(
        $pendingRequest['student_id']
        ?? $pendingRequest['student_number']
        ?? $pendingRequest['studentId']
        ?? $pendingRequest['studentID']
        ?? ''
    ));
    if ($studentId === '') {
        respondToCompanyRequest(false, 'The request is missing its student identifier.', 422);
    }

    $studentIdentifierQueries = [];
    foreach (['student_number', 'student_id', 'studentId', 'studentID', 'id_number', 'school_id', 'id'] as $field) {
        $studentIdentifierQueries[] = [$field => $studentId];
        if (ctype_digit($studentId)) {
            $studentIdentifierQueries[] = [$field => (int)$studentId];
        }
    }

    $student = $studentsColl->findOne([
        '$and' => [
            ['$or' => $studentIdentifierQueries],
            [
                'department' => new MongoDB\BSON\Regex(
                    '^' . preg_quote($department, '/') . '$',
                    'i'
                )
            ]
        ]
    ]);
    if ($student === null) {
        respondToCompanyRequest(false, 'This student is not in your department.', 403);
    }

    $companyName = trim((string)(
        $pendingRequest['company_name']
        ?? $pendingRequest['company']
        ?? $pendingRequest['ojt_company']
        ?? ''
    ));
    if ($companyName === '') {
        respondToCompanyRequest(false, 'The request is missing its OJT company.', 422);
    }

    if ($action === 'approve') {
        $documentsCompleteValue = $student['documents_complete'] ?? false;
        $documentsComplete = $documentsCompleteValue === true ||
            in_array(strtolower(trim((string)$documentsCompleteValue)), ['1', 'true', 'complete', 'completed'], true);
        if (
            strtolower(trim((string)($student['documents_approval_status'] ?? ''))) !== 'approved' ||
            !$documentsComplete
        ) {
            respondToCompanyRequest(
                false,
                'The student’s complete required documents must be approved before approving an OJT company.',
                422
            );
        }
    }

    $adviserSession = $_SESSION['adviser'];
    $adviserName = is_array($adviserSession)
        ? (string)($adviserSession['fullname'] ?? $adviserSession['full_name'] ?? $adviserSession['name'] ?? $adviserSession['username'] ?? 'Adviser')
        : (string)$adviserSession;
    $now = new MongoDB\BSON\UTCDateTime();
    $approved = $action === 'approve';
    $newStatus = $approved ? 'Approved' : 'Rejected';
    $companyNamePattern = '^' . preg_quote($companyName, '/') . '$';
    $companyFilter = [
        '$or' => [
            ['name' => ['$regex' => $companyNamePattern, '$options' => 'i']],
            ['company_name' => ['$regex' => $companyNamePattern, '$options' => 'i']]
        ]
    ];
    $companyRecord = $companiesColl->findOne($companyFilter);
    $studentSubmittedCompany = ($pendingRequest['company_submission_source'] ?? '') === 'student';
    if ($approved && $companyRecord === null) {
        $companyLatitude = $pendingRequest['latitude'] ?? null;
        $companyLongitude = $pendingRequest['longitude'] ?? null;
        if (
            !$studentSubmittedCompany ||
            trim((string)($pendingRequest['company_address'] ?? '')) === '' ||
            trim((string)($pendingRequest['company_contact'] ?? '')) === '' ||
            trim((string)($pendingRequest['contact_person'] ?? '')) === '' ||
            !is_numeric($companyLatitude) ||
            !is_numeric($companyLongitude) ||
            (float)$companyLatitude < -90 ||
            (float)$companyLatitude > 90 ||
            (float)$companyLongitude < -180 ||
            (float)$companyLongitude > 180
        ) {
            respondToCompanyRequest(false, 'The requested company is unavailable or its submitted details are incomplete.', 409);
        }
    }

    $deploymentFields = [
        'status' => $newStatus,
        'approval_status' => $newStatus,
        'reviewed_by' => $adviserName,
        'reviewed_by_department' => $department,
        'updated_at' => $now
    ];

    if ($approved) {
        $deploymentFields['approved_at'] = $now;
        $deploymentFields['rejection_reason'] = '';
    } else {
        $deploymentFields['rejected_at'] = $now;
        $deploymentFields['rejection_reason'] = $reason;
    }

    $studentFields = [
        'ojt_status' => $approved ? 'Deployed' : 'Rejected',
        'ojt_approval_status' => $newStatus,
        'ojt_approval_date' => $now,
        'updated_at' => $now
    ];
    if ($approved) {
        $studentFields['ojt_company'] = $companyName;
        $studentFields['deployment_date'] = $now;
    } else {
        $studentFields['ojt_rejection_reason'] = $reason;
    }

    $mongoSession = null;
    try {
        $mongoSession = $client->startSession();
        $mongoSession->startTransaction();

        $deploymentUpdate = $deploymentsColl->updateOne(
            [
                '_id' => $objectId,
                'status' => new MongoDB\BSON\Regex('^\\s*pending\\s*$', 'i')
            ],
            ['$set' => $deploymentFields],
            ['session' => $mongoSession]
        );
        if ($deploymentUpdate->getMatchedCount() !== 1) {
            $mongoSession->abortTransaction();
            $mongoSession->endSession();
            $mongoSession = null;
            respondToCompanyRequest(false, 'This request was already reviewed. Refresh the page to see the latest status.', 409);
        }

        $studentUpdate = $studentsColl->updateOne(
            ['_id' => $student['_id']],
            ['$set' => $studentFields],
            ['session' => $mongoSession]
        );
        if ($studentUpdate->getMatchedCount() !== 1) {
            throw new RuntimeException('The student deployment status could not be updated.');
        }

        if ($approved) {
            if ($companyRecord === null) {
                $companyAddress = trim((string)$pendingRequest['company_address']);
                $companyDescription = trim((string)($pendingRequest['company_description'] ?? ''));
                $companyContact = trim((string)$pendingRequest['company_contact']);
                $companiesColl->insertOne(
                    [
                        'name' => $companyName,
                        'company_name' => $companyName,
                        'department' => trim((string)($student['department'] ?? $department)),
                        'company_address' => $companyAddress,
                        'address' => $companyAddress,
                        'description' => $companyDescription,
                        'company_description' => $companyDescription,
                        'company_contact' => $companyContact,
                        'contact_number' => $companyContact,
                        'contact_person' => trim((string)$pendingRequest['contact_person']),
                        'latitude' => (float)$pendingRequest['latitude'],
                        'longitude' => (float)$pendingRequest['longitude'],
                        'student_id' => $student['_id'],
                        'created_at' => $now,
                        'approved_request_id' => $objectId
                    ],
                    ['session' => $mongoSession]
                );
            } else {
                $companyUpdate = $companiesColl->updateOne(
                    $companyFilter,
                    ['$set' => ['student_id' => $student['_id']]],
                    ['session' => $mongoSession]
                );
                if ($companyUpdate->getMatchedCount() !== 1) {
                    throw new RuntimeException('The approved company record could not be updated.');
                }
            }
        }

        $mongoSession->commitTransaction();
        $mongoSession->endSession();
        $mongoSession = null;
    } catch (Throwable $transactionError) {
        if ($mongoSession !== null) {
            try {
                $mongoSession->abortTransaction();
            } catch (Throwable $abortError) {
                error_log('Unable to abort adviser company request transaction: ' . $abortError->getMessage());
            }
            $mongoSession->endSession();
        }
        throw $transactionError;
    }

    respondToCompanyRequest(
        true,
        $approved
            ? 'The OJT company request was approved.'
            : 'The OJT company request was disapproved and the student was notified.'
    );
} catch (Throwable $e) {
    error_log('Adviser OJT company request action error: ' . $e->getMessage());
    respondToCompanyRequest(false, 'Unable to process the company request. Please try again.', 500);
}
