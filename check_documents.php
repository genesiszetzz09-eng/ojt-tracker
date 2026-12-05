<?php
// check_documents.php
session_start();
header('Content-Type: application/json');

include 'db_connect.php';
require_once __DIR__ . '/admin_access.php';

if (isset($_SESSION['admin']) || isset($_SESSION['superadmin'])) {
    enforceSippCoordinatorPageAccess();
}

$student_id = '';
if (!empty($_SESSION['student_id'])) {
    $student_id = (string) $_SESSION['student_id'];
} elseif (!empty($_GET['student_id'])) {
    $student_id = trim((string) $_GET['student_id']);
}

if ($student_id === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'missing_student']);
    exit();
}

try {
    $documentsColl = $conn->selectCollection('documents');
    $requirementsColl = $conn->selectCollection('document_requirements');
    $doc = $documentsColl->findOne([
        'student_id' => $student_id,
        'record_type' => ['$ne' => 'requirement_submission']
    ]);

    $uploaded = [];
    $submissionPaths = [];
    foreach ($documentsColl->find([
        'student_id' => $student_id,
        'record_type' => 'requirement_submission'
    ], ['sort' => ['date_uploaded' => -1]]) as $submission) {
        $requirementId = (string)($submission['requirement_id'] ?? '');
        $filePath = trim((string)($submission['file_path'] ?? ''));
        if ($requirementId !== '' && $filePath !== '') {
            $submissionPaths[$requirementId] = $filePath;
        }
    }

    $activeRequirements = $requirementsColl->find(
        ['status' => 'active'],
        ['projection' => ['_id' => 1, 'requirement_name' => 1, 'is_required' => 1]]
    );
    $customDocuments = $doc && isset($doc['custom_requirements'])
        ? (array)$doc['custom_requirements']
        : [];
    $isComplete = true;
    foreach ($activeRequirements as $requirement) {
        $requirementId = (string)($requirement['_id'] ?? '');
        if ($requirementId === '') {
            continue;
        }
        $key = 'requirement_' . $requirementId;
        $uploadedPath = $submissionPaths[$requirementId]
            ?? (string)($customDocuments[$requirementId] ?? '');
        $uploaded[$key] = $uploadedPath;
        if (!empty($requirement['is_required']) && $uploadedPath === '') {
            $isComplete = false;
        }
    }

    echo json_encode([
        'success' => true,
        'student_id' => $student_id,
        'uploaded' => $uploaded,
        'documents_complete' => $isComplete ? true : false
    ]);
    exit();

} catch (Throwable $e) {
    http_response_code(500);
    error_log('check_documents.php error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'server']);
    exit();
}