<?php

include "db_connect.php";

/*
=========================================================
GET EMAIL ADDRESS
=========================================================
*/

$emailAddress = strtolower(
    trim(
        $_GET['email'] ??
        $_POST['email_address'] ??
        ''
    )
);

$message = '';

$messageType = '';


/*
=========================================================
VERIFY OTP
=========================================================
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $otp = trim($_POST['otp'] ?? '');

    $pendingCollection =
        $conn->selectCollection('pending_registrations');

    $pending = $pendingCollection->findOne([
        'email_address' => $emailAddress
    ]);


    /*
    =====================================================
    CHECK IF REGISTRATION EXISTS
    =====================================================
    */

    if (!$pending) {

        $message =
            'Registration information could not be found. Please register again.';

        $messageType = 'error';

    }


    /*
    =====================================================
    CHECK OTP EXPIRATION
    =====================================================
    */

    elseif (
        !isset($pending['otp_expires_at']) ||
        $pending['otp_expires_at']->toDateTime()->getTimestamp() < time()
    ) {

        $message =
            'This verification code has expired. Please register again.';

        $messageType = 'error';

    }


    /*
    =====================================================
    VERIFY OTP FORMAT + HASH
    =====================================================
    */

    elseif (
        !preg_match('/^[0-9]{6}$/', $otp) ||
        !password_verify(
            $otp,
            $pending['otp_hash']
        )
    ) {

        $message =
            'The verification code is incorrect. Please try again.';

        $messageType = 'error';

    }


    /*
    =====================================================
    CREATE STUDENT ACCOUNT
    =====================================================
    */

    else {

        try {

            $studentsCollection = getStudentsCollection();
            $emailPattern = new MongoDB\BSON\Regex(
                '^' . preg_quote((string)$pending['email_address'], '/') . '$',
                'i'
            );
            $identityConditions = [];
            foreach (['email', 'email_address', 'emailAddress'] as $field) {
                $identityConditions[] = [$field => $emailPattern];
            }
            if ($studentsCollection->findOne(['$or' => $identityConditions])) {
                throw new RuntimeException('Email is already registered.');
            }

            $temporaryStudentId = 'pending_' . bin2hex(random_bytes(12));
            $passwordCreatedAt = $pending['date_created'] ?? new MongoDB\BSON\UTCDateTime();
            $studentsCollection->insertOne([
                'student_number' => $temporaryStudentId,
                'email_address' => (string)($pending['email_address'] ?? ''),
                'password' => (string)($pending['password'] ?? ''),
                'status' => 'Active',
                'date_created' => $passwordCreatedAt,
                'password_updated_at' => $passwordCreatedAt,
                'profile_completed' => false,
                'biometric_enrollment_required' => true
            ]);


            /*
            =================================================
            DELETE PENDING REGISTRATION
            =================================================
            */

            $pendingCollection->deleteOne([
                '_id' => $pending['_id']
            ]);


            /*
            =================================================
            SUCCESS MESSAGE
            =================================================
            */

            echo "
            <!DOCTYPE html>
            <html>
            <head>
                <meta charset='UTF-8'>
                <title>Registration Successful</title>

                <style>

                    body {
                        margin: 0;
                        min-height: 100vh;

                        display: flex;
                        align-items: center;
                        justify-content: center;

                        font-family:
                            Arial,
                            Helvetica,
                            sans-serif;

                        background:
                            linear-gradient(
                                135deg,
                                #0b3d0b,
                                #145214,
                                #237a23
                            );

                        color: white;
                    }

                    .success-box {
                        width: min(90%, 420px);

                        background: white;

                        color: #263326;

                        padding: 45px 30px;

                        border-radius: 25px;

                        text-align: center;

                        box-shadow:
                            0 25px 60px
                            rgba(0,0,0,.25);

                        animation:
                            successIn .5s ease;
                    }

                    .success-icon {
                        width: 85px;
                        height: 85px;

                        margin: 0 auto 20px;

                        border-radius: 50%;

                        display: flex;
                        align-items: center;
                        justify-content: center;

                        background: #e7f7e7;

                        color: #145214;

                        font-size: 45px;

                        animation:
                            pop .5s ease;
                    }

                    h1 {
                        color: #145214;
                        margin-bottom: 10px;
                    }

                    p {
                        color: #697469;
                        line-height: 1.6;
                    }

                    @keyframes successIn {

                        from {
                            opacity: 0;
                            transform: translateY(25px);
                        }

                        to {
                            opacity: 1;
                            transform: translateY(0);
                        }

                    }

                    @keyframes pop {

                        0% {
                            transform: scale(.5);
                        }

                        70% {
                            transform: scale(1.15);
                        }

                        100% {
                            transform: scale(1);
                        }

                    }

                </style>

            </head>

            <body>

                <div class='success-box'>

                    <div class='success-icon'>
                        ✓
                    </div>

                    <h1>
                        Registration Successful!
                    </h1>

                    <p>
                        Your OJTRACK account has been
                        successfully verified.
                    </p>

                    <p>
                        Sign in to complete your student profile...
                    </p>

                </div>

                <script>

                    setTimeout(function() {

                        window.location.href =
                            'main_login.php';

                    }, 2500);

                </script>

            </body>
            </html>
            ";

            exit();


        } catch (Throwable $e) {

            error_log(
                'Student verification failed: ' .
                $e->getMessage()
            );

            $message =
                'The account could not be created. Please try again.';

            $messageType = 'error';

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

    <title>
        Verify OJTRACK Account
    </title>


    <style>

        /*
        =====================================================
        GLOBAL
        =====================================================
        */

        * {
            box-sizing: border-box;
        }


        html {
            scroll-behavior: smooth;
        }


        body {

            margin: 0;

            min-height: 100vh;

            font-family:
                Arial,
                Helvetica,
                sans-serif;

            background:
                linear-gradient(
                    135deg,
                    #071f07,
                    #0c380c,
                    #145214,
                    #1f751f
                );

            display: flex;

            align-items: center;

            justify-content: center;

            overflow-x: hidden;

            padding: 30px 15px;

            color: #263326;

        }


        /*
        =====================================================
        ANIMATED BACKGROUND
        =====================================================
        */

        .background-shape {

            position: fixed;

            border-radius: 50%;

            pointer-events: none;

            filter: blur(2px);

            opacity: .25;

            animation:
                floating 7s ease-in-out infinite;

        }


        .shape-one {

            width: 260px;
            height: 260px;

            background: #4caf50;

            top: -100px;
            left: -80px;

        }


        .shape-two {

            width: 300px;
            height: 300px;

            background: #79c879;

            bottom: -130px;
            right: -100px;

            animation-delay: 2s;

        }


        .shape-three {

            width: 120px;
            height: 120px;

            background: #a5d6a7;

            top: 25%;
            right: 10%;

            animation-delay: 1s;

        }


        @keyframes floating {

            0%,
            100% {
                transform:
                    translateY(0)
                    rotate(0deg);
            }

            50% {
                transform:
                    translateY(-25px)
                    rotate(8deg);
            }

        }


        /*
        =====================================================
        MAIN CONTAINER
        =====================================================
        */

        .verification-wrapper {

            position: relative;

            width: 100%;

            max-width: 480px;

            z-index: 2;

        }


        /*
        =====================================================
        CARD
        =====================================================
        */

        .verification-card {

            background:
                rgba(255,255,255,.97);

            border-radius: 28px;

            padding: 38px;

            box-shadow:
                0 30px 80px
                rgba(0,0,0,.28);

            text-align: center;

            animation:
                cardAppear .7s ease;

        }


        @keyframes cardAppear {

            from {

                opacity: 0;

                transform:
                    translateY(30px)
                    scale(.97);

            }

            to {

                opacity: 1;

                transform:
                    translateY(0)
                    scale(1);

            }

        }


        /*
        =====================================================
        LOGO
        =====================================================
        */

        .logo-container {

            width: 78px;
            height: 78px;

            margin: 0 auto 18px;

            border-radius: 22px;

            background:
                linear-gradient(
                    135deg,
                    #145214,
                    #2c8a2c
                );

            display: flex;

            align-items: center;

            justify-content: center;

            color: white;

            font-size: 25px;

            font-weight: 900;

            letter-spacing: -1px;

            box-shadow:
                0 10px 25px
                rgba(20,82,20,.3);

            animation:
                logoFloat 3s ease-in-out infinite;

        }


        @keyframes logoFloat {

            0%,
            100% {
                transform: translateY(0);
            }

            50% {
                transform: translateY(-5px);
            }

        }


        /*
        =====================================================
        TITLE
        =====================================================
        */

        .title {

            margin: 0;

            color: #145214;

            font-size: 28px;

            font-weight: 800;

        }


        .subtitle {

            margin: 10px auto 25px;

            color: #697469;

            font-size: 14px;

            line-height: 1.7;

            max-width: 390px;

        }


        /*
        =====================================================
        EMAIL DISPLAY
        =====================================================
        */

        .email-display {

            display: inline-flex;

            align-items: center;

            gap: 8px;

            max-width: 100%;

            padding: 9px 14px;

            margin-bottom: 28px;

            background: #f0f7f0;

            border: 1px solid #d8ead8;

            border-radius: 50px;

            color: #145214;

            font-size: 13px;

            font-weight: 600;

            overflow: hidden;

            text-overflow: ellipsis;

            white-space: nowrap;

        }


        .email-icon {

            font-size: 16px;

        }


        /*
        =====================================================
        ERROR MESSAGE
        =====================================================
        */

        .error-message {

            display: flex;

            align-items: center;

            gap: 10px;

            padding: 13px 15px;

            margin-bottom: 22px;

            border-radius: 12px;

            background: #fff0f0;

            border: 1px solid #ffd0d0;

            color: #b42323;

            font-size: 13px;

            line-height: 1.5;

            text-align: left;

            animation:
                shake .35s ease;

        }


        @keyframes shake {

            0%,
            100% {
                transform: translateX(0);
            }

            25% {
                transform: translateX(-6px);
            }

            75% {
                transform: translateX(6px);
            }

        }


        /*
        =====================================================
        OTP LABEL
        =====================================================
        */

        .otp-label {

            display: block;

            margin-bottom: 14px;

            color: #475247;

            font-size: 13px;

            font-weight: 700;

            text-align: left;

        }


        /*
        =====================================================
        OTP INPUTS
        =====================================================
        */

        .otp-container {

            display: flex;

            justify-content: center;

            gap: 9px;

            margin-bottom: 20px;

        }


        .otp-input {

            width: 52px;

            height: 62px;

            border: 2px solid #d9e5d9;

            border-radius: 14px;

            outline: none;

            background: #fafdf9;

            color: #145214;

            text-align: center;

            font-size: 25px;

            font-weight: 800;

            transition:
                border-color .2s ease,
                box-shadow .2s ease,
                transform .2s ease,
                background .2s ease;

        }


        .otp-input:hover {

            border-color: #8fbc8f;

        }


        .otp-input:focus {

            border-color: #145214;

            background: #f1f9f1;

            box-shadow:
                0 0 0 4px
                rgba(20,82,20,.10);

            transform:
                translateY(-3px);

        }


        .otp-input.filled {

            border-color: #3b873b;

            background: #f0f8f0;

        }


        /*
        =====================================================
        VERIFY BUTTON
        =====================================================
        */

        .verify-button {

            position: relative;

            width: 100%;

            border: none;

            border-radius: 14px;

            padding: 16px;

            background:
                linear-gradient(
                    135deg,
                    #145214,
                    #267a26
                );

            color: white;

            font-size: 15px;

            font-weight: 700;

            cursor: pointer;

            overflow: hidden;

            transition:
                transform .2s ease,
                box-shadow .2s ease;

            box-shadow:
                0 8px 20px
                rgba(20,82,20,.25);

        }


        .verify-button:hover {

            transform:
                translateY(-2px);

            box-shadow:
                0 12px 25px
                rgba(20,82,20,.32);

        }


        .verify-button:active {

            transform:
                translateY(1px);

        }


        .verify-button::before {

            content: "";

            position: absolute;

            top: 0;

            left: -100%;

            width: 100%;

            height: 100%;

            background:
                linear-gradient(
                    90deg,
                    transparent,
                    rgba(255,255,255,.25),
                    transparent
                );

            transition:
                left .5s ease;

        }


        .verify-button:hover::before {

            left: 100%;

        }


        /*
        =====================================================
        COUNTDOWN
        =====================================================
        */

        .timer-container {

            margin-top: 18px;

            padding: 12px;

            background: #f7faf7;

            border-radius: 12px;

            color: #697469;

            font-size: 12px;

        }


        .timer {

            color: #145214;

            font-weight: 800;

        }


        /*
        =====================================================
        RESEND
        =====================================================
        */

        .resend-container {

            margin-top: 22px;

            font-size: 13px;

            color: #737d73;

        }


        .resend-button {

            border: none;

            background: none;

            color: #145214;

            font-weight: 700;

            cursor: pointer;

            padding: 3px;

            transition:
                color .2s ease;

        }


        .resend-button:hover {

            color: #0b330b;

            text-decoration: underline;

        }


        .resend-button:disabled {

            color: #a6afa6;

            cursor: not-allowed;

            text-decoration: none;

        }


        /*
        =====================================================
        SECURITY NOTE
        =====================================================
        */

        .security-note {

            display: flex;

            align-items: flex-start;

            gap: 10px;

            margin-top: 28px;

            padding-top: 20px;

            border-top:
                1px solid #e7eee7;

            text-align: left;

        }


        .security-icon {

            flex-shrink: 0;

            width: 32px;

            height: 32px;

            border-radius: 9px;

            display: flex;

            align-items: center;

            justify-content: center;

            background: #eaf5ea;

            color: #145214;

        }


        .security-text {

            margin: 0;

            color: #7a837a;

            font-size: 11px;

            line-height: 1.6;

        }


        .security-text strong {

            color: #4b554b;

        }


        /*
        =====================================================
        FOOTER
        =====================================================
        */

        .footer {

            margin-top: 18px;

            text-align: center;

            color: rgba(255,255,255,.7);

            font-size: 11px;

        }


        /*
        =====================================================
        RESPONSIVE
        =====================================================
        */

        @media (max-width: 480px) {

            body {

                padding:
                    20px 12px;

            }


            .verification-card {

                padding:
                    30px 20px;

                border-radius:
                    22px;

            }


            .title {

                font-size:
                    24px;

            }


            .otp-container {

                gap:
                    6px;

            }


            .otp-input {

                width:
                    44px;

                height:
                    56px;

                font-size:
                    22px;

                border-radius:
                    12px;

            }

        }


        @media (max-width: 350px) {

            .otp-container {

                gap:
                    4px;

            }


            .otp-input {

                width:
                    39px;

                height:
                    52px;

                font-size:
                    19px;

            }

        }

    </style>

</head>


<body>


    <!-- BACKGROUND DECORATIONS -->

    <div
        class="background-shape shape-one"
    ></div>

    <div
        class="background-shape shape-two"
    ></div>

    <div
        class="background-shape shape-three"
    ></div>


    <main class="verification-wrapper">


        <section class="verification-card">


            <!-- LOGO -->

            <div class="logo-container">
                OT
            </div>


            <!-- TITLE -->

            <h1 class="title">
                Verify Your Account
            </h1>


            <p class="subtitle">

                We've sent a 6-digit verification code
                to your email address.

                Enter it below to complete your
                OJTRACK registration.

            </p>


            <!-- EMAIL -->

            <div class="email-display">

                <span class="email-icon">
                    ✉
                </span>

                <span>
                    <?php
                    echo htmlspecialchars(
                        $emailAddress,
                        ENT_QUOTES,
                        'UTF-8'
                    );
                    ?>
                </span>

            </div>


            <!-- ERROR -->

            <?php if ($message): ?>

                <div
                    class="error-message"
                    role="alert"
                >

                    <span>
                        ⚠️
                    </span>

                    <span>

                        <?php
                        echo htmlspecialchars(
                            $message,
                            ENT_QUOTES,
                            'UTF-8'
                        );
                        ?>

                    </span>

                </div>

            <?php endif; ?>


            <!-- FORM -->

            <form
                method="post"
                id="otpForm"
                autocomplete="off"
            >


                <input
                    type="hidden"
                    name="email_address"
                    value="<?php
                        echo htmlspecialchars(
                            $emailAddress,
                            ENT_QUOTES,
                            'UTF-8'
                        );
                    ?>"
                >


                <label
                    class="otp-label"
                >
                    Enter verification code
                </label>


                <!-- OTP BOXES -->

                <div
                    class="otp-container"
                    id="otpContainer"
                >

                    <input
                        class="otp-input"
                        type="text"
                        inputmode="numeric"
                        maxlength="1"
                        autocomplete="one-time-code"
                        aria-label="OTP digit 1"
                    >

                    <input
                        class="otp-input"
                        type="text"
                        inputmode="numeric"
                        maxlength="1"
                        aria-label="OTP digit 2"
                    >

                    <input
                        class="otp-input"
                        type="text"
                        inputmode="numeric"
                        maxlength="1"
                        aria-label="OTP digit 3"
                    >

                    <input
                        class="otp-input"
                        type="text"
                        inputmode="numeric"
                        maxlength="1"
                        aria-label="OTP digit 4"
                    >

                    <input
                        class="otp-input"
                        type="text"
                        inputmode="numeric"
                        maxlength="1"
                        aria-label="OTP digit 5"
                    >

                    <input
                        class="otp-input"
                        type="text"
                        inputmode="numeric"
                        maxlength="1"
                        aria-label="OTP digit 6"
                    >

                </div>


                <!-- HIDDEN COMPLETE OTP -->

                <input
                    type="hidden"
                    name="otp"
                    id="otp"
                >


                <!-- VERIFY -->

                <button
                    type="submit"
                    class="verify-button"
                    id="verifyButton"
                >

                    <span id="buttonText">
                        Verify Account
                    </span>

                </button>


            </form>


            <!-- TIMER -->

            <div class="timer-container">

                ⏱ Your code expires in

                <span
                    class="timer"
                    id="timer"
                >
                    10:00
                </span>

            </div>


            <!-- RESEND -->

            <div class="resend-container">

                Didn't receive the code?

                <button
                    type="button"
                    class="resend-button"
                    id="resendButton"
                >
                    Resend Code
                </button>

            </div>


            <!-- SECURITY -->

            <div class="security-note">

                <div class="security-icon">
                    🔐
                </div>

                <p class="security-text">

                    <strong>
                        Keep your code private.
                    </strong>

                    Never share your verification code
                    with anyone.

                    OJTRACK staff will never ask for
                    your OTP or password.

                </p>

            </div>


        </section>


        <div class="footer">

            OJTRACK • OJT Management System

        </div>


    </main>


    <script>

        /*
        =====================================================
        OTP INPUT SYSTEM
        =====================================================
        */

        const inputs =
            document.querySelectorAll(
                '.otp-input'
            );

        const hiddenOtp =
            document.getElementById(
                'otp'
            );

        const form =
            document.getElementById(
                'otpForm'
            );

        const button =
            document.getElementById(
                'verifyButton'
            );

        const buttonText =
            document.getElementById(
                'buttonText'
            );


        /*
        =====================================================
        INPUT DIGITS
        =====================================================
        */

        inputs.forEach(function(input, index) {


            input.addEventListener(
                'input',
                function(e) {

                    let value =
                        e.target.value
                        .replace(/\D/g, '');

                    e.target.value =
                        value.slice(0, 1);


                    if (value) {

                        e.target.classList.add(
                            'filled'
                        );


                        if (
                            index <
                            inputs.length - 1
                        ) {

                            inputs[index + 1].focus();

                        }

                    }

                    updateOtp();

                }
            );


            /*
            =================================================
            BACKSPACE
            =================================================
            */

            input.addEventListener(
                'keydown',
                function(e) {

                    if (
                        e.key === 'Backspace' &&
                        !input.value &&
                        index > 0
                    ) {

                        inputs[index - 1].focus();

                    }

                }
            );


            /*
            =================================================
            ARROW LEFT
            =================================================
            */

            input.addEventListener(
                'keydown',
                function(e) {

                    if (
                        e.key === 'ArrowLeft' &&
                        index > 0
                    ) {

                        inputs[index - 1].focus();

                    }

                }
            );


            /*
            =================================================
            ARROW RIGHT
            =================================================
            */

            input.addEventListener(
                'keydown',
                function(e) {

                    if (
                        e.key === 'ArrowRight' &&
                        index <
                        inputs.length - 1
                    ) {

                        inputs[index + 1].focus();

                    }

                }
            );


        });


        /*
        =====================================================
        PASTE OTP
        =====================================================
        */

        document
            .getElementById('otpContainer')
            .addEventListener(
                'paste',
                function(e) {

                    e.preventDefault();

                    const pasted =
                        (
                            e.clipboardData ||
                            window.clipboardData
                        )
                        .getData('text')
                        .replace(/\D/g, '')
                        .slice(0, 6);


                    if (!pasted) {
                        return;
                    }


                    pasted
                        .split('')
                        .forEach(
                            function(
                                digit,
                                index
                            ) {

                                if (
                                    inputs[index]
                                ) {

                                    inputs[index]
                                        .value =
                                        digit;

                                    inputs[index]
                                        .classList
                                        .add(
                                            'filled'
                                        );

                                }

                            }
                        );


                    updateOtp();


                    if (
                        pasted.length === 6
                    ) {

                        inputs[5].focus();

                    }

                }
            );


        /*
        =====================================================
        UPDATE HIDDEN OTP
        =====================================================
        */

        function updateOtp() {

            let code = '';

            inputs.forEach(
                function(input) {

                    code += input.value;

                }
            );


            hiddenOtp.value = code;

        }


        /*
        =====================================================
        FORM VALIDATION
        =====================================================
        */

        form.addEventListener(
            'submit',
            function(e) {

                updateOtp();


                if (
                    hiddenOtp.value.length !== 6
                ) {

                    e.preventDefault();


                    inputs.forEach(
                        function(input) {

                            input.animate(
                                [
                                    {
                                        transform:
                                            'translateX(0)'
                                    },
                                    {
                                        transform:
                                            'translateX(-5px)'
                                    },
                                    {
                                        transform:
                                            'translateX(5px)'
                                    },
                                    {
                                        transform:
                                            'translateX(0)'
                                    }
                                ],
                                {
                                    duration: 300
                                }
                            );

                        }
                    );


                    inputs[0].focus();

                    return;

                }


                button.disabled = true;

                buttonText.textContent =
                    'Verifying...';

            }
        );


        /*
        =====================================================
        COUNTDOWN TIMER
        =====================================================
        */

        let remainingSeconds = 600;


        const timer =
            document.getElementById(
                'timer'
            );


        function updateTimer() {

            const minutes =
                Math.floor(
                    remainingSeconds / 60
                );


            const seconds =
                remainingSeconds % 60;


            timer.textContent =
                String(minutes)
                    .padStart(2, '0')
                + ':' +
                String(seconds)
                    .padStart(2, '0');


            if (
                remainingSeconds <= 60
            ) {

                timer.style.color =
                    '#c62828';

            }


            if (
                remainingSeconds <= 0
            ) {

                timer.textContent =
                    'Expired';

                return;

            }


            remainingSeconds--;

        }


        updateTimer();


        const countdown =
            setInterval(
                function() {

                    updateTimer();


                    if (
                        remainingSeconds <= 0
                    ) {

                        clearInterval(
                            countdown
                        );

                    }

                },
                1000
            );


        /*
        =====================================================
        RESEND BUTTON
        =====================================================
        */

        const resendButton =
            document.getElementById(
                'resendButton'
            );


        resendButton.addEventListener(
            'click',
            function() {

                /*
                ------------------------------------------------
                IMPORTANT:
                ------------------------------------------------

                This button currently provides the UI only.

                Connect it to your PHP resend-OTP endpoint
                if you already have one.
                */

                resendButton.disabled =
                    true;

                resendButton.textContent =
                    'Sending...';


                setTimeout(
                    function() {

                        resendButton.textContent =
                            'Code Sent ✓';


                        remainingSeconds =
                            600;


                        setTimeout(
                            function() {

                                resendButton.disabled =
                                    false;

                                resendButton.textContent =
                                    'Resend Code';

                            },
                            30000
                        );

                    },
                    1000
                );

            }
        );


        /*
        =====================================================
        AUTO FOCUS FIRST INPUT
        =====================================================
        */

        window.addEventListener(
            'load',
            function() {

                inputs[0].focus();

            }
        );

    </script>

</body>

</html>
