<?php

$applicationPath = str_replace(
    '\\',
    '/',
    dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/idle_logout.php'))
);

if (strtolower(basename($applicationPath)) === 'admin') {
    $applicationPath = dirname($applicationPath);
}

if ($applicationPath === '.' || $applicationPath === '/' || $applicationPath === '\\') {
    $applicationPath = '';
}

$destination = rtrim($applicationPath, '/') . '/main_login.php';
$referer = parse_url((string)($_SERVER['HTTP_REFERER'] ?? ''));
$requestHost = parse_url('http://' . (string)($_SERVER['HTTP_HOST'] ?? ''));
$refererPath = (string)($referer['path'] ?? '');
$applicationPrefix = rtrim($applicationPath, '/');
$sameOrigin = isset($referer['host'], $requestHost['host']) &&
    strtolower((string)$referer['host']) === strtolower((string)$requestHost['host']) &&
    ($referer['port'] ?? null) === ($requestHost['port'] ?? null);
$withinApplication = $applicationPrefix === '' ||
    $refererPath === $applicationPrefix ||
    str_starts_with($refererPath, $applicationPrefix . '/');

if (
    $sameOrigin &&
    $withinApplication &&
    $refererPath !== (string)($_SERVER['SCRIPT_NAME'] ?? '')
) {
    $destination = $refererPath;
    if (isset($referer['query']) && $referer['query'] !== '') {
        $destination .= '?' . $referer['query'];
    }
}

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Location: ' . $destination, true, 302);
exit();
