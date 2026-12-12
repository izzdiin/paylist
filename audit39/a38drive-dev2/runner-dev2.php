<?php
// Runner lomba Audit38 deV2: apply | finance, barrier berkas epoch.
$mode=$argv[1]??'';$epoch=(float)($argv[2]??0);
while(microtime(true)<$epoch){usleep(2000);}
if($mode==='apply'){
  require '/var/www/html/db_config.php';
  require_once '/var/www/html/bayarQR/qris_apply.php';
  $db=$conn??($mysqli??null);
  $r=qris_apply_payment($db,(int)$argv[3]);
  echo "APPLY ".json_encode($r)."\n"; exit(0);
}
if($mode==='finance'){
  $_SERVER['REQUEST_METHOD']='POST';
  session_start();
  $_SESSION['csrf_token']='a39-regress-token';
  $_SESSION['username']='system';$_SESSION['api_host']='';$_SESSION['api_username']='';$_SESSION['api_password']='';
  $_POST=['id'=>(string)$argv[3],'csrf_token'=>'a39-regress-token']; // Audit39 POST+CSRF, nominal server-derived
  $_GET=[];
  chdir('/var/www/html/finance');
  include '/var/www/html/finance/in.php';
  echo "\nFINANCE-SELESAI\n"; exit(0);
}
echo "mode tidak dikenal\n";exit(2);
