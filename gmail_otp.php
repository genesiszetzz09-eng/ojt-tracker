<?php

/**
 * =========================================================
 * OJTRACK - GMAIL EMAIL SENDER
 * =========================================================
 *
 * Sends verification, recovery, and temporary-password emails
 * using the Gmail API + OAuth 2.0 Refresh Token.
 *
 * Required .env values:
 *
 * GMAIL_CLIENT_ID=
 * GMAIL_CLIENT_SECRET=
 * GMAIL_REFRESH_TOKEN=
 * GMAIL_SENDER_EMAIL=
 *
 * =========================================================
 */


/**
 * Convert a string to Gmail-safe Base64 URL encoding.
 */
function gmailBase64UrlEncode(string $value): string
{
    return rtrim(
        strtr(
            base64_encode($value),
            '+/',
            '-_'
        ),
        '='
    );
}


/**
 * Check required Gmail settings.
 */
function gmailMissingSettings(): array
{
    $missing = [];

    foreach (
        [
            'GMAIL_CLIENT_ID',
            'GMAIL_CLIENT_SECRET',
            'GMAIL_REFRESH_TOKEN',
            'GMAIL_SENDER_EMAIL'
        ] as $name
    ) {
        if (!getenv($name)) {
            $missing[] = $name;
        }
    }

    return $missing;
}


/**
 * Escape HTML safely.
 */
function gmailEscape(string $value): string
{
    return htmlspecialchars(
        $value,
        ENT_QUOTES | ENT_HTML5,
        'UTF-8'
    );
}


/**
 * Send an OJTRACK verification, recovery, or temporary credential email.
 */
