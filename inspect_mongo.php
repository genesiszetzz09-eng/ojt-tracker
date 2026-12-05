<?php
require 'db_connect.php';
if ($conn) {
    echo 'CONNECTED';
} else {
    echo 'NOT_CONNECTED';
}
?>