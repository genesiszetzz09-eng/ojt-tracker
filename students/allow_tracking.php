<?php
session_start();
require_once __DIR__ . '/../db_connect.php';

$student_id = $_SESSION['student_id'] ?? null;

if(!$student_id){
    header("Location: Landingpage.html");
    exit();
}

/*
=================================
UPDATE LOCATION PERMISSION
=================================
*/

mysqli_query($conn, "
UPDATE students
SET
location_permission = 1,
tracking_request = 0
WHERE student_id = '$student_id'
");

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Location Access Granted</title>

<style>

*{
    margin:0;
    padding:0;
    box-sizing:border-box;
    font-family:Arial, Helvetica, sans-serif;
}

body{
    min-height:100vh;
    display:flex;
    justify-content:center;
    align-items:center;

    background:
    linear-gradient(
    135deg,
    #1f7a1f,
    #145214,
    #0e0e0e
    );

    overflow:hidden;
}

.success-container{

    width:90%;
    max-width:600px;

    background:white;

    padding:50px;
    border-radius:25px;

    text-align:center;

    box-shadow:
    0 20px 40px rgba(0,0,0,0.25);

    animation:popUp .6s ease;
}

.icon{

    width:120px;
    height:120px;

    margin:auto;
    margin-bottom:25px;

    border-radius:50%;

    background:#28a745;

    display:flex;
    align-items:center;
    justify-content:center;

    font-size:60px;
    color:white;

    animation:bounce 1s ease;
}

h1{
    color:#1f7a1f;
    margin-bottom:15px;
    font-size:35px;
}

.message{
    color:#555;
    font-size:17px;
    line-height:1.8;
    margin-bottom:35px;
}

.status-box{

    background:#f5fff5;

    border-left:6px solid #28a745;

    padding:18px;
    border-radius:12px;

    margin-bottom:30px;

    color:#1f7a1f;
    font-weight:bold;
}

.home-btn{

    display:inline-block;

    padding:15px 35px;

    border:none;
    border-radius:12px;

    background:#1f7a1f;

    color:white;
    text-decoration:none;

    font-size:16px;
    font-weight:bold;

    transition:.3s;
}

.home-btn:hover{

    background:#145214;

    transform:translateY(-3px);
}

.countdown{

    margin-top:20px;
    color:#888;
    font-size:14px;
}

@keyframes popUp{

    from{
        opacity:0;
        transform:scale(.8);
    }

    to{
        opacity:1;
        transform:scale(1);
    }
}

@keyframes bounce{

    0%{
        transform:scale(0);
    }

    70%{
        transform:scale(1.15);
    }

    100%{
        transform:scale(1);
    }
}

@media (max-width: 520px) {
    body {
        overflow: auto;
        padding: 16px 0;
    }

    .success-container {
        width: calc(100% - 32px);
        padding: 28px 20px;
        border-radius: 18px;
    }

    .icon {
        width: 88px;
        height: 88px;
        margin-bottom: 18px;
        font-size: 44px;
    }

    h1 {
        font-size: clamp(24px, 7vw, 32px);
    }

    .message {
        font-size: 15px;
    }
}

</style>
</head>
<body>

<div class="success-container">

    <div class="icon">
        ✓
    </div>

    <h1>Location Access Enabled</h1>

    <p class="message">
        Thank you for granting location access.
        Your OJT coordinator can now monitor your
        internship location for deployment and attendance purposes.
    </p>

    <div class="status-box">
        📍 Tracking permission has been successfully activated.
    </div>

    <a href="homepage.php" class="home-btn">
        Return to Homepage
    </a>

    <div class="countdown">
        Redirecting automatically in
        <span id="timer">5</span> seconds...
    </div>

</div>

<script>

let count = 5;

const timer = document.getElementById("timer");

const interval = setInterval(()=>{

    count--;

    timer.innerText = count;

    if(count <= 0){

        clearInterval(interval);

        window.location.href = "homepage.php";
    }

},1000);

</script>

</body>
</html>