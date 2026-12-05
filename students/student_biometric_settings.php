<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../student_biometric_helpers.php';

$sessionStudentId = trim((string)($_SESSION['student_id'] ?? ''));
if ($sessionStudentId === '') {
    header('Location: ../main_login.php');
    exit();
}

try {
    $students = getStudentsCollection();
    $identityConditions = [];
    foreach (['student_number', 'student_id', 'studentId', 'studentID', 'id_number', 'school_id'] as $field) {
        $identityConditions[] = [$field => $sessionStudentId];
    }
    $student = $students->findOne(['$or' => $identityConditions]);
    if (!$student && preg_match('/^[a-f0-9]{24}$/i', $sessionStudentId)) {
        $student = $students->findOne([
            '_id' => new MongoDB\BSON\ObjectId($sessionStudentId)
        ]);
    }
    if (!$student) {
        throw new RuntimeException('The student account could not be found.');
    }
    if (isset($student['profile_completed']) && $student['profile_completed'] === false) {
        header('Location: ../complete_student_profile.php');
        exit();
    }
} catch (Throwable $e) {
    error_log('Student passkey settings page failed: ' . $e->getMessage());
    http_response_code(503);
    exit('Passkey settings are temporarily unavailable. Please try again later.');
}

$_SESSION['student_biometric_csrf'] = bin2hex(random_bytes(32));
$csrfToken = $_SESSION['student_biometric_csrf'];
$credentialCount = count(studentBiometricCredentials($student));
$updated = isset($_GET['updated']) && $_GET['updated'] === '1';

