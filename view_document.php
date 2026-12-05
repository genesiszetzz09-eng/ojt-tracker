<?php

$relativePath = trim((string)($_GET['file'] ?? ''));
$relativePath = str_replace('\\', '/', $relativePath);

if (
    $relativePath === '' ||
    str_contains($relativePath, '..') ||
    str_starts_with($relativePath, '/') ||
    preg_match('#^[a-z]:/#i', $relativePath) ||
    preg_match('#https?://#i', $relativePath)
) {
    http_response_code(400);
    exit('Invalid file');
}

$candidatePaths = [];
$candidatePaths[] = $relativePath;

if (!str_starts_with($relativePath, 'students/')) {
    $candidatePaths[] = 'students/' . ltrim($relativePath, '/');
}

if (str_starts_with($relativePath, 'students/')) {
    $candidatePaths[] = ltrim(substr($relativePath, strlen('students/')), '/');
}

$filePath = null;
foreach ($candidatePaths as $candidate) {
    $candidatePath = realpath(__DIR__ . '/' . ltrim($candidate, '/'));
    if ($candidatePath !== false && is_file($candidatePath) && is_readable($candidatePath)) {
        $filePath = $candidatePath;
        break;
    }
}

if ($filePath === null) {
    http_response_code(404);
    exit('File not found');
}

$uploadsDirectory = realpath(__DIR__ . '/uploads');
$studentsUploadsDirectory = realpath(__DIR__ . '/students/uploads');
$studentDocumentsDirectory = realpath(__DIR__ . '/students_documents');
$uploadsPrefix = $uploadsDirectory !== false ? $uploadsDirectory . DIRECTORY_SEPARATOR : null;
$studentsUploadsPrefix = $studentsUploadsDirectory !== false ? $studentsUploadsDirectory . DIRECTORY_SEPARATOR : null;
$studentDocumentsPrefix = $studentDocumentsDirectory !== false ? $studentDocumentsDirectory . DIRECTORY_SEPARATOR : null;

if (
    ($uploadsPrefix !== null && str_starts_with($filePath, $uploadsPrefix)) ||
    ($studentsUploadsPrefix !== null && str_starts_with($filePath, $studentsUploadsPrefix)) ||
    ($studentDocumentsPrefix !== null && str_starts_with($filePath, $studentDocumentsPrefix))
) {
    // allowed file location
} else {
    http_response_code(404);
    exit('File not found');
}

$mimeType = 'application/octet-stream';
if (function_exists('finfo_open')) {
    $fileInfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($fileInfo !== false) {
        $mimeType = finfo_file($fileInfo, $filePath) ?: $mimeType;
        finfo_close($fileInfo);
    }
}

$extensionMimeTypes = [
    'pdf' => 'application/pdf',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png' => 'image/png',
    'gif' => 'image/gif'
];
$extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
if (isset($extensionMimeTypes[$extension])) {
    $mimeType = $extensionMimeTypes[$extension];
}

$inlineTypes = ['application/pdf', 'image/jpeg', 'image/png', 'image/gif'];
$forceDownload = ($_GET['download'] ?? '') === '1';
$disposition = !$forceDownload && in_array($mimeType, $inlineTypes, true)
    ? 'inline'
    : 'attachment';

header('Content-Type: ' . $mimeType);
header('Content-Disposition: ' . $disposition . '; filename="' . basename($filePath) . '"');
header('Content-Length: ' . filesize($filePath));
readfile($filePath);
exit;