function sendGmailOtp(
    string $recipient,
    string $otp,
    string $purpose = 'verification',
    string $accountRole = ''
): void
{
    /*
    =========================================================
    GET ENVIRONMENT VARIABLES
    =========================================================
    */

    $clientId = getenv('GMAIL_CLIENT_ID');
    $clientSecret = getenv('GMAIL_CLIENT_SECRET');
    $refreshToken = getenv('GMAIL_REFRESH_TOKEN');
    $sender = getenv('GMAIL_SENDER_EMAIL');


    /*
    =========================================================
    CHECK REQUIRED SETTINGS
    =========================================================
    */

    $missing = gmailMissingSettings();

    if (!empty($missing)) {
        throw new RuntimeException(
            'Missing .env value(s): ' . implode(', ', $missing)
        );
    }


    /*
    =========================================================
    VALIDATE CLIENT SECRET
    =========================================================
    */

    if (str_starts_with($clientSecret, '****')) {
        throw new RuntimeException(
            'GMAIL_CLIENT_SECRET is masked or incomplete. ' .
            'Copy the full client secret from Google Cloud Console.'
        );
    }


    /*
    =========================================================
    VALIDATE REFRESH TOKEN
    =========================================================
    */

    if (str_starts_with($refreshToken, 'ya29.')) {
        throw new RuntimeException(
            'GMAIL_REFRESH_TOKEN contains an access token. ' .
            'Generate and copy a refresh token instead.'
        );
    }


    /*
    =========================================================
    GET ACCESS TOKEN FROM GOOGLE
    =========================================================
    */

    $httpOptions = [
        'http' => [
            'method' => 'POST',
            'timeout' => 15,
            'ignore_errors' => true,

            'header' =>
                "Content-Type: application/x-www-form-urlencoded\r\n",

            'content' => http_build_query([
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'refresh_token' => $refreshToken,
                'grant_type' => 'refresh_token'
            ])
        ]
    ];


    $tokenContext = stream_context_create($httpOptions);


    $tokenResponse = @file_get_contents(
        'https://oauth2.googleapis.com/token',
        false,
        $tokenContext
    );


    $tokenData = json_decode(
        $tokenResponse ?: '',
        true
    );


    /*
    =========================================================
    CHECK ACCESS TOKEN
    =========================================================
    */

    if (
        empty($tokenData) ||
        empty($tokenData['access_token'])
    ) {

        $responseHeaders = $http_response_header ?? [];

        $status = 'no response';

        if (
            isset($responseHeaders[0]) &&
            preg_match(
                '/\s(\d{3})\s/',
                $responseHeaders[0],
                $matches
            )
        ) {
            $status = 'HTTP ' . $matches[1];
        }


        $oauthError = $tokenData['error'] ?? '';

        if ($oauthError === 'invalid_grant') {
            throw new RuntimeException(
                'Google rejected the Gmail refresh token (invalid_grant). ' .
                'Reauthorize Gmail and create a new refresh token using the same OAuth client ID and secret.'
            );
        }

        if ($oauthError === 'invalid_client') {
            throw new RuntimeException(
                'Google rejected the Gmail OAuth client (invalid_client). ' .
                'Check that GMAIL_CLIENT_ID and GMAIL_CLIENT_SECRET belong to the same OAuth client.'
            );
        }

        $reason = $tokenData['error_description']
            ?? ($oauthError !== '' ? $oauthError : $status);

        throw new RuntimeException(
            'Unable to obtain a Gmail OAuth access token (' . $reason . '). ' .
            'Check the Gmail OAuth client ID, client secret, refresh token, and OAuth consent configuration.'
        );
    }


    /*
    =========================================================
    PREPARE OTP
    =========================================================
    */

    $safeOtp = gmailEscape($otp);
    $safeRecipient = gmailEscape($recipient);
    $safeSender = gmailEscape($sender);
    $isPasswordRecovery = $purpose === 'password_recovery';
    $isTemporaryPassword = $purpose === 'temporary_password';
    if ($isTemporaryPassword) {
        $roleLabel = trim($accountRole) !== '' ? trim($accountRole) : 'OJTRACK';
        $emailSubject = 'OJTRACK Temporary Account Password';
        $emailWelcome = 'Your OJTRACK Account Is Ready';
        $emailDescription = 'A ' . $roleLabel . ' account was created for you. Sign in with the temporary password below. You must replace it immediately before using the system.';
        $emailCodeLabel = 'Temporary Password';
        $emailExpiration = 'Change this password immediately after signing in.';
        $emailSecurityText = 'This temporary password is for your first sign-in only. Change it immediately and do not share it.';
        $emailFooterText = 'If you were not expecting an OJTRACK account, contact the Director/OJT Head.';
    } else {
        $emailSubject = $isPasswordRecovery
            ? 'OJTRACK Password Recovery Code'
            : 'OJTRACK Verification Code';
        $emailWelcome = $isPasswordRecovery
            ? 'Reset Your Password'
            : 'Verify Your Account';
        $emailDescription = $isPasswordRecovery
            ? 'We received a request to reset your OJTRACK password. Use the recovery code below to continue securely.'
            : 'Hello! We received a request to verify your OJTRACK account. Use the verification code below to continue securely.';
        $emailCodeLabel = $isPasswordRecovery
            ? 'Your Password Recovery Code'
            : 'Your Verification Code';
        $emailExpiration = 'Expires in 10 minutes.';
        $emailSecurityText = 'Never share this verification code with anyone. OJTRACK staff will never ask you for your OTP or password.';
        $emailFooterText = 'If you did not request this verification code, you can safely ignore this email.';
    }
    $safeEmailSubject = gmailEscape($emailSubject);
    $safeEmailWelcome = gmailEscape($emailWelcome);
    $safeEmailDescription = gmailEscape($emailDescription);
    $safeEmailCodeLabel = gmailEscape($emailCodeLabel);
    $safeEmailExpiration = gmailEscape($emailExpiration);
    $safeEmailSecurityText = gmailEscape($emailSecurityText);
    $safeEmailFooterText = gmailEscape($emailFooterText);
    $credentialClass = $isTemporaryPassword ? ' temporary-password' : '';


    /*
    =========================================================
    HTML EMAIL
    =========================================================
    */

    $htmlMessage = <<<HTML
<!DOCTYPE html>

<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport"
      content="width=device-width, initial-scale=1.0">

<title>{$safeEmailSubject}</title>

<style>

    /*
    =========================================================
    GENERAL
    =========================================================
    */

    body {
        margin: 0;
        padding: 0;
        background: #f1f7f1;
        font-family:
            Arial,
            Helvetica,
            sans-serif;
        color: #263326;
    }


    .email-wrapper {
        width: 100%;
        padding: 40px 15px;
        box-sizing: border-box;
    }


    .email-container {
        max-width: 600px;
        margin: 0 auto;
        background: #ffffff;
        border-radius: 20px;
        overflow: hidden;

        box-shadow:
            0 12px 35px rgba(20, 82, 20, 0.12);
    }


    /*
    =========================================================
    HEADER
    =========================================================
    */

    .header {
        background: linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );

        padding: 35px 25px;
        text-align: center;
        color: #ffffff;
    }


    .logo {
        width: 72px;
        height: 72px;

        margin: 0 auto 15px;
        padding: 8px;
        box-sizing: border-box;
        overflow: hidden;

        background: #ffffff;

        border-radius: 50%;

        display: flex;
        align-items: center;
        justify-content: center;
        box-shadow: 0 6px 18px rgba(0, 0, 0, 0.15);
        transition: transform 0.25s ease, box-shadow 0.25s ease;
    }

    .logo:hover {
        transform: translateY(-3px) scale(1.05);
        box-shadow: 0 10px 24px rgba(0, 0, 0, 0.22);
    }

    .logo-image {
        display: block;
        width: 100%;
        height: 100%;
        object-fit: contain;
        transition: transform 0.25s ease;
    }

    .logo:hover .logo-image {
        transform: rotate(-4deg) scale(1.05);
    }


    .brand {
        margin: 0;

        font-size: 30px;

        font-weight: 800;

        letter-spacing: 1px;
    }


    .tagline {
        margin: 8px 0 0;

        font-size: 13px;

        opacity: 0.9;

        letter-spacing: 0.5px;
    }


    /*
    =========================================================
    CONTENT
    =========================================================
    */

    .content {
        padding: 40px 35px;
        text-align: center;
    }


    .welcome {
        margin: 0 0 10px;

        color: #145214;

        font-size: 23px;

        font-weight: 700;
    }


    .description {
        margin: 0 auto 28px;

        max-width: 470px;

        color: #657065;

        font-size: 15px;

        line-height: 1.7;
    }


    /*
    =========================================================
    OTP BOX
    =========================================================
    */

    .otp-label {
        margin-bottom: 10px;

        color: #687468;

        font-size: 12px;

        text-transform: uppercase;

        letter-spacing: 2px;

        font-weight: bold;
    }


    .otp-box {
        display: inline-block;

        min-width: 250px;

        padding: 20px 28px;

        margin: 5px auto 20px;

        background: #f1f8f1;

        border: 2px dashed #4b984b;

        border-radius: 15px;

        box-sizing: border-box;

        transition:
            transform 0.2s ease,
            box-shadow 0.2s ease;
    }


    .otp-box:hover {
        transform: translateY(-3px);

        box-shadow:
            0 8px 20px rgba(20, 82, 20, 0.12);
    }


    .otp {
        display: block;

        color: #145214;

        font-size: 38px;

        font-weight: 800;

        letter-spacing: 8px;

        line-height: 1.2;
    }

    .otp.temporary-password {
        font-size: 22px;
        letter-spacing: 2px;
        overflow-wrap: anywhere;
        word-break: break-all;
    }


    /*
    =========================================================
    EXPIRATION
    =========================================================
    */

    .expiration {
        display: inline-block;

        margin-top: 5px;

        padding: 8px 14px;

        background: #fff8e6;

        border-radius: 20px;

        color: #9a7210;

        font-size: 13px;

        font-weight: 600;
    }


    /*
    =========================================================
    SECURITY NOTICE
    =========================================================
    */

    .security-box {
        margin-top: 30px;

        padding: 18px;

        background: #f7faf7;

        border-left: 4px solid #145214;

        border-radius: 8px;

        text-align: left;
    }


    .security-title {
        margin: 0 0 7px;

        color: #145214;

        font-size: 14px;

        font-weight: 700;
    }


    .security-text {
        margin: 0;

        color: #667066;

        font-size: 13px;

        line-height: 1.6;
    }


    /*
    =========================================================
    FOOTER
    =========================================================
    */

    .footer {
        padding: 25px 30px;

        background: #f7faf7;

        text-align: center;

        border-top: 1px solid #e7eee7;
    }


    .footer-text {
        margin: 0;

        color: #7b857b;

        font-size: 12px;

        line-height: 1.6;
    }


    .footer-brand {
        margin-top: 10px;

        color: #145214;

        font-size: 13px;

        font-weight: 700;
    }


    /*
    =========================================================
    MOBILE
    =========================================================
    */

    @media only screen and (max-width: 600px) {

        .email-wrapper {
            padding: 20px 10px;
        }


        .email-container {
            border-radius: 15px;
        }


        .header {
            padding: 30px 20px;
        }


        .brand {
            font-size: 26px;
        }


        .content {
            padding: 30px 20px;
        }


        .welcome {
            font-size: 21px;
        }


        .otp-box {
            min-width: 100%;

            padding: 18px 15px;
        }


        .otp {
            font-size: 32px;

            letter-spacing: 6px;
        }

    }

