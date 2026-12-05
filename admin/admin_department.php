<?php
session_start();
include __DIR__ . "/../db_connect.php";
require_once __DIR__ . "/../admin_access.php";
require_once __DIR__ . "/../document_archive_helpers.php";

/* =========================================================
   ADMIN SESSION CHECK
========================================================= */
if (!isset($_SESSION['admin'])) {
    header("Location: ../main_login.php");
    exit();
}
$isStudentDocumentsApiRequest = (
    $_SERVER['REQUEST_METHOD'] === 'GET' &&
    in_array(
        $_GET['ajax'] ?? '',
        ['student_documents', 'student_documents_zip'],
        true
    )
) || (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['document_item_action'])
);
if (!$isStudentDocumentsApiRequest) {
    enforceSippCoordinatorPageAccess();
}
if (empty($_SESSION['document_review_csrf_token'])) {
    $_SESSION['document_review_csrf_token'] = bin2hex(random_bytes(32));
}

/* =========================================================
   DATABASE COLLECTIONS
========================================================= */
try {

    $studentsColl    = getStudentsCollection();
    $documentsColl   = getDocumentsCollection();
    $documentArchivesColl = getDocumentArchivesCollection($conn);
    $deploymentsColl = $conn->selectCollection("deployments");
    $companiesColl   = $conn->selectCollection("company");

} catch (Throwable $e) {

    error_log("Department page DB connection error: " . $e->getMessage());

    die("
        <div style='
            font-family:Arial;
            padding:40px;
            text-align:center;
            color:#b91c1c;
        '>
            <h2>Database Connection Error</h2>
            <p>Unable to load the department information.</p>
        </div>
    ");
}

/* =========================================================
   HELPER FUNCTIONS
========================================================= */

function e($value): string
{
    return htmlspecialchars(
        (string)($value ?? ""),
        ENT_QUOTES,
        "UTF-8"
    );
}

function getStudentName($student): string
{
    $first =
        $student["first_name"]
        ?? $student["firstname"]
        ?? $student["firstName"]
        ?? "";

    $middle =
        $student["middle_name"]
        ?? $student["middlename"]
        ?? $student["middleName"]
        ?? "";

    $last =
        $student["last_name"]
        ?? $student["lastname"]
        ?? $student["lastName"]
        ?? "";

    $name = trim(
        $first . " " .
        ($middle ? $middle . " " : "") .
        $last
    );

    return $name !== "" ? $name : "Unknown Student";
}

function getField($document, array $fields, $default = "")
{
    foreach ($fields as $field) {

        if (
            isset($document[$field]) &&
            $document[$field] !== ""
        ) {
            return $document[$field];
        }
    }

    return $default;
}

function getStudentDocumentQuery($student): ?array
{
    $identifierFields = [
        'student_id',
        'student_number',
        'studentId',
        'studentID',
        'id',
        'id_number',
        'school_id'
    ];
    $identifiers = [];

    foreach ($identifierFields as $field) {
        $value = trim((string)($student[$field] ?? ''));
        if ($value !== '') {
            $identifiers[$value] = true;
        }
    }

    $clauses = [];
    foreach (array_keys($identifiers) as $identifier) {
        foreach ($identifierFields as $field) {
            $clauses[] = [$field => $identifier];
            if (ctype_digit($identifier)) {
                $clauses[] = [$field => (int)$identifier];
            }
        }
    }

    if (
        isset($student['_id']) &&
        $student['_id'] instanceof MongoDB\BSON\ObjectId
    ) {
        $clauses[] = ['student_mongo_id' => $student['_id']];
    }

    return $clauses !== [] ? ['$or' => $clauses] : null;
}

function sendAdminStudentDocumentsZipError(
    int $status,
    string $message
): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(
        ['success' => false, 'message' => $message],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit();
}

function addAdminStudentZipFileCandidate(
    array &$files,
    $path,
    string $label
): void {
    if (!is_string($path) && !is_numeric($path)) {
        return;
    }

    $path = trim((string)$path);
    if ($path !== '') {
        $files[] = ['path' => $path, 'label' => $label];
    }
}

function safeAdminStudentZipEntryBase(string $label): string
{
    $safe = preg_replace('/[^\pL\pN_-]+/u', '_', trim($label));
    $safe = trim((string)$safe, '_-');

    return $safe !== '' ? $safe : 'Document';
}

function resolveAdminStudentZipFile(
    string $storedPath,
    string $projectRoot
): ?string {
    $storedPath = trim(str_replace('\\', '/', $storedPath));
    while (str_starts_with($storedPath, './')) {
        $storedPath = substr($storedPath, 2);
    }

    if (
        $storedPath === '' ||
        str_contains($storedPath, "\0") ||
        str_starts_with($storedPath, '/') ||
        preg_match('/^[a-z]:\//i', $storedPath) ||
        preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $storedPath) ||
        in_array('..', explode('/', $storedPath), true)
    ) {
        return null;
    }

    $lowerPath = strtolower($storedPath);
    if (
        !str_starts_with($lowerPath, 'uploads/') &&
        !str_starts_with($lowerPath, 'students/uploads/') &&
        !str_starts_with($lowerPath, 'students_documents/')
    ) {
        $storedPath = 'uploads/' . $storedPath;
        $lowerPath = strtolower($storedPath);
    }

    $storageRoots = [];
    if (str_starts_with($lowerPath, 'students/uploads/')) {
        $storageRoots[] = [
            $projectRoot . DIRECTORY_SEPARATOR . 'students' . DIRECTORY_SEPARATOR . 'uploads',
            substr($storedPath, strlen('students/uploads/'))
        ];
    } elseif (str_starts_with($lowerPath, 'uploads/')) {
        $relativeFile = substr($storedPath, strlen('uploads/'));
        $storageRoots[] = [
            $projectRoot . DIRECTORY_SEPARATOR . 'uploads',
            $relativeFile
        ];
        $storageRoots[] = [
            $projectRoot . DIRECTORY_SEPARATOR . 'students' . DIRECTORY_SEPARATOR . 'uploads',
            $relativeFile
        ];
    } elseif (str_starts_with($lowerPath, 'students_documents/')) {
        $storageRoots[] = [
            $projectRoot . DIRECTORY_SEPARATOR . 'students_documents',
            substr($storedPath, strlen('students_documents/'))
        ];
    }

    foreach ($storageRoots as [$root, $relativeFile]) {
        $resolvedRoot = realpath($root);
        if ($resolvedRoot === false) {
            continue;
        }

        $resolvedFile = realpath(
            $resolvedRoot . DIRECTORY_SEPARATOR .
            str_replace('/', DIRECTORY_SEPARATOR, $relativeFile)
        );
        if (
            $resolvedFile === false ||
            !is_file($resolvedFile) ||
            !is_readable($resolvedFile)
        ) {
            continue;
        }

        $rootPrefix = rtrim($resolvedRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $insideRoot = DIRECTORY_SEPARATOR === '\\'
            ? strncasecmp($resolvedFile, $rootPrefix, strlen($rootPrefix)) === 0
            : str_starts_with($resolvedFile, $rootPrefix);
        if ($insideRoot) {
            return $resolvedFile;
        }
    }

    return null;
}

function getLegacyStudentDocumentFields(): array
{
    return [
        'reg_form' => [
            'title' => 'Registration Form',
            'aliases' => ['reg_form', 'registration_form'],
            'requirement_names' => ['registrationform', 'registration']
        ],
        'cv' => [
            'title' => 'CV / Resume',
            'aliases' => ['cv', 'resume'],
            'requirement_names' => ['cv', 'resume', 'curriculumvitae']
        ],
        'mou' => [
            'title' => 'Memorandum of Understanding',
            'aliases' => ['mou', 'memorandum_of_understanding'],
            'requirement_names' => ['mou', 'memorandumofunderstanding']
        ],
        'endorsement' => [
            'title' => 'Endorsement Letter',
            'aliases' => ['endorsement', 'endorsement_letter'],
            'requirement_names' => ['endorsement', 'endorsementletter']
        ],
        'other' => [
            'title' => 'Other Document',
            'aliases' => ['other', 'other_document'],
            'requirement_names' => ['other', 'otherdocument']
        ]
    ];
}

function isComplete($value): bool
{
    return (
        $value === 1 ||
        $value === "1" ||
        $value === true ||
        strtolower((string)$value) === "complete" ||
        strtolower((string)$value) === "completed"
    );
}

function formatDocumentTimestamp($value): string
{
    if ($value instanceof MongoDB\BSON\UTCDateTime) {
        return $value->toDateTime()
            ->setTimezone(new DateTimeZone('Asia/Manila'))
            ->format('M d, Y h:i A');
    }

    if ($value instanceof DateTimeInterface) {
        return DateTimeImmutable::createFromInterface($value)
            ->setTimezone(new DateTimeZone('Asia/Manila'))
            ->format('M d, Y h:i A');
    }

    if (is_string($value) && trim($value) !== '') {
        $timestamp = strtotime($value);
        if ($timestamp !== false) {
            return date('M d, Y h:i A', $timestamp);
        }
    }

    return 'Not recorded';
}

function formatDocumentDeadline($value): string
{
    $deadline = trim((string)$value);
    if ($deadline === '') {
        return 'No deadline';
    }

    $date = str_contains($deadline, 'T')
        ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $deadline)
        : DateTimeImmutable::createFromFormat('!Y-m-d', $deadline);

    return $date
        ? $date->format(str_contains($deadline, 'T') ? 'M d, Y h:i A' : 'M d, Y')
        : $deadline;
}

function getStudentStoredUploads($student): array
{
    $firstName = trim((string)(
        $student['first_name']
        ?? $student['firstname']
        ?? $student['firstName']
        ?? ''
    ));
    $lastName = trim((string)(
        $student['last_name']
        ?? $student['lastname']
        ?? $student['lastName']
        ?? ''
    ));
    $studentName = preg_replace('/[^\pL\pN_-]/u', '', $lastName . $firstName);
    if (trim((string)$studentName) === '') {
        $studentName = preg_replace(
            '/[^A-Za-z0-9_-]/',
            '',
            (string)($student['student_number']
                ?? $student['student_id']
                ?? $student['studentId']
                ?? $student['id']
                ?? '')
        );
    }

    $department = strtoupper(trim((string)(
        $student['department']
        ?? $student['course']
        ?? $student['program']
        ?? $student['academic_program']
        ?? ''
    )));
    $department = preg_replace('/[^A-Z0-9_-]/', '', $department);

    if ($studentName === '' || $department === '') {
        return [];
    }

    $rejectedAfter = $student['documents_rejected_at'] ?? null;
    if ($rejectedAfter instanceof MongoDB\BSON\UTCDateTime) {
        $rejectedAfter = $rejectedAfter->toDateTime()->getTimestamp();
    } elseif ($rejectedAfter instanceof DateTimeInterface) {
        $rejectedAfter = $rejectedAfter->getTimestamp();
    } elseif (is_string($rejectedAfter)) {
        $rejectedAfter = strtotime($rejectedAfter) ?: 0;
    } else {
        $rejectedAfter = (int)$rejectedAfter;
    }

    $storageRoot = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'students_documents');
    $departmentDirectory = realpath(
        dirname(__DIR__) .
        DIRECTORY_SEPARATOR .
        'students_documents' .
        DIRECTORY_SEPARATOR .
        $department
    );
    if (
        $storageRoot === false ||
        $departmentDirectory === false ||
        !str_starts_with(
            strtolower($departmentDirectory . DIRECTORY_SEPARATOR),
            strtolower($storageRoot . DIRECTORY_SEPARATOR)
        )
    ) {
        return [];
    }

    $prefix = $studentName . '(';
    $allowedExtensions = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png'];
    $storedUploads = [];

    foreach (scandir($departmentDirectory) ?: [] as $fileName) {
        if (
            $fileName === '.' ||
            $fileName === '..' ||
            !str_starts_with(strtolower($fileName), strtolower($prefix))
        ) {
            continue;
        }

        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $fullPath = $departmentDirectory . DIRECTORY_SEPARATOR . $fileName;
        if (!in_array($extension, $allowedExtensions, true) || !is_file($fullPath)) {
            continue;
        }

        $fileTitle = pathinfo($fileName, PATHINFO_FILENAME);
        $requirementName = substr($fileTitle, strlen($prefix));
        $requirementName = preg_replace('/_[0-9]{10,}_[a-f0-9]{12}$/i', '', $requirementName);
        $requirementName = rtrim($requirementName, ')');
        if ($requirementName === '') {
            $requirementName = 'Uploaded Document';
        }

        $modifiedAt = filemtime($fullPath);
        if ($rejectedAfter > 0 && $modifiedAt !== false && $modifiedAt <= $rejectedAfter) {
            continue;
        }
        $storedPath = 'students_documents/' . $department . '/' . $fileName;
        $storedHash = hash('sha256', $storedPath);
        $storedStatuses = (array)($student['document_review_status'] ?? []);
        $storedUploads[] = [
            'title' => $requirementName,
            'path' => $storedPath,
            'review_key' => 'stored_upload:' . $storedHash,
            'approval_status' => strtolower(trim((string)($storedStatuses['stored_' . $storedHash] ?? 'pending'))),
            'required' => true,
            'deadline' => 'No deadline',
            'date_uploaded' => $modifiedAt !== false
                ? formatDocumentTimestamp(new DateTimeImmutable('@' . $modifiedAt))
                : 'Not recorded',
            'description' => ''
        ];
    }

    return $storedUploads;
}

function mergeStudentStoredUploads(array $submissions, $student): array
{
    $knownPaths = [];
    foreach ($submissions as $submission) {
        $path = strtolower(str_replace('\\', '/', trim((string)($submission['path'] ?? ''))));
        if ($path !== '') {
            $knownPaths[$path] = true;
        }
    }

    foreach (getStudentStoredUploads($student) as $storedUpload) {
        $path = strtolower($storedUpload['path']);
        if (!isset($knownPaths[$path])) {
            $submissions[] = $storedUpload;
            $knownPaths[$path] = true;
        }
    }

    return $submissions;
}

function documentSubmissionQuery(string $studentId): array
{
    $query = [];
    foreach (['student_id', 'student_number', 'studentId', 'id'] as $field) {
        $query[] = [$field => $studentId];
        if (ctype_digit($studentId)) {
            $query[] = [$field => (int)$studentId];
        }
    }

    return ['$or' => $query];
}

function findStudentRecordForRequest($studentsColl, string $studentId, string $recordId = '', array $options = [])
{
    if ($recordId !== '') {
        if (!preg_match('/^[a-f0-9]{24}$/i', $recordId)) {
            throw new InvalidArgumentException('Invalid student record ID.');
        }

        return $studentsColl->findOne(
            ['_id' => new MongoDB\BSON\ObjectId($recordId)],
            $options
        );
    }

    return $studentsColl->findOne(
        documentSubmissionQuery($studentId),
        $options
    );
}

