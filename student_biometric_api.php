<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/student_biometric_helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function studentBiometricJsonResponse(array $body, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit();
}

function studentBiometricReadJsonRequest(): array
{
    $rawBody = file_get_contents('php://input');
    if (!is_string($rawBody) || $rawBody === '') {
        throw new InvalidArgumentException('A JSON request body is required.');
    }
    if (strlen($rawBody) > 1048576) {
        throw new InvalidArgumentException('The passkey response is too large.');
    }

    $body = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($body)) {
        throw new InvalidArgumentException('The request body must be a JSON object.');
    }

    return $body;
}

function studentBiometricValidateClientOrigin(string $clientDataJson, string $expectedOrigin): void
{
    $clientData = json_decode($clientDataJson, true, 512, JSON_THROW_ON_ERROR);
    if (
        !is_array($clientData) ||
        !is_string($clientData['origin'] ?? null) ||
        ($clientData['crossOrigin'] ?? false) === true ||
        (isset($clientData['topOrigin']) && $clientData['topOrigin'] !== $expectedOrigin) ||
        !hash_equals($expectedOrigin, $clientData['origin'])
    ) {
        throw new RuntimeException('The WebAuthn response came from an unexpected browser origin.');
    }
}

function studentBiometricLoadPendingStudent(array $pending)
{
    $objectId = (string)($pending['student_object_id'] ?? '');
    if (!preg_match('/^[a-f0-9]{24}$/i', $objectId)) {
        throw new RuntimeException('The pending student account could not be identified.');
    }

    $students = getStudentsCollection();
    $student = $students->findOne([
        '_id' => new MongoDB\BSON\ObjectId($objectId)
    ]);
    if (!$student) {
        throw new RuntimeException('The pending student account no longer exists.');
    }

    return [$students, $student];
}

function studentBiometricLoadAuthenticatedStudent(): array
{
    $sessionIdentity = trim((string)($_SESSION['student_id'] ?? ''));
    if ($sessionIdentity === '') {
        throw new RuntimeException('Sign in to your student account before changing its passkey.');
    }

    $students = getStudentsCollection();
    $identityConditions = [];
    foreach (['student_number', 'student_id', 'studentId', 'studentID', 'id_number', 'school_id'] as $field) {
        $identityConditions[] = [$field => $sessionIdentity];
    }
    $student = $students->findOne(['$or' => $identityConditions]);
    if (!$student && preg_match('/^[a-f0-9]{24}$/i', $sessionIdentity)) {
        $student = $students->findOne([
            '_id' => new MongoDB\BSON\ObjectId($sessionIdentity)
        ]);
    }
    if (!$student || !isset($student['_id'])) {
        throw new RuntimeException('The signed-in student account could not be found.');
    }

    return [$students, $student, $sessionIdentity];
}

