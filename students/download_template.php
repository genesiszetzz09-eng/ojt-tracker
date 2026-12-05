<?php

session_start();

if (!isset($_SESSION['student_id'])) {
    header('Location: ../main_login.php');
    exit();
}

require_once __DIR__ . '/../db_connect.php';

$templateId = trim((string)($_GET['id'] ?? ''));
if (!preg_match('/^[a-fA-F0-9]{24}$/', $templateId)) {
    http_response_code(404);
    exit('Document template not found.');
}

try {
    $requirements = $conn->selectCollection('document_requirements');
    $requirement = $requirements->findOne([
        '_id' => new MongoDB\BSON\ObjectId($templateId)
    ]);
} catch (Throwable $e) {
    error_log('Student document template download error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to download this document template.');
}

if (
    !$requirement ||
    strtolower(trim((string)($requirement['status'] ?? 'active'))) !== 'active'
) {
    http_response_code(404);
    exit('Document template not found.');
}

$storedPath = str_replace('\\', '/', trim((string)($requirement['template_file'] ?? '')));
$templatePrefix = 'uploads/document_templates/';
if (!str_starts_with($storedPath, $templatePrefix)) {
    http_response_code(404);
    exit('Document template not found.');
}

$storedFilename = substr($storedPath, strlen($templatePrefix));
if ($storedFilename === '' || basename($storedFilename) !== $storedFilename) {
    http_response_code(404);
    exit('Document template not found.');
}

$templateDirectory = realpath(dirname(__DIR__) . '/admin/uploads/document_templates');
$filePath = $templateDirectory === false
    ? false
    : realpath($templateDirectory . DIRECTORY_SEPARATOR . $storedFilename);

if (
    $templateDirectory === false ||
    $filePath === false ||
    dirname($filePath) !== $templateDirectory ||
    !is_file($filePath)
) {
    http_response_code(404);
    exit('Document template not found.');
}

$extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
$contentTypes = [
    'pdf' => 'application/pdf',
    'doc' => 'application/msword',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png'
];
if (!isset($contentTypes[$extension])) {
    http_response_code(404);
    exit('Document template not found.');
}

$requirementName = trim((string)($requirement['requirement_name'] ?? 'Document Template'));
$downloadName = preg_replace('/[^A-Za-z0-9._-]+/', '_', $requirementName);
$downloadName = trim((string)$downloadName, '._-');
if ($downloadName === '') {
    $downloadName = 'document_template';
}
$downloadName .= '.' . $extension;

header('Content-Type: ' . $contentTypes[$extension]);
header('Content-Disposition: attachment; filename="' . $downloadName . '"');
header('Content-Length: ' . (string)filesize($filePath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');

readfile($filePath);
exit();
