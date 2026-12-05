<?php
require 'db_connect.php';
if ($conn) {
    echo 'mongo-connected';
} else {
    echo 'mongo-disconnected';
}
?>