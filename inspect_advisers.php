<?php
include 'db_connect.php';

$coll = $conn->selectCollection('advisers');
$docs = $coll->find([]);

foreach ($docs as $doc) {
    $arr = json_decode(json_encode($doc), true);
    echo json_encode($arr, JSON_PRETTY_PRINT) . PHP_EOL . '---' . PHP_EOL;
}