function studentBiometricChallengeFor(string $mode, array $pending): array
{
    $challenge = $_SESSION['student_biometric_challenge'] ?? null;
    if (
        !is_array($challenge) ||
        ($challenge['mode'] ?? '') !== $mode ||
        ($challenge['student_object_id'] ?? '') !== ($pending['student_object_id'] ?? '') ||
        !is_string($challenge['value'] ?? null) ||
        !is_string($challenge['origin'] ?? null) ||
        !is_string($challenge['rp_id'] ?? null) ||
        !is_int($challenge['expires_at'] ?? null) ||
        $challenge['expires_at'] < time()
    ) {
        unset($_SESSION['student_biometric_challenge']);
        throw new RuntimeException('This biometric request has expired. Start again.');
    }

    unset($_SESSION['student_biometric_challenge']);
    return $challenge;
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        studentBiometricJsonResponse(['error' => 'POST is required.'], 405);
    }

    $action = (string)($_GET['action'] ?? '');
    $isManageAction = in_array(
        $action,
        ['manage-authorize', 'manage-enroll-options', 'manage-enroll-verify'],
        true
    );
    if ($isManageAction) {
        if (!isset($_SESSION['student_id'])) {
            studentBiometricJsonResponse(['error' => 'Sign in to your student account before changing its passkey.'], 401);
        }
        try {
            [, $authenticatedStudent, $sessionIdentity] = studentBiometricLoadAuthenticatedStudent();
        } catch (Throwable $e) {
            error_log('Student passkey settings account lookup failed: ' . $e->getMessage());
            studentBiometricJsonResponse(['error' => 'The signed-in student account could not be verified. Sign in again.'], 401);
        }
        if (isset($authenticatedStudent['profile_completed']) && $authenticatedStudent['profile_completed'] === false) {
            studentBiometricJsonResponse(['error' => 'Complete your student profile before changing passkey settings.'], 403);
        }
        $pending = [
            'student_object_id' => (string)$authenticatedStudent['_id'],
            'student_id' => $sessionIdentity,
            'mode' => 'manage-enroll',
            'created_at' => time()
        ];
    } else {
        $pending = $_SESSION['pending_student_biometric'] ?? null;
        if (
            !is_array($pending) ||
            !isset($pending['created_at']) ||
            !is_int($pending['created_at']) ||
            $pending['created_at'] < time() - 900
        ) {
            studentBiometricClearPending();
            studentBiometricJsonResponse(['error' => 'Your pending sign-in has expired. Please sign in again.'], 401);
        }
    }
    $csrfToken = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $sessionToken = (string)($_SESSION['student_biometric_csrf'] ?? '');
    if ($csrfToken === '' || $sessionToken === '' || !hash_equals($sessionToken, $csrfToken)) {
        studentBiometricJsonResponse(['error' => 'The security check failed. Reload the page and try again.'], 403);
    }

    $actionConfiguration = [
        'enroll-options' => ['mode' => 'enroll', 'operation' => 'options'],
        'enroll-verify' => ['mode' => 'enroll', 'operation' => 'verify'],
        'authenticate-options' => ['mode' => 'authenticate', 'operation' => 'options'],
        'authenticate-verify' => ['mode' => 'authenticate', 'operation' => 'verify'],
        'manage-authorize' => ['mode' => 'manage-enroll', 'operation' => 'authorize'],
        'manage-enroll-options' => ['mode' => 'manage-enroll', 'operation' => 'options'],
        'manage-enroll-verify' => ['mode' => 'manage-enroll', 'operation' => 'verify']
    ][$action] ?? null;
    if (
        !is_array($actionConfiguration) ||
        ($pending['mode'] ?? '') !== $actionConfiguration['mode']
    ) {
        studentBiometricJsonResponse(['error' => 'This biometric action is not available for the current sign-in.'], 403);
    }

    [$students, $student] = studentBiometricLoadPendingStudent($pending);
    $credentials = studentBiometricCredentials($student);
    $mode = $actionConfiguration['mode'];

    if ($mode === 'enroll') {
        $enrollmentRequired = filter_var(
            $student['biometric_enrollment_required'] ?? false,
            FILTER_VALIDATE_BOOLEAN
        );
        if (!$enrollmentRequired || $credentials !== []) {
            studentBiometricJsonResponse(['error' => 'This account is not awaiting passkey enrollment. Sign in again.'], 409);
        }
    } elseif ($mode === 'manage-enroll') {
        if (isset($student['profile_completed']) && $student['profile_completed'] === false) {
            studentBiometricJsonResponse(['error' => 'Complete your student profile before changing passkey settings.'], 403);
        }
    } elseif ($credentials === []) {
        studentBiometricJsonResponse(['error' => 'No passkey is registered for this account. Use password recovery to enroll again.'], 409);
    }

    if ($mode === 'manage-enroll' && $actionConfiguration['operation'] !== 'authorize') {
        $authorization = $_SESSION['student_biometric_manage_authorized'] ?? null;
        if (
            !is_array($authorization) ||
            ($authorization['student_object_id'] ?? '') !== (string)$pending['student_object_id'] ||
            !is_int($authorization['authorized_at'] ?? null) ||
            $authorization['authorized_at'] < time() - 300
        ) {
            unset($_SESSION['student_biometric_manage_authorized']);
            studentBiometricJsonResponse(['error' => 'Confirm your account password before changing your passkey.'], 403);
        }
    }

    if ($actionConfiguration['operation'] === 'authorize') {
        $body = studentBiometricReadJsonRequest();
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';
        $storedPassword = (string)(
            $student['password']
            ?? $student['password_hash']
            ?? $student['passwordHash']
            ?? ''
        );
        if (
            $password === '' ||
            $storedPassword === '' ||
            (
                !password_verify($password, $storedPassword) &&
                !hash_equals($storedPassword, $password)
            )
        ) {
            studentBiometricJsonResponse(['error' => 'The current account password is incorrect.'], 403);
        }

        $_SESSION['student_biometric_manage_authorized'] = [
            'student_object_id' => (string)$pending['student_object_id'],
            'authorized_at' => time()
        ];
        studentBiometricJsonResponse(['ok' => true]);
    }

    if ($actionConfiguration['operation'] === 'options') {
        $originContext = studentBiometricCurrentOrigin();
        $webAuthn = new lbuchs\WebAuthn\WebAuthn(
            'OJTRACK Student Accounts',
            $originContext['rp_id'],
            ['none'],
            true
        );

        if ($mode === 'enroll' || $mode === 'manage-enroll') {
            $studentObjectId = (string)$pending['student_object_id'];
            $userId = substr(hash('sha256', 'ojtrack-student:' . $studentObjectId, true), 0, 32);
            $email = trim((string)($student['email_address'] ?? $student['email'] ?? 'student'));
            $displayName = trim((string)(
                $student['full_name']
                ?? $student['fullname']
                ?? $student['name']
                ?? $email
            ));
            $excludedCredentialIds = [];
            if ($mode === 'manage-enroll') {
                foreach ($credentials as $existingCredential) {
                    $excludedCredentialIds[] = studentBiometricBase64UrlDecode(
                        (string)($existingCredential['id'] ?? '')
                    );
                }
            }
            $args = $webAuthn->getCreateArgs(
                $userId,
                $email !== '' ? $email : 'student',
                $displayName !== '' ? $displayName : 'Student',
                240,
                true,
                true,
                false,
                $excludedCredentialIds
            );
        } else {
            $credentialIds = [];
            foreach ($credentials as $credential) {
                $storedId = (string)($credential['id'] ?? '');
                $credentialIds[] = studentBiometricBase64UrlDecode($storedId);
            }
            $args = $webAuthn->getGetArgs(
                $credentialIds,
                240,
                false,
                false,
                false,
                false,
                true,
                true
            );
        }

        $_SESSION['student_biometric_challenge'] = [
            'mode' => $mode,
            'student_object_id' => (string)$pending['student_object_id'],
            'value' => $webAuthn->getChallenge()->getBinaryString(),
            'rp_id' => $originContext['rp_id'],
            'origin' => $originContext['origin'],
            'expires_at' => time() + 240
        ];

        studentBiometricJsonResponse(['options' => $args->publicKey]);
    }

    $body = studentBiometricReadJsonRequest();
    $credential = $body['credential'] ?? null;
    if (!is_array($credential) || !is_array($credential['response'] ?? null)) {
        throw new InvalidArgumentException('The browser returned an incomplete passkey response.');
    }

    foreach (['id', 'rawId', 'type'] as $requiredField) {
        if (!is_string($credential[$requiredField] ?? null)) {
            throw new InvalidArgumentException('The browser returned an incomplete passkey response.');
        }
    }
    if ($credential['type'] !== 'public-key') {
        throw new InvalidArgumentException('The browser returned an unsupported credential type.');
    }

    $rawId = studentBiometricBase64UrlDecode($credential['rawId']);
    if (!hash_equals(studentBiometricBase64UrlEncode($rawId), $credential['id'])) {
        throw new InvalidArgumentException('The passkey identifier is invalid.');
    }

    $clientDataJson = studentBiometricBase64UrlDecode(
        (string)($credential['response']['clientDataJSON'] ?? '')
    );
    $challenge = studentBiometricChallengeFor($mode, $pending);
    studentBiometricValidateClientOrigin($clientDataJson, $challenge['origin']);

    $webAuthn = new lbuchs\WebAuthn\WebAuthn(
        'OJTRACK Student Accounts',
        $challenge['rp_id'],
        ['none'],
        true
    );

    if ($mode === 'enroll' || $mode === 'manage-enroll') {
        $attestationObject = studentBiometricBase64UrlDecode(
            (string)($credential['response']['attestationObject'] ?? '')
        );
        $createdCredential = $webAuthn->processCreate(
            $clientDataJson,
            $attestationObject,
            $challenge['value'],
            true,
            true,
            false,
            false
        );

        if (
            !is_string($createdCredential->credentialId ?? null) ||
            !hash_equals($rawId, $createdCredential->credentialId) ||
            !is_string($createdCredential->credentialPublicKey ?? null) ||
            $createdCredential->credentialPublicKey === ''
        ) {
            throw new RuntimeException('The passkey registration could not be verified.');
        }

        $newCredential = [
            'id' => studentBiometricBase64UrlEncode($createdCredential->credentialId),
            'public_key' => $createdCredential->credentialPublicKey,
            'signature_counter' => (int)($createdCredential->signatureCounter ?? 0),
            'created_at' => new MongoDB\BSON\UTCDateTime()
        ];
        $objectId = new MongoDB\BSON\ObjectId((string)$pending['student_object_id']);
        if ($mode === 'manage-enroll') {
            $result = $students->updateOne(
                ['_id' => $objectId],
                [
                    '$set' => [
                        'webauthn_credentials' => [$newCredential],
                        'biometric_enrollment_required' => false,
                        'biometric_enrolled_at' => new MongoDB\BSON\UTCDateTime()
                    ]
                ]
            );
        } else {
            $result = $students->updateOne(
                [
                    '_id' => $objectId,
                    'biometric_enrollment_required' => true,
                    '$or' => [
                        ['webauthn_credentials' => ['$exists' => false]],
                        ['webauthn_credentials' => []]
                    ]
                ],
                [
                    '$push' => ['webauthn_credentials' => $newCredential],
                    '$set' => [
                        'biometric_enrollment_required' => false,
                        'biometric_enrolled_at' => new MongoDB\BSON\UTCDateTime()
                    ]
                ]
            );
        }
        if ($result->getModifiedCount() !== 1) {
            throw new RuntimeException('The account changed during passkey enrollment. Sign in again.');
        }
        if ($mode === 'manage-enroll') {
            unset($_SESSION['student_biometric_manage_authorized']);
        }
    } else {
        $credentialId = studentBiometricBase64UrlEncode($rawId);
        $storedCredential = null;
        foreach ($credentials as $candidate) {
            if (hash_equals((string)($candidate['id'] ?? ''), $credentialId)) {
                $storedCredential = $candidate;
                break;
            }
        }
        if (!$storedCredential) {
            throw new RuntimeException('This passkey is not registered to the student account.');
        }

        $userHandle = $credential['response']['userHandle'] ?? null;
        if (is_string($userHandle) && $userHandle !== '') {
            $expectedUserHandle = substr(
                hash('sha256', 'ojtrack-student:' . (string)$pending['student_object_id'], true),
                0,
                32
            );
            if (!hash_equals($expectedUserHandle, studentBiometricBase64UrlDecode($userHandle))) {
                throw new RuntimeException('The passkey belongs to a different student account.');
            }
        }

        $authenticatorData = studentBiometricBase64UrlDecode(
            (string)($credential['response']['authenticatorData'] ?? '')
        );
        $signature = studentBiometricBase64UrlDecode(
            (string)($credential['response']['signature'] ?? '')
        );
        $previousCounter = (int)($storedCredential['signature_counter'] ?? 0);
        $webAuthn->processGet(
            $clientDataJson,
            $authenticatorData,
            $signature,
            (string)($storedCredential['public_key'] ?? ''),
            $challenge['value'],
            $previousCounter,
            true,
            true
        );

        $nextCounter = $webAuthn->getSignatureCounter();
        if ($nextCounter !== null && $nextCounter > $previousCounter) {
            $result = $students->updateOne(
                [
                    '_id' => new MongoDB\BSON\ObjectId((string)$pending['student_object_id']),
                    'webauthn_credentials' => [
                        '$elemMatch' => [
                            'id' => $credentialId,
                            'signature_counter' => $previousCounter
                        ]
                    ]
                ],
                ['$set' => ['webauthn_credentials.$.signature_counter' => $nextCounter]]
            );
            if ($result->getModifiedCount() !== 1) {
                throw new RuntimeException('The passkey counter changed during sign-in. Please try again.');
            }
        }
    }

    if ($mode === 'manage-enroll') {
        studentBiometricJsonResponse([
            'ok' => true,
            'redirect' => 'student_biometric_settings.php?updated=1'
        ]);
    }

    $completion = studentBiometricFinishLogin($student);
    studentBiometricJsonResponse([
        'ok' => true,
        'redirect' => $completion['redirect']
    ]);
} catch (InvalidArgumentException $e) {
    studentBiometricJsonResponse(['error' => $e->getMessage()], 400);
} catch (JsonException $e) {
    studentBiometricJsonResponse(['error' => 'The browser returned invalid passkey data. Reload the page and try again.'], 400);
} catch (Throwable $e) {
    error_log('Student WebAuthn operation failed: ' . $e->getMessage());
    studentBiometricJsonResponse([
        'error' => 'Biometric verification could not be completed. Please try again or contact support.'
    ], 500);
}
