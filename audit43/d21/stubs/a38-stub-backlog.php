<?php
// Backlog sintetis: proses 2 item/tick, gateway lambat 6 dtk.
$f = getenv('PAYLIST_A38_COUNTER') ?: '/tmp/a38-counter';
$n = is_file($f) ? (int)file_get_contents($f) : 0;
sleep(6);
file_put_contents($f, (string)($n + 2));
echo "backlog progress " . ($n + 2) . "\n";
