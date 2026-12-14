<?php
require '../db_config.php';
require 'Tripay.php';
// Audit57: kunci provider tidak diteruskan sebagai argumen.
$tripay = new Tripay();
echo $tripay->callBack();
$conn->close();
?>
