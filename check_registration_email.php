<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

$email = strtolower(trim((string) ($_GET['email'] ?? '')));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['error' => 'Enter a valid email address.']);
    exit;
}

try {
    require_once __DIR__ . '/db_connect.php';

    $students = getStudentsCollection();
    $emailPattern = new MongoDB\BSON\Regex(
        '^' . preg_quote($email, '/') . '$',
        'i'
    );
    $emailConditions = [];
    foreach (['email', 'email_address', 'emailAddress'] as $field) {
        $emailConditions[] = [$field => $emailPattern];
    }
    $exists = $students->findOne(
        ['$or' => $emailConditions],
        ['projection' => ['_id' => 1]]
    ) !== null;

    echo json_encode(['available' => !$exists]);
} catch (Throwable $e) {
    error_log('Registration email availability check failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Email availability could not be checked.']);
}
