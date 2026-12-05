<?php

$query = $_GET;
$location = 'admin_documents.php';

if ($query !== []) {
    $location .= '?' . http_build_query($query);
}

header('Location: ' . $location);
exit;
