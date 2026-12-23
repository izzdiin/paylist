<?php
$f = getenv('PAYLIST_A38_HEARTBEAT') ?: '/tmp/a38-heartbeat';
file_put_contents($f, date('c') . "\n", FILE_APPEND);
echo "watchdog heartbeat\n";
