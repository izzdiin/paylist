<?php
$n=(int)(getenv('PAYLIST_A44_SLEEP')?:20); echo "stub-sleep $n mulai\n"; sleep($n);
$marker=getenv('PAYLIST_A44_MARKER'); if($marker) file_put_contents($marker,"selesai\n");
echo "stub-sleep selesai\n";
