<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['adviser']) || !isset($_SESSION['department'])) {
    header('Location: adviser/adviserlogin.php');
    exit();
}

include __DIR__ . '/adviser/adviser_student_evaluation.php';
