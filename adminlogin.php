<?php
session_start();
include "db_connect.php";

$error = "";

if(isset($_POST['login'])){

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    try {
        $adminsCollection = getAdminsCollection();
        $row = $adminsCollection->findOne(['username' => $username]);
        $storedPassword = (string)($row['password'] ?? $row['password_hash'] ?? '');
        $passwordMatches = $row && $storedPassword !== '' && (
            password_verify($password, $storedPassword) ||
            hash_equals($storedPassword, (string)$password)
        );
        $accountStatuses = [
            strtolower(trim((string)($row['status'] ?? ''))),
            strtolower(trim((string)($row['account_status'] ?? '')))
        ];
        $accountIsInactive = array_intersect(
            $accountStatuses,
            ['inactive', 'revoked', 'disabled', 'deactivated']
        ) !== [];

        if ($passwordMatches && !$accountIsInactive) {
            try {
                $adminsCollection->updateOne(
                    ['_id' => $row['_id']],
                    [
                        '$set' => [
                            'last_login' => new MongoDB\BSON\UTCDateTime()
                        ]
                    ]
                );
            } catch (Throwable $logError) {
                error_log('Admin login timestamp update failed: ' . $logError->getMessage());
            }

            logAccountActivity('admin', $username, 'Admin Login', 'Admin signed in.');
            $_SESSION['admin'] = $username;
            header("Location: adminpage.php");
            exit();
        } else {
            $error = $passwordMatches && $accountIsInactive
                ? "This account has been deactivated. Contact your superadmin."
                : "Invalid Username or Password";
        }
    } catch (Throwable $e) {
        error_log('Admin login failed: ' . $e->getMessage());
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

<title>OJTRACK Admin Login</title>


<style>

/* =========================================
   RESET
========================================= */

*{
    margin:0;
    padding:0;
    box-sizing:border-box;
    font-family:Arial, Helvetica, sans-serif;
}


/* =========================================
   BODY
========================================= */

body{

    min-height:100vh;

    display:flex;

    justify-content:center;

    align-items:center;

    background:linear-gradient(
        135deg,
        #145214 60%,
        #ffffff 90%,
        #111111 100%
    );

}


/* =========================================
   LOGIN CONTAINER
========================================= */

.login-container{

    width:420px;

    background:white;

    padding:40px;

    border-radius:20px;

    box-shadow:
        0 10px 30px rgba(0,0,0,0.2);

    animation:
        fadeIn 0.8s ease;

    position:relative;

}


/* =========================================
   SWITCH LOGIN
========================================= */

.switch-login{

    position:absolute;

    top:20px;

    left:20px;

    z-index:100;

}


/* =========================================
   SWITCH BUTTON
========================================= */

.switch-btn{

    display:flex;

    align-items:center;

    gap:7px;

    padding:9px 13px;

    background:#ffffff;

    color:#145214;

    border:2px solid #145214;

    border-radius:10px;

    font-size:12px;

    font-weight:bold;

    cursor:pointer;

    transition:0.3s;

    box-shadow:
        0 4px 10px rgba(0,0,0,0.08);

}


/* SWITCH ICON */

.switch-btn .icon{

    font-size:16px;

    display:flex;

    align-items:center;

    justify-content:center;

}


/* SWITCH BUTTON HOVER */

.switch-btn:hover{

    background:#145214;

    color:#ffffff;

    transform:translateY(-2px);

    box-shadow:
        0 6px 15px
        rgba(20,82,20,0.25);

}


/* =========================================
   LOGIN OPTIONS DROPDOWN
========================================= */

.login-options{

    position:absolute;

    top:46px;

    left:0;

    width:190px;

    display:none;

    background:#ffffff;

    border:2px solid #e5e5e5;

    border-radius:12px;

    padding:8px;

    box-shadow:
        0 10px 25px
        rgba(0,0,0,0.15);

    animation:
        fadeInMenu 0.25s ease;

}


/* SHOW DROPDOWN */

.login-options.show{

    display:block;

}


/* =========================================
   LOGIN OPTION LINKS
========================================= */

.login-options a{

    display:flex;

    align-items:center;

    gap:10px;

    padding:11px 12px;

    color:#111111;

    text-decoration:none;

    font-size:14px;

    font-weight:600;

    border-radius:8px;

    transition:0.3s;

}


/* =========================================
   OPTION ICON
========================================= */

.login-options a .option-icon{

    width:25px;

    height:25px;

    display:flex;

    align-items:center;

    justify-content:center;

    background:#eaf5ea;

    color:#145214;

    border-radius:50%;

    font-size:13px;

    transition:0.3s;

}


/* =========================================
   OPTION HOVER
========================================= */

.login-options a:hover{

    background:#145214;

    color:#ffffff;

    transform:translateX(3px);

}


.login-options a:hover .option-icon{

    background:#ffffff;

    color:#145214;

}


/* =========================================
   LOGO
========================================= */

.logo{

    text-align:center;

    margin-bottom:25px;

    /* Creates space for switch button */

    padding-top:35px;

}


.logo h1{

    color:#145214;

    font-size:36px;

    margin-bottom:5px;

}


.logo p{

    color:#666;

    font-size:14px;

}


/* =========================================
   FORM
========================================= */

.form-group{

    margin-bottom:20px;

}


.form-group label{

    display:block;

    margin-bottom:8px;

    font-weight:bold;

    color:#333;

}


.form-group input{

    width:100%;

    padding:14px;

    border:1px solid #ccc;

    border-radius:12px;

    font-size:15px;

    transition:0.3s;

}


.form-group input:focus{

    border-color:#145214;

    outline:none;

    box-shadow:
        0 0 8px
        rgba(20,82,20,0.2);

}


/* =========================================
   LOGIN BUTTON
========================================= */

.login-btn{

    width:100%;

    padding:14px;

    border:none;

    border-radius:12px;

    background:#145214;

    color:white;

    font-size:16px;

    font-weight:bold;

    cursor:pointer;

    transition:0.3s;

}


.login-btn:hover{

    background:#1f7a1f;

    transform:translateY(-2px);

}


/* =========================================
   ERROR
========================================= */

.error{

    background:#ffebeb;

    color:red;

    padding:12px;

    border-radius:10px;

    margin-bottom:20px;

    text-align:center;

    font-size:14px;

}


/* =========================================
   FOOTER
========================================= */

.footer{

    text-align:center;

    margin-top:20px;

    font-size:13px;

    color:#666;

}


/* =========================================
   ANIMATION
========================================= */

@keyframes fadeIn{

    from{

        opacity:0;

        transform:
            translateY(40px);

    }

    to{

        opacity:1;

        transform:
            translateY(0);

    }

}


@keyframes fadeInMenu{

    from{

        opacity:0;

        transform:
            translateY(-8px);

    }

    to{

        opacity:1;

        transform:
            translateY(0);

    }

}


/* =========================================
   RESPONSIVE
========================================= */

@media(max-width:500px){

    .login-container{

        width:95%;

        padding:30px 20px;

    }


    .logo h1{

        font-size:30px;

    }


    .switch-login{

        top:15px;

        left:15px;

    }

}


</style>

</head>


<body>


<!-- =========================================
     LOGIN CONTAINER
========================================= -->

<div class="login-container">


    <!-- =========================================
         SWITCH LOGIN BUTTON
    ========================================= -->

    <div class="switch-login">


        <!-- BUTTON -->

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

            <span>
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


            <!-- STUDENT -->

            <a href="main_login.php">

                <span class="option-icon">
                    👨‍🎓
                </span>

                <span>
                    Student Login
                </span>

            </a>


            <!-- ADMIN -->

            <a href="adminlogin.php">

                <span class="option-icon">
                    🛡️
                </span>

                <span>
                    Admin Login
                </span>

            </a>


            <!-- ADVISER -->

            <a href="adviserlogin.php">

                <span class="option-icon">
                    👨‍🏫
                </span>

                <span>
                    Adviser Login
                </span>

            </a>


            <!-- SUPERADMIN -->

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
         LOGO
    ========================================= -->

    <div class="logo">

        <h1>
            OJTRACK
        </h1>

        <p>
            Admin Monitoring System
        </p>

    </div>


    <!-- =========================================
         ERROR MESSAGE
    ========================================= -->

    <?php if($error != ""){ ?>

        <div class="error">

            <?= htmlspecialchars($error) ?>

        </div>

    <?php } ?>


    <!-- =========================================
         LOGIN FORM
    ========================================= -->

    <form
        method="POST"
    >


        <!-- USERNAME -->

        <div class="form-group">

            <label>
                Admin Username
            </label>

            <input
                type="text"
                name="username"
                placeholder="Enter admin username"
                required
            >

        </div>


        <!-- PASSWORD -->

        <div class="form-group">

            <label>
                Password
            </label>

            <input
                type="password"
                name="password"
                placeholder="Enter password"
                required
            >

        </div>


        <!-- LOGIN BUTTON -->

        <button
            type="submit"
            name="login"
            class="login-btn"
        >

            Login

        </button>


    </form>


    <!-- =========================================
         FOOTER
    ========================================= -->

    <div class="footer">

        © 2026 OJTRACK Admin Panel

    </div>


</div>


<!-- =========================================
     JAVASCRIPT
========================================= -->

<script>


/* =========================================
   TOGGLE LOGIN OPTIONS
========================================= */

function toggleLoginOptions(){

    const options =
        document.getElementById(
            "loginOptions"
        );


    options.classList.toggle(
        "show"
    );

}


/* =========================================
   CLOSE MENU WHEN CLICKING OUTSIDE
========================================= */

document.addEventListener(
    "click",
    function(event){

        const switchLogin =
            document.querySelector(
                ".switch-login"
            );


        const options =
            document.getElementById(
                "loginOptions"
            );


        if(
            !switchLogin.contains(
                event.target
            )
        ){

            options.classList.remove(
                "show"
            );

        }

    }
);


</script>


</body>

</html>
