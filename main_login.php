<?php
$incomingHost = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
if (
    preg_match('/^127\.0\.0\.1(?::([0-9]{1,5}))?$/', $incomingHost, $hostMatch) &&
    ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
) {
    $requestUri = (string)($_SERVER['REQUEST_URI'] ?? '/main_login.php');
    if (strpbrk($requestUri, "\r\n") !== false) {
        $requestUri = '/main_login.php';
    }
    $localPort = isset($hostMatch[1]) ? ':' . $hostMatch[1] : '';
    header('Location: http://localhost' . $localPort . $requestUri, true, 302);
    exit();
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/student_biometric_helpers.php';

$error = isset($_GET['account']) && $_GET['account'] === 'inactive'
    ? 'This account has been deactivated. Contact your superadmin.'
    : '';
$submittedEmail = is_string($_POST['email'] ?? null)
    ? $_POST['email']
    : '';
$roleCollections = [
    'student' => ['collection' => $studentsCollection, 'destination' => 'students/Homepage.php'],
    'admin' => ['collection' => $adminsCollection, 'destination' => 'admin/adminpage.php'],
    'adviser' => ['collection' => $advisersCollection, 'destination' => 'adviserpage.php'],
    'superadmin' => ['collection' => $superadminCollection, 'destination' => 'superadmin.php']
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = is_string($_POST['email'] ?? null)
        ? strtolower(trim($_POST['email']))
        : '';
    $password = is_string($_POST['password'] ?? null)
        ? $_POST['password']
        : '';

    if (
        $email === '' ||
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        $password === ''
    ) {
        $error = 'Please enter a valid email and password.';
    } else {
        try {
            $emailConditions = [];
            $emailPattern = new MongoDB\BSON\Regex(
                '^' . preg_quote($email, '/') . '$',
                'i'
            );
            foreach (['email', 'email_address', 'emailAddress'] as $field) {
                $emailConditions[] = [$field => $emailPattern];
            }

            $identityQuery = ['$or' => $emailConditions];

            $matchingAccounts = [];
            $inactiveAccountMatched = false;
            foreach ($roleCollections as $role => $configuration) {
                $collectionNames = [$configuration['collection']];
                if ($role === 'adviser') {
                    $collectionNames[] = $advisersCollection === 'advisers' ? 'adviser' : 'advisers';
                }

                foreach (array_unique($collectionNames) as $candidateCollectionName) {
                    $candidateCollection = $conn->selectCollection($candidateCollectionName);
                    foreach ($candidateCollection->find($identityQuery) as $candidate) {
                        $storedPassword = (string) (
                            $candidate['password'] ??
                            $candidate['password_hash'] ??
                            $candidate['passwordHash'] ??
                            ''
                        );
                        if (
                            $storedPassword === '' ||
                            (
                                !password_verify($password, $storedPassword) &&
                                !hash_equals($storedPassword, (string) $password)
                            )
                        ) {
                            continue;
                        }

                        $accountStatuses = [
                            strtolower(trim((string)($candidate['status'] ?? ''))),
                            strtolower(trim((string)($candidate['account_status'] ?? '')))
                        ];
                        $accountIsInactive = in_array($role, ['admin', 'adviser'], true)
                            && array_intersect(
                                $accountStatuses,
                                ['inactive', 'revoked', 'disabled', 'deactivated']
                            ) !== [];
                        if ($accountIsInactive) {
                            $inactiveAccountMatched = true;
                            continue;
                        }

                        $matchingAccounts[] = [
                            'role' => $role,
                            'configuration' => $configuration,
                            'collection' => $candidateCollection,
                            'collection_name' => $candidateCollectionName,
                            'row' => $candidate
                        ];
                    }
                }
            }

            if (count($matchingAccounts) > 1) {
                $error = 'These credentials match multiple accounts. Contact support.';
            } elseif ($matchingAccounts === [] && $inactiveAccountMatched) {
                $error = 'This account has been deactivated. Contact your superadmin.';
            } elseif ($matchingAccounts === []) {
                $error = 'Invalid login details. Please check your account information.';
            } else {
                $matchedAccount = $matchingAccounts[0];
                $selectedRole = $matchedAccount['role'];
                $configuration = $matchedAccount['configuration'];
                $collection = $matchedAccount['collection'];
                $collectionName = $matchedAccount['collection_name'];
                $row = $matchedAccount['row'];
                $studentBiometricDestination = null;
                $studentIdentity = '';
                $studentProfileIncomplete = $selectedRole === 'student'
                    && isset($row['profile_completed'])
                    && $row['profile_completed'] === false;
                if ($selectedRole === 'student') {
                    if ($studentProfileIncomplete) {
                        $studentIdentity = isset($row['_id']) ? (string)$row['_id'] : '';
                    } else {
                        foreach (['student_number', 'student_id', 'studentId', 'studentID'] as $field) {
                            $studentIdentity = trim((string)($row[$field] ?? ''));
                            if ($studentIdentity !== '') {
                                break;
                            }
                        }
                    }
                    if ($studentIdentity === '') {
                        $error = $studentProfileIncomplete
                            ? 'The student account could not be loaded. Contact support.'
                            : 'The student account is missing its student number. Contact support.';
                    }
                }

                if ($error === '') {
                    session_regenerate_id(true);
                    unset(
                        $_SESSION['student_id'],
                        $_SESSION['admin'],
                        $_SESSION['adviser'],
                        $_SESSION['adviser_id'],
                        $_SESSION['adviser_collection'],
                        $_SESSION['department'],
                        $_SESSION['adviser_dashboard'],
                        $_SESSION['superadmin'],
                        $_SESSION['superadmin_name'],
                        $_SESSION['password_change_required'],
                        $_SESSION['password_change_role'],
                        $_SESSION['pending_student_biometric'],
                        $_SESSION['student_biometric_csrf'],
                        $_SESSION['student_biometric_challenge'],
                        $_SESSION['student_biometric_manage_authorized']
                    );

                    if ($selectedRole === 'student') {
                        $studentBiometricDestination = studentBiometricBeginLogin(
                            $row,
                            $studentIdentity,
                            $studentProfileIncomplete
                        );
                        if ($studentBiometricDestination === null) {
                            $_SESSION['student_id'] = $studentIdentity;
                            $studentActivityName = trim((string)(
                                $row['full_name']
                                ?? $row['fullname']
                                ?? $row['name']
                                ?? trim(
                                    (string)($row['first_name'] ?? '') . ' ' .
                                    (string)($row['middle_name'] ?? '') . ' ' .
                                    (string)($row['last_name'] ?? '')
                                )
                            ));
                            if ($studentActivityName === '') {
                                $studentActivityName = $email;
                            }
                            logAccountActivity(
                                'student',
                                $studentActivityName,
                                'Student Login',
                                'Student signed in.',
                                $studentIdentity
                            );
                        }
                    } elseif ($selectedRole === 'admin') {
                        $authenticatedName = (string) ($row['username'] ?? $email);
                        $_SESSION['admin'] = $authenticatedName;
                        try {
                            $collection->updateOne(
                                ['_id' => $row['_id']],
                                [
                                    '$set' => [
                                        'last_login' => new MongoDB\BSON\UTCDateTime()
                                    ]
                                ]
                            );
                        } catch (Throwable $timestampError) {
                            error_log('Admin login timestamp update failed: ' . $timestampError->getMessage());
                        }
                        logAccountActivity('admin', $authenticatedName, 'Admin Login', 'Admin signed in.');
                    } elseif ($selectedRole === 'adviser') {
                        $department = trim((string) ($row['department'] ?? ''));
                        $department = $department !== '' ? $department : 'CCSE';
                        $_SESSION['adviser'] = $row['adviser_name'] ?? $row['fullname'] ?? $row['name'] ?? $email;
                        $_SESSION['adviser_id'] = isset($row['_id']) ? (string) $row['_id'] : null;
                        $_SESSION['adviser_collection'] = $collectionName;
                        $_SESSION['department'] = $department;
                        $_SESSION['adviser_dashboard'] = 'adviserpage.php';

                        if (isset($row['_id'])) {
                            $collection->updateOne(
                                ['_id' => $row['_id']],
                                [
                                    '$set' => [
                                        'status' => 'Online',
                                        'department' => $department,
                                        'last_login' => new MongoDB\BSON\UTCDateTime()
                                    ]
                                ]
                            );
                        }
                        logAccountActivity(
                            'adviser',
                            (string) $_SESSION['adviser'],
                            'Adviser Login',
                            'Adviser signed in.'
                        );
                    } else {
                        $_SESSION['superadmin'] = isset($row['_id']) ? (string) $row['_id'] : ($row['id'] ?? null);
                        $_SESSION['superadmin_name'] = $row['username'] ?? $email;
                        try {
                            $collection->updateOne(
                                ['_id' => $row['_id']],
                                [
                                    '$set' => [
                                        'last_login' => new MongoDB\BSON\UTCDateTime()
                                    ]
                                ]
                            );
                        } catch (Throwable $timestampError) {
                            error_log('Superadmin login timestamp update failed: ' . $timestampError->getMessage());
                        }
                        logAccountActivity(
                            'superadmin',
                            (string) $_SESSION['superadmin_name'],
                            'Superadmin Login',
                            'Superadmin signed in.'
                        );
                    }

                    $destination = $studentProfileIncomplete
                        ? 'complete_student_profile.php'
                        : $configuration['destination'];
                    if ($studentBiometricDestination !== null) {
                        $destination = $studentBiometricDestination;
                    }
                    $requiresPasswordChange = filter_var(
                        $row['password_change_required'] ?? false,
                        FILTER_VALIDATE_BOOLEAN
                    );
                    if (
                        $requiresPasswordChange &&
                        in_array($selectedRole, ['admin', 'adviser'], true)
                    ) {
                        $_SESSION['password_change_required'] = true;
                        $_SESSION['password_change_role'] = $selectedRole;
                        $destination = $selectedRole === 'adviser'
                            ? 'adviser/adviser_user_profile.php'
                            : 'admin/admin_user_profile.php';
                    }
                    header('Location: ' . $destination);
                    exit();
                }
            }
        } catch (Throwable $e) {
            error_log('Unified login failed: ' . $e->getMessage());
            $error = 'Login is unavailable right now. Please try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>OJTRACK MANAGEMENT SYSTEM</title>


    <style>

        :root {
            --primary: #145214;
            --primary-light: #1f7a1f;
            --primary-dark: #0d3b0d;
            --primary-soft: #eaf7ea;
            --text: #253525;
            --muted: #6d7c6d;
            --bg: #f7fbf7;
        }

        /* =========================================
           RESET
        ========================================= */

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;

            font-family:
                Arial,
                Helvetica,
                sans-serif;
        }


        /* =========================================
           BODY
        ========================================= */

        body {

            min-height: 100vh;

            display: flex;

            justify-content: center;

            align-items: center;

            color: var(--text);

            background:
                radial-gradient(
                    circle at 10% 10%,
                    rgba(31,122,31,0.10),
                    transparent 28%
                ),
                radial-gradient(
                    circle at 90% 90%,
                    rgba(20,82,20,0.06),
                    transparent 30%
                ),
                linear-gradient(
                    135deg,
                    #f7fbf7 0%,
                    #eaf7ea 38%,
                    #ffffff 70%,
                    #f2faf2 100%
                );

            background-size: 200% 200%;
            animation: backgroundMove 14s ease infinite;

            overflow: hidden;
        }

        @keyframes backgroundMove {
            0%, 100% { background-position: 0% 50%; }
            50% { background-position: 100% 50%; }
        }


        /* =========================================
           MAIN CONTAINER
        ========================================= */

        .container {

            width: 900px;

            height: 600px;

            background: linear-gradient(145deg, #ffffff, var(--bg));

            border-radius: 20px;

            overflow: hidden;

            display: flex;

            box-shadow:
                0 20px 50px
                rgba(20,82,20,0.12);

            border: 1px solid rgba(255,255,255,0.85);
            transition: box-shadow 0.3s ease;
        }

        .container:hover {
            box-shadow: 0 25px 60px rgba(20,82,20,0.18);
        }


        /* =========================================
           LEFT SIDE
        ========================================= */

        .left-side {

            width: 50%;

            background:
                linear-gradient(
                    135deg,
                    var(--primary-dark),
                    var(--primary),
                    var(--primary-light),
                    #2f9630
                );
            background-size: 200% 200%;
            animation: backgroundMove 12s ease infinite;
            transition: filter 0.3s ease;

            color: white;

            display: flex;

            flex-direction: column;

            justify-content: center;

            align-items: center;

            padding: 40px;

            text-align: center;

            position: relative;

            overflow: hidden;
        }

        .left-side:hover {
            filter: saturate(1.08);
        }


        /* Decorative circles */

        .left-side::before {

            content: "";

            position: absolute;

            width: 220px;

            height: 220px;

            border-radius: 50%;

            background: rgba(255,255,255,0.09);

            top: -80px;

            left: -80px;
        }


        .left-side::after {

            content: "";

            position: absolute;

            width: 260px;

            height: 260px;

            border-radius: 50%;

            background: rgba(0,0,0,0.08);

            bottom: -120px;

            right: -100px;
        }

        .tracking-logo {

            position: relative;
            z-index: 2;
            width: 158px;
            height: 158px;
            display: grid;
            place-items: center;
            margin-bottom: 20px;
            border: 1px solid rgba(255,255,255,.72);
            border-radius: 50%;
            background: linear-gradient(145deg, #ffffff, #eff8ef);
            box-shadow:
                0 16px 34px rgba(0,0,0,.2),
                inset 0 1px 0 rgba(255,255,255,.95);
            animation: logoFloat 4s ease-in-out infinite;
            transition:
                transform .28s ease,
                box-shadow .28s ease;
        }

        .left-side::before,
        .left-side::after {
            animation: floatDecoration 9s ease-in-out infinite;
            pointer-events: none;
        }

        .left-side::after {
            animation-direction: reverse;
        }

        @keyframes floatDecoration {
            0%, 100% { transform: translateY(0); }
            50% { transform: translateY(-14px); }
        }

        .tracking-logo::before {

            content: "";
            position: absolute;
            inset: -8px;
            z-index: -1;
            border: 1px solid rgba(255,255,255,.32);
            border-radius: 50%;
            transition: inset .28s ease, border-color .28s ease;
        }

        .tracking-logo img {

            display: block;
            width: 100%;
            height: 100%;
            padding: 7px;
            object-fit: contain;
            border-radius: inherit;
        }

        .tracking-logo:hover {

            transform: translateY(-5px) scale(1.04) rotate(-1deg);
            box-shadow:
                0 22px 42px rgba(0,0,0,.25),
                0 0 24px rgba(255,255,255,.18);
        }

        .tracking-logo:hover::before {

            inset: -13px;
            border-color: rgba(255,255,255,.58);
        }

        @keyframes logoFloat {
            0%, 100% { translate: 0 0; }
            50% { translate: 0 -5px; }
        }


        .left-side h1 {

            font-size: 42px;

            margin-bottom: 15px;

            font-weight: bold;

            position: relative;

            z-index: 2;

            letter-spacing: 1px;
        }


        .left-side p {

            font-size: 16px;

            line-height: 1.6;

            opacity: 0.92;

            max-width: 360px;

            position: relative;

            z-index: 2;
        }


        /* =========================================
           RIGHT SIDE
        ========================================= */

        .right-side {

            width: 50%;

            background: #ffffff;

            display: flex;

            justify-content: center;

            align-items: center;

            padding: 40px;

            position: relative;
        }


        /* =========================================
           TOP CONTROLS
        ========================================= */

        .top-controls {

            position: absolute;

            top: 20px;

            left: 20px;

            right: 20px;

            display: flex;

            justify-content: space-between;

            align-items: flex-start;

            z-index: 100;
        }


        /* =========================================
           BACK TO HOME BUTTON
        ========================================= */

        .back-home {

            display: inline-grid;

            align-items: center;

            justify-content: center;

            width: 44px;

            height: 44px;

            background: #ffffff;

            color: var(--primary);

            border: 2px solid var(--primary);

            border-radius: 50%;

            text-decoration: none;

            font-size: 19px;

            cursor: pointer;

            transition:
                background 0.3s ease,
                color 0.3s ease,
                transform 0.3s ease,
                box-shadow 0.3s ease;

            box-shadow:
                0 4px 10px
                rgba(0,0,0,0.06);
        }


        /* Home icon */

        .back-home .back-icon {

            display: grid;

            place-items: center;

            width: 20px;

            height: 20px;

            line-height: 1;

            transition:
                transform 0.3s ease,
                color 0.3s ease;
        }


        /* Back button hover */

        .back-home:hover {

            background: var(--primary);

            color: #ffffff;

            transform: translateY(-2px);

            box-shadow:
                0 6px 15px
                rgba(31,122,31,0.22);
        }


        .back-home:hover .back-icon {

            transform: scale(1.12);
        }


        .back-home:focus-visible {

            outline: 3px solid #39b54a;

            outline-offset: 4px;
        }


        /* Back button active */

        .back-home:active {

            transform: translateY(0);

            box-shadow:
                0 3px 8px
                rgba(31,122,31,0.15);
        }


        /* =========================================
           SWITCH LOGIN CONTAINER
        ========================================= */

        .switch-login {

            position: relative;

            z-index: 100;
        }


        /* =========================================
           SWITCH LOGIN BUTTON
        ========================================= */

        .switch-btn {

            display: flex;

            align-items: center;

            gap: 8px;

            padding: 10px 15px;

            background: #ffffff;

            color: var(--primary);

            border: 2px solid var(--primary);

            border-radius: 10px;

            font-size: 13px;

            font-weight: bold;

            cursor: pointer;

            transition:
                0.3s;

            box-shadow:
                0 4px 10px
                rgba(0,0,0,0.08);
        }


        .switch-btn .icon {

            font-size: 17px;

            display: flex;

            align-items: center;

            justify-content: center;
        }


        .switch-btn:hover {

            background: #1f7a1f;

            color: #ffffff;

            transform: translateY(-2px);

            box-shadow:
                0 6px 15px
                rgba(31,122,31,0.25);
        }


        /* =========================================
           LOGIN OPTIONS DROPDOWN
        ========================================= */

        .login-options {

            position: absolute;

            top: 48px;

            left: 0;

            width: 190px;

            display: none;

            background: #ffffff;

            border: 1px solid rgba(20,82,20,0.12);

            border-radius: 12px;

            padding: 8px;

            box-shadow:
                0 10px 25px
                rgba(0,0,0,0.15);

            animation:
                fadeIn 0.25s ease;
        }


        .login-options.show {

            display: block;
        }


        /* =========================================
           LOGIN OPTION LINKS
        ========================================= */

        .login-options a {

            display: flex;

            align-items: center;

            gap: 10px;

            padding: 11px 12px;

            color: var(--text);

            text-decoration: none;

            font-size: 14px;

            font-weight: 600;

            border-radius: 8px;

            transition:
                0.3s;
        }


        /* =========================================
           OPTION ICON
        ========================================= */

        .login-options a .option-icon {

            width: 25px;

            height: 25px;

            display: flex;

            align-items: center;

            justify-content: center;

            background: var(--primary-soft);

            color: #1f7a1f;

            border-radius: 50%;

            font-size: 13px;

            transition:
                0.3s;
        }


        /* =========================================
           OPTION HOVER
        ========================================= */

        .login-options a:hover {

            background: var(--primary-light);

            color: #ffffff;

            transform: translateX(3px);
        }


        .login-options a:hover .option-icon {

            background: #ffffff;

            color: #1f7a1f;
        }


        /* =========================================
           LOGIN BOX
        ========================================= */

        .login-box {

            width: 100%;

            max-width: 360px;

            position: relative;

            padding-top: 14px;
        }


        /* =========================================
           LOGIN TITLE
        ========================================= */

        .login-box h2 {

            color: var(--text);

            margin: 0 0 9px;

            font-size: 32px;

            line-height: 1.2;

            text-align: center;
        }


        /* =========================================
           SUBTITLE
        ========================================= */

        .login-box .subtitle {

            text-align: center;

            color: var(--muted);

            margin: 0 0 26px;

            font-size: 14px;

            line-height: 1.5;
        }

        .login-box form {
            display: grid;
            gap: 16px;
        }


        /* =========================================
           INPUT GROUP
        ========================================= */

        .input-group {

            display: grid;
            gap: 7px;
        }


        /* =========================================
           INPUT LABEL
        ========================================= */

        .input-group label {

            display: block;

            margin-bottom: 0;

            color: var(--text);

            font-weight: 600;

            font-size: 14px;

            transition: color 0.2s ease;
        }

        .input-group:focus-within label {
            color: var(--primary);
        }


        /* =========================================
           INPUT AND SELECT
        ========================================= */

        .input-group input,
        .input-group select {

            width: 100%;

            height: 48px;

            padding: 0 14px;

            border: 1px solid rgba(20,82,20,0.20);

            border-radius: 11px;

            outline: none;

            transition: border-color 0.25s ease, box-shadow 0.25s ease, background 0.25s ease;

            font-size: 15px;

            background: #ffffff;
        }


        /* =========================================
           INPUT HOVER
        ========================================= */

        .input-group input:hover,
        .input-group select:hover {

            border-color: rgba(31,122,31,0.45);
        }


        /* =========================================
           INPUT FOCUS
        ========================================= */

        .input-group input:focus,
        .input-group select:focus {

            border-color: #1f7a1f;

            box-shadow:
                0 0 0 4px
                rgba(31,122,31,0.12);

            background: #fbfefb;
        }


        /* =========================================
           LOGIN BUTTON
        ========================================= */

        .login-btn {

            width: 100%;

            min-height: 48px;

            padding: 0 16px;

            margin-top: 2px;

            background: linear-gradient(135deg, var(--primary-light), var(--primary));
            background-size: 180% 180%;

            color: white;

            border: none;

            border-radius: 10px;

            font-size: 16px;

            font-weight: bold;

            cursor: pointer;

            box-shadow: 0 7px 18px rgba(20,82,20,0.16);
            transition: transform 0.25s ease, box-shadow 0.25s ease, background-position 0.35s ease;
        }


        /* =========================================
           LOGIN BUTTON HOVER
        ========================================= */

        .login-btn:hover {

            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            background-position: 100% 50%;

            transform: translateY(-2px);

            box-shadow:
                0 5px 12px
                rgba(20,82,20,0.25);
        }


        /* =========================================
           LOGIN BUTTON ACTIVE
        ========================================= */

        .login-btn:active {

            transform: translateY(0) scale(0.99);
        }

        .login-btn:focus-visible {
            outline: 3px solid rgba(31,122,31,0.32);
            outline-offset: 3px;
        }


        /* =========================================
           EXTRA LINKS
        ========================================= */

        .extra-links {

            margin-top: 23px;

            padding-top: 16px;

            border-top: 1px solid rgba(20,82,20,0.10);

            text-align: center;

            font-size: 14px;

            line-height: 1.5;
        }


        .extra-links p {

            margin: 0;
        }


        .extra-links p + p {

            margin-top: 8px;
        }


        .extra-links a {

            color: #1f7a1f;

            text-decoration: none;

            font-weight: bold;

            transition:
                0.3s;
        }


        .extra-links a:hover {

            color: #145214;

            text-decoration: underline;
        }


        /* =========================================
           FORGOT PASSWORD
        ========================================= */

        .forgot-link {

            display: inline-block;

            color: #1f7a1f;

            font-weight: bold;

            text-decoration: none;

            cursor: pointer;
        }


        .forgot-link:hover {

            text-decoration: underline;

            color: #145214;
        }


        /* =========================================
           REGISTER LINK
        ========================================= */

        .register-link {

            color: #1f7a1f;

            font-weight: bold;

            text-decoration: none;
        }


        .register-link:hover {

            text-decoration: underline;

            color: #145214;
        }


        /* =========================================
           REGISTER SECTION
        ========================================= */

        .register-section {

            margin-top: 6px;
        }


        /* =========================================
           ANIMATION
        ========================================= */

        @keyframes fadeIn {

            from {

                opacity: 0;

                transform:
                    translateY(-8px);
            }

            to {

                opacity: 1;

                transform:
                    translateY(0);
            }
        }


        /* =========================================
           LOGIN BOX ENTRANCE
        ========================================= */

        @keyframes loginAppear {

            from {

                opacity: 0;

                transform:
                    translateY(15px);
            }

            to {

                opacity: 1;

                transform:
                    translateY(0);
            }
        }


        .login-box {

            animation:
                loginAppear 0.5s ease;
        }


        /* =========================================
           RESPONSIVE
        ========================================= */

        @media(max-width: 768px) {

            body {

                overflow: auto;

                padding: 20px 0;
            }


            .container {

                width: 95%;

                height: auto;

                min-height: 700px;

                flex-direction: column;
            }


            .left-side,
            .right-side {

                width: 100%;

                padding: 30px;
            }


            .left-side {

                height: auto;
                min-height: 300px;
            }

            .tracking-logo {

                width: 112px;
                height: 112px;
                margin-bottom: 13px;
                border-radius: 50%;
            }

            .tracking-logo::before {

                border-radius: 50%;
            }


            .right-side {

                min-height: 520px;

                align-items: center;

                padding-top: 80px;

                padding-bottom: 40px;
            }


            .top-controls {

                top: 20px;

                left: 20px;

                right: 20px;
            }


            .login-box {

                max-width: 100%;

                padding-top: 0;
            }

        }


        /* =========================================
           SMALL MOBILE SCREEN
        ========================================= */

        @media(max-width: 480px) {

            .container {

                width: 95%;

                border-radius: 15px;
            }


            .left-side {

                min-height: 270px;

                padding: 25px;
            }

            .tracking-logo {

                width: 94px;
                height: 94px;
                margin-bottom: 10px;
                border-radius: 50%;
            }

            .tracking-logo::before {

                border-radius: 50%;
            }


            .left-side h1 {

                font-size: 30px;
            }


            .left-side p {

                font-size: 14px;
            }


            .right-side {

                padding:
                    75px
                    25px
                    35px
                    25px;

                min-height: 540px;

                align-items: center;
            }


            .top-controls {

                top: 18px;

                left: 18px;

                right: 18px;
            }





            .switch-btn {

                font-size: 12px;

                padding: 9px 12px;
            }


            .login-box {

                padding-top: 0;
            }


            .login-box h2 {

                font-size: 28px;
            }


            .login-box .subtitle {

                font-size: 13px;

                margin-bottom: 18px;
            }


            .input-group {

                margin-bottom: 0;
            }


            .input-group input,
            .input-group select {

                height: 48px;

                font-size: 14px;
            }


            .login-btn {

                height: 44px;
            }


            .extra-links {

                font-size: 13px;

                margin-top: 14px;
            }

        }


        /* =========================================
           VERY SMALL DEVICES
        ========================================= */

        @media(max-width: 360px) {

            .top-controls {

                left: 14px;

                right: 14px;
            }

            @media (prefers-reduced-motion: reduce) {

                .tracking-logo {
                    animation: none;
                }

                .tracking-logo,
                .tracking-logo::before {
                    transition: none;
                }
            }


            .switch-btn {

                padding:
                    8px 10px;

                gap: 5px;
            }


            .switch-btn .icon {

                font-size: 15px;
            }


            .login-options {

                width: 175px;
            }

        }

        @media(prefers-reduced-motion: reduce) {
            body,
            .left-side {
                animation: none;
                background-position: 50% 50%;
            }

            .left-side::before,
            .left-side::after,
            .tracking-logo {
                animation: none;
            }

            *,
            *::before,
            *::after {
                scroll-behavior: auto !important;
                transition-duration: 0.01ms !important;
            }
        }

    </style>

</head>


<body>


    <!-- =========================================
         MAIN CONTAINER
    ========================================= -->

    <div class="container">


        <!-- =========================================
             LEFT SIDE
        ========================================= -->

        <div class="left-side">

            <div class="tracking-logo">
                <img
                    src="OJTRACK Student Tracking Logo.png"
                    alt="OJTRACK Student Tracking"
                >
            </div>

            <h1>
                OJTRACK SYSTEM
            </h1>

            <p>

                One secure sign-in for students,
                administrators, advisers, and
                super administrators.

            </p>

        </div>


        <!-- =========================================
             RIGHT SIDE
        ========================================= -->

        <div class="right-side">


            <!-- =====================================
                 TOP CONTROLS
            ====================================== -->

            <div class="top-controls">


                <!-- =================================
                     BACK TO HOME
                ================================== -->

                <a
                    href="index.php"
                    class="back-home"
                    title="Home"
                    aria-label="Go to home page"
                >

                    <svg
                        class="back-icon"
                        viewBox="0 0 24 24"
                        aria-hidden="true"
                        focusable="false"
                    >
                        <path
                            d="M3 10.8 12 3l9 7.8v9.7a.5.5 0 0 1-.5.5h-5.8v-6.2H9.3V21H3.5a.5.5 0 0 1-.5-.5z"
                            fill="currentColor"
                        />
                    </svg>

                </a>


            </div>


            <!-- =====================================
                 LOGIN BOX
            ====================================== -->

            <div class="login-box">


                <h2>
                    Account Login
                </h2>


                <p class="subtitle">
                    Sign in with your email and password
                </p>


                <form
                    action="main_login.php"
                    method="POST"
                >

                    <?php if ($error !== ''): ?>
                        <p role="alert" style="margin-bottom: 12px; color: #b42318; text-align: center; font-size: 14px;">
                            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                        </p>
                    <?php endif; ?>

                    <div class="input-group">
                        <label for="email">Email Address</label>
                        <input
                            type="email"
                            id="email"
                            name="email"
                            value="<?= htmlspecialchars($submittedEmail, ENT_QUOTES, 'UTF-8') ?>"
                            placeholder="Enter your registered email"
                            autocomplete="email"
                            required
                        >
                    </div>

                    <div class="input-group">
                        <label for="password">Password</label>
                        <input
                            type="password"
                            id="password"
                            name="password"
                            placeholder="Enter your password"
                            autocomplete="current-password"
                            required
                        >
                    </div>

                    <button type="submit" class="login-btn">Sign In</button>
                </form>


                <!-- =================================
                     FORGOT PASSWORD + REGISTER
                ================================== -->

                <div class="extra-links">


                    <!-- FORGOT PASSWORD -->

                    <p>

                        <a
                            href="forgot_password.php"
                            class="forgot-link"
                        >

                            Forgot Password?

                        </a>

                    </p>


                    <!-- REGISTER -->

                    <p class="register-section">

                        Don't have an account?

                        <a
                            href="Registrationpage.html"
                            class="register-link"
                        >

                            Register Here

                        </a>

                    </p>


                </div>


            </div>


        </div>


    </div>


</body>

</html>