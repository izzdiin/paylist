<?php
$marker=getenv('PAYLIST_A44_MARKER')?:'/tmp/a44-marker-nested';
$p=proc_open(['setsid','sh','-c','sleep 8; touch '.escapeshellarg($marker)],[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes);
echo "nested-spawned marker=$marker\n"; sleep(30); echo "nested-leader-selesai-tidak-boleh\n";
