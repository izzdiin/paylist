<?php
$n = (int)(getenv('PAYLIST_A38_SLEEP') ?: 30);
echo "stub-sleep $n mulai\n";
sleep($n);
$marker = getenv('PAYLIST_A38_MARKER');
if ($marker) file_put_contents($marker, "selesai\n");
echo "stub-sleep selesai\n";
