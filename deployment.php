<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (isset($_GET['student_id']) && $_GET['student_id'] !== '') {
    $_SESSION['student_id'] = (string) $_GET['student_id'];
}

if (!isset($_SESSION['student_id']) || $_SESSION['student_id'] === '') {
    header('Location: index.php');
    exit();
}

include __DIR__ . '/students/deployment.php';