try {
    studentBiometricCurrentOrigin();
    $originError = '';
} catch (RuntimeException $e) {
    $originError = $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fingerprint &amp; PIN Settings | OJTRACK</title>
    <style>
        :root {
            --green: #145214;
            --green-dark: #0d3b0d;
            --text: #253525;
            --muted: #647064;
            --border: #dce8dc;
            --background: #f4f8f4;
            --error: #9c2525;
        }
        * { box-sizing: border-box; }
        body {
            min-height: 100vh;
            margin: 0;
            padding: 28px 16px;
            color: var(--text);
            background: linear-gradient(135deg, #eaf5ea, var(--background));
            font-family: "Segoe UI", Arial, sans-serif;
        }
        main {
            width: min(100%, 700px);
            margin: 0 auto;
            padding: 36px;
            border: 1px solid var(--border);
            border-radius: 20px;
            background: #fff;
            box-shadow: 0 18px 55px rgba(13, 59, 13, .12);
        }
        .eyebrow {
            margin: 0 0 8px;
            color: var(--green);
            font-size: 12px;
            font-weight: 800;
            letter-spacing: .08em;
            text-transform: uppercase;
        }
        h1 { margin: 0; color: var(--green-dark); font-size: clamp(24px, 5vw, 32px); }
        h2 { margin: 0 0 8px; color: var(--green-dark); font-size: 18px; }
        p { color: var(--muted); line-height: 1.65; }
        .card {
            margin-top: 22px;
            padding: 22px;
            border: 1px solid var(--border);
            border-radius: 14px;
            background: #fbfefb;
        }
        .status-pill {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            margin-top: 6px;
            padding: 6px 10px;
            border-radius: 999px;
            color: var(--green-dark);
            background: #e8f5e8;
            font-size: 12px;
            font-weight: 700;
        }
        .status-pill::before {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #258425;
            content: "";
        }
        label {
            display: block;
            margin-top: 15px;
            color: var(--text);
            font-size: 13px;
            font-weight: 700;
        }
        input {
            width: 100%;
            min-height: 46px;
            margin-top: 7px;
            padding: 10px 12px;
            border: 1px solid #cbd9cb;
            border-radius: 9px;
            color: var(--text);
            font: inherit;
        }
        input:focus-visible {
            border-color: #287528;
            outline: 3px solid rgba(40,117,40,.2);
        }
        button {
            min-height: 46px;
            margin-top: 14px;
            padding: 10px 16px;
            border: 0;
            border-radius: 9px;
            color: #fff;
            background: var(--green);
            font: inherit;
            font-weight: 700;
            cursor: pointer;
        }
        button:hover:not(:disabled) { background: var(--green-dark); }
        button:disabled { cursor: not-allowed; opacity: .55; }
        .secondary-button {
            color: var(--green-dark);
            background: #e8f5e8;
        }
        .secondary-button:hover:not(:disabled) { background: #d8ecd8; }
        #status { min-height: 24px; margin: 12px 0 0; font-size: 13px; font-weight: 600; }
        #status.error { color: var(--error); }
        #status.success { color: var(--green); }
        .notice {
            padding: 12px 14px;
            border-radius: 9px;
            color: var(--green-dark);
            background: #eaf7ea;
            font-size: 13px;
        }
        .error-notice { color: var(--error); background: #fff1f1; }
        details {
            margin-top: 14px;
            padding: 13px 15px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: #fff;
        }
        summary { color: var(--green-dark); font-weight: 700; cursor: pointer; }
        details li { margin: 8px 0; color: var(--muted); line-height: 1.5; }
        .actions { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
        .back-link { color: var(--green); font-weight: 700; text-decoration: none; }
        .back-link:hover { text-decoration: underline; }
        .small-note { margin-bottom: 0; font-size: 12px; }
        [hidden] { display: none !important; }
        @media (max-width: 560px) {
            main { padding: 25px 19px; }
            .card { padding: 18px; }
            .actions button { width: 100%; }
        }
    </style>
</head>
<body>
    <main>
        <p class="eyebrow">Student account security</p>
        <h1>Fingerprint &amp; PIN settings</h1>
        <p>Manage the passkey this account uses when you sign in. Your fingerprint, face, or device PIN stays on your device; OJTRACK never receives or stores it.</p>

        <?php if ($updated): ?>
            <p class="notice" role="status">Your OJTRACK passkey was replaced successfully. Use the new passkey the next time you sign in.</p>
        <?php endif; ?>

        <section class="card" aria-labelledby="passkeyHeading">
            <h2 id="passkeyHeading">OJTRACK passkey</h2>
            <p class="status-pill">
                <?= $credentialCount > 0
                    ? htmlspecialchars((string)$credentialCount, ENT_QUOTES, 'UTF-8') . ' passkey' . ($credentialCount === 1 ? '' : 's') . ' registered'
                    : 'No passkey registered' ?>
            </p>
            <p>Register a new passkey on this device to replace the passkey currently linked to your account. Your device will ask you to verify using an available fingerprint, face, or screen-lock PIN.</p>

            <?php if ($originError !== ''): ?>
                <p class="notice error-notice"><?= htmlspecialchars($originError, ENT_QUOTES, 'UTF-8') ?></p>
            <?php else: ?>
                <div id="passwordStep">
                    <label for="currentPassword">Confirm your current account password</label>
                    <input
                        id="currentPassword"
                        type="password"
                        autocomplete="current-password"
                        required
                    >
                    <button type="button" id="authorizeButton">Continue</button>
                </div>
                <div id="registerStep" hidden>
                    <p class="notice">Password confirmed. Continue to let your device register the replacement passkey.</p>
                    <div class="actions">
                        <button type="button" id="registerButton">Register replacement passkey</button>
                        <button type="button" class="secondary-button" id="cancelButton">Cancel</button>
                    </div>
                </div>
                <p id="status" role="status" aria-live="polite"></p>
            <?php endif; ?>
            <p class="small-note">Your current passkey remains active unless the new passkey is registered successfully.</p>
        </section>

        <section class="card" aria-labelledby="devicePinHeading">
            <h2 id="devicePinHeading">Change your device fingerprint or PIN</h2>
            <p>A website cannot change your fingerprint enrollment or device PIN. Those are controlled by your device and never sent to OJTRACK. Make changes in your device’s security settings, then register a replacement OJTRACK passkey above if needed.</p>
            <details>
                <summary>Show where to update it on your device</summary>
                <ul>
                    <li><strong>Windows:</strong> Settings → Accounts → Sign-in options → Fingerprint recognition or PIN (Windows Hello).</li>
                    <li><strong>iPhone or iPad:</strong> Settings → Face ID &amp; Passcode or Touch ID &amp; Passcode.</li>
                    <li><strong>Android:</strong> Settings → Security and privacy (or Security) → Device unlock / Fingerprint.</li>
                </ul>
                <p class="small-note">Menu names vary by device model and software version. Change and verify the device unlock method there; do not enter your device PIN on this page.</p>
            </details>
        </section>

        <div class="actions" style="margin-top: 20px">
            <a class="back-link" href="Homepage.php">← Back to student home</a>
        </div>
    </main>
    <?php if ($originError === ''): ?>
    <script>
        const csrfToken = <?= json_encode(
            $csrfToken,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        ) ?>;
        const passwordStep = document.getElementById('passwordStep');
        const registerStep = document.getElementById('registerStep');
        const currentPassword = document.getElementById('currentPassword');
        const authorizeButton = document.getElementById('authorizeButton');
        const registerButton = document.getElementById('registerButton');
        const cancelButton = document.getElementById('cancelButton');
        const statusText = document.getElementById('status');

        function setStatus(message, type) {
            statusText.textContent = message;
            statusText.className = type || '';
        }

        function decodeBase64Url(value) {
            const base64 = value.replace(/-/g, '+').replace(/_/g, '/');
            const padded = base64 + '='.repeat((4 - base64.length % 4) % 4);
            const binary = atob(padded);
            const bytes = new Uint8Array(binary.length);
            for (let index = 0; index < binary.length; index += 1) {
                bytes[index] = binary.charCodeAt(index);
            }
            return bytes;
        }

        function encodeBase64Url(buffer) {
            const bytes = new Uint8Array(buffer);
            let binary = '';
            for (let index = 0; index < bytes.length; index += 1) {
                binary += String.fromCharCode(bytes[index]);
            }
            return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
        }

        async function apiRequest(action, body) {
            const response = await fetch('../student_biometric_api.php?action=' + encodeURIComponent(action), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify(body || {})
            });
            const result = await response.json();
            if (!response.ok) {
                throw new Error(result.error || 'The passkey request failed.');
            }
            return result;
        }

        function preparePublicKeyOptions(options) {
            options.challenge = decodeBase64Url(options.challenge);
            options.user.id = decodeBase64Url(options.user.id);
            options.excludeCredentials = (options.excludeCredentials || []).map(function (item) {
                return { ...item, id: decodeBase64Url(item.id) };
            });
            return options;
        }

        authorizeButton.addEventListener('click', async function () {
            const password = currentPassword.value;
            if (!password) {
                setStatus('Enter your current account password to continue.', 'error');
                currentPassword.focus();
                return;
            }

            authorizeButton.disabled = true;
            setStatus('Confirming your account password...');
            try {
                await apiRequest('manage-authorize', { password: password });
                currentPassword.value = '';
                passwordStep.hidden = true;
                registerStep.hidden = false;
                setStatus('');
            } catch (error) {
                setStatus(error.message || 'Password confirmation failed.', 'error');
            } finally {
                authorizeButton.disabled = false;
            }
        });

        cancelButton.addEventListener('click', function () {
            window.location.assign('Homepage.php');
        });

        registerButton.addEventListener('click', async function () {
            if (!window.PublicKeyCredential || !navigator.credentials) {
                setStatus('This browser does not support passkeys. Try a current version of Chrome, Edge, Safari, or Firefox.', 'error');
                return;
            }

            registerButton.disabled = true;
            cancelButton.disabled = true;
            setStatus('Preparing passkey registration...');
            try {
                const optionsResult = await apiRequest('manage-enroll-options');
                const publicKey = preparePublicKeyOptions(optionsResult.options);
                const credential = await navigator.credentials.create({ publicKey: publicKey });
                if (!credential) {
                    throw new Error('Your device did not return a passkey. Please try again.');
                }

                setStatus('Verifying the replacement passkey...');
                const result = await apiRequest('manage-enroll-verify', {
                    credential: {
                        id: credential.id,
                        rawId: encodeBase64Url(credential.rawId),
                        type: credential.type,
                        response: {
                            clientDataJSON: encodeBase64Url(credential.response.clientDataJSON),
                            attestationObject: encodeBase64Url(credential.response.attestationObject)
                        }
                    }
                });
                setStatus('Passkey updated successfully.', 'success');
                window.location.assign(result.redirect);
            } catch (error) {
                const message = error && error.name === 'NotAllowedError'
                    ? 'Passkey registration was cancelled or timed out. Your current passkey is unchanged.'
                    : (error && error.message) || 'Passkey registration failed. Your current passkey is unchanged.';
                setStatus(message, 'error');
                registerButton.disabled = false;
                cancelButton.disabled = false;
            }
        });
    </script>
    <?php endif; ?>
</body>
</html>
