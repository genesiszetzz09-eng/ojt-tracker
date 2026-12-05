<?php
session_start();

$message = $_SESSION['reset_message'] ?? '';
$message_type = $_SESSION['reset_message_type'] ?? '';

unset($_SESSION['reset_message']);
unset($_SESSION['reset_message_type']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Forgot Password - OJTRACK</title>

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: Arial, Helvetica, sans-serif;
        }

        body {
            min-height: 100vh;

            display: flex;
            justify-content: center;
            align-items: center;

            background: linear-gradient(
                135deg,
                #1f7a1f 60%,
                #ffffff 90%,
                #111111 100%
            );

            padding: 20px;
        }

        .container {
            width: 430px;

            background: white;

            border-radius: 20px;

            padding: 40px;

            box-shadow:
                0 15px 40px rgba(0,0,0,0.25);
        }

        .logo {
            text-align: center;

            font-size: 30px;

            font-weight: bold;

            color: #1f7a1f;

            margin-bottom: 8px;
        }

        .title {
            text-align: center;

            font-size: 25px;

            color: #111;

            margin-bottom: 10px;
        }

        .subtitle {
            text-align: center;

            color: #666;

            font-size: 14px;

            line-height: 1.5;

            margin-bottom: 25px;
        }

        .input-group {
            margin-bottom: 18px;
        }

        label {
            display: block;

            margin-bottom: 7px;

            font-size: 14px;

            font-weight: bold;

            color: #111;
        }

        input,
        select {
            width: 100%;

            height: 46px;

            padding: 0 14px;

            border: 2px solid #ddd;

            border-radius: 10px;

            outline: none;

            font-size: 15px;

            transition: 0.3s;
        }

        input:focus,
        select:focus {
            border-color: #1f7a1f;

            box-shadow:
                0 0 10px rgba(31,122,31,0.15);
        }

        .reset-btn {
            width: 100%;

            height: 46px;

            border: none;

            border-radius: 10px;

            background: #1f7a1f;

            color: white;

            font-size: 16px;

            font-weight: bold;

            cursor: pointer;

            transition: 0.3s;
        }

        .reset-btn:hover {
            background: #145214;

            transform: translateY(-2px);

            box-shadow:
                0 5px 12px rgba(20,82,20,0.25);
        }

        .message {
            padding: 12px;

            border-radius: 8px;

            margin-bottom: 18px;

            font-size: 14px;

            text-align: center;
        }

        .success {
            background: #eaf7ea;

            color: #176317;

            border: 1px solid #b8dfb8;
        }

        .error {
            background: #fdeaea;

            color: #a52222;

            border: 1px solid #efb5b5;
        }

        .back {
            text-align: center;

            margin-top: 20px;
        }

        .back a {
            color: #1f7a1f;

            text-decoration: none;

            font-weight: bold;

            font-size: 14px;
        }

        .back a:hover {
            text-decoration: underline;
        }

        .security-note {
            margin-top: 20px;

            padding: 12px;

            background: #f5f5f5;

            border-radius: 10px;

            font-size: 12px;

            color: #666;

            line-height: 1.5;

            text-align: center;

        }

        @media (max-width: 480px) {
            body {
                padding: 14px;
            }

            .container {
                width: 100%;
                padding: 28px 20px;
                border-radius: 16px;
            }

            .title {
                font-size: 22px;
            }
        }

    </style>
</head>

<body>

<div class="container">

    <div class="logo">
        OJTRACK SYSTEM
    </div>

    <h2 class="title">
        Forgot Password?
    </h2>

    <p class="subtitle">
        Enter the details linked to your student account. We will send a one-time recovery code to your registered email.
    </p>


    <?php if ($message): ?>

        <div class="message <?php echo htmlspecialchars($message_type, ENT_QUOTES, 'UTF-8'); ?>">
        <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
        </div>

    <?php endif; ?>


    <form
        action="forgot_password_process.php"
        method="POST"
    >

        <div class="input-group">

            <label>
                Student ID No.
            </label>

            <input
                type="text"
                name="student_id"
                placeholder="Enter your Student ID"
                required
            >

        </div>

        <div class="input-group">

            <label for="department">
                Department
            </label>

            <select
                id="department"
                name="department"
                required
            >
                <option value="">Select your department</option>
                <option value="CCSE">CCSE</option>
                <option value="CCST">CCST</option>
                <option value="COA">COA</option>
                <option value="CTED">CTED</option>
                <option value="HM">HM</option>
                <option value="BA">BA</option>
                <option value="CAS">CAS</option>
            </select>

        </div>

        <div class="input-group">

            <label for="email">
                Registered Email Address
            </label>

            <input
                type="email"
                id="email"
                name="email"
                placeholder="Enter your registered email"
                required
                autocomplete="email"
            >

        </div>


        <button
            type="submit"
            class="reset-btn"
        >
            Recover Account
        </button>

    </form>


    <div class="back">

        <a href="main_login.php">
            ← Back to Student Login
        </a>

    </div>


    <div class="security-note">

        🔒 Your Student ID, department, and email must match the
        information registered in your OJTRACK account. A recovery code will be sent to your registered email.

    </div>

</div>

</body>
</html>