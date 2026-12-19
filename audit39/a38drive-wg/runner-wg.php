<?php
// Runner lomba Audit38 wg: manual-release vs auto rematch/apply, barrier epoch.
$mode=$argv[1]??'';$epoch=(float)($argv[2]??0);
require '/var/www/html/db_config.php';
require_once '/var/www/html/paylist/paylist_apply.php';
require_once '/var/www/html/paylist/paylist_match.php';
$db=$conn??($mysqli??null);
while(microtime(true)<$epoch){usleep(2000);}
if($mode==='manual'){
  $r=paylist_manual_release($db,(int)$argv[3],'a38-operator','A38BUKTIRACE001',(int)$argv[4],'lainnya');
  echo "MANUAL ".json_encode($r)."\n";exit(0);
}
if($mode==='auto'){
  $r=paylist_rematch_log($db,(int)$argv[3],'a38-auto');
  echo "AUTO ".json_encode($r)."\n";exit(0);
}
echo "mode tidak dikenal\n";exit(2);
