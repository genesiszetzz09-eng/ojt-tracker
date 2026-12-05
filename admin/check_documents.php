<?php
// check_documents.php
session_start();
header('Content-Type: application/json');

include __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../admin_access.php';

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
    $doc = $documentsColl->findOne([
        'student_id' => $student_id,
        'record_type' => ['$ne' => 'requirement_submission']
    ]);

    $fields = ['reg_form','cv','mou','endorsement'];
    $uploaded = [];
    foreach ($fields as $f) {
        $uploaded[$f] = '';
        if ($doc && isset($doc[$f]) && trim((string)$doc[$f]) !== '') {
            $uploaded[$f] = (string)$doc[$f];
        }
    }

    $isComplete = true;
    foreach ($uploaded as $val) {
        if ($val === '') { $isComplete = false; break; }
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