function getStudentRequiredDocumentReviewState(
    $conn,
    $documentsColl,
    $student,
    array $studentQuery,
    $legacyDocument,
    $session
): array {
    $requirements = $conn->selectCollection('document_requirements')->find(
        [
            'status' => 'active',
            'is_required' => ['$in' => [1, true]]
        ],
        [
            'projection' => [
                '_id' => 1,
                'name' => 1,
                'title' => 1,
                'requirement_name' => 1
            ],
            'session' => $session
        ]
    );

    $legacyCustom = (array)($legacyDocument['custom_requirements'] ?? []);
    $legacyCustomStatuses = (array)($legacyDocument['custom_requirement_review_status'] ?? []);
    $legacyFieldStatuses = (array)($legacyDocument['document_review_status'] ?? []);
    $standardDocumentFields = getLegacyStudentDocumentFields();
    $normalizeName = static function (string $value): string {
        return preg_replace('/[^a-z0-9]/', '', strtolower($value));
    };

    $requiredCount = 0;
    $complete = true;
    $allApproved = true;
    foreach ($requirements as $requirement) {
        $requiredCount++;
        $requirementId = (string)($requirement['_id'] ?? '');
        $submission = $requirementId !== ''
            ? $documentsColl->findOne(
                [
                    '$and' => [
                        $studentQuery,
                        ['record_type' => 'requirement_submission'],
                        ['requirement_id' => $requirementId],
                        ['file_path' => ['$exists' => true, '$ne' => '']]
                    ]
                ],
                ['sort' => ['date_uploaded' => -1], 'session' => $session]
            )
            : null;

        if ($submission) {
            if (strtolower(trim((string)($submission['approval_status'] ?? ''))) !== 'approved') {
                $allApproved = false;
            }
            continue;
        }

        if (!empty($legacyCustom[$requirementId])) {
            if (
                strtolower(trim((string)($legacyCustomStatuses[$requirementId] ?? '')))
                !== 'approved'
            ) {
                $allApproved = false;
            }
            continue;
        }

        $requirementName = (string)(
            $requirement['requirement_name']
            ?? $requirement['name']
            ?? $requirement['title']
            ?? ''
        );
        $normalizedRequirementName = $normalizeName($requirementName);
        $standardField = null;
        foreach ($standardDocumentFields as $field => $metadata) {
            if (in_array($normalizedRequirementName, $metadata['requirement_names'], true)) {
                $standardField = $field;
                break;
            }
        }

        if (
            $standardField !== null &&
            trim((string)getField(
                $legacyDocument ?? [],
                $standardDocumentFields[$standardField]['aliases']
            )) !== ''
        ) {
            if (
                strtolower(trim((string)($legacyFieldStatuses[$standardField] ?? '')))
                !== 'approved'
            ) {
                $allApproved = false;
            }
            continue;
        }

        $storedMatch = null;
        foreach (getStudentStoredUploads($student) as $storedUpload) {
            if ($normalizeName((string)$storedUpload['title']) === $normalizedRequirementName) {
                $storedMatch = $storedUpload;
                break;
            }
        }
        if ($storedMatch !== null) {
            $storedHash = hash('sha256', (string)$storedMatch['path']);
            $storedStatuses = (array)($student['document_review_status'] ?? []);
            if (
                strtolower(trim((string)($storedStatuses['stored_' . $storedHash] ?? '')))
                !== 'approved'
            ) {
                $allApproved = false;
            }
            continue;
        }

        $complete = false;
        $allApproved = false;
    }

    if ($requiredCount > 0) {
        return ['complete' => $complete, 'approved' => $complete && $allApproved];
    }

    $uploadedCount = 0;
    foreach ($documentsColl->find(
        [
            '$and' => [
                $studentQuery,
                ['record_type' => 'requirement_submission'],
                ['file_path' => ['$exists' => true, '$ne' => '']]
            ]
        ],
        ['session' => $session]
    ) as $submission) {
        $uploadedCount++;
        if (strtolower(trim((string)($submission['approval_status'] ?? ''))) !== 'approved') {
            $allApproved = false;
        }
    }
    foreach ($legacyCustom as $requirementId => $path) {
        if (trim((string)$path) !== '') {
            $uploadedCount++;
            if (
                strtolower(trim((string)($legacyCustomStatuses[$requirementId] ?? '')))
                !== 'approved'
            ) {
                $allApproved = false;
            }
        }
    }
    foreach ($standardDocumentFields as $field => $metadata) {
        if (
            trim((string)getField($legacyDocument ?? [], $metadata['aliases'])) !== ''
        ) {
            $uploadedCount++;
            if (strtolower(trim((string)($legacyFieldStatuses[$field] ?? ''))) !== 'approved') {
                $allApproved = false;
            }
        }
    }
    foreach (getStudentStoredUploads($student) as $storedUpload) {
        $uploadedCount++;
        $storedHash = hash('sha256', (string)$storedUpload['path']);
        $storedStatuses = (array)($student['document_review_status'] ?? []);
        if (
            strtolower(trim((string)($storedStatuses['stored_' . $storedHash] ?? '')))
            !== 'approved'
        ) {
            $allApproved = false;
        }
    }

    $complete = isComplete($student['documents_complete'] ?? 0);
    return [
        'complete' => $complete,
        'approved' => $complete && $uploadedCount > 0 && $allApproved
    ];
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['document_item_action'])
) {
    header('Content-Type: application/json; charset=UTF-8');

    try {
        $csrfToken = (string)($_POST['csrf_token'] ?? '');
        if (
            $csrfToken === '' ||
            !hash_equals((string)$_SESSION['document_review_csrf_token'], $csrfToken)
        ) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Your session expired. Refresh and try again.']);
            exit();
        }

        $action = strtolower(trim((string)($_POST['document_item_action'] ?? '')));
        $studentId = trim((string)($_POST['student_id'] ?? ''));
        $recordId = trim((string)($_POST['student_record_id'] ?? ''));
        $documentKey = trim((string)($_POST['document_key'] ?? ''));
        if (
            $studentId === '' ||
            !in_array($action, ['approve', 'reject'], true) ||
            !preg_match('/^[a-f0-9]{24}$/i', $recordId) ||
            $documentKey === ''
        ) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid document review request.']);
            exit();
        }

        $studentRecord = findStudentRecordForRequest($studentsColl, $studentId, $recordId);
        if (!$studentRecord) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Student record was not found.']);
            exit();
        }
        if (!currentAdminCanAccessStudent($studentRecord)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'This student is outside your department.']);
            exit();
        }

        $studentQuery = getStudentDocumentQuery($studentRecord);
        if ($studentQuery === null) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Student document identifiers were not found.']);
            exit();
        }
        $legacyDocument = $documentsColl->findOne([
            '$and' => [
                $studentQuery,
                ['record_type' => ['$ne' => 'requirement_submission']]
            ]
        ]);
        $reviewStatus = $action === 'approve' ? 'approved' : 'disapproved';
        $now = new MongoDB\BSON\UTCDateTime();
        $admin = $_SESSION['admin'];
        if (is_array($admin)) {
            $admin = $admin['fullname']
                ?? $admin['full_name']
                ?? $admin['name']
                ?? $admin['username']
                ?? 'Admin';
        }
        $admin = (string)$admin;
        $documentTitle = 'Uploaded document';
        $disapprovedRequirementId = '';
        $updateCollection = $documentsColl;
        $updateFilter = null;
        $archiveEntry = null;
        $updateFields = [
            'reviewed_at' => $now,
            'reviewed_by' => $admin,
            'updated_at' => $now
        ];

        if (str_starts_with($documentKey, 'submission:')) {
            $submissionId = substr($documentKey, strlen('submission:'));
            if (!preg_match('/^[a-f0-9]{24}$/i', $submissionId)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid document reference.']);
                exit();
            }
            $submission = $documentsColl->findOne([
                '$and' => [
                    $studentQuery,
                    ['_id' => new MongoDB\BSON\ObjectId($submissionId)],
                    ['record_type' => 'requirement_submission'],
                    ['file_path' => ['$exists' => true, '$ne' => '']]
                ]
            ]);
            if (!$submission) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Uploaded document was not found.']);
                exit();
            }
            $documentTitle = (string)(
                $submission['requirement_name']
                ?? $submission['requirements']
                ?? $submission['requirement']
                ?? $documentTitle
            );
            $disapprovedRequirementId = (string)($submission['requirement_id'] ?? '');
            $archiveEntry = [
                'file_path' => (string)$submission['file_path'],
                'uploaded_at' => $submission['date_uploaded'] ?? null,
                'source_record_id' => (string)$submission['_id'],
                'requirement_id' => (string)($submission['requirement_id'] ?? '')
            ];
            $updateFilter = ['_id' => $submission['_id']];
            $updateFields['approval_status'] = $reviewStatus;
        } elseif (str_starts_with($documentKey, 'legacy_requirement:')) {
            $requirementId = substr($documentKey, strlen('legacy_requirement:'));
            if (
                !preg_match('/^[a-f0-9]{24}$/i', $requirementId) ||
                !$legacyDocument ||
                empty($legacyDocument['custom_requirements'][$requirementId])
            ) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Uploaded document was not found.']);
                exit();
            }
            $documentTitle = (string)($legacyDocument['custom_requirements_names'][$requirementId] ?? 'Additional Document');
            $disapprovedRequirementId = $requirementId;
            $archiveEntry = [
                'file_path' => (string)$legacyDocument['custom_requirements'][$requirementId],
                'uploaded_at' => $legacyDocument['custom_requirements_uploaded_at'][$requirementId] ?? null,
                'source_record_id' => (string)$legacyDocument['_id'],
                'requirement_id' => $requirementId
            ];
            $updateFilter = ['_id' => $legacyDocument['_id']];
            $updateFields['custom_requirement_review_status.' . $requirementId] = $reviewStatus;
        } elseif (str_starts_with($documentKey, 'legacy_field:')) {
            $field = substr($documentKey, strlen('legacy_field:'));
            $legacyFields = getLegacyStudentDocumentFields();
            if (
                !isset($legacyFields[$field]) ||
                !$legacyDocument ||
                trim((string)getField($legacyDocument, $legacyFields[$field]['aliases'])) === ''
            ) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Uploaded document was not found.']);
                exit();
            }
            $documentTitle = $legacyFields[$field]['title'];
            $archiveEntry = [
                'file_path' => (string)getField($legacyDocument, $legacyFields[$field]['aliases']),
                'uploaded_at' => $legacyDocument['uploaded_at'][$field] ?? null,
                'source_record_id' => (string)$legacyDocument['_id'],
                'requirement_id' => $field
            ];
            $updateFilter = ['_id' => $legacyDocument['_id']];
            $updateFields['document_review_status.' . $field] = $reviewStatus;
        } elseif (str_starts_with($documentKey, 'stored_upload:')) {
            $storedHash = substr($documentKey, strlen('stored_upload:'));
            if (!preg_match('/^[a-f0-9]{64}$/i', $storedHash)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid document reference.']);
                exit();
            }
            $storedUpload = null;
            foreach (getStudentStoredUploads($studentRecord) as $candidate) {
                if (hash('sha256', (string)$candidate['path']) === $storedHash) {
                    $storedUpload = $candidate;
                    break;
                }
            }
            if ($storedUpload === null) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Uploaded document was not found.']);
                exit();
            }
            $documentTitle = (string)$storedUpload['title'];
            $archiveEntry = [
                'file_path' => (string)$storedUpload['path'],
                'uploaded_at' => $storedUpload['date_uploaded'] ?? null,
                'source_record_id' => 'stored_upload:' . $storedHash,
                'requirement_id' => $storedHash
            ];
            $updateCollection = $studentsColl;
            $updateFilter = ['_id' => $studentRecord['_id']];
            $updateFields['document_review_status.stored_' . $storedHash] = $reviewStatus;
        } else {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid document reference.']);
            exit();
        }

        $session = $client->startSession();
        $session->startTransaction();
        try {
            $itemUpdateResult = $updateCollection->updateOne(
                $updateFilter,
                ['$set' => $updateFields],
                ['session' => $session]
            );
            if ($itemUpdateResult->getMatchedCount() !== 1) {
                throw new RuntimeException('The document changed before the review could be saved.');
            }
            if ($action === 'reject' && $archiveEntry !== null) {
                archiveDisapprovedDocumentVersion(
                    $documentArchivesColl,
                    (array)$studentRecord,
                    $studentId,
                    $documentTitle,
                    $archiveEntry['file_path'],
                    $archiveEntry['uploaded_at'],
                    $archiveEntry['source_record_id'],
                    $archiveEntry['requirement_id'],
                    $admin,
                    $now,
                    $session
                );
            }

            $reviewLegacyDocument = $legacyDocument === null ? null : (array)$legacyDocument;
            if (str_starts_with($documentKey, 'stored_upload:')) {
                $studentRecord['document_review_status'] = (array)($studentRecord['document_review_status'] ?? []);
                $studentRecord['document_review_status']['stored_' . $storedHash] = $reviewStatus;
            } elseif (str_starts_with($documentKey, 'legacy_requirement:')) {
                $requirementId = substr($documentKey, strlen('legacy_requirement:'));
                $reviewLegacyDocument['custom_requirement_review_status'] = (array)(
                    $reviewLegacyDocument['custom_requirement_review_status'] ?? []
                );
                $reviewLegacyDocument['custom_requirement_review_status'][$requirementId] = $reviewStatus;
            } elseif (str_starts_with($documentKey, 'legacy_field:')) {
                $field = substr($documentKey, strlen('legacy_field:'));
                $reviewLegacyDocument['document_review_status'] = (array)(
                    $reviewLegacyDocument['document_review_status'] ?? []
                );
                $reviewLegacyDocument['document_review_status'][$field] = $reviewStatus;
            }
            $reviewState = getStudentRequiredDocumentReviewState(
                $conn,
                $documentsColl,
                $studentRecord,
                $studentQuery,
                $reviewLegacyDocument,
                $session
            );
            $overallStatus = $action === 'reject'
                ? 'rejected'
                : ($reviewState['complete'] && $reviewState['approved'] ? 'approved' : 'pending');
            $studentReviewFields = [
                'documents_approval_status' => $overallStatus,
                'documents_review_note' => $action === 'reject'
                    ? $documentTitle . ' was disapproved. Please re-upload it for review.'
                    : '',
                'documents_reviewed_at' => $now,
                'documents_reviewed_by' => $admin,
                'documents_complete' => $overallStatus === 'approved'
                    ? 1
                    : ($overallStatus === 'rejected' ? 0 : ($reviewState['complete'] ? 1 : 0)),
                'updated_at' => $now
            ];
            $studentUpdate = ['$set' => $studentReviewFields];
            if ($action === 'reject') {
                $studentUpdate['$set']['documents_disapproved_document'] = $documentTitle;
                if (preg_match('/^[a-f0-9]{24}$/i', $disapprovedRequirementId)) {
                    $studentUpdate['$set']['documents_disapproved_requirement_id'] = $disapprovedRequirementId;
                } else {
                    $studentUpdate['$unset']['documents_disapproved_requirement_id'] = '';
                }
            } else {
                $studentUpdate['$unset'] = [
                    'documents_disapproved_document' => '',
                    'documents_disapproved_requirement_id' => ''
                ];
            }
            $studentUpdateResult = $studentsColl->updateOne(
                ['_id' => $studentRecord['_id']],
                $studentUpdate,
                ['session' => $session]
            );
            if ($studentUpdateResult->getMatchedCount() !== 1) {
                throw new RuntimeException('The student record changed before the review could be saved.');
            }

            $studentName = getStudentName($studentRecord);
            $studentNumber = trim((string)getField(
                $studentRecord,
                ['student_number', 'student_id', 'studentId', 'studentID', 'id_number'],
                $studentId
            ));
            $activityLogged = logAccountActivity(
                'admin',
                $admin,
                $action === 'approve' ? 'Approve Document' : 'Decline Document',
                $action === 'approve'
                    ? 'Approved ' . $documentTitle . '.'
                    : 'Disapproved ' . $documentTitle . ' and requested re-upload.',
                $studentNumber !== '' ? $studentName . ' (Student No. ' . $studentNumber . ')' : $studentName,
                ['session' => $session]
            );
            if (!$activityLogged) {
                throw new RuntimeException('The activity log could not be saved; the review was not committed.');
            }
            $session->commitTransaction();
        } catch (Throwable $reviewError) {
            try {
                $session->abortTransaction();
            } catch (Throwable $abortError) {
                error_log('Unable to abort failed individual document review: ' . $abortError->getMessage());
            }
            throw $reviewError;
        }

        echo json_encode([
            'success' => true,
            'document_status' => $reviewStatus,
            'documents_approval_status' => $overallStatus,
            'documents_complete' => $studentReviewFields['documents_complete'] === 1,
            'documents_review_note' => $studentReviewFields['documents_review_note'],
            'message' => $overallStatus === 'approved'
                ? 'All required documents are approved. OJT deployment is unlocked.'
                : ($overallStatus === 'rejected'
                    ? $documentTitle . ' was disapproved. The student must re-upload it.'
                    : 'Document review saved. OJT remains locked until every required document is approved.')
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit();
    } catch (Throwable $e) {
        error_log('Admin individual document review failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Unable to save the document review right now.']);
        exit();
    }
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['document_review_action'])
) {
    header('Content-Type: application/json; charset=UTF-8');

    try {
        $action = strtolower(trim((string)$_POST['document_review_action']));
        $studentId = trim((string)($_POST['student_id'] ?? ''));
        $recordId = trim((string)($_POST['student_record_id'] ?? ''));
        $note = trim((string)($_POST['review_note'] ?? ''));

        if (
            $studentId === '' ||
            !in_array($action, ['approve', 'reject'], true) ||
            ($recordId !== '' && !preg_match('/^[a-f0-9]{24}$/i', $recordId))
        ) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid document review request.']);
            exit();
        }

        $studentRecord = findStudentRecordForRequest(
            $studentsColl,
            $studentId,
            $recordId
        );
        if (!$studentRecord) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Student record was not found.']);
            exit();
        }

        $studentQuery = getStudentDocumentQuery($studentRecord);
        if ($studentQuery === null) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Student document identifiers were not found.']);
            exit();
        }
        $uploadedIds = [];
        $uploadedSubmissions = [];
        foreach ($documentsColl->find([
            '$and' => [
                $studentQuery,
                ['record_type' => 'requirement_submission']
            ]
        ]) as $submission) {
            $filePath = trim((string)($submission['file_path'] ?? ''));
            if ($filePath !== '') {
                $requirementId = (string)($submission['requirement_id'] ?? '');
                $uploadedIds[$requirementId] = true;
                $uploadedSubmissions[] = [
                    'file_path' => $filePath,
                    'uploaded_at' => $submission['date_uploaded'] ?? null,
                    'source_record_id' => (string)($submission['_id'] ?? ''),
                    'requirement_id' => $requirementId,
                    'requirement_name' => (string)(
                        $submission['requirement_name']
                        ?? $submission['requirements']
                        ?? $submission['requirement']
                        ?? 'Document Requirement'
                    )
                ];
            }
        }

        $legacy = $documentsColl->findOne([
            '$and' => [
                $studentQuery,
                ['record_type' => ['$ne' => 'requirement_submission']]
            ]
        ]);
        $legacyRequirements = (array)($legacy['custom_requirements'] ?? []);
        $requiredRequirements = $conn->selectCollection('document_requirements')->find([
            'status' => 'active',
            'is_required' => ['$in' => [1, true]]
        ], ['projection' => ['_id' => 1]]);

        $requiredCount = 0;
        $complete = true;
        foreach ($requiredRequirements as $requirement) {
            $requiredCount++;
            $requirementId = (string)($requirement['_id'] ?? '');
            if (
                $requirementId === '' ||
                (empty($uploadedIds[$requirementId]) && empty($legacyRequirements[$requirementId]))
            ) {
                $complete = false;
                break;
            }
        }
        if ($requiredCount === 0) {
            $complete = isComplete($studentRecord['documents_complete'] ?? 0);
        }

        if (!$complete) {
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'message' => 'Required documents must be complete before they can be reviewed.'
            ]);
            exit();
        }

        $status = $action === 'approve' ? 'approved' : 'rejected';
        $requirementStatus = $action === 'approve' ? 'approved' : 'disapproved';
        $now = new MongoDB\BSON\UTCDateTime();
        $admin = $_SESSION['admin'] ?? 'Admin';
        if (is_array($admin)) {
            $admin = $admin['fullname']
                ?? $admin['full_name']
                ?? $admin['name']
                ?? $admin['username']
                ?? 'Admin';
        }

        $studentReviewFields = [
            'documents_approval_status' => $status,
            'documents_review_note' => $action === 'reject'
                ? ($note !== '' ? $note : 'Please update and re-upload your required documents.')
                : '',
            'documents_reviewed_at' => $now,
            'documents_reviewed_by' => (string)$admin,
            'documents_complete' => $action === 'approve' ? 1 : 0,
            'updated_at' => $now
        ];
        if ($action === 'reject') {
            $studentReviewFields['documents_rejected_at'] = $now;
        }
        $submissionFilter = [
            '$and' => [
                $studentQuery,
                ['record_type' => 'requirement_submission']
            ]
        ];
        $submissionUpdate = [
            '$set' => [
                'approval_status' => $requirementStatus,
                'reviewed_at' => $now,
                'reviewed_by' => (string)$admin,
                'updated_at' => $now
            ]
        ];
        if ($action === 'reject') {
            $submissionUpdate['$unset'] = ['file_path' => ''];
        }
        $studentName = getStudentName($studentRecord);
        $studentNumber = trim((string)getField(
            $studentRecord,
            ['student_number', 'student_id', 'studentId', 'studentID', 'id_number'],
            $studentId
        ));
        $affectedStudent = $studentName;
        if ($studentNumber !== '' && $studentNumber !== $studentName) {
            $affectedStudent .= ' (Student No. ' . $studentNumber . ')';
        }
        $reviewDetails = $action === 'approve'
            ? 'Approved the student\'s required documents.'
            : 'Rejected the student\'s required documents and requested re-upload.';
        if ($action === 'reject' && $note !== '') {
            $reviewDetails .= ' Review note: ' . $note;
        }

        $reviewSession = $client->startSession();
        $reviewSession->startTransaction();
        try {
            if ($action === 'reject') {
                foreach ($uploadedSubmissions as $submission) {
                    archiveDisapprovedDocumentVersion(
                        $documentArchivesColl,
                        (array)$studentRecord,
                        $studentId,
                        $submission['requirement_name'],
                        $submission['file_path'],
                        $submission['uploaded_at'],
                        $submission['source_record_id'],
                        $submission['requirement_id'],
                        (string)$admin,
                        $now,
                        $reviewSession
                    );
                }
            }

            $studentUpdateResult = $studentsColl->updateOne(
                ['_id' => $studentRecord['_id']],
                ['$set' => $studentReviewFields],
                ['session' => $reviewSession]
            );
            if ($studentUpdateResult->getMatchedCount() !== 1) {
                throw new RuntimeException('The student record changed before the review could be saved.');
            }

            $documentsColl->updateMany(
                $submissionFilter,
                $submissionUpdate,
                ['session' => $reviewSession]
            );

            if ($action === 'reject' && $legacy) {
                $legacySnapshot = [];
                $legacyData = (array)$legacy;
                foreach ([
                    'reg_form',
                    'registration_form',
                    'cv',
                    'resume',
                    'mou',
                    'memorandum_of_understanding',
                    'endorsement',
                    'endorsement_letter',
                    'other',
                    'other_document',
                    'custom_requirements',
                    'custom_requirements_uploaded_at'
                ] as $field) {
                    if (isset($legacy[$field])) {
                        $legacySnapshot[$field] = $legacy[$field];
                    }
                }
                foreach ((array)($legacyData['custom_requirements'] ?? []) as $requirementId => $filePath) {
                    $filePath = trim((string)$filePath);
                    if ($filePath === '') {
                        continue;
                    }
                    archiveDisapprovedDocumentVersion(
                        $documentArchivesColl,
                        (array)$studentRecord,
                        $studentId,
                        (string)($legacyData['custom_requirements_names'][$requirementId] ?? 'Additional Document'),
                        $filePath,
                        $legacyData['custom_requirements_uploaded_at'][$requirementId] ?? null,
                        (string)$legacy['_id'] . ':legacy_requirement:' . (string)$requirementId,
                        (string)$requirementId,
                        (string)$admin,
                        $now,
                        $reviewSession
                    );
                }
                foreach (getLegacyStudentDocumentFields() as $field => $metadata) {
                    $filePath = trim((string)getField($legacy, $metadata['aliases']));
                    if ($filePath === '') {
                        continue;
                    }
                    archiveDisapprovedDocumentVersion(
                        $documentArchivesColl,
                        (array)$studentRecord,
                        $studentId,
                        $metadata['title'],
                        $filePath,
                        $legacyData['uploaded_at'][$field] ?? null,
                        (string)$legacy['_id'] . ':legacy_field:' . $field,
                        $field,
                        (string)$admin,
                        $now,
                        $reviewSession
                    );
                }

                $legacyUnset = [];
                foreach (array_keys($legacySnapshot) as $field) {
                    $legacyUnset[$field] = '';
                }
                if ($legacySnapshot !== []) {
                    $documentsColl->updateOne(
                        ['_id' => $legacy['_id']],
                        [
                            '$set' => [
                                'rejected_uploads' => $legacySnapshot,
                                'rejected_at' => $now
                            ],
                            '$unset' => $legacyUnset
                        ],
                        ['session' => $reviewSession]
                    );
                }
            }

            $activityLogged = logAccountActivity(
                'admin',
                (string)$admin,
                $action === 'approve' ? 'Approve Documents' : 'Decline',
                $reviewDetails,
                $affectedStudent,
                ['session' => $reviewSession]
            );
            if (!$activityLogged) {
                throw new RuntimeException('The activity log could not be saved; the document review was not committed.');
            }

            $reviewSession->commitTransaction();
        } catch (Throwable $reviewError) {
            try {
                $reviewSession->abortTransaction();
            } catch (Throwable $abortError) {
                error_log('Unable to abort failed document review transaction: ' . $abortError->getMessage());
            }
            throw $reviewError;
        }

        echo json_encode([
            'success' => true,
            'status' => $status,
            'message' => $status === 'approved'
                ? 'Documents approved. OJT deployment is now unlocked for the student.'
                : 'Documents rejected. The student must upload the required documents again.'
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit();
    } catch (Throwable $e) {
        error_log('Admin document review failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Unable to review documents right now.']);
        exit();
    }
}

