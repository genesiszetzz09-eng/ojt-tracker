<?php

function studentBiometricCredentials($student): array
{
    $credentials = $student['webauthn_credentials'] ?? [];
    if ($credentials instanceof Traversable) {
        return iterator_to_array($credentials, false);
    }

    return is_array($credentials) ? $credentials : [];
}

function studentBiometricBeginLogin($student, string $studentIdentity, bool $profileIncomplete): ?string
{
    $credentials = studentBiometricCredentials($student);
    $enrollmentRequired = filter_var(
        $student['biometric_enrollment_required'] ?? false,
        FILTER_VALIDATE_BOOLEAN
    );

    if ($credentials === [] && !$enrollmentRequired) {
        return null;
    }

    if (!isset($student['_id'])) {
        throw new RuntimeException('Student account is missing its database identifier.');
    }

    $_SESSION['pending_student_biometric'] = [
        'student_object_id' => (string)$student['_id'],
        'student_id' => $studentIdentity,
        'profile_incomplete' => $profileIncomplete,
        'mode' => $credentials === [] ? 'enroll' : 'authenticate',
        'created_at' => time()
    ];
    $_SESSION['student_biometric_csrf'] = bin2hex(random_bytes(32));
    unset($_SESSION['student_biometric_challenge']);

    return 'student_biometric.php';
}

function studentBiometricClearPending(): void
{
    unset(
        $_SESSION['pending_student_biometric'],
        $_SESSION['student_biometric_csrf'],
        $_SESSION['student_biometric_challenge']
    );
}

function studentBiometricCurrentOrigin(): array
{
    $httpHost = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    $parsedHost = parse_url('http://' . $httpHost);
    if (
        !is_array($parsedHost) ||
        isset($parsedHost['user']) ||
        isset($parsedHost['pass']) ||
        isset($parsedHost['path']) ||
        isset($parsedHost['query']) ||
        isset($parsedHost['fragment'])
    ) {
        throw new RuntimeException('The browser host is not valid for biometric authentication.');
    }

    $host = strtolower((string)($parsedHost['host'] ?? ''));
    $port = $parsedHost['port'] ?? null;
    $normalizedAuthority = $host . ($port !== null ? ':' . $port : '');

    if (
        $host === '' ||
        !hash_equals($normalizedAuthority, $httpHost) ||
        (!filter_var($host, FILTER_VALIDATE_IP) &&
            !preg_match('/^(localhost|(?:[a-z0-9-]+\.)*[a-z0-9-]+)$/', $host))
    ) {
        throw new RuntimeException('The browser host is not valid for biometric authentication.');
    }

    $isHttps = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    if (!$isHttps && $host !== 'localhost') {
        throw new RuntimeException(
            'Biometric authentication requires HTTPS. For local testing, open the site using http://localhost.'
        );
    }

    $scheme = $isHttps ? 'https' : 'http';
    $origin = $scheme . '://' . $host . ($port !== null ? ':' . $port : '');

    return [
        'rp_id' => $host,
        'origin' => $origin
    ];
}

function studentBiometricBase64UrlEncode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function studentBiometricBase64UrlDecode(string $value): string
{
    if ($value === '' || !preg_match('/^[A-Za-z0-9_-]+$/D', $value)) {
        throw new InvalidArgumentException('Invalid WebAuthn response encoding.');
    }

    $base64 = strtr($value, '-_', '+/');
    $base64 .= str_repeat('=', (4 - strlen($base64) % 4) % 4);
    $decoded = base64_decode($base64, true);
    if ($decoded === false) {
        throw new InvalidArgumentException('Invalid WebAuthn response encoding.');
    }

    return $decoded;
}

function studentBiometricFinishLogin($student): array
{
    $pending = $_SESSION['pending_student_biometric'] ?? null;
    if (!is_array($pending)) {
        throw new RuntimeException('The pending student login has expired.');
    }

    session_regenerate_id(true);
    $_SESSION['student_id'] = (string)$pending['student_id'];
    studentBiometricClearPending();

    $studentName = trim((string)(
        $student['full_name']
        ?? $student['fullname']
        ?? $student['name']
        ?? trim(
            (string)($student['first_name'] ?? '') . ' ' .
            (string)($student['middle_name'] ?? '') . ' ' .
            (string)($student['last_name'] ?? '')
        )
    ));
    if ($studentName === '') {
        $studentName = 'Student';
    }

    try {
        logAccountActivity(
            'student',
            $studentName,
            'Student Login',
            'Student signed in using a passkey.',
            (string)$pending['student_id']
        );
    } catch (Throwable $e) {
        error_log('Student passkey login activity could not be recorded: ' . $e->getMessage());
    }

    return [
        'redirect' => !empty($pending['profile_incomplete'])
            ? 'complete_student_profile.php'
            : 'students/Homepage.php'
    ];
}