</style>

</head>


<body>

<div class="email-wrapper">

    <div class="email-container">


        <!-- HEADER -->

        <div class="header">

            <div class="logo">
                <img
                    class="logo-image"
                    src="cid:ojtrack-logo"
                    alt="OJTRACK Student Tracking Logo"
                    width="56"
                    height="56"
                    style="display:block;width:56px;height:56px;object-fit:contain;"
                >
            </div>

            <h1 class="brand">
                OJTRACK
            </h1>

            <p class="tagline">
                Secure OJT Management System
            </p>

        </div>


        <!-- CONTENT -->

        <div class="content">

            <h2 class="welcome">
                {$safeEmailWelcome}
            </h2>


            <p class="description">

                {$safeEmailDescription}

            </p>


            <div class="otp-label">
                {$safeEmailCodeLabel}
            </div>


            <div class="otp-box">

                <span class="otp{$credentialClass}">
                    {$safeOtp}
                </span>

            </div>


            <br>


            <div class="expiration">
                {$safeEmailExpiration}
            </div>


            <!-- SECURITY -->

            <div class="security-box">

                <p class="security-title">
                    🔐 Security Reminder
                </p>

                <p class="security-text">

                    {$safeEmailSecurityText}

                </p>

            </div>

        </div>


        <!-- FOOTER -->

        <div class="footer">

            <p class="footer-text">

                {$safeEmailFooterText}

            </p>


            <div class="footer-brand">
                OJTRACK • OJT Management System
            </div>

        </div>


    </div>