if (
    $_SERVER['REQUEST_METHOD'] === 'GET' &&
    ($_GET['ajax'] ?? '') === 'student_documents_zip'
) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
    if (!class_exists(ZipArchive::class)) {
        sendAdminStudentDocumentsZipError(
            500,
            'ZIP downloads are unavailable because the server ZIP extension is not enabled.'
        );
    }

    $tempZipPath = null;
    $zip = null;
    try {
        $studentFilter = currentAdminStudentScopeFilter();
        $studentsCursor = $studentsColl->find(
            $studentFilter,
            ['sort' => ['_id' => -1]]
        );

        $tempZipPath = tempnam(sys_get_temp_dir(), 'ojtrack-admin-students-');
        if ($tempZipPath === false) {
            throw new RuntimeException('The ZIP file could not be prepared on the server.');
        }

        $zip = new ZipArchive();
        if ($zip->open($tempZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The ZIP file could not be created.');
        }

        $projectRoot = dirname(__DIR__);
        $usedStudentFolders = [];
        $emptyStudentFolders = [];
        $studentCount = 0;
        $documentCount = 0;
        $legacyFields = getLegacyStudentDocumentFields();

        foreach ($studentsCursor as $studentRecord) {
            if (!currentAdminCanAccessStudent($studentRecord)) {
                continue;
            }
            $studentCount++;

            $studentName = trim(getStudentName($studentRecord));
            if ($studentName === '') {
                $studentName = 'Student';
            }
            $studentId = trim((string)getField(
                $studentRecord,
                ['student_number', 'student_id', 'studentId', 'studentID', 'id_number', 'school_id', 'id']
            ));
            if ($studentId === '') {
                $studentId = substr((string)($studentRecord['_id'] ?? ''), -8);
            }

            $folderBase = safeAdminStudentZipEntryBase($studentName) .
                '_' .
                safeAdminStudentZipEntryBase($studentId);
            $studentFolder = $folderBase;
            $folderSuffix = 2;
            while (isset($usedStudentFolders[strtolower($studentFolder)])) {
                $studentFolder = $folderBase . '_' . $folderSuffix;
                $folderSuffix++;
            }
            $usedStudentFolders[strtolower($studentFolder)] = true;

            $files = [];
            $studentQuery = getStudentDocumentQuery($studentRecord);
            if ($studentQuery !== null) {
                foreach ($documentsColl->find(
                    [
                        '$and' => [
                            $studentQuery,
                            ['record_type' => 'requirement_submission'],
                            ['file_path' => ['$exists' => true, '$ne' => '']]
                        ]
                    ],
                    ['sort' => ['date_uploaded' => -1, '_id' => -1]]
                ) as $submission) {
                    addAdminStudentZipFileCandidate(
                        $files,
                        $submission['file_path'] ?? '',
                        (string)(
                            $submission['requirement_name']
                            ?? $submission['requirements']
                            ?? $submission['requirement']
                            ?? 'Document Requirement'
                        )
                    );
                }

                $legacyDocument = $documentsColl->findOne(
                    [
                        '$and' => [
                            $studentQuery,
                            ['record_type' => ['$ne' => 'requirement_submission']]
                        ]
                    ],
                    ['sort' => ['_id' => -1]]
                );
                if ($legacyDocument !== null) {
                    foreach ((array)($legacyDocument['custom_requirements'] ?? []) as $requirementId => $path) {
                        addAdminStudentZipFileCandidate(
                            $files,
                            $path,
                            (string)($legacyDocument['custom_requirements_names'][$requirementId] ?? 'Additional Document')
                        );
                    }

                    foreach ($legacyFields as $field => $metadata) {
                        addAdminStudentZipFileCandidate(
                            $files,
                            getField($legacyDocument, $metadata['aliases']),
                            $metadata['title']
                        );
                    }
                }

                foreach ($documentArchivesColl->find($studentQuery) as $archive) {
                    $archiveLabel = trim((string)($archive['requirement_name'] ?? ''));
                    addAdminStudentZipFileCandidate(
                        $files,
                        $archive['archive_file_path'] ?? $archive['file_path'] ?? '',
                        'Archived ' . ($archiveLabel !== '' ? $archiveLabel : 'Document')
                    );
                }
            }

            foreach (getStudentStoredUploads($studentRecord) as $storedUpload) {
                addAdminStudentZipFileCandidate(
                    $files,
                    $storedUpload['path'] ?? '',
                    (string)($storedUpload['title'] ?? 'Uploaded Document')
                );
            }

            usort($files, static function (array $left, array $right): int {
                return strcasecmp($left['label'], $right['label']);
            });

            $studentUsedNames = [];
            $studentSeenFiles = [];
            foreach ($files as $file) {
                $resolvedPath = resolveAdminStudentZipFile($file['path'], $projectRoot);
                if ($resolvedPath === null) {
                    throw new RuntimeException(
                        'An uploaded document is unavailable. No ZIP was created.'
                    );
                }

                $fileKey = DIRECTORY_SEPARATOR === '\\'
                    ? strtolower($resolvedPath)
                    : $resolvedPath;
                if (isset($studentSeenFiles[$fileKey])) {
                    continue;
                }
                $studentSeenFiles[$fileKey] = true;

                $entryBase = safeAdminStudentZipEntryBase($file['label']);
                $extension = strtolower(pathinfo($resolvedPath, PATHINFO_EXTENSION));
                if (!preg_match('/^[a-z0-9]{1,10}$/', $extension)) {
                    $extension = '';
                }

                $entryName = $entryBase . ($extension !== '' ? '.' . $extension : '');
                $duplicateIndex = 2;
                while (isset($studentUsedNames[strtolower($entryName)])) {
                    $entryName = $entryBase .
                        '_' .
                        $duplicateIndex .
                        ($extension !== '' ? '.' . $extension : '');
                    $duplicateIndex++;
                }
                $studentUsedNames[strtolower($entryName)] = true;

                if (!$zip->addFile($resolvedPath, $studentFolder . '/' . $entryName)) {
                    throw new RuntimeException('A document could not be added to the ZIP file.');
                }
                $documentCount++;
            }

            if ($studentSeenFiles === []) {
                $emptyStudentFolders[] = $studentFolder;
            }
        }

        if ($studentCount === 0) {
            $zip->close();
            $zip = null;
            unlink($tempZipPath);
            $tempZipPath = null;
            sendAdminStudentDocumentsZipError(
                404,
                'No students were found in your authorized Student List scope.'
            );
        }
        if ($documentCount === 0) {
            $zip->close();
            $zip = null;
            unlink($tempZipPath);
            $tempZipPath = null;
            sendAdminStudentDocumentsZipError(
                404,
                'No uploaded documents were found for students in your scope.'
            );
        }

        foreach ($emptyStudentFolders as $studentFolder) {
            if (!$zip->addEmptyDir($studentFolder)) {
                throw new RuntimeException('A student folder could not be added to the ZIP file.');
            }
        }
        if (!$zip->close()) {
            $zip = null;
            throw new RuntimeException('The ZIP file could not be completed.');
        }
        $zip = null;

        session_write_close();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="Student_List_Documents.zip"');
        header('Content-Length: ' . filesize($tempZipPath));
        header('X-Document-Count: ' . $documentCount);
        header('X-Student-Count: ' . $studentCount);
        readfile($tempZipPath);
        unlink($tempZipPath);
        exit();
    } catch (Throwable $error) {
        if ($zip instanceof ZipArchive) {
            $zip->close();
        }
        if (is_string($tempZipPath) && is_file($tempZipPath)) {
            unlink($tempZipPath);
        }

        error_log('Admin Student List ZIP download failed: ' . $error->getMessage());
        sendAdminStudentDocumentsZipError(
            500,
            $error instanceof RuntimeException
                ? $error->getMessage()
                : 'The student document ZIP could not be created.'
        );
    }
}

