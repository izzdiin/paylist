<?php
$n = (int)(getenv('PAYLIST_A39_SLEEP') ?: 10);
echo "stub-sleep $n\n";
sleep($n);
$marker = getenv('PAYLIST_A39_MARKER');
if ($marker) file_put_contents($marker, "done\n");
echo "stub-sleep-done\n";
exit(0);
