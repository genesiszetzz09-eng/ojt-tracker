<?php

require_once __DIR__ . '/db_connect.php';

$token = trim((string)($_GET['token'] ?? ''));
$message = trim((string)($_GET['message'] ?? ''));
$messageType = ($_GET['type'] ?? '') === 'success' ? 'success' : 'error';
$recovery = null;
$errorMessage = '';

if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
    $errorMessage = 'This recovery request is invalid. Request a new recovery code.';
} else {
    try {
        $recovery = getStudentsCollection()->findOne([
            'password_reset_token_hash' => hash('sha256', $token),
            'password_reset_expires_at' => [
                '$gt' => new MongoDB\BSON\UTCDateTime()
            ],
            'password_reset_attempts' => ['$lt' => 5]
        ], [
            'projection' => ['student_id' => 1, 'student_number' => 1]
        ]);

        if (!$recovery) {
            $errorMessage = 'This recovery request is invalid or expired. Request a new recovery code.';
        }
    } catch (Throwable $e) {
        error_log('Password recovery request lookup failed: ' . $e->getMessage());
        $errorMessage = 'Account recovery is temporarily unavailable. Please try again later.';
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password - OJTRACK</title>
    <style>
        * { box-sizing: border-box; font-family: Arial, Helvetica, sans-serif; }
        body {
            min-height: 100vh; margin: 0; padding: 20px; display: grid; place-items: center;
            background: linear-gradient(135deg, #145214, #eaf7ea 75%, #fff);
        }
        .container {
            width: min(100%, 440px); padding: 38px; border-radius: 20px; background: #fff;
            box-shadow: 0 18px 48px rgba(0, 0, 0, .18);
        }
        .logo { margin-bottom: 8px; color: #1f7a1f; font-size: 25px; font-weight: 800; text-align: center; }
        h1 { margin: 0 0 10px; color: #172417; font-size: 24px; text-align: center; }
        .subtitle { margin: 0 0 24px; color: #657265; font-size: 14px; line-height: 1.5; text-align: center; }
        .student {
            margin-bottom: 18px; padding: 11px; border-radius: 10px; background: #eaf5ea;
            color: #145214; font-size: 14px; text-align: center;
        }
        .error {
            margin-bottom: 18px; padding: 12px; border: 1px solid #efb5b5;
            border-radius: 9px; background: #fdeaea; color: #a52222; font-size: 13px; line-height: 1.5;
        }
        .notice {
            margin-bottom: 18px; padding: 12px; border-radius: 9px; font-size: 13px; line-height: 1.5;
        }
        .notice.error { border: 1px solid #efb5b5; background: #fdeaea; color: #a52222; }
        .notice.success { border: 1px solid #b8dfb8; background: #eaf7ea; color: #176317; }
        .input-group { margin-bottom: 17px; }
        label { display: block; margin-bottom: 7px; color: #263426; font-size: 13px; font-weight: 700; }
        input {
            width: 100%; height: 46px; padding: 0 13px; border: 1px solid #d6ded6;
            border-radius: 9px; font-size: 15px; outline: none;
        }
        input:focus { border-color: #1f7a1f; box-shadow: 0 0 0 3px rgba(31, 122, 31, .12); }
        button {
            width: 100%; height: 46px; border: 0; border-radius: 9px; background: #1f7a1f;
            color: #fff; font-size: 15px; font-weight: 700; cursor: pointer; transition: .2s;
        }
        button:hover { background: #145214; transform: translateY(-1px); }
        .back { margin-top: 19px; text-align: center; }
        .back a { color: #1f7a1f; font-size: 13px; font-weight: 700; text-decoration: none; }
        .back a:hover { text-decoration: underline; }
        @media (max-width: 480px) {
            body { padding: 14px; }
            .container { padding: 28px 20px; border-radius: 16px; }
            h1 { font-size: 21px; }
        }
    </style>
</head>
<body>
<main class="container">
    <div class="logo">OJTRACK SYSTEM</div>
    <h1>Create a New Password</h1>
    <p class="subtitle">Enter the six-digit recovery code sent to your registered email, then choose a new password.</p>

    <?php if ($message !== '' && $errorMessage === ''): ?>
        <div class="notice <?= htmlspecialchars($messageType, ENT_QUOTES, 'UTF-8') ?>" role="alert">
            <?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($errorMessage !== ''): ?>
        <div class="error" role="alert"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></div>
        <div class="back"><a href="forgot_password.php">Request a new recovery code</a></div>
    <?php else: ?>
        <div class="student">
            Student ID:
            <strong><?= htmlspecialchars(
                (string)($recovery['student_id'] ?? $recovery['student_number'] ?? ''),
                ENT_QUOTES,
                'UTF-8'
            ) ?></strong>
        </div>
        <form action="reset_password_process.php" method="POST" autocomplete="off">
            <input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">

            <div class="input-group">
                <label for="otp">Email recovery code</label>
                <input
                    id="otp"
                    type="text"
                    name="otp"
                    inputmode="numeric"
                    pattern="[0-9]{6}"
                    maxlength="6"
                    placeholder="Enter 6-digit code"
                    autocomplete="one-time-code"
                    required
                >
            </div>

            <div class="input-group">
                <label for="password">New password</label>
                <input id="password" type="password" name="password" minlength="8" autocomplete="new-password" required>
            </div>

            <div class="input-group">
                <label for="confirm_password">Confirm new password</label>
                <input id="confirm_password" type="password" name="confirm_password" minlength="8" autocomplete="new-password" required>
            </div>

            <button type="submit">Update Password</button>
        </form>
    <?php endif; ?>
</main>
</body>
</html>
