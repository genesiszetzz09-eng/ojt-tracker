<?php
session_start();
include "db_connect.php";

// If already logged in
if (isset($_SESSION['superadmin'])) {
    header("Location: superadmin.php");
    exit();
}

$error = "";

// LOGIN PROCESS
if (isset($_POST['login'])) {

    $username = trim($_POST['username'] ?? '');
    $password = is_string($_POST['password'] ?? null)
        ? $_POST['password']
        : '';

    try {
        $superadminCollection = getSuperadminCollection();
        $row = $superadminCollection->findOne([
            'username' => $username
        ]);

        if ($row) {
            $superadminMongoId = $row['_id'] ?? null;
            $row = json_decode(json_encode($row), true);

            $passwordMatches = false;
            foreach (['password', 'password_hash'] as $passwordField) {
                $storedPassword = $row[$passwordField] ?? null;
                if (
                    is_string($storedPassword) &&
                    $storedPassword !== '' &&
                    (
                        password_verify($password, $storedPassword) ||
                        hash_equals($storedPassword, $password)
                    )
                ) {
                    $passwordMatches = true;
                    break;
                }
            }

            if ($passwordMatches) {
                try {
                    if ($superadminMongoId !== null) {
                        $superadminCollection->updateOne(
                            ['_id' => $superadminMongoId],
                            [
                                '$set' => [
                                    'last_login' => new MongoDB\BSON\UTCDateTime()
                                ]
                            ]
                        );
                    }
                } catch (Throwable $logError) {
                    error_log('Superadmin login timestamp update failed: ' . $logError->getMessage());
                }

                logAccountActivity(
                    'superadmin',
                    (string)($row['username'] ?? $username),
                    'Superadmin Login',
                    'Superadmin signed in.'
                );

                $_SESSION['superadmin'] = isset($row['_id'])
                    ? (string)$row['_id']
                    : (string)($row['id'] ?? $username);
                $_SESSION['superadmin_name'] = $row['username'] ?? $username;

                header("Location: superadmin.php");
                exit();
            } else {
                $error = "Incorrect password!";
            }
        } else {
            $error = "User not found!";
        }
    } catch (Throwable $e) {
        error_log('Superadmin login failed: ' . $e->getMessage());
        $error = "Login failed. Please try again.";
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

<title>Super Admin Login</title>

<style>

    /* =========================================
       RESET
    ========================================= */

    * {
        margin: 0;
        padding: 0;
        box-sizing: border-box;
        font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
    }


    /* =========================================
       BODY
    ========================================= */

    body {
        height: 100vh;

        display: flex;
        justify-content: center;
        align-items: center;

        background:
            linear-gradient(
                -45deg,
                #145214,
                #39b54a,
                #0f3f0f,
                #66cdaa
            );

        background-size: 400% 400%;

        animation: gradientMove 10s ease infinite;

        overflow: hidden;

        position: relative;
    }


    /* =========================================
       ANIMATED BACKGROUND
    ========================================= */

    @keyframes gradientMove {

        0% {
            background-position: 0% 50%;
        }

        50% {
            background-position: 100% 50%;
        }

        100% {
            background-position: 0% 50%;
        }

    }


    /* =========================================
       FLOATING BACKGROUND SHAPES
    ========================================= */

    body::before,
    body::after {

        content: "";

        position: absolute;

        width: 300px;
        height: 300px;

        background: rgba(255, 255, 255, 0.08);

        border-radius: 50%;

        filter: blur(60px);

        animation: float 6s ease-in-out infinite;

        pointer-events: none;
    }


    body::before {

        top: 10%;
        left: 10%;

    }


    body::after {

        bottom: 10%;
        right: 10%;

        animation-delay: 3s;

    }


    @keyframes float {

        0%,
        100% {
            transform: translateY(0);
        }

        50% {
            transform: translateY(-30px);
        }

    }


    /* =========================================
       LOGIN BOX
    ========================================= */

    .login-box {

        width: 360px;

        padding: 40px;

        border-radius: 20px;

        background: rgba(255, 255, 255, 0.15);

        backdrop-filter: blur(15px);
        -webkit-backdrop-filter: blur(15px);

        border: 1px solid rgba(255, 255, 255, 0.3);

        box-shadow:
            0 15px 35px rgba(0, 0, 0, 0.2);

        text-align: center;

        animation: fadeIn 0.8s ease;

        position: relative;

        z-index: 2;
    }


    /* =========================================
       FADE IN ANIMATION
    ========================================= */

    @keyframes fadeIn {

        from {

            opacity: 0;

            transform: translateY(20px);

        }

        to {

            opacity: 1;

            transform: translateY(0);

        }

    }


    /* =========================================
       SWITCH LOGIN
       TOP LEFT OF LOGIN BOX
    ========================================= */

    .switch-login {

        position: absolute;

        top: 15px;
        left: 15px;

        z-index: 100;
    }


    /* =========================================
       SWITCH LOGIN BUTTON
    ========================================= */

    .switch-btn {

        display: flex;

        align-items: center;

        justify-content: center;

        gap: 7px;

        padding: 8px 11px;

        background: rgba(255, 255, 255, 0.95);

        color: #145214;

        border: 1px solid rgba(255, 255, 255, 0.5);

        border-radius: 9px;

        font-size: 12px;

        font-weight: bold;

        cursor: pointer;

        transition: 0.3s;

        box-shadow:
            0 4px 12px rgba(0, 0, 0, 0.15);
    }


    /* SWITCH ICON */

    .switch-btn .icon {

        font-size: 14px;

        display: flex;

        align-items: center;

        justify-content: center;
    }


    /* SWITCH ARROW */

    .switch-btn .arrow {

        font-size: 11px;

        transition: 0.3s;
    }


    /* SWITCH BUTTON HOVER */

    .switch-btn:hover {

        background: #d4ffd4;

        color: #145214;

        transform: translateY(-2px);

        box-shadow:
            0 6px 15px rgba(0, 0, 0, 0.2);
    }


    /* =========================================
       LOGIN OPTIONS DROPDOWN
    ========================================= */

    .login-options {

        position: absolute;

        top: 45px;
        left: 0;

        width: 190px;

        display: none;

        background: #ffffff;

        border-radius: 12px;

        padding: 8px;

        box-shadow:
            0 10px 25px rgba(0, 0, 0, 0.25);

        animation: dropdownFade 0.25s ease;
    }


    /* SHOW DROPDOWN */

    .login-options.show {

        display: block;

    }


    /* =========================================
       DROPDOWN ANIMATION
    ========================================= */

    @keyframes dropdownFade {

        from {

            opacity: 0;

            transform: translateY(-8px);

        }

        to {

            opacity: 1;

            transform: translateY(0);

        }

    }


    /* =========================================
       LOGIN OPTION LINKS
    ========================================= */

    .login-options a {

        display: flex;

        align-items: center;

        gap: 10px;

        padding: 10px;

        color: #222;

        text-decoration: none;

        font-size: 13px;

        font-weight: 600;

        border-radius: 8px;

        transition: 0.3s;
    }


    /* OPTION ICON */

    .option-icon {

        width: 26px;
        height: 26px;

        display: flex;

        align-items: center;

        justify-content: center;

        background: #eaf5ea;

        color: #145214;

        border-radius: 50%;

        font-size: 13px;

        transition: 0.3s;
    }


    /* OPTION HOVER */

    .login-options a:hover {

        background: #145214;

        color: #ffffff;

        transform: translateX(3px);
    }


    .login-options a:hover .option-icon {

        background: #ffffff;

        color: #145214;
    }


    /* =========================================
       LOGIN TITLE
    ========================================= */

    .login-box h2 {

        margin-top: 35px;

        margin-bottom: 20px;

        color: #ffffff;

        font-size: 26px;

        letter-spacing: 1px;
    }


    /* =========================================
       ERROR MESSAGE
    ========================================= */

    .error {

        color: #ff4d4d;

        font-size: 14px;

        margin-bottom: 10px;

        font-weight: bold;

        background: rgba(255, 255, 255, 0.2);

        padding: 8px;

        border-radius: 8px;
    }


    /* =========================================
       FORM
    ========================================= */

    form {

        width: 100%;
    }


    /* =========================================
       INPUTS
    ========================================= */

    input {

        width: 100%;

        padding: 14px;

        margin: 8px 0;

        border: none;

        border-radius: 12px;

        outline: none;

        font-size: 14px;

        background: rgba(255, 255, 255, 0.9);

        transition: 0.3s;
    }


    input:focus {

        transform: scale(1.03);

        box-shadow:
            0 0 10px rgba(57, 181, 74, 0.6);
    }


    /* =========================================
       LOGIN BUTTON
    ========================================= */

    .login-btn {

        width: 100%;

        padding: 14px;

        margin-top: 12px;

        border: none;

        border-radius: 12px;

        cursor: pointer;

        font-weight: bold;

        font-size: 15px;

        color: #ffffff;

        background:
            linear-gradient(
                135deg,
                #145214,
                #39b54a
            );

        transition: 0.3s;

        position: relative;

        overflow: hidden;
    }


    /* BUTTON SHINE EFFECT */

    .login-btn::after {

        content: "";

        position: absolute;

        top: 0;
        left: -100%;

        width: 100%;
        height: 100%;

        background: rgba(255, 255, 255, 0.2);

        transition: 0.4s;
    }


    .login-btn:hover::after {

        left: 100%;

    }


    /* BUTTON HOVER */

    .login-btn:hover {

        transform: translateY(-2px);

        box-shadow:
            0 10px 25px rgba(20, 82, 20, 0.4);
    }


    /* =========================================
       RESPONSIVE DESIGN
    ========================================= */

    @media (max-width: 500px) {

        .login-box {

            width: 90%;

            padding: 35px 25px;

        }


        .login-box h2 {

            font-size: 23px;

        }


        .switch-login {

            top: 15px;

            left: 15px;

        }

    }

</style>

</head>

<body>

<!-- =========================================
     LOGIN BOX
========================================= -->

<div class="login-box">


    <!-- =========================================
         SWITCH LOGIN
    ========================================= -->

    <div class="switch-login">


        <!-- SWITCH BUTTON -->

        <button
            type="button"
            class="switch-btn"
            onclick="toggleLoginOptions()"
        >

            <span class="icon">
                👤
            </span>

            <span>
                Switch Login
            </span>

            <span class="arrow">
                ▾
            </span>

        </button>


        <!-- =========================================
             LOGIN OPTIONS
        ========================================= -->

        <div
            class="login-options"
            id="loginOptions"
        >


            <!-- STUDENT LOGIN -->

            <a href="main_login.php">

                <span class="option-icon">
                    👨‍🎓
                </span>

                <span>
                    Student Login
                </span>

            </a>


            <!-- ADMIN LOGIN -->

            <a href="adminlogin.php">

                <span class="option-icon">
                    🛡️
                </span>

                <span>
                    Admin Login
                </span>

            </a>


            <!-- ADVISER LOGIN -->

            <a href="adviserlogin.php">

                <span class="option-icon">
                    👨‍🏫
                </span>

                <span>
                    Adviser Login
                </span>

            </a>


            <!-- SUPERADMIN LOGIN -->

            <a href="superadminlogin.php">

                <span class="option-icon">
                    ⭐
                </span>

                <span>
                    Superadmin Login
                </span>

            </a>


        </div>

    </div>


    <!-- =========================================
         LOGIN TITLE
    ========================================= -->

    <h2>
        Super Admin Login
    </h2>


    <!-- =========================================
         ERROR MESSAGE
    ========================================= -->

    <?php if ($error != "") { ?>

        <div class="error">
            <?= htmlspecialchars($error) ?>
        </div>

    <?php } ?>


    <!-- =========================================
         LOGIN FORM
    ========================================= -->

    <form method="POST">


        <!-- USERNAME -->

        <input
            type="text"
            name="username"
            placeholder="Username"
            required
        >


        <!-- PASSWORD -->

        <input
            type="password"
            name="password"
            placeholder="Password"
            required
        >


        <!-- LOGIN BUTTON -->

        <button
            type="submit"
            name="login"
            class="login-btn"
        >
            Login
        </button>


    </form>


</div>


<!-- =========================================
     JAVASCRIPT
========================================= -->

<script>


    /* =========================================
       TOGGLE LOGIN OPTIONS
    ========================================= */

    function toggleLoginOptions() {

        const options =
            document.getElementById("loginOptions");

        options.classList.toggle("show");

    }


    /* =========================================
       CLOSE DROPDOWN WHEN CLICKING OUTSIDE
    ========================================= */

    document.addEventListener(
        "click",
        function(event) {

            const switchLogin =
                document.querySelector(".switch-login");

            const options =
                document.getElementById("loginOptions");


            if (!switchLogin.contains(event.target)) {

                options.classList.remove("show");

            }

        }
    );

</script>

</body>

</html>
