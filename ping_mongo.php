<?php
require 'db_connect.php';
$uri = getenv('MONGODB_URI') ?: '';
$manager = new MongoDB\Driver\Manager($uri);
try {
    $result = $manager->executeCommand('admin', new MongoDB\Driver\Command(['ping' => 1]));
    echo 'PING_OK';
    foreach ($result as $doc) {
        echo PHP_EOL . json_encode($doc);
    }
} catch (Throwable $e) {
    echo 'PING_FAIL: ' . $e->getMessage();
}
?>