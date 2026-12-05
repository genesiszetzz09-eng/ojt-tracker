<?php
require 'vendor/autoload.php';
$uris = [
  'mongodb+srv://gokuwukong23_db_user:gokuwukong23_db_user@cluster0.yfhhmtf.mongodb.net/?retryWrites=true&w=majority&authSource=admin&tls=true&tlsAllowInvalidCertificates=true',
  'mongodb+srv://gokuwukong23_db_user:gokuwukong23_db_user@atlas-lnsqqw-shard-0.yfhhmtf.mongodb.net/?retryWrites=true&w=majority&authSource=admin&tls=true&tlsAllowInvalidCertificates=true',
  'mongodb://gokuwukong23_db_user:gokuwukong23_db_user@ac-maic4wf-shard-00-00.yfhhmtf.mongodb.net:27017,ac-maic4wf-shard-00-01.yfhhmtf.mongodb.net:27017,ac-maic4wf-shard-00-02.yfhhmtf.mongodb.net:27017/?tls=true&tlsAllowInvalidCertificates=true&replicaSet=atlas-lnsqqw-shard-0&authSource=admin&appName=Cluster0&retryWrites=true&w=majority'
];
foreach ($uris as $u) {
  echo "TRY: $u\n";
  try {
    $m = new MongoDB\Driver\Manager($u);
    $r = $m->executeCommand('admin', new MongoDB\Driver\Command(['ping' => 1]));
    echo "OK\n";
    foreach ($r as $doc) { echo json_encode($doc) . "\n"; }
  } catch (Throwable $e) {
    echo get_class($e) . ': ' . $e->getMessage() . "\n";
  }
  echo "---\n";
}