if (
    $_SERVER['REQUEST_METHOD'] === 'GET' &&
    ($_GET['ajax'] ?? '') === 'student_documents'
) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    $requestedStudentId = trim((string)($_GET['student_id'] ?? ''));
    $requestedRecordId = trim((string)($_GET['student_record_id'] ?? ''));
    if ($requestedStudentId === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'missing_student_id']);
        exit();
    }
    if (
        $requestedRecordId !== '' &&
        !preg_match('/^[a-f0-9]{24}$/i', $requestedRecordId)
    ) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'invalid_student_record_id']);
        exit();
    }

    try {
        $studentRecord = findStudentRecordForRequest(
            $studentsColl,
            $requestedStudentId,
            $requestedRecordId,
            [
            'projection' => [
                'documents_complete' => 1,
                'documents_approval_status' => 1,
                'documents_review_note' => 1,
                'department' => 1,
                'dept' => 1,
                'student_id' => 1,
                'student_number' => 1,
                'studentId' => 1,
                'id' => 1,
                'first_name' => 1,
                'firstname' => 1,
                'firstName' => 1,
                'middle_name' => 1,
                'middlename' => 1,
                'middleName' => 1,
                'last_name' => 1,
                'lastname' => 1,
                'lastName' => 1,
                'email' => 1,
                'email_address' => 1,
                'phone' => 1,
                'phone_number' => 1,
                'contact_number' => 1,
                'address' => 1,
                'home_address' => 1,
                'gender' => 1,
                'birthdate' => 1,
                'birth_date' => 1,
                'date_of_birth' => 1,
                'course' => 1,
                'program' => 1,
                'academic_program' => 1,
                'major' => 1,
                'specialization' => 1,
                'concentration' => 1,
                'section' => 1,
                'company_name' => 1,
                'ojt_company' => 1,
                'company' => 1
            ]
            ]
        );

        if (!$studentRecord) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'student_not_found']);
            exit();
        }
        if (!currentAdminCanAccessStudent($studentRecord)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'student_out_of_scope']);
            exit();
        }

        $studentQuery = getStudentDocumentQuery($studentRecord);
        if ($studentQuery === null) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'student_identifiers_not_found']);
            exit();
        }

        $submissionCursor = $documentsColl->find(
            [
                '$and' => [
                    $studentQuery,
                    ['record_type' => 'requirement_submission']
                ]
            ],
            [
                'sort' => ['date_uploaded' => -1, '_id' => -1],
                'limit' => 100
            ]
        );

        $submissions = [];
        $uploadedRequirementIds = [];
        $seenRequirementIds = [];
        $studentNumber = trim((string)getField(
            $studentRecord,
            ['student_number', 'student_id', 'studentId', 'studentID', 'id_number', 'school_id', 'id'],
            $requestedStudentId
        ));
        foreach ($submissionCursor as $submission) {
            $filePath = trim((string)($submission['file_path'] ?? ''));
            if ($filePath === '') {
                continue;
            }

            $requirementId = (string)($submission['requirement_id'] ?? '');
            if ($requirementId !== '') {
                if (isset($seenRequirementIds[$requirementId])) {
                    continue;
                }
                $seenRequirementIds[$requirementId] = true;
                $uploadedRequirementIds[$requirementId] = true;
            }

            $submissions[] = [
                'title' => (string)(
                    $submission['requirement_name']
                    ?? $submission['requirements']
                    ?? $submission['requirement']
                    ?? 'Document Requirement'
                ),
                'path' => $filePath,
                'id' => $requirementId,
                'review_key' => 'submission:' . (string)($submission['_id'] ?? ''),
                'approval_status' => strtolower(trim((string)($submission['approval_status'] ?? 'pending'))),
                'required' => true,
                'deadline' => formatDocumentDeadline($submission['deadline'] ?? ''),
                'date_uploaded' => formatDocumentTimestamp($submission['date_uploaded'] ?? null),
                'description' => (string)($submission['description'] ?? '')
            ];
        }

        $legacyDocument = $documentsColl->findOne([
            '$and' => [
                $studentQuery,
                ['record_type' => ['$ne' => 'requirement_submission']]
            ]
        ]);
        $legacyRequirements = (array)($legacyDocument['custom_requirements'] ?? []);
        $legacyUploadDates = (array)($legacyDocument['custom_requirements_uploaded_at'] ?? []);
        $legacyRequirementStatuses = (array)($legacyDocument['custom_requirement_review_status'] ?? []);
        $legacyDocumentStatuses = (array)($legacyDocument['document_review_status'] ?? []);
        $currentRequirementIds = array_fill_keys(
            array_map(
                static function (array $submission): string {
                    return (string)($submission['id'] ?? '');
                },
                $submissions
            ),
            true
        );

        foreach ($legacyRequirements as $requirementId => $legacyPath) {
            $legacyPath = trim((string)$legacyPath);
            if (
                $legacyPath === '' ||
                !empty($currentRequirementIds[(string)$requirementId])
            ) {
                continue;
            }

            $submissions[] = [
                'title' => (string)($legacyDocument['custom_requirements_names'][$requirementId] ?? 'Additional Document'),
                'path' => $legacyPath,
                'id' => (string)$requirementId,
                'review_key' => 'legacy_requirement:' . (string)$requirementId,
                'approval_status' => strtolower(trim((string)($legacyRequirementStatuses[$requirementId] ?? 'pending'))),
                'required' => true,
                'deadline' => 'No deadline',
                'date_uploaded' => formatDocumentTimestamp(
                    $legacyUploadDates[$requirementId] ?? null
                ),
                'description' => ''
            ];
        }

        $standardDocumentFields = getLegacyStudentDocumentFields();
        $normalizeDocumentTitle = static function (string $title): string {
            return (string)preg_replace('/[^a-z0-9]/', '', strtolower($title));
        };
        foreach ($standardDocumentFields as $field => $metadata) {
            $filePath = trim((string)getField($legacyDocument ?? [], $metadata['aliases']));
            if ($filePath === '') {
                continue;
            }

            $standardRequirementNames = $metadata['requirement_names'];
            $standardRequirementNames[] = $normalizeDocumentTitle($metadata['title']);
            $hasCurrentRequirementSubmission = false;
            foreach ($submissions as $submission) {
                $submissionTitle = $normalizeDocumentTitle((string)($submission['title'] ?? ''));
                if (
                    $submissionTitle !== '' &&
                    in_array($submissionTitle, $standardRequirementNames, true)
                ) {
                    $hasCurrentRequirementSubmission = true;
                    break;
                }
            }
            if ($hasCurrentRequirementSubmission) {
                continue;
            }

            $submissions[] = [
                'title' => $metadata['title'],
                'path' => $filePath,
                'id' => $field,
                'review_key' => 'legacy_field:' . $field,
                'approval_status' => strtolower(trim((string)($legacyDocumentStatuses[$field] ?? 'pending'))),
                'required' => true,
                'deadline' => 'No deadline',
                'date_uploaded' => formatDocumentTimestamp(
                    $legacyDocument['uploaded_at'][$field] ?? null
                ),
                'description' => ''
            ];
        }
        $submissions = mergeStudentStoredUploads($submissions, $studentRecord);

        $requiredRequirements = $conn
            ->selectCollection('document_requirements')
            ->find(
                [
                    'status' => 'active',
                    'is_required' => ['$in' => [1, true]]
                ],
                ['projection' => ['_id' => 1, 'name' => 1, 'title' => 1, 'requirement_name' => 1]]
            );

        $documentsComplete = true;
        $hasRequiredRequirements = false;
        foreach ($requiredRequirements as $requirement) {
            $hasRequiredRequirements = true;
            $requirementId = (string)($requirement['_id'] ?? '');
            $isUploaded = !empty($uploadedRequirementIds[$requirementId])
                || !empty($legacyRequirements[$requirementId]);
            if (!$isUploaded) {
                $requirementName = (string)(
                    $requirement['requirement_name']
                    ?? $requirement['name']
                    ?? $requirement['title']
                    ?? ''
                );
                $normalizedRequirementName = preg_replace(
                    '/[^a-z0-9]/',
                    '',
                    strtolower($requirementName)
                );
                foreach ($standardDocumentFields as $field => $metadata) {
                    if (
                        in_array(
                            $normalizedRequirementName,
                            $metadata['requirement_names'],
                            true
                        ) &&
                        trim((string)getField(
                            $legacyDocument ?? [],
                            $metadata['aliases']
                        )) !== ''
                    ) {
                        $isUploaded = true;
                        break;
                    }
                }
                if (!$isUploaded) {
                    foreach (getStudentStoredUploads($studentRecord) as $storedUpload) {
                        if (
                            preg_replace('/[^a-z0-9]/', '', strtolower((string)$storedUpload['title']))
                            === $normalizedRequirementName
                        ) {
                            $isUploaded = true;
                            break;
                        }
                    }
                }
            }
            if (
                !$isUploaded
            ) {
                $documentsComplete = false;
                break;
            }
        }
        if (!$hasRequiredRequirements) {
            $documentsComplete = isComplete($studentRecord['documents_complete'] ?? 0);
        }

        $studentName = getStudentName($studentRecord);
        $program = (string)getField($studentRecord, ['academic_program', 'program', 'course']);
        $major = (string)getField($studentRecord, ['major', 'specialization', 'concentration']);
        $studentIdentifiers = array_values(array_unique(array_filter([
            $studentNumber,
            $requestedStudentId,
            trim((string)($studentRecord['student_id'] ?? '')),
            trim((string)($studentRecord['studentId'] ?? ''))
        ])));
        $deploymentConditions = [];
        foreach ($studentIdentifiers as $identifier) {
            $deploymentConditions[] = ['student_id' => $identifier];
        }
        $deployment = $deploymentConditions !== []
            ? $deploymentsColl->findOne(
                ['$or' => $deploymentConditions],
                ['sort' => ['_id' => -1]]
            )
            : null;
        $companyName = (string)getField(
            $deployment ?? [],
            ['company_name', 'company', 'ojt_company', 'company_name_selected'],
            getField($studentRecord, ['company_name', 'ojt_company', 'company'])
        );
        $birthdate = getField(
            $studentRecord,
            ['birthdate', 'birth_date', 'date_of_birth']
        );
        if (
            $birthdate instanceof MongoDB\BSON\UTCDateTime ||
            $birthdate instanceof DateTimeInterface
        ) {
            $birthdate = formatDocumentTimestamp($birthdate);
        }

        echo json_encode([
            'success' => true,
            'documents' => $submissions,
            'documents_complete' => $documentsComplete,
            'documents_approval_status' => strtolower(trim((string)($studentRecord['documents_approval_status'] ?? 'pending'))),
            'documents_review_note' => (string)($studentRecord['documents_review_note'] ?? ''),
            'student' => [
                'name' => $studentName,
                'student_number' => $studentNumber,
                'email' => (string)getField($studentRecord, ['email_address', 'email']),
                'department' => (string)getField($studentRecord, ['department', 'dept']),
                'program' => $program,
                'major' => $major,
                'section' => (string)getField($studentRecord, ['section']),
                'gender' => (string)getField($studentRecord, ['gender']),
                'birthdate' => (string)$birthdate,
                'phone' => (string)getField($studentRecord, ['phone', 'phone_number', 'contact_number']),
                'address' => (string)getField($studentRecord, ['address', 'home_address']),
                'company' => $companyName
            ]
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit();

    } catch (Throwable $e) {
        error_log('Department latest document load error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'document_load_failed']);
        exit();
    }
}

/* =========================================================
   OJT REQUEST APPROVAL / DISAPPROVAL - AJAX
========================================================= */
if (
    $_SERVER["REQUEST_METHOD"] === "POST" &&
    isset($_POST["ojt_request_action"])
) {

    header("Content-Type: application/json; charset=UTF-8");

    try {
        $requestAction = strtolower(trim((string)($_POST["ojt_request_action"] ?? "")));
        $requestStudentId = trim((string)($_POST["student_id"] ?? ""));

        if (
            $requestStudentId === "" ||
            !in_array($requestAction, ["approve", "reject"], true)
        ) {
            echo json_encode(["success" => false, "message" => "Invalid OJT request."]);
            exit;
        }

        $requestStudent = $studentsColl->findOne([
            '$or' => [
                ['student_number' => $requestStudentId],
                ['student_id' => $requestStudentId],
                ['id' => $requestStudentId]
            ]
        ]);

        if (!$requestStudent) {
            echo json_encode(["success" => false, "message" => "Student account was not found."]);
            exit;
        }

        $requestDeployment = $deploymentsColl->findOne([
            "student_id" => $requestStudentId,
            "status" => new MongoDB\BSON\Regex('^\\s*pending\\s*$', 'i')
        ], ["sort" => ["_id" => -1]]);

        $requestCompanyName = getField(
            $requestDeployment ?? [],
            ["company_name", "ojt_company", "company"]
        );

        if (!$requestDeployment || trim((string)$requestCompanyName) === "") {
            echo json_encode(["success" => false, "message" => "This student has no selected OJT company."]);
            exit;
        }

        if (
            $requestAction === "approve" &&
            (
                strtolower(trim((string)($requestStudent["documents_approval_status"] ?? ""))) !== "approved" ||
                !isComplete($requestStudent["documents_complete"] ?? 0)
            )
        ) {
            echo json_encode([
                "success" => false,
                "message" => "Approve the student's complete required documents before approving an OJT company."
            ]);
            exit;
        }

        $companyNamePattern = '^' . preg_quote((string)$requestCompanyName, '/') . '$';
        $companyStudentMongoId = $requestStudent["_id"] ?? null;
        $companyFilter = [
            '$or' => [
                ["name" => ['$regex' => $companyNamePattern, '$options' => 'i']],
                ["company_name" => ['$regex' => $companyNamePattern, '$options' => 'i']]
            ]
        ];
        $companyToCreate = null;
        if (
            $requestAction === "approve" &&
            $companiesColl->findOne($companyFilter) === null &&
            ($requestDeployment['company_submission_source'] ?? '') === 'student'
        ) {
            $companyAddress = trim((string)($requestDeployment['company_address'] ?? ''));
            $companyDescription = trim((string)($requestDeployment['company_description'] ?? ''));
            $companyContact = trim((string)($requestDeployment['company_contact'] ?? ''));
            $contactPerson = trim((string)($requestDeployment['contact_person'] ?? ''));
            $latitude = $requestDeployment['latitude'] ?? null;
            $longitude = $requestDeployment['longitude'] ?? null;
            if (
                $companyAddress === '' ||
                $companyContact === '' ||
                $contactPerson === '' ||
                !is_numeric($latitude) ||
                !is_numeric($longitude) ||
                (float)$latitude < -90 ||
                (float)$latitude > 90 ||
                (float)$longitude < -180 ||
                (float)$longitude > 180
            ) {
                echo json_encode([
                    "success" => false,
                    "message" => "The submitted company details or confirmed map location are incomplete."
                ]);
                exit;
            }

            $companyToCreate = [
                'name' => (string)$requestCompanyName,
                'company_name' => (string)$requestCompanyName,
                'department' => trim((string)($requestStudent['department'] ?? '')),
                'company_address' => $companyAddress,
                'address' => $companyAddress,
                'description' => $companyDescription,
                'company_description' => $companyDescription,
                'company_contact' => $companyContact,
                'contact_number' => $companyContact,
                'contact_person' => $contactPerson,
                'latitude' => (float)$latitude,
                'longitude' => (float)$longitude,
                'student_id' => $companyStudentMongoId
            ];
        }

        $newStatus = $requestAction === "approve" ? "Deployed" : "Rejected";
        $now = new MongoDB\BSON\UTCDateTime();
        if ($newStatus === "Deployed" && $companyToCreate !== null) {
            $companyToCreate['created_at'] = $now;
            $companiesColl->insertOne($companyToCreate);
        }

        $studentFilter = isset($requestStudent["student_number"])
            ? ["student_number" => $requestStudentId]
            : (isset($requestStudent["student_id"])
                ? ["student_id" => $requestStudentId]
                : ["id" => $requestStudentId]);

        $studentsColl->updateOne(
            $studentFilter,
            [
                '$set' => [
                    "ojt_status" => $newStatus,
                    "ojt_approval_status" => $newStatus,
                    "ojt_approval_date" => $now,
                    "updated_at" => $now
                ]
            ]
        );

        $deploymentSet = [
            "status" => $newStatus,
            "approval_status" => $newStatus,
            "updated_at" => $now
        ];

        if ($newStatus === "Deployed") {
            $deploymentSet["approved_at"] = $now;
        } else {
            $deploymentSet["rejected_at"] = $now;
        }

        $deploymentsColl->updateOne(
            ["_id" => $requestDeployment["_id"]],
            ['$set' => $deploymentSet]
        );

        if ($newStatus === "Deployed") {
            if ($companyToCreate === null && $companyStudentMongoId instanceof MongoDB\BSON\ObjectId) {
                $companiesColl->updateOne(
                    $companyFilter,
                    ['$set' => ['student_id' => $companyStudentMongoId]]
                );
            }
        }

        try {
            $createdBy = $_SESSION["admin"] ?? "Admin";

            if (is_array($createdBy)) {
                $createdBy = $createdBy["fullname"]
                    ?? $createdBy["full_name"]
                    ?? $createdBy["name"]
                    ?? $createdBy["username"]
                    ?? "Admin";
            }

            $studentName = getStudentName($requestStudent);
            $studentNumber = trim((string)getField(
                $requestStudent,
                ['student_number', 'student_id', 'studentId', 'studentID', 'id_number'],
                ''
            ));
            $affectedStudent = $studentName;
            if ($studentNumber !== '' && $studentNumber !== $studentName) {
                $affectedStudent .= ' (Student No. ' . $studentNumber . ')';
            }
            $action = $newStatus === "Deployed" ? "Set Company" : "Decline";
            $details = $newStatus === "Deployed"
                ? "Approved the OJT company request and set company to " . (string)$requestCompanyName . "."
                : "Declined the OJT company request for " . (string)$requestCompanyName . ".";
            logAccountActivity(
                "admin",
                (string)$createdBy,
                $action,
                $details,
                $affectedStudent
            );
        } catch (Throwable $logError) {
            error_log("OJT request activity log error: " . $logError->getMessage());
        }

        echo json_encode([
            "success" => true,
            "status" => $newStatus,
            "message" => $newStatus === "Deployed"
                ? "OJT company request approved successfully."
                : "OJT company request disapproved successfully."
        ]);
        exit;

    } catch (Throwable $e) {
        error_log("OJT request update error: " . $e->getMessage());
        echo json_encode(["success" => false, "message" => "Unable to process the OJT request. Please try again."]);
        exit;
    }
}

/* =========================================================
   SELECTED DEPARTMENT
========================================================= */

$allowedDepartments = [
    "COA",
    "CCST",
    "CCSE",
    "CAS",
    "CTED",
    "HM",
    "BA"
];

$selectedDepartment =
    strtoupper(trim($_GET["department"] ?? ""));

$selectedProgram = trim((string)($_GET['program'] ?? ''));
if (strlen($selectedProgram) > 120) {
    $selectedProgram = '';
}

$selectedMajor = trim((string)($_GET['major'] ?? ''));
if (strlen($selectedMajor) > 120) {
    $selectedMajor = '';
}

$selectedSection = trim((string)($_GET['section'] ?? ''));
if (strlen($selectedSection) > 120) {
    $selectedSection = '';
}

if (!in_array($selectedDepartment, $allowedDepartments, true)) {
    $selectedDepartment = "";
}

$departmentScopeConditions = [];

if ($selectedProgram !== '') {
    $departmentScopeConditions[] = [
        '$or' => [
            ['program' => $selectedProgram],
            ['academic_program' => $selectedProgram],
            ['course' => $selectedProgram]
        ]
    ];
}

if ($selectedMajor === '__missing__') {
    foreach (['major', 'specialization', 'concentration'] as $majorField) {
        $departmentScopeConditions[] = [
            '$or' => [
                [$majorField => ['$exists' => false]],
                [$majorField => null],
                [$majorField => '']
            ]
        ];
    }
} elseif ($selectedMajor !== '') {
    $departmentScopeConditions[] = [
        '$or' => [
            ['major' => $selectedMajor],
            ['specialization' => $selectedMajor],
            ['concentration' => $selectedMajor]
        ]
    ];
}

if ($selectedSection === '__missing__') {
    $departmentScopeConditions[] = [
        '$or' => [
            ['section' => ['$exists' => false]],
            ['section' => null],
            ['section' => '']
        ]
    ];
} elseif ($selectedSection !== '') {
    $departmentScopeConditions[] = ['section' => $selectedSection];
}

$studentScopeConditions = $departmentScopeConditions;
if ($selectedDepartment !== '') {
    array_unshift($studentScopeConditions, ['department' => $selectedDepartment]);
}

$studentScopeFilter = count($studentScopeConditions) === 0
    ? []
    : (count($studentScopeConditions) === 1
        ? $studentScopeConditions[0]
        : ['$and' => $studentScopeConditions]);

$scopeQueryValues = array_filter([
    'program' => $selectedProgram,
    'major' => $selectedMajor,
    'section' => $selectedSection
], static function ($value) {
    return $value !== '';
});
$selectedScopeQuery = http_build_query($scopeQueryValues, '', '&', PHP_QUERY_RFC3986);

/* =========================================================
   GET STUDENT COUNTS
========================================================= */

$departmentCounts = [];

foreach ($allowedDepartments as $department) {

    try {

        $departmentFilterConditions = array_merge(
            [['department' => $department]],
            $departmentScopeConditions
        );
        $departmentFilter = count($departmentFilterConditions) === 1
            ? $departmentFilterConditions[0]
            : ['$and' => $departmentFilterConditions];

        $departmentCounts[$department] =
            (int)$studentsColl->countDocuments($departmentFilter);

    } catch (Throwable $e) {

        $departmentCounts[$department] = 0;
    }
}

$allDepartmentStudentCount = array_sum($departmentCounts);

/* =========================================================
   STATUS COUNTS
========================================================= */

$totalStudents = 0;
$pendingStudents = 0;
$approvedStudents = 0;
$rejectedStudents = 0;

try {

    $totalStudents = (int)$studentsColl->countDocuments($studentScopeFilter);

    $baseFilter = $studentScopeFilter;

    $approvedStudents =
        (int)$studentsColl->countDocuments(
            array_merge(
                $baseFilter,
                ["ojt_status" => "Deployed"]
            )
        );

    $rejectedStudents =
        (int)$studentsColl->countDocuments(
            array_merge(
                $baseFilter,
                ["ojt_status" => "Rejected"]
            )
        );

    $pendingStudents =
        max(
            0,
            $totalStudents -
            $approvedStudents -
            $rejectedStudents
        );

} catch (Throwable $e) {

    error_log(
        "Department status count error: " .
        $e->getMessage()
    );
}

/* =========================================================
   GET STUDENTS
========================================================= */

$students = [];
$activeRequiredRequirementIds = [];

try {
    $requirementsCursor = $conn
        ->selectCollection('document_requirements')
        ->find(
            [
                'status' => 'active',
                'is_required' => ['$in' => [1, true]]
            ],
            ['projection' => ['_id' => 1]]
        );

    foreach ($requirementsCursor as $requirement) {
        $requirementId = (string)($requirement['_id'] ?? '');
        if ($requirementId !== '') {
            $activeRequiredRequirementIds[] = $requirementId;
        }
    }
} catch (Throwable $e) {
    error_log('Department required documents load error: ' . $e->getMessage());
}

try {

    $filter = $studentScopeFilter;

    $cursor = $studentsColl->find(
        $filter,
        [
            "sort" => [
                "_id" => -1
            ]
        ]
    );

    foreach ($cursor as $student) {

        $studentId = (string)(
            $student["student_number"]
            ?? $student["student_id"]
            ?? $student["id"]
            ?? ""
        );

        if ($studentId === "") {
            continue;
        }

        $documentsApprovedForOjt =
            strtolower(trim((string)($student["documents_approval_status"] ?? ""))) === "approved" &&
            isComplete($student["documents_complete"] ?? 0);

        /* Only an approved deployment represents an assigned OJT company. */
        $deployment = null;
        $companyName = "";
        if ($documentsApprovedForOjt) {
            try {
                $deployment = $deploymentsColl->findOne(
                    [
                        "student_id" => $studentId,
                        "status" => new MongoDB\BSON\Regex('^\\s*(approved|deployed)\\s*$', 'i')
                    ],
                    ["sort" => ["_id" => -1]]
                );
            } catch (Throwable $e) {
                error_log(
                    "Approved deployment lookup failed for student " .
                    $studentId . ": " . $e->getMessage()
                );
            }
        }

        $companyName = getField(
            $deployment ?? [],
            ["company_name", "ojt_company", "company"]
        );

        $company = null;

        if ($companyName !== "") {

            try {

                $company =
                    $companiesColl->findOne([
                        "company_name" => $companyName
                    ]);

            } catch (Throwable $e) {
                $company = null;
            }
        }

        /* -------------------------------------------------
           DOCUMENTS
        ------------------------------------------------- */

        $documents = null;
        $documentSubmissions = [];
        $documentsComplete = isComplete($student["documents_complete"] ?? 0);

        try {

            $studentDocumentIdentifiers = getStudentDocumentQuery($student);
            if ($studentDocumentIdentifiers !== null) {
                $studentDocumentQuery = [
                    '$and' => [
                        $studentDocumentIdentifiers,
                        ['record_type' => ['$ne' => 'requirement_submission']]
                    ]
                ];

                $documents =
                    $documentsColl->findOne($studentDocumentQuery);

                $uploadedRequirementIds = [];
                $submissionCursor = $documentsColl->find(
                    [
                        '$and' => [
                            $studentDocumentIdentifiers,
                            ['record_type' => 'requirement_submission']
                        ]
                    ],
                    [
                        'sort' => ['date_uploaded' => -1],
                        'limit' => 100
                    ]
                );

                foreach ($submissionCursor as $submission) {
                    $filePath = trim((string)($submission['file_path'] ?? ''));
                    if ($filePath === '') {
                        continue;
                    }

                    $requirementId = (string)($submission['requirement_id'] ?? '');
                    if ($requirementId !== '') {
                        $uploadedRequirementIds[$requirementId] = true;
                    }

                    $documentSubmissions[] = [
                        'title' => (string)(
                            $submission['requirement_name']
                            ?? $submission['requirements']
                            ?? $submission['requirement']
                            ?? 'Document Requirement'
                        ),
                        'path' => $filePath,
                        'id' => $requirementId,
                        'approval_status' => (string)($submission['approval_status'] ?? 'Awaiting review'),
                        'deadline' => formatDocumentDeadline($submission['deadline'] ?? ''),
                        'date_uploaded' => formatDocumentTimestamp($submission['date_uploaded'] ?? null),
                        'description' => (string)($submission['description'] ?? '')
                    ];
                }

                $legacyRequirements = (array)($documents['custom_requirements'] ?? []);
                $legacyUploadDates = (array)($documents['custom_requirements_uploaded_at'] ?? []);
                $currentRequirementIds = array_fill_keys(
                    array_column($documentSubmissions, 'id'),
                    true
                );

                foreach ($legacyRequirements as $requirementId => $legacyPath) {
                    $legacyPath = trim((string)$legacyPath);
                    if (
                        $legacyPath === '' ||
                        !empty($currentRequirementIds[(string)$requirementId])
                    ) {
                        continue;
                    }

                    $documentSubmissions[] = [
                        'title' => 'Additional Document',
                        'path' => $legacyPath,
                        'id' => (string)$requirementId,
                        'approval_status' => 'pending',
                        'deadline' => 'No deadline',
                        'date_uploaded' => formatDocumentTimestamp(
                            $legacyUploadDates[$requirementId] ?? null
                        ),
                        'description' => ''
                    ];
                }

                if ($activeRequiredRequirementIds !== []) {
                    $documentsComplete = true;
                    foreach ($activeRequiredRequirementIds as $requiredId) {
                        if (
                            empty($uploadedRequirementIds[$requiredId]) &&
                            empty($legacyRequirements[$requiredId])
                        ) {
                            $documentsComplete = false;
                            break;
                        }
                    }
                } else {
                    $documentsComplete = isComplete($student["documents_complete"] ?? 0);
                }
            }

        } catch (Throwable $e) {
            error_log(
                'Department student document load error for student ' .
                $studentId . ': ' . $e->getMessage()
            );
        }

        if (
            strtolower(trim((string)($student['documents_approval_status'] ?? 'pending')))
            !== 'rejected'
        ) {
            $documentSubmissions = mergeStudentStoredUploads(
                $documentSubmissions,
                $student
            );
        }

        /* -------------------------------------------------
           STUDENT STATUS
        ------------------------------------------------- */

        $status =
            $student["ojt_status"]
            ?? "Pending";

        if ($status === "") {
            $status = "Pending";
        }

        /* -------------------------------------------------
           DOCUMENT STATUS
        ------------------------------------------------- */

        /* -------------------------------------------------
           ADD STUDENT DATA
        ------------------------------------------------- */

        $students[] = [

            "id" =>
                $studentId,

            "student_number" =>
                getField(
                    $student,
                    ["student_number", "student_id", "studentId", "id"],
                    $studentId
                ),

            "record_id" =>
                (string)($student["_id"] ?? ""),

            "name" =>
                getStudentName($student),

            "first_name" =>
                getField(
                    $student,
                    ["first_name", "firstname", "firstName"]
                ),

            "middle_name" =>
                getField(
                    $student,
                    ["middle_name", "middlename", "middleName"]
                ),

            "last_name" =>
                getField(
                    $student,
                    ["last_name", "lastname", "lastName"]
                ),

            "department" =>
                getField(
                    $student,
                    ["department"]
                ),

            "program" =>
                getField(
                    $student,
                    [
                        "program",
                        "academic_program",
                        "course"
                    ]
                ),

            "section" =>
                getField(
                    $student,
                    ["section"]
                ),

            "email" =>
                getField(
                    $student,
                    [
                        "email_address",
                        "email"
                    ]
                ),

            "contact" =>
                getField(
                    $student,
                    [
                        "contact_number",
                        "phone",
                        "phone_number"
                    ]
                ),

            "address" =>
                getField(
                    $student,
                    [
                        "address",
                        "home_address"
                    ]
                ),

            "gender" =>
                getField(
                    $student,
                    ["gender"]
                ),

            "birthdate" =>
                getField(
                    $student,
                    [
                        "birthdate",
                        "birth_date",
                        "date_of_birth"
                    ]
                ),

            "company" =>
                $companyName,

            "company_address" =>
                getField(
                    $company ?? [],
                    [
                        "address",
                        "company_address",
                        "location"
                    ]
                ),

            "company_contact" =>
                getField(
                    $company ?? [],
                    [
                        "contact_number",
                        "phone",
                        "company_contact"
                    ]
                ),

            "company_email" =>
                getField(
                    $company ?? [],
                    [
                        "email",
                        "email_address",
                        "company_email"
                    ]
                ),

            "latitude" =>
                getField(
                    $deployment ?? [],
                    [
                        "latitude",
                        "company_latitude"
                    ],
                    getField(
                        $company ?? [],
                        [
                            "latitude",
                            "company_latitude"
                        ]
                    )
                ),

            "longitude" =>
                getField(
                    $deployment ?? [],
                    [
                        "longitude",
                        "company_longitude"
                    ],
                    getField(
                        $company ?? [],
                        [
                            "longitude",
                            "company_longitude"
                        ]
                    )
                ),

            "status" =>
                $status,

            "documents_complete" =>
                $documentsComplete,

            "documents_approval_status" =>
                strtolower(trim((string)($student["documents_approval_status"] ?? "pending"))),

            "documents_review_note" =>
                (string)($student["documents_review_note"] ?? ""),

            "documents" =>
                $documents
                ? [
                    "reg_form" =>
                        getField(
                            $documents,
                            [
                                "reg_form",
                                "registration_form"
                            ]
                        ),

                    "cv" =>
                        getField(
                            $documents,
                            [
                                "cv",
                                "resume"
                            ]
                        ),

                    "mou" =>
                        getField(
                            $documents,
                            [
                                "mou",
                                "memorandum_of_understanding"
                            ]
                        ),

                    "endorsement" =>
                        getField(
                            $documents,
                            [
                                "endorsement",
                                "endorsement_letter"
                            ]
                        ),

                    "other" =>
                        getField(
                            $documents,
                            [
                                "other",
                                "other_document"
                            ]
                        )
                ]
                : [
                    "reg_form" => "",
                    "cv" => "",
                    "mou" => "",
                    "endorsement" => "",
                    "other" => ""
                ],

            "custom_documents" =>
                $documentSubmissions
        ];
    }

} catch (Throwable $e) {

    error_log(
        "Department student loading error: " .
        $e->getMessage()
    );
}

/* =========================================================
   GET PENDING OJT COMPANY REQUESTS
========================================================= */
$requestStudents = [];

try {
    $requestFilter = $studentScopeFilter;

    $requestFilter["ojt_status"] = [
        '$nin' => ["Deployed", "Rejected"]
    ];

    $requestCursor = $studentsColl->find(
        $requestFilter,
        ["sort" => ["_id" => -1]]
    );

    foreach ($requestCursor as $requestStudent) {
            $requestStudentId = (string)(
                $requestStudent["student_number"]
                ?? $requestStudent["student_id"]
            ?? $requestStudent["id"]
            ?? ""
        );

        if ($requestStudentId === "") {
            continue;
        }

        $requestDeployment = null;
        try {
            $requestDeployment = $deploymentsColl->findOne(
                [
                    "student_id" => $requestStudentId,
                    "status" => new MongoDB\BSON\Regex('^\\s*pending\\s*$', 'i')
                ],
                ["sort" => ["_id" => -1]]
            );
        } catch (Throwable $e) {
            $requestDeployment = null;
        }

        $requestCompany = getField(
            $requestDeployment ?? [],
            ["company_name", "ojt_company", "company"]
        );

        if (!$requestDeployment || trim((string)$requestCompany) === "") {
            continue;
        }

        $requestStudents[] = [
            "id" => $requestStudentId,
            "name" => getStudentName($requestStudent),
            "department" => getField($requestStudent, ["department"], "N/A"),
            "program" => getField($requestStudent, ["academic_program", "program", "course"], "N/A"),
            "company" => (string)$requestCompany,
            "status" => getField($requestStudent, ["ojt_status"], "Pending")
        ];
    }
} catch (Throwable $e) {
    error_log("Pending OJT request loading error: " . $e->getMessage());
}

$requestCount = count($requestStudents);

/* =========================================================
   JSON DATA FOR JAVASCRIPT
========================================================= */

$studentsJson = json_encode(
    $students,
    JSON_HEX_TAG |
    JSON_HEX_APOS |
    JSON_HEX_AMP |
    JSON_HEX_QUOT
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

<title>OJTRACK - Departments</title>

<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css"
>

<style>

/* =========================================================
   GLOBAL
========================================================= */

*{
    margin:0;
    padding:0;
    box-sizing:border-box;
    font-family:
        Inter,
        system-ui,
        -apple-system,
        "Segoe UI",
        Roboto,
        Arial,
        sans-serif;
}

body{
    background:#eef2f7;
    min-height:100vh;
    color:#0f172a;
}

/* =========================================================
   SIDEBAR
========================================================= */

.sidebar{
    width:260px;
    height:100vh;
    position:fixed;
    left:0;
    top:0;
    background:
        linear-gradient(
            180deg,
            #145214,
            #1f7a1f
        );
    color:white;
    padding:20px;
    overflow-y:auto;
    box-shadow:
        5px 0 20px rgba(0,0,0,.08);
    z-index:1000;
}

.sidebar h2{
    text-align:center;
    margin-bottom:25px;
    font-size:21px;
    letter-spacing:1px;
    font-weight:800;
}

.sidebar a{
    display:flex;
    align-items:center;
    gap:12px;
    color:white;
    text-decoration:none;
    padding:13px 14px;
    margin-bottom:9px;
    border-radius:10px;
    font-size:15px;
    font-weight:700;
    transition:.25s;
}

.sidebar a i{
    width:20px;
    text-align:center;
}

.sidebar a:hover:not(.logo),
.sidebar a.active:not(.logo){
    background:rgba(144,238,144,.13);
    border-left:3px solid #d9fdd9;
    transform:translateX(5px);
}

.sidebar::-webkit-scrollbar{
    width:7px;
}

.sidebar::-webkit-scrollbar-thumb{
    background:rgba(255,255,255,.25);
    border-radius:10px;
}

/* =========================================================
   MAIN
========================================================= */

.main{
    margin-left:260px;
    padding:25px;
    width:calc(100% - 260px);
}

/* =========================================================
   HEADER
========================================================= */

.header{
    background:white;
    padding:20px 22px;
    border-radius:15px;
    margin-bottom:20px;
    display:flex;
    justify-content:space-between;
    align-items:center;
    box-shadow:
        0 8px 25px rgba(16,24,40,.05);
}

.header h1{
    color:#145214;
    font-size:24px;
    margin-bottom:5px;
}

.header p{
    color:#64748b;
    font-size:13px;
}

.header-badge{
    background:#e8f5e8;
    color:#145214;
    padding:10px 15px;
    border-radius:20px;
    font-weight:800;
    font-size:13px;
}

/* =========================================================
   SUMMARY CARDS
========================================================= */

.summary-cards{
    display:grid;
    grid-template-columns:
        repeat(3, minmax(200px,1fr));
    gap:18px;
    margin-bottom:20px;
}

.summary-card{
    position:relative;
    background:white;
    padding:20px;
    border-radius:15px;
    box-shadow:
        0 8px 25px rgba(16,24,40,.05);
    overflow:hidden;
    transition:.25s;
}

.summary-card:hover{
    transform:translateY(-5px);
    box-shadow:
        0 15px 35px rgba(16,24,40,.1);
}

.summary-card::before{
    content:"";
    position:absolute;
    left:0;
    top:0;
    width:100%;
    height:5px;
    background:
        linear-gradient(
            90deg,
            #145214,
            #39b54a
        );
}

.summary-icon{
    width:45px;
    height:45px;
    border-radius:12px;
    display:flex;
    align-items:center;
    justify-content:center;
    background:#eaf6ea;
    color:#145214;
    font-size:20px;
    margin-bottom:12px;
}

.summary-card.pending .summary-icon{
    background:#fff4e5;
    color:#f97316;
}

.summary-card.approved .summary-icon{
    background:#e8f8f0;
    color:#10b981;
}

.summary-card.rejected .summary-icon{
    background:#feecec;
    color:#ef4444;
}

.summary-card h3{
    font-size:13px;
    color:#64748b;
    margin-bottom:5px;
}

.summary-card .number{
    font-size:31px;
    font-weight:900;
}

/* =========================================================
   DEPARTMENT BUTTONS
========================================================= */

.section-title{
    color:#145214;
    font-size:18px;
    font-weight:800;
    margin-bottom:13px;
}

.department-buttons{
    display:grid;
    grid-template-columns:repeat(8, minmax(90px,1fr));
    gap:12px;
    margin-bottom:20px;
    overflow-x:auto;
    padding:5px 2px 8px;
}

.department-btn{
    display:flex;
    flex-direction:column;
    align-items:center;
    justify-content:center;
    min-height:112px;
    border:none;
    background:white;
    padding:12px 6px;
    border-radius:13px;
    cursor:pointer;
    box-shadow:
        0 6px 20px rgba(16,24,40,.05);
    color:#145214;
    font-weight:900;
    font-size:13px;
    text-align:center;
    transition:.25s;
    border:2px solid transparent;
}

.department-btn:hover{
    transform:translateY(-4px);
    border-color:#39b54a;
}

.department-btn.active{
    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );
    color:white;
    border-color:#145214;
}

.department-btn i{
    display:block;
    font-size:21px;
    margin-bottom:7px;
}

.department-count{
    display:block;
    font-size:12px;
    opacity:.75;
    margin-top:4px;
}

/* =========================================================
   SEARCH
========================================================= */

.controls{
    background:white;
    padding:15px;
    border-radius:13px;
    box-shadow:
        0 6px 20px rgba(16,24,40,.04);
    margin-bottom:15px;
}

.search-wrapper{
    position:relative;
}

.search-wrapper i{
    position:absolute;
    left:14px;
    top:50%;
    transform:translateY(-50%);
    color:#94a3b8;
}

.search-wrapper input{
    width:100%;
    padding:13px 15px 13px 42px;
    border:1px solid #e2e8f0;
    border-radius:10px;
    outline:none;
    font-size:14px;
    transition:.2s;
}

.search-wrapper input:focus{
    border-color:#39b54a;
    box-shadow:
        0 0 0 3px rgba(57,181,74,.1);
}

/* =========================================================
   SEARCH ACTION BUTTONS
========================================================= */

.controls-row{
    display:flex;
    align-items:center;
    gap:12px;
    width:100%;
}

.controls-row .search-wrapper{
    flex:1;
    min-width:0;
}

.page-actions{
    display:flex;
    gap:10px;
    flex-shrink:0;
}

.page-action-btn{
    border:none;
    padding:13px 16px;
    border-radius:10px;
    cursor:pointer;
    font-size:12px;
    font-weight:900;
    display:flex;
    align-items:center;
    justify-content:center;
    gap:8px;
    white-space:nowrap;
    transition:.25s;
}

.sort-dropdown{
    flex:1;
    min-width:150px;
    position:relative;
}

.sort-trigger{
    width:100%;
    border:1px solid #cfe8cf;
    background:#eaf6ea;
    color:#145214;
    padding:13px 16px;
    border-radius:10px;
    font-size:12px;
    font-weight:900;
    cursor:pointer;
    display:flex;
    align-items:center;
    justify-content:space-between;
    transition:.25s;
}

.sort-trigger:hover,
.sort-trigger:focus-visible{
    border-color:#39b54a;
    background-color:#dff1df;
    box-shadow:0 7px 16px rgba(20,82,20,.12);
    outline:none;
}

.sort-trigger:active{
    transform:scale(.97);
}

.sort-trigger[aria-expanded="true"]{
    border-radius:10px 10px 0 0;
    box-shadow:none;
}

.sort-options{
    position:absolute;
    z-index:20;
    top:calc(100% - 1px);
    left:0;
    right:0;
    padding:5px;
    background:#ffffff;
    border:1px solid #cfe8cf;
    border-top:0;
    border-radius:0 0 10px 10px;
    box-shadow:0 10px 24px rgba(16,24,40,.14);
}

.sort-options[hidden]{
    display:none;
}

.sort-option{
    width:100%;
    padding:10px 12px;
    border:0;
    border-radius:7px;
    background:transparent;
    color:#145214;
    text-align:left;
    font-size:12px;
    font-weight:800;
    cursor:pointer;
}

.sort-option:hover,
.sort-option:focus-visible{
    background:#eaf6ea;
    outline:none;
}

.page-action-btn:active{
    transform:scale(.97);
}

.student-list-btn{
    background:#eaf6ea;
    color:#145214;
    border:1px solid #cfe8cf;
}

.student-list-btn:hover,
.student-list-btn.active{
    background:#145214;
    color:white;
    transform:translateY(-2px);
    box-shadow:0 7px 16px rgba(20,82,20,.18);
}

.request-btn{
    background:#ffffff;
    color:#145214;
    border:1px solid #cfe8cf;
    box-shadow:0 5px 14px rgba(20,82,20,.08);
}

.request-btn:hover,
.request-btn.active{
    background:#145214;
    color:white;
    transform:translateY(-2px);
    box-shadow:0 8px 20px rgba(20,82,20,.22);
}

.request-count{
    min-width:21px;
    height:21px;
    padding:0 6px;
    border-radius:20px;
    background:#f97316;
    color:white;
    display:inline-flex;
    align-items:center;
    justify-content:center;
    font-size:10px;
    font-weight:900;
}

/* =========================================================
   REQUEST TABLE
========================================================= */

#requestSection{
    display:none;
}

