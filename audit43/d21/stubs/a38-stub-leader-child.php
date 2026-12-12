<?php
// Leader exit normal segera; child hidup 30 dtk lalu menulis marker.
$marker = getenv('PAYLIST_A38_MARKER') ?: '/tmp/a38-marker-leader';
$cmd = 'sleep 30; touch ' . escapeshellarg($marker);
$p = proc_open(['sh','-c',$cmd], [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']], $pipes);
echo "leader-exit child-spawned marker=$marker\n";
exit(0);
