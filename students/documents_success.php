<?php
session_start();

if(!isset($_SESSION['student_id'])){
    header("Location: login.php");
    exit();
}

$student_id = $_SESSION['student_id'];
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Documents Uploaded</title>

<style>

*{
    margin:0;
    padding:0;
    box-sizing:border-box;
    font-family: Arial, Helvetica, sans-serif;
}

body{
    height:100vh;
    display:flex;
    justify-content:center;
    align-items:center;
    background:linear-gradient(135deg,#1f7a1f 60%, #ffffff 90%, #111111 100%);
}

.container{
    width:450px;
    background:white;
    padding:40px;
    border-radius:25px;
    text-align:center;
    box-shadow:0 15px 35px rgba(0,0,0,0.2);
}

.icon{
    width:100px;
    height:100px;
    margin:auto;
    border-radius:50%;
    background:#1f7a1f;
    display:flex;
    justify-content:center;
    align-items:center;
    color:white;
    font-size:50px;
    margin-bottom:20px;
}

h1{
    color:#1f7a1f;
    margin-bottom:15px;
}

p{
    color:#444;
    line-height:1.6;
    margin-bottom:25px;
}

.student{
    font-weight:bold;
    color:#111;
}

.btn{
    display:inline-block;
    padding:14px 28px;
    border-radius:12px;
    background:#1f7a1f;
    color:white;
    text-decoration:none;
    font-weight:bold;
    transition:0.3s;
}

.btn:hover{
    background:#145214;
    transform:scale(1.05);
}

@media (max-width: 480px) {
    body {
        min-height: 100vh;
        height: auto;
        padding: 16px;
    }

    .container {
        width: 100%;
        padding: 28px 20px;
        border-radius: 18px;
    }

    .icon {
        width: 82px;
        height: 82px;
        font-size: 40px;
    }

    h1 {
        font-size: clamp(22px, 7vw, 30px);
    }

    .btn {
        width: 100%;
        padding: 13px 18px;
    }
}

</style>
</head>

<body>

<div class="container">

    <div class="icon">
        ✔
    </div>

    <h1>Upload Successful</h1>

    <p>
        Your OJT requirements have been successfully uploaded.
        <br><br>

        Student ID:
        <span class="student">
            <?php echo $student_id; ?>
        </span>

        <br><br>

        The admin can now review your submitted documents.
    </p>

    <a href="Homepage.php" class="btn">
        Back to Homepage
    </a>

</div>

</body>
</html>