.request-header{
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:15px;
    margin-bottom:15px;
}

.request-title{
    display:flex;
    align-items:center;
    gap:11px;
}

.request-title-icon{
    width:43px;
    height:43px;
    border-radius:11px;
    display:flex;
    align-items:center;
    justify-content:center;
    background:#fff4e5;
    color:#f97316;
    font-size:18px;
    flex-shrink:0;
}

.request-title h2{
    color:#145214;
    font-size:18px;
    margin-bottom:3px;
}

.request-title p{
    color:#64748b;
    font-size:12px;
}

.request-table-scroll{
    overflow-x:auto;
}

.request-table{
    width:100%;
    border-collapse:collapse;
    min-width:950px;
}

.request-table th{
    background:#145214;
    color:white;
    padding:13px 10px;
    font-size:12px;
    text-align:center;
}

.request-table td{
    padding:13px 10px;
    border-bottom:1px solid #edf1f5;
    text-align:center;
    font-size:13px;
}

.request-table tbody tr{
    transition:.25s;
}

.request-table tbody tr:hover{
    background:#f5faf5;
}

.request-company{
    color:#145214;
    display:inline-flex;
    align-items:center;
    gap:6px;
}

.request-status{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:5px;
    padding:6px 11px;
    border-radius:20px;
    font-size:11px;
    font-weight:800;
}

.request-status.pending{
    background:#ffedd5;
    color:#c2410c;
}

.request-actions{
    display:flex;
    justify-content:center;
    gap:7px;
}

.approve-btn,
.disapprove-btn{
    border:none;
    padding:8px 11px;
    border-radius:8px;
    cursor:pointer;
    font-size:11px;
    font-weight:800;
    display:inline-flex;
    align-items:center;
    gap:5px;
    transition:.2s;
}

.approve-btn{
    background:#dcfce7;
    color:#15803d;
}

.approve-btn:hover{
    background:#16a34a;
    color:white;
    transform:translateY(-2px);
}

.disapprove-btn{
    background:#fee2e2;
    color:#b91c1c;
}

.disapprove-btn:hover{
    background:#dc2626;
    color:white;
    transform:translateY(-2px);
}

.approve-btn:disabled,
.disapprove-btn:disabled{
    opacity:.55;
    cursor:not-allowed;
    transform:none;
}

/* =========================================================
   REQUEST TOAST
========================================================= */

.request-toast{
    position:fixed;
    right:25px;
    bottom:25px;
    z-index:5000;
    min-width:290px;
    max-width:430px;
    background:white;
    border-radius:12px;
    padding:14px 17px;
    display:flex;
    align-items:center;
    gap:11px;
    box-shadow:0 15px 40px rgba(0,0,0,.15);
    border-left:5px solid #145214;
    color:#145214;
    font-size:13px;
    font-weight:800;
    opacity:0;
    transform:translateY(20px);
    pointer-events:none;
    transition:opacity .25s ease,transform .25s ease;
}

.request-toast.show{
    opacity:1;
    transform:translateY(0);
}

.request-toast.error{
    border-left-color:#dc2626;
    color:#b91c1c;
}

.request-toast i{
    font-size:19px;
}

/* =========================================================
   TABLE
========================================================= */

.table-container{
    background:white;
    padding:15px;
    border-radius:15px;
    box-shadow:
        0 8px 25px rgba(16,24,40,.05);
    overflow:auto;
}

.table-header{
    display:flex;
    justify-content:space-between;
    align-items:center;
    margin-bottom:15px;
}

.table-header h2{
    font-size:18px;
    color:#145214;
}

.student-count{
    color:#64748b;
    font-size:13px;
}

table{
    width:100%;
    border-collapse:collapse;
    min-width:850px;
}

th{
    background:#145214;
    color:white;
    padding:13px 10px;
    font-size:13px;
    text-align:center;
}

td{
    padding:12px 10px;
    border-bottom:1px solid #edf1f5;
    text-align:center;
    font-size:13px;
}

tbody tr{
    transition:.2s;
}

tbody tr:hover{
    background:#f5faf5;
}

.student-name{
    font-weight:800;
    color:#145214;
}

.student-id{
    font-weight:700;
    color:#475569;
}

/* =========================================================
   STATUS
========================================================= */

.status{
    display:inline-flex;
    align-items:center;
    gap:5px;
    padding:6px 11px;
    border-radius:20px;
    font-size:11px;
    font-weight:800;
}

.status.approved{
    background:#dcfce7;
    color:#15803d;
}

