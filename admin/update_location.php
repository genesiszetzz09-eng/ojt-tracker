<?php

session_start();
include __DIR__ . "/../db_connect.php";

if(!isset($_SESSION['student_id'])){
    exit();
}

$student_id = $_SESSION['student_id'];

if(
    isset($_POST['latitude']) &&
    isset($_POST['longitude'])
){

    $latitude = $_POST['latitude'];
    $longitude = $_POST['longitude'];

    date_default_timezone_set("Asia/Manila");

    $time = date("Y-m-d H:i:s");

    mysqli_query($conn,

    "UPDATE students SET

    latitude='$latitude',
    longitude='$longitude',
    last_location_update='$time'

    WHERE student_id='$student_id'");

}
?>