</div>

</body>

</html>
HTML;


    /*
    =========================================================
    PLAIN TEXT FALLBACK
    =========================================================

    Some email clients may not properly display HTML.
    */

    $plainMessage =
        $emailSubject . "\n\n" .
        $emailDescription . "\n\n" .
        $emailCodeLabel . ': ' . $otp . "\n\n" .
        $emailExpiration . "\n\n" .
        $emailSecurityText . "\n\n" .
        $emailFooterText;


    /*
    =========================================================
    CREATE MIME EMAIL
    =========================================================
    */

    $logoPath = __DIR__ . DIRECTORY_SEPARATOR . 'OJTRACK Student Tracking Logo.png';
    if (!is_file($logoPath) || !is_readable($logoPath)) {
        throw new RuntimeException('The OJTRACK logo asset is missing or unreadable.');
    }

    $logoData = file_get_contents($logoPath);
    if (
        !is_string($logoData) ||
        strlen($logoData) < 8 ||
        substr($logoData, 0, 8) !== "\x89PNG\r\n\x1a\n"
    ) {
        throw new RuntimeException('The OJTRACK logo asset is not a valid PNG image.');
    }

    $encodedLogo = chunk_split(base64_encode($logoData), 76, "\r\n");
    $alternativeBoundary = 'ojtrack_alt_' . bin2hex(random_bytes(16));
    $relatedBoundary = 'ojtrack_related_' . bin2hex(random_bytes(16));


    $headers =
        "From: OJTRACK <{$safeSender}>\r\n" .
        "To: {$safeRecipient}\r\n" .
        "Subject: {$emailSubject}\r\n" .
        "MIME-Version: 1.0\r\n" .
        "Content-Type: multipart/related; " .
        "boundary=\"{$relatedBoundary}\"; type=\"multipart/alternative\"\r\n";


    $message =
        $headers .
        "\r\n" .

        "--{$relatedBoundary}\r\n" .
        "Content-Type: multipart/alternative; boundary=\"{$alternativeBoundary}\"\r\n" .
        "\r\n" .
        "--{$alternativeBoundary}\r\n" .
        "Content-Type: text/plain; charset=UTF-8\r\n" .
        "Content-Transfer-Encoding: 8bit\r\n" .
        "\r\n" .
        $plainMessage .
        "\r\n\r\n" .

        "--{$alternativeBoundary}\r\n" .
        "Content-Type: text/html; charset=UTF-8\r\n" .
        "Content-Transfer-Encoding: 8bit\r\n" .
        "\r\n" .
        $htmlMessage .
        "\r\n\r\n" .

        "--{$alternativeBoundary}--\r\n" .
        "--{$relatedBoundary}\r\n" .
        "Content-Type: image/png; name=\"ojtrack-logo.png\"\r\n" .
        "Content-Transfer-Encoding: base64\r\n" .
        "Content-ID: <ojtrack-logo>\r\n" .
        "Content-Disposition: inline; filename=\"ojtrack-logo.png\"\r\n" .
        "\r\n" .
        $encodedLogo .
        "--{$relatedBoundary}--";


    /*
    =========================================================
    GMAIL API ENDPOINT
    =========================================================
    */

    $endpoint =
        'https://gmail.googleapis.com/gmail/v1/users/me/messages/send';


    /*
    =========================================================
    SEND EMAIL
    =========================================================
    */

    $sendOptions = [
        'http' => [
            'method' => 'POST',
            'timeout' => 15,
            'ignore_errors' => true,

            'header' =>
                "Authorization: Bearer " .
                $tokenData['access_token'] .
                "\r\n" .

                "Content-Type: application/json\r\n",

            'content' => json_encode([
                'raw' => gmailBase64UrlEncode($message)
            ])
        ]
    ];


    $sendContext =
        stream_context_create($sendOptions);


    $sendResponse = @file_get_contents(
        $endpoint,
        false,
        $sendContext
    );


    /*
    =========================================================
    CHECK RESPONSE STATUS
    =========================================================
    */

    $responseHeaders =
        $http_response_header ?? [];


    $sendStatus = 0;


    if (
        isset($responseHeaders[0]) &&
        preg_match(
            '/\s(\d{3})\s/',
            $responseHeaders[0],
            $matches
        )
    ) {

        $sendStatus = (int) $matches[1];

    }


    /*
    =========================================================
    HANDLE ERROR
    =========================================================
    */

    if (
        $sendStatus < 200 ||
        $sendStatus >= 300
    ) {

        error_log(
            'Gmail API response: ' .
            ($sendResponse ?: 'empty response')
        );


        throw new RuntimeException(
            'Gmail API could not send the OJTRACK email.'
        );
    }

}

function sendGmailTemporaryPassword(
    string $recipient,
    string $temporaryPassword,
    string $accountRole
): void {
    sendGmailOtp(
        $recipient,
        $temporaryPassword,
        'temporary_password',
        $accountRole
    );
}