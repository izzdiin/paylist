<?php
// Descendant detached sesi-sendiri (setsid) + leader exit sangat cepat.
$marker=getenv('PAYLIST_A44_MARKER')?:'/tmp/a44-marker-detached';
$p=proc_open(['setsid','sh','-c','sleep 8; touch '.escapeshellarg($marker)],[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes);
echo "detached-spawned marker=$marker\n"; exit(0);
