<?php
$marker=getenv('PAYLIST_A44_MARKER')?:'/tmp/a44-marker-leader';
$p=proc_open(['sh','-c','sleep 8; touch '.escapeshellarg($marker)],[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes);
echo "leader-child-spawned marker=$marker\n"; exit(0);