.status.pending{
    background:#ffedd5;
    color:#c2410c;
}

.status.rejected{
    background:#fee2e2;
    color:#b91c1c;
}

.doc-status{
    display:inline-flex;
    align-items:center;
    gap:5px;
    padding:6px 10px;
    border-radius:20px;
    font-size:11px;
    font-weight:800;
}

.doc-status.complete{
    background:#dcfce7;
    color:#15803d;
}

.doc-status.incomplete{
    background:#fee2e2;
    color:#b91c1c;
}

/* =========================================================
   VIEW BUTTON
========================================================= */

.view-btn{
    border:none;
    background:#145214;
    color:white;
    padding:9px 13px;
    border-radius:8px;
    cursor:pointer;
    font-weight:800;
    font-size:12px;
    transition:.2s;
}

.view-btn:hover{
    background:#1f7a1f;
    transform:translateY(-2px);
}

.view-btn i{
    margin-right:5px;
}

/* =========================================================
   EMPTY STATE
========================================================= */

.empty-state{
    text-align:center;
    padding:50px 20px;
    color:#64748b;
}

.empty-state i{
    font-size:45px;
    color:#a7cfa7;
    margin-bottom:12px;
}

.empty-state h3{
    color:#475569;
    margin-bottom:5px;
}

/* =========================================================
   MODAL
========================================================= */

.modal{
    position:fixed;
    inset:0;
    background:rgba(15,23,42,.65);
    display:none;
    align-items:center;
    justify-content:center;
    padding:20px;
    z-index:2000;
    backdrop-filter:blur(4px);
}

.modal.show{
    display:flex;
}

.modal-content{
    width:min(1050px,100%);
    max-height:92vh;
    overflow-y:auto;
    overscroll-behavior:contain;
    scroll-behavior:smooth;
    scrollbar-gutter:stable;
    scrollbar-width:thin;
    scrollbar-color:#1f7a1f #e8f1e8;
    background:white;
    border-radius:18px;
    box-shadow:
        0 30px 70px rgba(0,0,0,.25);
    animation:
        modalIn .25s ease;
}

.modal-content::-webkit-scrollbar{
    width:12px;
}

.modal-content::-webkit-scrollbar-track{
    margin:10px 0;
    border-radius:999px;
    background:#e8f1e8;
}

