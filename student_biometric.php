<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/student_biometric_helpers.php';

$pending = $_SESSION['pending_student_biometric'] ?? null;
if (
    !is_array($pending) ||
    !in_array($pending['mode'] ?? '', ['enroll', 'authenticate'], true) ||
    !isset($pending['created_at']) ||
    !is_int($pending['created_at']) ||
    $pending['created_at'] < time() - 900
) {
    studentBiometricClearPending();
    header('Location: main_login.php');
    exit();
}

$mode = $pending['mode'];
$csrfToken = (string)($_SESSION['student_biometric_csrf'] ?? '');
if ($csrfToken === '') {
    studentBiometricClearPending();
    header('Location: main_login.php');
    exit();
}

$originError = '';
try {
    studentBiometricCurrentOrigin();
} catch (RuntimeException $e) {
    $originError = $e->getMessage();
}

$title = $mode === 'enroll' ? 'Set up your passkey' : 'Verify your passkey';
$description = $mode === 'enroll'
    ? 'Create a secure passkey for your student account. Your device may use a fingerprint, face recognition, or its screen lock PIN.'
    : 'Confirm your identity with the passkey registered to this student account.';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?> | OJTRACK</title>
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
            display: grid;
            place-items: center;
            padding: 24px;
            color: var(--text);
            background: linear-gradient(135deg, #eaf5ea, var(--background));
            font-family: "Segoe UI", Arial, sans-serif;
        }
        main {
            width: min(100%, 500px);
            padding: 40px;
            border: 1px solid var(--border);
            border-radius: 22px;
            background: #fff;
            box-shadow: 0 18px 55px rgba(13, 59, 13, .12);
            text-align: center;
        }
        .icon {
            width: 76px;
            height: 76px;
            margin: 0 auto 20px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: #eaf5ea;
            color: var(--green);
            font-size: 38px;
        }
        h1 { margin: 0 0 12px; color: var(--green-dark); font-size: 27px; }
        p { color: var(--muted); line-height: 1.65; }
        button {
            width: 100%;
            min-height: 50px;
            margin-top: 20px;
            border: 0;
            border-radius: 10px;
            background: var(--green);
            color: white;
            font-size: 16px;
            font-weight: 700;
            cursor: pointer;
        }
        button:disabled { cursor: wait; opacity: .7; }
        a { display: inline-block; margin-top: 18px; color: var(--green); }
        #status { min-height: 26px; margin: 15px 0 0; font-weight: 600; }
        #status.error { color: var(--error); }
        #status.success { color: var(--green); }
        .privacy-note { margin-top: 22px; font-size: 13px; }
        @media (max-width: 520px) { main { padding: 30px 22px; } }
    </style>
</head>
<body>
    <main>
        <div class="icon" aria-hidden="true"><?= $mode === 'enroll' ? '&#9678;' : '&#10003;' ?></div>
        <h1><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></h1>
        <p><?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?></p>
        <?php if ($originError !== ''): ?>
            <p id="status" class="error"><?= htmlspecialchars($originError, ENT_QUOTES, 'UTF-8') ?></p>
            <a href="main_login.php">Return to sign in</a>
        <?php else: ?>
            <button type="button" id="biometricButton">
                <?= $mode === 'enroll' ? 'Set up passkey' : 'Continue with passkey' ?>
            </button>
            <p id="status" role="status" aria-live="polite"></p>
            <p class="privacy-note">
                OJTRACK never receives or stores your fingerprint or face data. Your device verifies you and returns a cryptographic passkey.
            </p>
            <?php if ($mode === 'authenticate'): ?>
                <p class="privacy-note">If you lost this device, use password recovery to register a replacement passkey.</p>
            <?php endif; ?>
            <a href="main_login.php">Cancel and return to sign in</a>
        <?php endif; ?>
    </main>
    <?php if ($originError === ''): ?>
    <script>
        const mode = <?= json_encode($mode) ?>;
        const csrfToken = <?= json_encode($csrfToken) ?>;
        const button = document.getElementById('biometricButton');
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
            const response = await fetch('student_biometric_api.php?action=' + encodeURIComponent(action), {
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
                throw new Error(result.error || 'The biometric request failed.');
            }
            return result;
        }

        function preparePublicKeyOptions(options) {
            options.challenge = decodeBase64Url(options.challenge);
            if (options.user) {
                options.user.id = decodeBase64Url(options.user.id);
            }
            if (Array.isArray(options.allowCredentials)) {
                options.allowCredentials = options.allowCredentials.map(function (item) {
                    return { ...item, id: decodeBase64Url(item.id) };
                });
            }
            if (Array.isArray(options.excludeCredentials)) {
                options.excludeCredentials = options.excludeCredentials.map(function (item) {
                    return { ...item, id: decodeBase64Url(item.id) };
                });
            }
            return options;
        }

        function packCredential(credential) {
            const packed = {
                id: credential.id,
                rawId: encodeBase64Url(credential.rawId),
                type: credential.type,
                response: {
                    clientDataJSON: encodeBase64Url(credential.response.clientDataJSON)
                }
            };
            if (mode === 'enroll') {
                packed.response.attestationObject = encodeBase64Url(credential.response.attestationObject);
                if (typeof credential.response.getTransports === 'function') {
                    packed.response.transports = credential.response.getTransports();
                }
            } else {
                packed.response.authenticatorData = encodeBase64Url(credential.response.authenticatorData);
                packed.response.signature = encodeBase64Url(credential.response.signature);
                packed.response.userHandle = credential.response.userHandle
                    ? encodeBase64Url(credential.response.userHandle)
                    : null;
            }
            return packed;
        }

        button.addEventListener('click', async function () {
            if (!window.PublicKeyCredential || !navigator.credentials) {
                setStatus('This browser does not support passkeys. Try a current version of Chrome, Edge, Safari, or Firefox.', 'error');
                return;
            }

            button.disabled = true;
            setStatus(mode === 'enroll'
                ? 'Preparing secure passkey setup...'
                : 'Preparing passkey verification...');

            try {
                const optionsAction = mode === 'enroll' ? 'enroll-options' : 'authenticate-options';
                const optionsResult = await apiRequest(optionsAction);
                const publicKey = preparePublicKeyOptions(optionsResult.options);
                const credential = mode === 'enroll'
                    ? await navigator.credentials.create({ publicKey: publicKey })
                    : await navigator.credentials.get({ publicKey: publicKey });

                if (!credential) {
                    throw new Error('Your device did not return a passkey. Please try again.');
                }

                setStatus('Verifying your passkey…');
                const verifyAction = mode === 'enroll' ? 'enroll-verify' : 'authenticate-verify';
                const result = await apiRequest(verifyAction, {
                    credential: packCredential(credential)
                });
                setStatus(mode === 'enroll' ? 'Passkey set up successfully.' : 'Identity verified.');
                window.location.assign(result.redirect);
            } catch (error) {
                const message = error && error.name === 'NotAllowedError'
                    ? 'Passkey setup or verification was cancelled or timed out. Try again.'
                    : (error && error.message) || 'Passkey verification failed. Please try again.';
                setStatus(message, 'error');
                button.disabled = false;
            }
        });
    </script>
    <?php endif; ?>
</body>
</html>
