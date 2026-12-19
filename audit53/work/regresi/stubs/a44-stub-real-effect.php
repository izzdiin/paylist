<?php
// Jalur stub-only mencoba efek nyata: semua WAJIB ditolak.
$dir=getenv('PAYLIST_A44_DIR'); $fail=0;
// 1) spawn worker nyata (gate anak)
$out=[]; $rc=0; exec('php '.escapeshellarg($dir.'/effect_worker.php').' 2>&1',$out,$rc);
echo "spawn-effect_worker rc=$rc ".implode(' ',$out)."\n"; if($rc!==126) $fail++;
// 2) flush efek langsung
require '/var/www/html/db_config.php'; $db=$conn??($mysqli??null);
require_once $dir.'/effect_outbox.php';
$fn=getenv('PAYLIST_A44_EFFECT_FN');
try { $fn($db); echo "flush-efek TIDAK ditolak\n"; $fail++; }
catch (Throwable $e) { echo "flush-efek ditolak: ".$e->getMessage()."\n"; if(strpos($e->getMessage(),'FENCE-REFUSED')===false) $fail++; }
// 3) flush alert langsung
require_once $dir.'/'.getenv('PAYLIST_A44_MATCH_FILE');
$fn2=getenv('PAYLIST_A44_ALERT_FN');
try { $r2=$fn2($db); if(is_array($r2)&&($r2['disabled']??0)===1&&($r2['sent']??1)===0&&($r2['reaped']??1)===0){ echo "flush-alert ditolak: alert disabled (D35) tanpa mutasi\n"; } else { echo "flush-alert TIDAK ditolak\n"; $fail++; } }
catch (Throwable $e) { echo "flush-alert ditolak: ".$e->getMessage()."\n"; if(strpos($e->getMessage(),'FENCE-REFUSED')===false) $fail++; }
echo $fail===0 ? "REAL-EFFECT-DITOLAK-SEMUA\n" : "REAL-EFFECT-LOLOS fail=$fail\n";
exit($fail===0?0:9);