.modal-content::-webkit-scrollbar-thumb{
    min-height:44px;
    border:3px solid #e8f1e8;
    border-radius:999px;
    background:linear-gradient(180deg,#39a84a,#145214);
    transition:background .2s ease,border-color .2s ease;
}

.modal-content::-webkit-scrollbar-thumb:hover{
    border-color:#d8ead8;
    background:linear-gradient(180deg,#4bc65c,#1f7a1f);
}

.modal-content::-webkit-scrollbar-thumb:active{
    background:#104510;
}

.modal-content:focus-visible{
    outline:3px solid rgba(57,181,74,.65);
    outline-offset:3px;
}

@keyframes modalIn{
    from{
        opacity:0;
        transform:translateY(20px) scale(.98);
    }
    to{
        opacity:1;
        transform:none;
    }
}

.modal-header{
    position:sticky;
    top:0;
    z-index:2;
    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );
    color:white;
    padding:20px 22px;
    display:flex;
    justify-content:space-between;
    align-items:center;
}

.modal-header h2{
    font-size:20px;
}

.modal-close{
    width:38px;
    height:38px;
    border:none;
    border-radius:50%;
    background:rgba(255,255,255,.15);
    color:white;
    cursor:pointer;
    font-size:18px;
}

.modal-close:hover{
    background:rgba(255,255,255,.25);
}

.modal-body{
    padding:22px;
}

/* =========================================================
   PROFILE HEADER
========================================================= */

.profile-summary{
    background:#f4faf4;
    border:1px solid #dceedd;
    border-radius:14px;
    padding:18px;
    display:flex;
    align-items:center;
    gap:16px;
    margin-bottom:20px;
}

.profile-icon{
    width:65px;
    height:65px;
    border-radius:50%;
    background:
        linear-gradient(
            135deg,
            #145214,
            #39b54a
        );
    color:white;
    display:flex;
    justify-content:center;
    align-items:center;
    font-size:27px;
}

.profile-summary h3{
    color:#145214;
    font-size:20px;
    margin-bottom:5px;
}

.profile-summary p{
    color:#64748b;
    font-size:13px;
}

/* =========================================================
   INFO SECTIONS
========================================================= */

.info-section{
    margin-bottom:20px;
}

.info-title{
    display:flex;
    align-items:center;
    gap:8px;
    color:#145214;
    font-size:16px;
    font-weight:900;
    padding-bottom:10px;
    border-bottom:2px solid #e8f2e8;
    margin-bottom:12px;
}

.info-grid{
    display:grid;
    grid-template-columns:
        repeat(2, minmax(200px,1fr));
    gap:10px;
}

.info-item{
    background:#f8fafc;
    padding:12px;
    border-radius:9px;
}

.info-item label{
    display:block;
    color:#64748b;
    font-size:11px;
    font-weight:700;
    margin-bottom:4px;
    text-transform:uppercase;
}

.info-item span{
    color:#0f172a;
    font-size:13px;
    font-weight:700;
    word-break:break-word;
}

/* =========================================================
   DOCUMENTS
========================================================= */

.documents-grid{
    display:grid;
    grid-template-columns:
        repeat(2, minmax(200px,1fr));
    gap:12px;
}

.document-card{
    border:1px solid #e2e8f0;
    border-radius:12px;
    padding:14px;
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:10px;
    transition:.2s;
}

.document-card:hover{
    border-color:#39b54a;
    background:#f7fcf7;
}

.document-info{
    display:flex;
    align-items:center;
    gap:10px;
}

.document-icon{
    width:38px;
    height:38px;
    border-radius:9px;
    background:#eaf6ea;
    color:#145214;
    display:flex;
    align-items:center;
    justify-content:center;
}

.document-info strong{
    display:block;
    font-size:13px;
}

.document-info small{
    color:#64748b;
    font-size:10px;
}

.document-view{
    text-decoration:none;
    background:#145214;
    color:white;
    padding:7px 10px;
    border-radius:7px;
    font-size:11px;
    font-weight:800;
}

.document-view:hover{
    background:#1f7a1f;
}

.document-missing{
    color:#ef4444;
    font-size:11px;
    font-weight:800;
}

/* =========================================================
   APPROVAL NOTICE
========================================================= */

.approval-box{
    border-radius:13px;
    padding:16px;
    margin-top:10px;
    display:flex;
    align-items:center;
    gap:13px;
}

.approval-box.approved{
    background:#ecfdf5;
    border:1px solid #a7f3d0;
    color:#047857;
}

.approval-box.pending{
    background:#fff7ed;
    border:1px solid #fed7aa;
    color:#c2410c;
}

.approval-box.rejected{
    background:#fef2f2;
    border:1px solid #fecaca;
    color:#b91c1c;
}

.approval-box i{
    font-size:25px;
}

.approval-box strong{
    display:block;
    margin-bottom:3px;
}

.approval-box span{
    font-size:12px;
}

.document-review-actions{
    display:flex;
    flex-wrap:wrap;
    gap:10px;
    margin-top:14px;
}

.document-review-button{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:8px;
    min-height:42px;
    padding:10px 15px;
    border:0;
    border-radius:11px;
    color:#fff;
    font-size:13px;
    font-weight:800;
    cursor:pointer;
    box-shadow:0 5px 13px rgba(0,0,0,.12);
    transition:transform .2s ease, box-shadow .2s ease, opacity .2s ease;
}

.document-review-button:hover:not(:disabled){
    transform:translateY(-2px);
    box-shadow:0 8px 18px rgba(0,0,0,.17);
}

.document-review-button:disabled{
    opacity:.65;
    cursor:wait;
}

.document-review-button.approve{
    background:linear-gradient(135deg,#1f7a1f,#145214);
}

.document-review-button.reject{
    background:linear-gradient(135deg,#c2410c,#9f1239);
}

.document-review-overlay{
    position:fixed;
    inset:0;
    z-index:3000;
    display:grid;
    place-items:center;
    padding:20px;
    background:rgba(15,23,42,.68);
    backdrop-filter:blur(5px);
}

.document-review-overlay[hidden]{
    display:none;
}

.document-review-dialog{
    width:min(520px,100%);
    padding:24px;
    border:1px solid #fee2e2;
    border-radius:18px;
    background:#fff;
    box-shadow:0 28px 80px rgba(15,23,42,.3);
    animation:modalIn .2s ease;
}

.document-review-dialog-header{
    display:flex;
    align-items:flex-start;
    gap:14px;
    margin-bottom:18px;
}

.document-review-dialog-icon{
    flex:0 0 44px;
    width:44px;
    height:44px;
    display:grid;
    place-items:center;
    border-radius:13px;
    background:#fff1f2;
    color:#be123c;
    font-size:19px;
}

.document-review-dialog h3{
    margin:1px 0 5px;
    color:#0f172a;
    font-size:19px;
}

.document-review-dialog p{
    color:#64748b;
    font-size:13px;
    line-height:1.55;
}

.document-review-dialog label{
    display:block;
    margin-bottom:7px;
    color:#334155;
    font-size:13px;
    font-weight:800;
}

.document-review-dialog textarea{
    width:100%;
    min-height:124px;
    resize:vertical;
    padding:12px 13px;
    border:1px solid #cbd5e1;
    border-radius:11px;
    color:#0f172a;
    font:inherit;
    font-size:14px;
    line-height:1.5;
    transition:border-color .2s ease,box-shadow .2s ease;
}

.document-review-dialog textarea:focus{
    border-color:#e11d48;
    outline:0;
    box-shadow:0 0 0 3px rgba(225,29,72,.14);
}

.document-review-dialog textarea:disabled{
    background:#f8fafc;
    cursor:wait;
}

.document-review-note-meta{
    display:flex;
    justify-content:space-between;
    gap:12px;
    margin-top:6px;
    color:#64748b;
    font-size:11px;
}

.document-review-overlay-error{
    min-height:18px;
    margin-top:7px;
    color:#b91c1c;
    font-size:12px;
}

.document-review-dialog-actions{
    display:flex;
    justify-content:flex-end;
    gap:10px;
    margin-top:20px;
}

.document-review-dialog-actions button{
    min-height:42px;
    padding:10px 15px;
    border:0;
    border-radius:10px;
    font-size:13px;
    font-weight:800;
    cursor:pointer;
    transition:transform .2s ease,opacity .2s ease;
}

.document-review-dialog-actions button:hover:not(:disabled){
    transform:translateY(-1px);
}

.document-review-dialog-actions button:disabled{
    cursor:wait;
    opacity:.65;
}

.document-review-cancel{
    background:#f1f5f9;
    color:#334155;
}

.document-review-confirm{
    display:inline-flex;
    align-items:center;
    gap:8px;
    background:linear-gradient(135deg,#c2410c,#9f1239);
    color:#fff;
}

.ojt-request-confirm-overlay{
    position:fixed;
    inset:0;
    z-index:3100;
    display:grid;
    place-items:center;
    padding:20px;
    background:rgba(15,23,42,.68);
    backdrop-filter:blur(5px);
}

.ojt-request-confirm-overlay[hidden]{
    display:none;
}

.ojt-request-confirm-dialog{
    width:min(460px,100%);
    padding:24px;
    border:1px solid #dceedd;
    border-radius:18px;
    background:#fff;
    box-shadow:0 28px 80px rgba(15,23,42,.3);
    animation:modalIn .2s ease;
}

.ojt-request-confirm-dialog h3{
    margin:0 0 9px;
    color:#145214;
    font-size:19px;
}

.ojt-request-confirm-dialog p{
    color:#526352;
    font-size:14px;
    line-height:1.55;
}

.ojt-request-confirm-actions{
    display:flex;
    justify-content:flex-end;
    gap:10px;
    margin-top:22px;
}

.ojt-request-confirm-actions button{
    min-height:42px;
    padding:10px 16px;
    border:0;
    border-radius:10px;
    font-size:13px;
    font-weight:800;
    cursor:pointer;
    transition:transform .2s ease,opacity .2s ease;
}

.ojt-request-confirm-actions button:hover:not(:disabled){
    transform:translateY(-1px);
}

.ojt-request-confirm-actions button:disabled{
    cursor:wait;
    opacity:.65;
}

.ojt-request-cancel{
    background:#f1f5f9;
    color:#334155;
}

.ojt-request-confirm-approve{
    background:linear-gradient(135deg,#1f7a1f,#145214);
    color:#fff;
}

/* =========================================================
   RESPONSIVE
========================================================= */

@media(max-width:1100px){

    .department-buttons{
        grid-template-columns:repeat(8, minmax(90px,1fr));
        gap:10px;
    }

}

@media(max-width:850px){

    .sidebar{
        width:220px;
    }

    .main{
        margin-left:220px;
        width:calc(100% - 220px);
    }

    .summary-cards{
        grid-template-columns:1fr;
    }

}

@media(max-width:650px){

    .sidebar{
        position:relative;
        width:100%;
        height:auto;
    }

    .main{
        margin-left:0;
        width:100%;
        padding:15px;
    }

    body{
        display:block;
    }

    .department-buttons{
        grid-template-columns:repeat(8, minmax(90px,1fr));
        gap:8px;
    }

    .header{
        flex-direction:column;
        align-items:flex-start;
        gap:10px;
    }

    .info-grid,
    .documents-grid{
        grid-template-columns:1fr;
    }

    .modal-body{
        padding:15px;
    }

}


/* =========================================================
   REQUEST RESPONSIVE
========================================================= */

@media(max-width:900px){
    .controls-row{
        flex-direction:column;
        align-items:stretch;
    }

    .page-actions{
        width:100%;
    }

    .page-action-btn{
        flex:1;
    }
}

@media(max-width:600px){
    .request-header{
        align-items:flex-start;
        flex-direction:column;
    }

    .page-actions{
        flex-direction:column;
    }

    .page-action-btn{
        width:100%;
    }

    .sort-dropdown{
        width:100%;
    }

    .request-toast{
        left:15px;
        right:15px;
        bottom:15px;
        min-width:auto;
    }
}
</style>

</head>

<body>

<?php include __DIR__ . '/admin_sidebar.php'; ?>

<!-- =======================================================
     MAIN
======================================================== -->

<div class="main">

    <!-- HEADER -->

    <div class="header">

        <div>

            <h1>
                <i class="fa-solid fa-building-columns"></i>
                Department Management
            </h1>

            <p>
                View students, OJT information, uploaded
                documents, and approval status by department.
            </p>

        </div>

    </div>


    <!-- ===================================================
         SUMMARY CARDS
    ==================================================== -->

    <div class="summary-cards">

        <div class="summary-card pending">

            <div class="summary-icon">
                <i class="fa-solid fa-clock"></i>
            </div>

            <h3>Pending OJT</h3>

            <div class="number">
                <?= $pendingStudents ?>
            </div>

        </div>


        <div class="summary-card approved">

            <div class="summary-icon">
                <i class="fa-solid fa-circle-check"></i>
            </div>

            <h3>Completed / Approved</h3>

            <div class="number">
                <?= $approvedStudents ?>
            </div>

        </div>


        <div class="summary-card rejected">

            <div class="summary-icon">
                <i class="fa-solid fa-circle-xmark"></i>
            </div>

            <h3>Rejected</h3>

            <div class="number">
                <?= $rejectedStudents ?>
            </div>

        </div>

    </div>


    <!-- ===================================================
         DEPARTMENTS
    ==================================================== -->

    <div class="section-title">

        <i class="fa-solid fa-graduation-cap"></i>

        Select Department

    </div>

    <div class="department-buttons">

        <button
            type="button"
            class="department-btn <?= $selectedDepartment === "" ? 'active' : '' ?>"
            aria-pressed="<?= $selectedDepartment === "" ? 'true' : 'false' ?>"
            onclick="window.location.href='admin_department.php<?= $selectedScopeQuery !== '' ? '?' . e($selectedScopeQuery) : '' ?>'"
        >
            <i class="fa-solid fa-layer-group"></i>
            VIEW ALL DEPARTMENTS
            <span class="department-count">
                <?= number_format($allDepartmentStudentCount) ?>
                Students
            </span>
        </button>

        <?php foreach ($allowedDepartments as $department): ?>

            <button
                type="button"
                class="department-btn
                <?= $selectedDepartment === $department
                    ? 'active'
                    : ''
                ?>"
                aria-pressed="<?= $selectedDepartment === $department ? 'true' : 'false' ?>"
                onclick="
                    window.location.href =
                    'admin_department.php?department=<?= e($department) ?><?= $selectedScopeQuery !== '' ? '&amp;' . e($selectedScopeQuery) : '' ?>'
                "
            >

                <i class="fa-solid fa-building"></i>

                <?= e($department) ?>

                <span class="department-count">
                    <?= $departmentCounts[$department] ?>
                    Students
                </span>

            </button>

        <?php endforeach; ?>

    </div>

    <!-- ===================================================
         SEARCH + PAGE ACTIONS
    ==================================================== -->

    <div class="controls">

        <div class="controls-row">

            <div class="search-wrapper">
                <i class="fa-solid fa-magnifying-glass"></i>
                <input
                    type="text"
                    id="studentSearch"
                    placeholder="Search student ID, name, program, or OJT company..."
                    autocomplete="off"
                >
            </div>

            <div class="page-actions">

                <div class="sort-dropdown">
                    <button
                        type="button"
                        id="sortButton"
                        class="sort-trigger"
                        aria-haspopup="true"
                        aria-expanded="false"
                        aria-controls="studentSortOptions"
                    >
                        Sort
                        <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                    </button>
                    <div
                        id="studentSortOptions"
                        class="sort-options"
                        role="group"
                        aria-label="Sort students"
                        hidden
                    >
                        <button
                            type="button"
                            class="sort-option"
                            data-sort-mode="newest"
                        >From Newest User</button>
                        <button
                            type="button"
                            class="sort-option"
                            data-sort-mode="az"
                        >A-Z</button>
                    </div>
                </div>

                <button
                    type="button"
                    class="page-action-btn student-list-btn active"
                    id="studentListBtn"
                    onclick="showStudentList()"
                >
                    <i class="fa-solid fa-users"></i>
                    Student List
                </button>

                <button
                    type="button"
                    class="page-action-btn request-btn"
                    id="requestBtn"
                    onclick="showRequests()"
                >
                    <i class="fa-solid fa-building-circle-check"></i>
                    OJT Requests
                    <span class="request-count" id="requestCount">
                        <?= $requestCount ?>
                    </span>
                </button>

            </div>

        </div>

    </div>


    <!-- ===================================================
         STUDENT LIST SECTION
    ==================================================== -->

    <div id="studentListSection">

        <div class="table-container">

        <div class="table-header">

            <h2>

                <i class="fa-solid fa-users"></i>

                <?php if ($selectedSection !== ''): ?>

                    <?= e($selectedProgram) ?> / <?= e($selectedMajor === '__missing__' ? 'Major not recorded' : $selectedMajor) ?> / <?= e($selectedSection === '__missing__' ? 'Section not recorded' : $selectedSection) ?> Students

                <?php elseif ($selectedMajor !== ''): ?>

                    <?= e($selectedProgram) ?> / <?= e($selectedMajor === '__missing__' ? 'Major not recorded' : $selectedMajor) ?> Students

                <?php elseif ($selectedProgram !== ""): ?>

                    <?= e($selectedProgram) ?> Students

                <?php elseif ($selectedDepartment !== ""): ?>

                    <?= e($selectedDepartment) ?> Students

                <?php else: ?>

                    All Students

                <?php endif; ?>

            </h2>

        </div>


        <?php if (count($students) > 0): ?>

        <table id="studentTable">

            <thead>

                <tr>

                    <th>Student ID</th>

                    <th>Student Name</th>

                    <th>Program</th>

                    <th>OJT Company</th>

                    <th>Documents</th>

                    <th>Approval Status</th>

                    <th>Information</th>

                </tr>

            </thead>

            <tbody>

            <?php foreach ($students as $index => $student): ?>

                <tr
                    class="student-row"
                    data-newest-order="<?= (int)$index ?>"
                    data-search="
                        <?= e(
                            strtolower(
                                $student["id"] .
                                " " .
                                $student["name"] .
                                " " .
                                $student["program"] .
                                " " .
                                $student["company"]
                            )
                        ) ?>
                    "
                >

                    <td>

                        <span class="student-id">
                            <?= e($student["id"]) ?>
                        </span>

                    </td>


                    <td>

                        <span class="student-name">
                            <?= e($student["name"]) ?>
                        </span>

                    </td>


                    <td>

                        <?= e(
                            $student["program"]
                            ?: "N/A"
                        ) ?>

                    </td>


                    <td>

                        <?php if ($student["company"]): ?>

                            <strong>
                                <?= e($student["company"]) ?>
                            </strong>

                        <?php else: ?>

                            <span
                                style="
                                    color:#94a3b8;
                                "
                            >
                                No Company
                            </span>

                        <?php endif; ?>

                    </td>


                    <td id="documentsStatus-<?= (int)$index ?>">

                        <?php if (
                            $student["documents_complete"]
                        ): ?>

                            <span
                                class="doc-status complete"
                            >
                                <i
                                    class="fa-solid fa-check"
                                ></i>
                                Complete
                            </span>

                        <?php else: ?>

                            <span
                                class="doc-status incomplete"
                            >
                                <i
                                    class="fa-solid fa-xmark"
                                ></i>
                                Incomplete
                            </span>

                        <?php endif; ?>

                    </td>


                    <td>

                        <?php if (
                            $student["status"] ===
                            "Deployed"
                        ): ?>

                            <span
                                class="status approved"
                            >
                                <i
                                    class="fa-solid fa-check"
                                ></i>
                                Approved
                            </span>

                        <?php elseif (
                            $student["status"] ===
                            "Rejected"
                        ): ?>

                            <span
                                class="status rejected"
                            >
                                <i
                                    class="fa-solid fa-xmark"
                                ></i>
                                Rejected
                            </span>

                        <?php else: ?>

                            <span
                                class="status pending"
                            >
                                <i
                                    class="fa-solid fa-clock"
                                ></i>
                                Pending
                            </span>

                        <?php endif; ?>

                    </td>


                    <td>

                        <button
                            class="view-btn"
                            onclick="openStudent(<?= $index ?>)"
                        >

                            <i
                                class="fa-solid fa-eye"
                            ></i>

                            View

                        </button>

                    </td>

                </tr>

            <?php endforeach; ?>

            </tbody>

        </table>

        <div
            id="noSearchResults"
            class="empty-state"
            style="display:none;"
        >

            <i
                class="fa-solid fa-magnifying-glass"
            ></i>

            <h3>No Student Found</h3>

            <p>
                No student matches your search.
            </p>

        </div>

        <?php else: ?>

            <div class="empty-state">

                <i
                    class="fa-solid fa-user-slash"
                ></i>

                <h3>No Students Found</h3>

                <p>
                    There are currently no students
                    in this department.
                </p>

            </div>

        <?php endif; ?>

        </div>

    </div>


    <!-- ===================================================
         OJT REQUEST SECTION
    ==================================================== -->

    <div id="requestSection">

        <div class="table-container">

            <div class="request-header">

                <div class="request-title">
                    <div class="request-title-icon">
                        <i class="fa-solid fa-building-circle-check"></i>
                    </div>

                    <div>
                        <h2>OJT Company Requests</h2>
                        <p>Review students' selected OJT companies before deployment.</p>
                    </div>
                </div>

                <span class="request-status pending" id="requestSummary">
                    <i class="fa-solid fa-clock"></i>
                    <?= $requestCount ?> Pending
                </span>

            </div>

            <div class="request-table-scroll">

                <table class="request-table">

                    <thead>
                        <tr>
                            <th>Student ID</th>
                            <th>Student Name</th>
                            <th>Department</th>
                            <th>Program</th>
                            <th>Chosen OJT Company</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody id="requestTableBody">

                    <?php if ($requestCount > 0): ?>

                        <?php foreach ($requestStudents as $request): ?>

                            <tr
                                class="request-row"
                                data-search="<?= e(strtolower(
                                    $request['id'] . ' ' .
                                    $request['name'] . ' ' .
                                    $request['department'] . ' ' .
                                    $request['program'] . ' ' .
                                    $request['company']
                                )) ?>"
                            >

                                <td>
                                    <span class="student-id">
                                        <?= e($request['id']) ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="student-name">
                                        <?= e($request['name']) ?>
                                    </span>
                                </td>

                                <td><?= e($request['department']) ?></td>
                                <td><?= e($request['program']) ?></td>

                                <td>
                                    <strong class="request-company">
                                        <i class="fa-solid fa-building"></i>
                                        <?= e($request['company']) ?>
                                    </strong>
                                </td>

                                <td>
                                    <span class="request-status pending">
                                        <i class="fa-solid fa-clock"></i>
                                        Pending
                                    </span>
                                </td>

                                <td>
                                    <div class="request-actions">

                                        <button
                                            type="button"
                                            class="approve-btn"
                                            onclick="updateOJTRequest('<?= e($request['id']) ?>', 'approve', this)"
                                        >
                                            <i class="fa-solid fa-check"></i>
                                            Approve
                                        </button>

                                        <button
                                            type="button"
                                            class="disapprove-btn"
                                            onclick="updateOJTRequest('<?= e($request['id']) ?>', 'reject', this)"
                                        >
                                            <i class="fa-solid fa-xmark"></i>
                                            Disapprove
                                        </button>

                                    </div>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr id="noRequestsRow">
                            <td colspan="7">
                                <div class="empty-state">
                                    <i class="fa-solid fa-inbox"></i>
                                    <h3>No OJT Requests</h3>
                                    <p>There are currently no pending OJT company requests.</p>
                                </div>
                            </td>
                        </tr>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </div>

    </div>

</div>


<!-- =======================================================
     STUDENT INFORMATION MODAL
======================================================== -->

<div
    class="modal"
    id="studentModal"
    onclick="closeModalOutside(event)"
>

    <div
        class="modal-content"
        tabindex="0"
        role="dialog"
        aria-modal="true"
        aria-labelledby="studentModalTitle"
        onclick="event.stopPropagation()"
    >

        <div class="modal-header">

            <h2 id="studentModalTitle">

                <i
                    class="fa-solid fa-user-graduate"
                ></i>

                Student Information

            </h2>

            <button
                class="modal-close"
                onclick="closeStudent()"
            >

                <i class="fa-solid fa-xmark"></i>

            </button>

        </div>


        <div
            class="modal-body"
            id="studentModalBody"
        ></div>

    </div>

</div>

<div
    class="document-review-overlay"
    id="documentReviewOverlay"
    hidden
    aria-hidden="true"
>
    <section
        class="document-review-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="documentReviewDialogTitle"
        aria-describedby="documentReviewDialogDescription"
    >
        <div class="document-review-dialog-header">
            <div class="document-review-dialog-icon" aria-hidden="true">
                <i class="fa-solid fa-rotate"></i>
            </div>
            <div>
                <h3 id="documentReviewDialogTitle">Request document re-upload</h3>
                <p id="documentReviewDialogDescription">
                    The current submissions will be returned to the student. Add clear instructions explaining what needs to be corrected.
                </p>
            </div>
        </div>

        <form id="documentReviewForm">
            <label for="documentReviewNote">Instructions for the student</label>
            <textarea
                id="documentReviewNote"
                name="review_note"
                maxlength="1000"
                placeholder="For example: Please upload a clearer copy of your signed endorsement form."
            ></textarea>
            <div class="document-review-note-meta">
                <span>Instructions are optional; a default message will be shown if left blank.</span>
                <span><span id="documentReviewNoteCount">0</span>/1000</span>
            </div>
            <div
                class="document-review-overlay-error"
                id="documentReviewOverlayError"
                role="alert"
                aria-live="polite"
            ></div>
            <div class="document-review-dialog-actions">
                <button type="button" class="document-review-cancel" id="cancelDocumentReview">
                    Cancel
                </button>
                <button type="submit" class="document-review-confirm" id="confirmDocumentReview">
                    <i class="fa-solid fa-rotate"></i>
                    Reject &amp; Request Re-upload
                </button>
            </div>
        </form>
    </section>
</div>

<div
    class="ojt-request-confirm-overlay"
    id="ojtRequestConfirmOverlay"
    hidden
    aria-hidden="true"
>
    <section
        class="ojt-request-confirm-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="ojtRequestConfirmTitle"
        aria-describedby="ojtRequestConfirmDescription"
    >
        <h3 id="ojtRequestConfirmTitle">Confirm OJT company request</h3>
        <p id="ojtRequestConfirmDescription">
            Are you sure you want to approve this student's OJT company request?
        </p>
        <div
            class="document-review-overlay-error"
            id="ojtRequestConfirmError"
            role="alert"
            aria-live="polite"
        ></div>
        <div class="ojt-request-confirm-actions">
            <button type="button" class="ojt-request-cancel" id="cancelOJTRequestApproval">
                Cancel
            </button>
            <button type="button" class="ojt-request-confirm-approve" id="confirmOJTRequestApproval">
                <i class="fa-solid fa-check" aria-hidden="true"></i>
                Approve Request
            </button>
        </div>
    </section>
</div>


<script>

/* =========================================================
   STUDENT DATA
========================================================= */

const students =
    <?= $studentsJson ?: "[]" ?>;

let pendingDocumentReviewButton = null;

const documentReviewOverlay = document.getElementById('documentReviewOverlay');
const documentReviewForm = document.getElementById('documentReviewForm');
const documentReviewNote = document.getElementById('documentReviewNote');
const documentReviewNoteCount = document.getElementById('documentReviewNoteCount');
const documentReviewOverlayError = document.getElementById('documentReviewOverlayError');
const confirmDocumentReview = document.getElementById('confirmDocumentReview');
const cancelDocumentReview = document.getElementById('cancelDocumentReview');
const ojtRequestConfirmOverlay = document.getElementById('ojtRequestConfirmOverlay');
const ojtRequestConfirmError = document.getElementById('ojtRequestConfirmError');
const confirmOJTRequestApproval = document.getElementById('confirmOJTRequestApproval');
const cancelOJTRequestApproval = document.getElementById('cancelOJTRequestApproval');
let pendingOJTApproval = null;

function closeDocumentReviewOverlay() {
    if (!documentReviewOverlay || !documentReviewForm) return;

    documentReviewOverlay.hidden = true;
    documentReviewOverlay.setAttribute('aria-hidden', 'true');
    documentReviewForm.reset();
    documentReviewNoteCount.textContent = '0';
    documentReviewOverlayError.textContent = '';
    pendingDocumentReviewButton?.focus();
    pendingDocumentReviewButton = null;
}

function closeOJTRequestConfirmOverlay(force = false) {
    if (
        !ojtRequestConfirmOverlay ||
        (!force && confirmOJTRequestApproval.disabled)
    ) return;

    ojtRequestConfirmOverlay.hidden = true;
    ojtRequestConfirmOverlay.setAttribute('aria-hidden', 'true');
    ojtRequestConfirmError.textContent = '';
    const trigger = pendingOJTApproval?.button;
    pendingOJTApproval = null;
    trigger?.focus();
}

function openOJTRequestConfirmOverlay(studentId, button) {
    if (!ojtRequestConfirmOverlay || !studentId || !button) return;

    pendingOJTApproval = { studentId, button };
    ojtRequestConfirmError.textContent = '';
    ojtRequestConfirmOverlay.hidden = false;
    ojtRequestConfirmOverlay.setAttribute('aria-hidden', 'false');
    confirmOJTRequestApproval.focus();
}

function openDocumentReviewOverlay(button) {
    if (!documentReviewOverlay || !documentReviewNote) return;

    pendingDocumentReviewButton = button;
    documentReviewOverlay.hidden = false;
    documentReviewOverlay.setAttribute('aria-hidden', 'false');
    documentReviewOverlayError.textContent = '';
    documentReviewNote.value = '';
    documentReviewNoteCount.textContent = '0';
    documentReviewNote.focus();
}

async function reviewStudentDocuments(action, button) {
    if (!activeReviewStudentId || !button) return;

    if (action === 'reject') {
        openDocumentReviewOverlay(button);
        return;
    }

    await submitStudentDocumentReview(action, '', button);
}

async function submitStudentDocumentReview(action, reviewNote, button) {
    if (!activeReviewStudentId || !button) return;

    const buttons = document.querySelectorAll('.document-review-button');
    buttons.forEach(item => item.disabled = true);
    const originalText = button.innerHTML;
    button.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving review...';
    if (action === 'reject') {
        confirmDocumentReview.disabled = true;
        cancelDocumentReview.disabled = true;
        documentReviewNote.disabled = true;
        documentReviewOverlayError.textContent = '';
        confirmDocumentReview.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving request...';
    }

    try {
        const formData = new FormData();
        formData.append('document_review_action', action);
        formData.append('student_id', activeReviewStudentId);
        formData.append('student_record_id', activeReviewStudentRecordId);
        formData.append('review_note', reviewNote);

        const response = await fetch(window.location.href, {
            method: 'POST',
            body: formData,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const result = await response.json();
        if (!response.ok || !result.success) {
            throw new Error(result.message || 'Unable to save the document review.');
        }

        const student = students.find(item => item.id === activeReviewStudentId);
        if (student) {
            student.documents_approval_status = result.status;
            student.documents_review_note = reviewNote;
            student.documents_complete = result.status === 'approved';
            if (result.status === 'rejected') {
                student.custom_documents = [];
            }
        }

        const reviewStatus = document.getElementById('documentReviewStatus');
        if (reviewStatus) {
            reviewStatus.className = `approval-box ${result.status === 'approved' ? 'approved' : 'rejected'}`;
            reviewStatus.innerHTML = result.status === 'approved'
                ? '<i class="fa-solid fa-circle-check"></i><div><strong>Documents Approved</strong><span>The student can now access OJT deployment and choose a company.</span></div>'
                : `<i class="fa-solid fa-circle-xmark"></i><div><strong>Documents Rejected</strong><span>${escapeHTML(reviewNote || 'The student must upload the required documents again.')}</span></div>`;
        }
        document.querySelector('.document-review-actions')?.remove();

        if (action === 'reject') {
            closeDocumentReviewOverlay();
        }

        const studentIndex = students.findIndex(item => item.id === activeReviewStudentId);
        if (studentIndex >= 0) {
            await openStudent(studentIndex);
        }
        showRequestToast(result.message, 'success');
    } catch (error) {
        console.error('[OJTRACK admin_department] Document review failed:', error);
        buttons.forEach(item => item.disabled = false);
        button.innerHTML = originalText;
        if (action === 'reject') {
            confirmDocumentReview.disabled = false;
            cancelDocumentReview.disabled = false;
            documentReviewNote.disabled = false;
            confirmDocumentReview.innerHTML = '<i class="fa-solid fa-rotate"></i> Reject &amp; Request Re-upload';
            documentReviewOverlayError.textContent = error.message || 'Unable to save the document review. Please try again.';
        }
        showRequestToast(error.message || 'Unable to save the document review.', 'error');
    }
}

documentReviewNote?.addEventListener('input', () => {
    documentReviewNoteCount.textContent = String(documentReviewNote.value.length);
});

documentReviewForm?.addEventListener('submit', event => {
    event.preventDefault();
    if (!pendingDocumentReviewButton) {
        documentReviewOverlayError.textContent = 'The student review session has expired. Close this window and reopen the student record.';
        return;
    }

    submitStudentDocumentReview(
        'reject',
        documentReviewNote.value.trim(),
        pendingDocumentReviewButton
    );
});

cancelDocumentReview?.addEventListener('click', closeDocumentReviewOverlay);

documentReviewOverlay?.addEventListener('click', event => {
    if (event.target === documentReviewOverlay && !confirmDocumentReview.disabled) {
        closeDocumentReviewOverlay();
    }
});

document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && ojtRequestConfirmOverlay && !ojtRequestConfirmOverlay.hidden) {
        event.stopImmediatePropagation();
        closeOJTRequestConfirmOverlay();
        return;
    }

    if (event.key === 'Escape' && documentReviewOverlay && !documentReviewOverlay.hidden) {
        event.stopPropagation();
        if (!confirmDocumentReview.disabled) {
            closeDocumentReviewOverlay();
        }
    }
});

cancelOJTRequestApproval?.addEventListener('click', closeOJTRequestConfirmOverlay);
ojtRequestConfirmOverlay?.addEventListener('click', event => {
    if (event.target === ojtRequestConfirmOverlay) {
        closeOJTRequestConfirmOverlay();
    }
});
confirmOJTRequestApproval?.addEventListener('click', () => {
    if (!pendingOJTApproval) return;
    const { studentId, button } = pendingOJTApproval;
    processOJTRequest(studentId, 'approve', button);
});


/* =========================================================
   SEARCH
========================================================= */

const searchInput =
    document.getElementById("studentSearch");

const rows =
    document.querySelectorAll(".student-row");

const noSearchResults =
    document.getElementById("noSearchResults");

if (searchInput) {

    searchInput.addEventListener(
        "input",
        function(){

            const search =
                this.value
                    .toLowerCase()
                    .trim();

            let visible = 0;

            rows.forEach(function(row){

                const text =
                    row.dataset.search
                    || "";

                if (
                    text.includes(search)
                ){

                    row.style.display = "";
                    visible++;

                } else {

                    row.style.display = "none";

                }

            });

            if (noSearchResults) {

                noSearchResults.style.display =
                    visible === 0
                    ? "block"
                    : "none";

            }

        }
    );

}

const studentTableBody =
    document.querySelector("#studentTable tbody");

const sortButton =
    document.getElementById("sortButton");

const studentSortOptions =
    document.getElementById("studentSortOptions");

function sortStudentRows(sortMode) {
    if (studentTableBody) {
        const sortedRows = Array.from(
            studentTableBody.querySelectorAll(".student-row")
        );

        sortedRows.sort(function(firstRow, secondRow) {
            if (sortMode === "az") {
                const firstName =
                    firstRow.cells[1]?.textContent.trim() || "";
                const secondName =
                    secondRow.cells[1]?.textContent.trim() || "";

                return firstName.localeCompare(
                    secondName,
                    undefined,
                    { sensitivity: "base" }
                );
            }

            return (
                Number(firstRow.dataset.newestOrder) -
                Number(secondRow.dataset.newestOrder)
            );
        });

        sortedRows.forEach(function(row) {
            studentTableBody.appendChild(row);
        });
    }
}

if (sortButton && studentSortOptions) {
    sortButton.addEventListener("click", function() {
        const isOpen = sortButton.getAttribute("aria-expanded") === "true";
        sortButton.setAttribute("aria-expanded", String(!isOpen));
        studentSortOptions.hidden = isOpen;
    });

    studentSortOptions
        .querySelectorAll("[data-sort-mode]")
        .forEach(function(option) {
            option.addEventListener("click", function() {
                sortStudentRows(option.dataset.sortMode || "newest");
                studentSortOptions.hidden = true;
                sortButton.setAttribute("aria-expanded", "false");
                sortButton.focus();
            });
        });

    document.addEventListener("click", function(event) {
        if (
            !event.target.closest(".sort-dropdown") &&
            !studentSortOptions.hidden
        ) {
            studentSortOptions.hidden = true;
            sortButton.setAttribute("aria-expanded", "false");
        }
    });

    sortButton.addEventListener("keydown", function(event) {
        if (event.key === "Escape" && !studentSortOptions.hidden) {
            studentSortOptions.hidden = true;
            sortButton.setAttribute("aria-expanded", "false");
        }
    });
}


/* =========================================================
   ESCAPE HTML
========================================================= */

function escapeHTML(value){

    if (
        value === null ||
        value === undefined ||
        value === ""
    ){

        return "N/A";

    }

    return String(value)
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#039;");
}


/* =========================================================
   STATUS HTML
========================================================= */

function getStatusHTML(status){

    if(status === "Deployed"){

        return `
            <span class="status approved">
                <i class="fa-solid fa-circle-check"></i>
                APPROVED / DEPLOYED
            </span>
        `;

    }

    if(status === "Rejected"){

        return `
            <span class="status rejected">
                <i class="fa-solid fa-circle-xmark"></i>
                REJECTED
            </span>
        `;

    }

    return `
        <span class="status pending">
            <i class="fa-solid fa-clock"></i>
            PENDING APPROVAL
        </span>
    `;
}


/* =========================================================
   DOCUMENT
========================================================= */

function documentHTML(
    title,
    file,
    details = null
){

    if(file){

        let path = String(file);

        /*
         * If the database already contains
         * uploads/file.pdf, use it directly.
         */
        if(
            !path.startsWith("http://") &&
            !path.startsWith("https://") &&
            !path.startsWith("/")
        ){

            /*
             * Do not duplicate uploads/uploads
             */
            if(
                !path.startsWith("students_documents/") &&
                !path.startsWith("uploads/")
            ){

                path =
                    "uploads/" + path;

            }

        }

        const documentURL =
            path.startsWith("http://") || path.startsWith("https://")
                ? path
                : "../view_document.php?file=" + encodeURIComponent(path);

        return `
            <div class="document-card">

                <div class="document-info">

                    <div class="document-icon">

                        <i
                            class="fa-solid fa-file-lines"
                        ></i>

                    </div>

                    <div>

                        <strong>
                            ${escapeHTML(title)}
                        </strong>

                        <small>
                            ${details ? `Uploaded: ${escapeHTML(details.date_uploaded || "Not recorded")}` : "Uploaded"}
                            ${details ? `<br>Deadline: ${escapeHTML(details.deadline || "No deadline")}` : ""}
                            ${details ? `<br>Approval: ${escapeHTML(details.approval_status || "Awaiting review")}` : ""}
                            ${details && details.description ? `<br>${escapeHTML(details.description)}` : ""}
                        </small>

                    </div>

                </div>

                <a
                    href="${escapeHTML(documentURL)}"
                    target="_blank"
                    class="document-view"
                >

                    <i
                        class="fa-solid fa-eye"
                    ></i>

                    View

                </a>

            </div>
        `;

    }

    return `
        <div class="document-card">

            <div class="document-info">

                <div
                    class="document-icon"
                    style="
                        background:#fef2f2;
                        color:#ef4444;
                    "
                >

                    <i
                        class="fa-solid fa-file-circle-xmark"
                    ></i>

                </div>

                <div>

                    <strong>
                        ${escapeHTML(title)}
                    </strong>

                    <small>
                        Not uploaded
                    </small>

                </div>

            </div>

            <span class="document-missing">
                Missing
            </span>

        </div>
    `;

}


/* =========================================================
   OPEN STUDENT
========================================================= */

let activeReviewStudentId = '';
let activeReviewStudentRecordId = '';

async function openStudent(index){

    const student =
        students[index];

    if(!student){
        return;
    }
    activeReviewStudentId = student.id;
    activeReviewStudentRecordId = student.record_id || '';

    try{
        const documentsUrl = new URL(window.location.href);
        documentsUrl.searchParams.set("ajax", "student_documents");
        documentsUrl.searchParams.set("student_id", student.id);
        documentsUrl.searchParams.set("student_record_id", activeReviewStudentRecordId);

        const documentsResponse = await fetch(documentsUrl.toString(), {
            method: "GET",
            credentials: "same-origin",
            cache: "no-store",
            headers: {
                "Accept": "application/json"
            }
        });

        if(!documentsResponse.ok){
            throw new Error("Unable to refresh the student's uploaded documents.");
        }

        const latestDocuments = await documentsResponse.json();
        if(!latestDocuments.success){
            throw new Error(latestDocuments.error || "Unable to refresh documents.");
        }

        student.custom_documents = latestDocuments.documents || [];
        student.documents_complete = Boolean(latestDocuments.documents_complete);
        student.documents_approval_status = String(
            latestDocuments.documents_approval_status || 'pending'
        ).trim().toLowerCase();
        student.documents_review_note = latestDocuments.documents_review_note || '';

        const documentStatusCell = document.getElementById(`documentsStatus-${index}`);
        if(documentStatusCell){
            documentStatusCell.innerHTML = student.documents_complete
                ? '<span class="doc-status complete"><i class="fa-solid fa-check"></i> Complete</span>'
                : '<span class="doc-status incomplete"><i class="fa-solid fa-xmark"></i> Incomplete</span>';
        }

    }catch(error){
        console.error("[OJTRACK admin_department] Document refresh failed:", error);
    }

    const modal =
        document.getElementById(
            "studentModal"
        );

    const body =
        document.getElementById(
            "studentModalBody"
        );


    /* -----------------------------------------------------
       APPROVAL NOTICE
    ----------------------------------------------------- */

    let approvalClass =
        "pending";

    let approvalIcon =
        "fa-clock";

    let approvalTitle =
        "OJT Application Pending";

    let approvalText =
        "This student's OJT deployment has not yet been approved.";

    if(student.status === "Deployed"){

        approvalClass =
            "approved";

        approvalIcon =
            "fa-circle-check";

        approvalTitle =
            "OJT Application Approved";

        approvalText =
            "This student has been approved and deployed for OJT.";

    }

    else if(student.status === "Rejected"){

        approvalClass =
            "rejected";

        approvalIcon =
            "fa-circle-xmark";

        approvalTitle =
            "OJT Application Rejected";

        approvalText =
            "This student's OJT deployment application was rejected.";

    }


    /* -----------------------------------------------------
       MODAL CONTENT
    ----------------------------------------------------- */

    body.innerHTML = `

        <div class="profile-summary">

            <div class="profile-icon">

                <i
                    class="fa-solid fa-user"
                ></i>

            </div>

            <div>

                <h3>
                    ${escapeHTML(student.name)}
                </h3>

                <p>
                    Student ID:
                    <strong>
                        ${escapeHTML(student.id)}
                    </strong>
                    &nbsp; • &nbsp;
                    Department:
                    <strong>
                        ${escapeHTML(student.department)}
                    </strong>
                </p>

            </div>

        </div>


        <!-- APPROVAL -->

        <div
            class="approval-box ${approvalClass}"
        >

            <i
                class="fa-solid ${approvalIcon}"
            ></i>

            <div>

                <strong>
                    ${escapeHTML(approvalTitle)}
                </strong>

                <span>
                    ${escapeHTML(approvalText)}
                </span>

            </div>

        </div>


        <!-- PERSONAL INFORMATION -->

        <div class="info-section">

            <div class="info-title">

                <i
                    class="fa-solid fa-id-card"
                ></i>

                Personal Information

            </div>

            <div class="info-grid">

                <div class="info-item">

                    <label>First Name</label>

                    <span>
                        ${escapeHTML(student.first_name)}
                    </span>

                </div>

                <div class="info-item">

                    <label>Last Name</label>

                    <span>
                        ${escapeHTML(student.last_name)}
                    </span>

                </div>

                <div class="info-item">

                    <label>Contact Number</label>

                    <span>
                        ${escapeHTML(student.contact)}
                    </span>

                </div>

                <div class="info-item">

                    <label>Email</label>

                    <span>
                        ${escapeHTML(student.email)}
                    </span>

                </div>

                <div class="info-item">

                    <label>Student Number</label>

                    <span>
                        ${escapeHTML(student.student_number)}
                    </span>

                </div>

            </div>

        </div>


        <!-- ACADEMIC -->

        <div class="info-section">

            <div class="info-title">

                <i
                    class="fa-solid fa-graduation-cap"
                ></i>

                Academic Information

            </div>

            <div class="info-grid">

                <div class="info-item">

                    <label>Section</label>

                    <span>
                        ${escapeHTML(student.section)}
                    </span>

                </div>

                <div class="info-item">

                    <label>Department</label>

                    <span>
                        ${escapeHTML(student.department)}
                    </span>

                </div>

                <div class="info-item">

                    <label>Program</label>

                    <span>
                        ${escapeHTML(student.program)}
                    </span>

                </div>

                <div class="info-item">

                    <label>OJT Status</label>

                    <span>
                        ${getStatusHTML(student.status)}
                    </span>

                </div>

            </div>

        </div>


        <!-- OJT INFORMATION -->

        <div class="info-section">

            <div class="info-title">

                <i
                    class="fa-solid fa-building-circle-check"
                ></i>

                OJT / Company Information

            </div>

            <div class="info-grid">

                <div class="info-item">

                    <label>OJT Company</label>

                    <span>
                        ${escapeHTML(student.company || "No approved company")}
                    </span>

                </div>

                <div class="info-item">

                    <label>Company Address</label>

                    <span>
                        ${escapeHTML(student.company_address)}
                    </span>

                </div>

                <div class="info-item">

                    <label>Company Contact</label>

                    <span>
                        ${escapeHTML(student.company_contact)}
                    </span>

                </div>

                <div class="info-item">

                    <label>Company Email</label>

                    <span>
                        ${escapeHTML(student.company_email)}
                    </span>

                </div>

                <div class="info-item">

                    <label>Company Latitude</label>

                    <span>
                        ${escapeHTML(student.latitude)}
                    </span>

                </div>

                <div class="info-item">

                    <label>Company Longitude</label>

                    <span>
                        ${escapeHTML(student.longitude)}
                    </span>

                </div>

            </div>

        </div>


        <!-- DOCUMENTS -->

        <div class="info-section">

            <div class="info-title">

                <i
                    class="fa-solid fa-folder-open"
                ></i>

                Uploaded OJT Documents

            </div>

            <div class="documents-grid">

                ${(student.custom_documents || []).length
                    ? (student.custom_documents || []).map(doc =>
                    documentHTML(
                        doc.title || "Document Requirement",
                        doc.path || "",
                        doc
                    )
                    ).join("")
                    : '<div class="empty-state">No requirement documents have been uploaded.</div>'
                }

            </div>

        </div>


        <!-- DOCUMENT STATUS -->

        <div class="info-section">

            <div class="info-title">

                <i
                    class="fa-solid fa-clipboard-check"
                ></i>

                Document Verification

            </div>

            ${
                String(student.documents_approval_status || '').trim().toLowerCase() === "approved"
                ? `
                    <div class="approval-box approved" id="documentReviewStatus">
                        <i class="fa-solid fa-circle-check"></i>
                        <div>
                            <strong>Documents Approved</strong>
                            <span>The student can now access OJT deployment and choose a company.</span>
                        </div>
                    </div>
                `
                : !student.documents_complete
                ? `
                    <div class="approval-box pending">
                        <i class="fa-solid fa-triangle-exclamation"></i>
                        <div>
                            <strong>Documents Incomplete</strong>
                            <span>One or more required OJT documents have not been submitted.</span>
                        </div>
                    </div>
                `
                : student.documents_approval_status === "rejected"
                ? `
                    <div class="approval-box rejected" id="documentReviewStatus">
                        <i class="fa-solid fa-circle-xmark"></i>
                        <div>
                            <strong>Documents Rejected</strong>
                            <span>${escapeHTML(student.documents_review_note || "The student must upload the required documents again.")}</span>
                        </div>
                    </div>
                `
                : `
                    <div class="approval-box pending" id="documentReviewStatus">
                        <i class="fa-solid fa-clock"></i>
                        <div>
                            <strong>Documents Awaiting Review</strong>
                            <span>Review the uploaded files and approve them or request re-upload.</span>
                        </div>
                    </div>
                `
            }

            ${
                student.documents_complete &&
                String(student.documents_approval_status || '').trim().toLowerCase() !== "approved"
                ? `
                    <div class="document-review-actions">
                        <button type="button" class="document-review-button approve" data-document-action="approve">
                            <i class="fa-solid fa-circle-check"></i> Approve &amp; Unlock Deployment
                        </button>
                        <button type="button" class="document-review-button reject" data-document-action="reject">
                            <i class="fa-solid fa-rotate"></i> Reject &amp; Request Re-upload
                        </button>
                    </div>
                `
                : ""
            }

        </div>

    `;

    body.querySelectorAll('[data-document-action]').forEach(button => {
        button.addEventListener('click', () => reviewStudentDocuments(button.dataset.documentAction, button));
    });

    modal.classList.add("show");
    modal.querySelector(".modal-content").focus({ preventScroll: true });

    document.body.style.overflow =
        "hidden";
}


/* =========================================================
   CLOSE MODAL
========================================================= */

function closeStudent(){

    const modal =
        document.getElementById(
            "studentModal"
        );

    modal.classList.remove("show");

    document.body.style.overflow =
        "";

}


/* =========================================================
   CLOSE OUTSIDE
========================================================= */

function closeModalOutside(event){

    if(
        event.target.id ===
        "studentModal"
    ){

        closeStudent();

    }

}


/* =========================================================
   ESC KEY
========================================================= */

document.addEventListener(
    "keydown",
    function(event){

        if(
            event.key === "Escape" &&
            (!documentReviewOverlay || documentReviewOverlay.hidden)
        ){

            closeStudent();

        }

    }
);


/* =========================================================
   STUDENT LIST / REQUEST VIEW
========================================================= */

function showStudentList(){
    const studentList = document.getElementById("studentListSection");
    const requests = document.getElementById("requestSection");
    const listBtn = document.getElementById("studentListBtn");
    const requestBtnEl = document.getElementById("requestBtn");

    if(studentList) studentList.style.display = "block";
    if(requests) requests.style.display = "none";
    if(listBtn) listBtn.classList.add("active");
    if(requestBtnEl) requestBtnEl.classList.remove("active");
}

function showRequests(){
    const studentList = document.getElementById("studentListSection");
    const requests = document.getElementById("requestSection");
    const listBtn = document.getElementById("studentListBtn");
    const requestBtnEl = document.getElementById("requestBtn");

    if(studentList) studentList.style.display = "none";
    if(requests) requests.style.display = "block";
    if(listBtn) listBtn.classList.remove("active");
    if(requestBtnEl) requestBtnEl.classList.add("active");
}

/* =========================================================
   REQUEST SEARCH
========================================================= */

function filterRequestRows(){
    const input = document.getElementById("studentSearch");
    if(!input) return;

    const query = input.value.toLowerCase().trim();

    document.querySelectorAll(".request-row").forEach(function(row){
        const text = row.dataset.search || row.innerText.toLowerCase();
        row.style.display = text.includes(query) ? "" : "none";
    });
}

/* =========================================================
   APPROVE / DISAPPROVE
========================================================= */

async function updateOJTRequest(studentId, action, button){

    if(!studentId || !button) return;

    const approve = action === "approve";
    const actionText = approve ? "approve" : "disapprove";

    if (approve) {
        openOJTRequestConfirmOverlay(studentId, button);
        return;
    }

    if(!confirm("Are you sure you want to " + actionText + " this student's OJT company request?")){
        return;
    }

    processOJTRequest(studentId, action, button);
}

async function processOJTRequest(studentId, action, button) {
    const row = button.closest("tr");
    const buttons = row ? row.querySelectorAll("button") : [button];

    buttons.forEach(function(btn){
        btn.disabled = true;
    });

    const original = button.innerHTML;
    button.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Processing';
    if (action === 'approve') {
        confirmOJTRequestApproval.disabled = true;
        cancelOJTRequestApproval.disabled = true;
        confirmOJTRequestApproval.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Approving...';
        ojtRequestConfirmError.textContent = '';
    }

    try{
        const formData = new FormData();
        formData.append("ojt_request_action", action);
        formData.append("student_id", studentId);

        const response = await fetch(window.location.href, {
            method:"POST",
            body:formData,
            headers:{"X-Requested-With":"XMLHttpRequest"}
        });

        const result = await response.json();

        if(!result.success){
            throw new Error(result.message || "Unable to update the request.");
        }

        if (action === 'approve') {
            closeOJTRequestConfirmOverlay(true);
        }

        if(row){
            row.style.opacity = "0";
            row.style.transform = "translateX(25px)";
            row.style.transition = "opacity .3s ease, transform .3s ease";

            setTimeout(function(){
                row.remove();
                updateRequestCount();
            },300);
        }

        showRequestToast(result.message, "success");

    }catch(error){
        console.error(error);

        buttons.forEach(function(btn){
            btn.disabled = false;
        });

        button.innerHTML = original;

        if (action === 'approve') {
            confirmOJTRequestApproval.disabled = false;
            cancelOJTRequestApproval.disabled = false;
            confirmOJTRequestApproval.innerHTML = '<i class="fa-solid fa-check" aria-hidden="true"></i> Approve Request';
            ojtRequestConfirmError.textContent = error.message || "Unable to approve the request. Please try again.";
        }

        showRequestToast(
            error.message || "Something went wrong. Please try again.",
            "error"
        );
    }
}

/* =========================================================
   REQUEST COUNT
========================================================= */

function updateRequestCount(){
    const rows = document.querySelectorAll("#requestTableBody .request-row");
    const count = rows.length;
    const countBadge = document.getElementById("requestCount");
    const summary = document.getElementById("requestSummary");

    if(countBadge) countBadge.textContent = count;

    if(summary){
        summary.innerHTML = '<i class="fa-solid fa-clock"></i> ' + count + ' Pending';
    }

    if(count === 0){
        const tbody = document.getElementById("requestTableBody");

        if(tbody){
            tbody.innerHTML = `
                <tr id="noRequestsRow">
                    <td colspan="7">
                        <div class="empty-state">
                            <i class="fa-solid fa-circle-check"></i>
                            <h3>All Requests Processed</h3>
                            <p>There are no pending OJT company requests.</p>
                        </div>
                    </td>
                </tr>
            `;
        }
    }
}

/* =========================================================
   TOAST
========================================================= */

function showRequestToast(message, type){
    type = type || "success";

    let toast = document.getElementById("requestToast");

    if(!toast){
        toast = document.createElement("div");
        toast.id = "requestToast";
        document.body.appendChild(toast);
    }

    const icon = type === "success" ? "fa-circle-check" : "fa-circle-xmark";

    toast.className = "request-toast " + type + " show";
    toast.innerHTML =
        '<i class="fa-solid ' + icon + '"></i>' +
        '<span>' + escapeHTML(message) + '</span>';

    clearTimeout(window.requestToastTimer);

    window.requestToastTimer = setTimeout(function(){
        toast.classList.remove("show");
    },3500);
}

/* Make the existing search field work for both views. */
if(searchInput){
    searchInput.addEventListener("input", function(){
        filterRequestRows();
    });
}
</script>

</body>
</html>