<?php

session_start();
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/adviser_assignment.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

function sendAdviserBulkZipError(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(
        ['success' => false, 'message' => $message],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

function addAdviserBulkDocumentCandidate(array &$files, $path, string $label): void
{
    if (!is_string($path) && !is_numeric($path)) {
        return;
    }

    $path = trim((string)$path);
    if ($path !== '') {
        $files[] = ['path' => $path, 'label' => $label];
    }
}

function resolveAdviserBulkDocumentPath(string $relativePath, string $projectRoot): ?string
{
    $relativePath = trim(str_replace('\\', '/', $relativePath));
    if (
        $relativePath === '' ||
        str_starts_with($relativePath, '/') ||
        preg_match('#^[a-z]:/#i', $relativePath) ||
        preg_match('#^[a-z][a-z0-9+.-]*://#i', $relativePath) ||
        in_array('..', explode('/', $relativePath), true)
    ) {
        return null;
    }

    $lowerPath = strtolower($relativePath);
    $storageRoots = [];
    if (str_starts_with($lowerPath, 'students/uploads/')) {
        $storageRoots[] = [
            $projectRoot . DIRECTORY_SEPARATOR . 'students' . DIRECTORY_SEPARATOR . 'uploads',
            substr($relativePath, strlen('students/uploads/'))
        ];
    } elseif (str_starts_with($lowerPath, 'uploads/')) {
        $relativeFile = substr($relativePath, strlen('uploads/'));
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
            substr($relativePath, strlen('students_documents/'))
        ];
    }

    foreach ($storageRoots as [$root, $file]) {
        $resolvedRoot = realpath($root);
        if ($resolvedRoot === false) {
            continue;
        }

        $resolvedFile = realpath(
            $resolvedRoot . DIRECTORY_SEPARATOR .
            str_replace('/', DIRECTORY_SEPARATOR, $file)
        );
        if ($resolvedFile === false || !is_file($resolvedFile) || !is_readable($resolvedFile)) {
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

function safeAdviserBulkZipEntryBase(string $label): string
{
    $safe = preg_replace('/[^\pL\pN_-]+/u', '_', trim($label));
    $safe = trim((string)$safe, '_-');
    return $safe !== '' ? $safe : 'Document';
}

function adviserBulkStudentIdentityFilter(
    array $student,
    $studentMongoId,
    string $requestedStudentId
): array {
    $identifierFields = [
        'student_number',
        'student_id',
        'studentId',
        'studentID',
        'id_number',
        'school_id',
        'id'
    ];
    $identifiers = [$requestedStudentId];
    foreach ($identifierFields as $field) {
        $value = trim((string)($student[$field] ?? ''));
        if ($value !== '') {
            $identifiers[] = $value;
        }
    }
    $identifiers = array_values(array_unique(array_filter($identifiers)));

    $clauses = [];
    if ($studentMongoId instanceof MongoDB\BSON\ObjectId) {
        $clauses[] = ['student_mongo_id' => $studentMongoId];
        $clauses[] = ['student_mongo_id' => (string)$studentMongoId];
    }
    foreach ($identifierFields as $field) {
        foreach ($identifiers as $identifier) {
            $clauses[] = [$field => $identifier];
            if (ctype_digit($identifier)) {
                $clauses[] = [$field => (int)$identifier];
            }
        }
    }

    return ['$or' => $clauses];
}

function collectAdviserBulkStudentFiles(
    $documentsCollection,
    $studentDocumentsCollection,
    $archivesCollection,
    array $identityFilter,
    array $requirementNames
): array {
    $files = [];
    $standardFields = [
        'reg_form' => 'Registration Form',
        'cv' => 'CV',
        'mou' => 'Memorandum of Understanding',
        'endorsement' => 'Endorsement'
    ];

    foreach ($documentsCollection->find([
        '$and' => [
            $identityFilter,
            ['record_type' => ['$ne' => 'requirement_submission']]
        ]
    ]) as $document) {
        foreach ($standardFields as $field => $label) {
            addAdviserBulkDocumentCandidate($files, $document[$field] ?? '', $label);
        }

        $customRequirements = $document['custom_requirements'] ?? [];
        if (is_iterable($customRequirements)) {
            foreach ($customRequirements as $requirementId => $path) {
                $requirementName = $requirementNames[(string)$requirementId] ?? '';
                addAdviserBulkDocumentCandidate(
                    $files,
                    $path,
                    $requirementName !== ''
                        ? $requirementName
                        : 'Custom Requirement ' . (string)$requirementId
                );
            }
        }
        addAdviserBulkDocumentCandidate(
            $files,
            $document['file_path'] ?? '',
            'Additional Document'
        );
    }

    foreach ($documentsCollection->find([
        '$and' => [
            $identityFilter,
            ['record_type' => 'requirement_submission']
        ]
    ]) as $submission) {
        $label = trim((string)(
            $submission['requirement_name'] ??
            $submission['requirement'] ??
            $submission['requirements'] ??
            'Requirement Submission'
        ));
        addAdviserBulkDocumentCandidate($files, $submission['file_path'] ?? '', $label);
    }

    foreach ($studentDocumentsCollection->find($identityFilter) as $document) {
        $label = trim((string)(
            $document['requirement_name'] ??
            $document['requirement'] ??
            $document['document_name'] ??
            'Student Document'
        ));
        addAdviserBulkDocumentCandidate($files, $document['file_path'] ?? '', $label);
    }

    foreach ($archivesCollection->find($identityFilter) as $archive) {
        $label = trim((string)(
            $archive['requirement_name'] ??
            $archive['title'] ??
            'Previous Upload'
        ));
        addAdviserBulkDocumentCandidate(
            $files,
            $archive['archive_file_path'] ?? '',
            'Archived ' . $label
        );
    }

    return $files;
}

function adviserBulkStudentName(array $student): string
{
    $name = trim(
        (string)($student['first_name'] ?? $student['firstname'] ?? $student['firstName'] ?? '') . ' ' .
        (string)($student['last_name'] ?? $student['lastname'] ?? $student['lastName'] ?? '')
    );
    if ($name !== '') {
        return $name;
    }

    return trim((string)(
        $student['full_name'] ??
        $student['fullname'] ??
        $student['name'] ??
        'Student'
    ));
}

if (!isset($_SESSION['adviser']) || !isset($_SESSION['department'])) {
    sendAdviserBulkZipError(401, 'Please sign in again to download student documents.');
}
if (!class_exists(ZipArchive::class)) {
    sendAdviserBulkZipError(500, 'ZIP downloads are unavailable because the server ZIP extension is not enabled.');
}

$assignmentKey = trim((string)($_GET['assignment'] ?? ''));
if ($assignmentKey !== '' && !preg_match('/^[a-f0-9]{64}$/i', $assignmentKey)) {
    sendAdviserBulkZipError(400, 'The selected assignment is invalid.');
}

$tempZipPath = null;
$zip = null;

try {
    $assignmentAccount = adviserFindCurrentAssignmentAccount($conn);
    $assignedProgramSections = $assignmentAccount === null
        ? []
        : adviserAssignedProgramSections($assignmentAccount['document']);
    $department = trim((string)($_SESSION['department'] ?? ''));
    if ($assignmentAccount === null || $assignedProgramSections === [] || $department === '') {
        sendAdviserBulkZipError(403, 'Your adviser assignment could not be verified.');
    }

    $targetProgramSections = $assignedProgramSections;
    if ($assignmentKey !== '') {
        $targetProgramSections = [];
        foreach ($assignedProgramSections as $assignment) {
            if (hash_equals(adviserProgramSectionKey($assignment), $assignmentKey)) {
                $targetProgramSections[] = $assignment;
                break;
            }
        }
        if ($targetProgramSections === []) {
            sendAdviserBulkZipError(403, 'The selected section is not assigned to your adviser account.');
        }
    }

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
            adviserStudentProgramSectionQuery($targetProgramSections)
        ]
    ];
    $studentsCollection = getStudentsCollection();
    $students = [];
    foreach ($studentsCollection->find($studentQuery, ['sort' => ['_id' => 1]]) as $studentDocument) {
        $student = json_decode(json_encode($studentDocument), true);
        if (
            !is_array($student) ||
            !adviserStudentMatchesProgramSection($student, $targetProgramSections)
        ) {
            continue;
        }

        $studentMongoId = $studentDocument['_id'] ?? null;
        if (!$studentMongoId instanceof MongoDB\BSON\ObjectId) {
            throw new RuntimeException('A student record could not be safely identified.');
        }

        $studentId = trim((string)(
            $student['student_number'] ??
            $student['student_id'] ??
            $student['studentId'] ??
            $student['studentID'] ??
            $student['id_number'] ??
            $student['school_id'] ??
            ''
        ));
        $students[] = [
            'document' => $student,
            'mongo_id' => $studentMongoId,
            'student_id' => $studentId
        ];
    }
    if ($students === []) {
        sendAdviserBulkZipError(404, 'No students were found in this assigned-section scope.');
    }

    $documentsCollection = getDocumentsCollection();
    $studentDocumentsCollection = $conn->selectCollection('student_documents');
    $archivesCollection = $conn->selectCollection('document_archives');
    $requirementsCollection = $conn->selectCollection('document_requirements');
    $requirementNames = [];
    foreach ($requirementsCollection->find([], ['projection' => ['requirement_name' => 1]]) as $requirement) {
        $requirementNames[(string)$requirement['_id']] =
            trim((string)($requirement['requirement_name'] ?? ''));
    }

    $tempZipPath = tempnam(sys_get_temp_dir(), 'ojtrack-adviser-bulk-docs-');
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
    $documentCount = 0;
    foreach ($students as $studentRecord) {
        $student = $studentRecord['document'];
        $studentName = adviserBulkStudentName($student);
        $studentIdentifier = $studentRecord['student_id'] !== ''
            ? $studentRecord['student_id']
            : substr((string)$studentRecord['mongo_id'], -8);
        $folderBase = safeAdviserBulkZipEntryBase($studentName) . '_' .
            safeAdviserBulkZipEntryBase($studentIdentifier);
        $studentFolder = $folderBase;
        $folderSuffix = 2;
        while (isset($usedStudentFolders[strtolower($studentFolder)])) {
            $studentFolder = $folderBase . '_' . $folderSuffix;
            $folderSuffix++;
        }
        $usedStudentFolders[strtolower($studentFolder)] = true;

        $identityFilter = adviserBulkStudentIdentityFilter(
            $student,
            $studentRecord['mongo_id'],
            $studentRecord['student_id']
        );
        $files = collectAdviserBulkStudentFiles(
            $documentsCollection,
            $studentDocumentsCollection,
            $archivesCollection,
            $identityFilter,
            $requirementNames
        );
        if ($files === []) {
            $emptyStudentFolders[] = $studentFolder;
            continue;
        }
        usort($files, static function (array $left, array $right): int {
            return strcasecmp($left['label'], $right['label']);
        });

        $studentUsedNames = [];
        $studentSeenFiles = [];
        foreach ($files as $file) {
            $resolvedPath = resolveAdviserBulkDocumentPath($file['path'], $projectRoot);
            if ($resolvedPath === null) {
                throw new RuntimeException('An uploaded document is unavailable. No ZIP was created.');
            }

            $fileKey = DIRECTORY_SEPARATOR === '\\'
                ? strtolower($resolvedPath)
                : $resolvedPath;
            if (isset($studentSeenFiles[$fileKey])) {
                continue;
            }
            $studentSeenFiles[$fileKey] = true;

            $entryBase = safeAdviserBulkZipEntryBase($file['label']);
            $extension = strtolower(pathinfo($resolvedPath, PATHINFO_EXTENSION));
            if (!preg_match('/^[a-z0-9]{1,10}$/', $extension)) {
                $extension = '';
            }
            $entryName = $entryBase . ($extension !== '' ? '.' . $extension : '');
            $duplicateIndex = 2;
            while (isset($studentUsedNames[strtolower($entryName)])) {
                $entryName = $entryBase . '_' . $duplicateIndex .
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

    if ($documentCount === 0) {
        $zip->close();
        $zip = null;
        unlink($tempZipPath);
        $tempZipPath = null;
        sendAdviserBulkZipError(404, 'No uploaded documents were found for students in this scope.');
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
    header(
        'Content-Disposition: attachment; filename="Student_OJT_Document_Records.zip"; ' .
        "filename*=UTF-8''Student_OJT_Document_Records.zip"
    );
    header('Content-Length: ' . filesize($tempZipPath));
    header('X-Document-Count: ' . $documentCount);
    header('X-Student-Count: ' . count($students));
    readfile($tempZipPath);
    unlink($tempZipPath);
    exit;
} catch (Throwable $error) {
    if ($zip instanceof ZipArchive) {
        $zip->close();
    }
    if (is_string($tempZipPath) && is_file($tempZipPath)) {
        unlink($tempZipPath);
    }

    error_log('Adviser bulk student document ZIP failed: ' . $error->getMessage());
    $message = $error instanceof RuntimeException
        ? $error->getMessage()
        : 'The student document ZIP could not be created.';
    sendAdviserBulkZipError(500, $message);
}
