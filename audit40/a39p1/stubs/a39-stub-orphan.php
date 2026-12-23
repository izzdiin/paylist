<?php
// Orphan cepat: child setsid (sesi baru) + leader exit segera
// sehingga child reparent ke PID 1 job sebelum snapshot berkala.
$marker = getenv('PAYLIST_A39_MARKER') ?: '/run/paylist-job/orphan-marker';
$cmd = 'sleep 8; touch ' . escapeshellarg($marker);
$p = proc_open(['/usr/bin/setsid','sh','-c',$cmd],
    [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']], $pipes);
echo "leader-exit orphan-spawned marker=$marker\n";
exit(0);
