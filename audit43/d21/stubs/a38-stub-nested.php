<?php
// Child nested process group/session sendiri (setsid), leader tidur.
$marker = getenv('PAYLIST_A38_MARKER') ?: '/tmp/a38-marker-nested';
$cmd = 'sleep 30; touch ' . escapeshellarg($marker);
$p = proc_open(['setsid','sh','-c',$cmd], [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']], $pipes);
echo "nested-spawned marker=$marker\n";
sleep(30);
echo "nested-leader-selesai-tidak-boleh\n";
