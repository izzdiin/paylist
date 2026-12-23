<?php
// Audit46 state probe staging (read-only): log 918/919/920, klaim,
// antrean efek/alert/prov, config alert. Tanpa tulis apa pun.
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php';
$db = $conn ?? ($mysqli ?? null);
function q1($db,$sql){ $r=$db->query($sql); if(!$r) return 'ERR'; $row=$r->fetch_assoc(); return $row?array_values($row)[0]:null; }
function qstat($db,$tbl){ $r=$db->query("SELECT status,COUNT(*) n FROM $tbl GROUP BY status ORDER BY status"); if(!$r) return 'ERR'; $o=[]; while($row=$r->fetch_assoc()) $o[]=$row['status'].'='.$row['n']; return implode(',', $o) ?: 'kosong'; }
$isWg = (bool)$db->query("SHOW TABLES LIKE 'paylist_log'")->num_rows;
if ($isWg) {
  $log=$db->query("SELECT id,match_status,applied_at,amount,spent_of_log_id FROM paylist_log WHERE id IN (918,919,920) ORDER BY id");
  $rows=$log->fetch_all(MYSQLI_ASSOC);
  echo "billing=warganet log918=".json_encode($rows)." hash=".hash('sha256',json_encode($rows))."\n";
  $r=$db->query("SELECT COUNT(*) n, COALESCE(SUM(CRC32(CONCAT(account,':',amount,':',identity_key,':',log_id))),0) crc FROM paylist_spent_claims WHERE (idtrx IS NULL OR idtrx NOT LIKE 'A4%-%')")->fetch_assoc();
  echo "klaim_nonfixture=[".$r['n'].",\"".$r['crc']."\"]\n";
  echo "effect_outbox=".q1($db,"SELECT COUNT(*) FROM paylist_effect_outbox")." effect_status=".qstat($db,'paylist_effect_outbox')
      ." alert_outbox=".q1($db,"SELECT COUNT(*) FROM paylist_alert_outbox")." alert_status=".qstat($db,'paylist_alert_outbox')
      ." prov=".q1($db,"SELECT COUNT(*) FROM paylist_mikrotik_provisioning")
      ." alert_enabled=".q1($db,"SELECT enabled FROM paylist_alert_config ORDER BY id ASC LIMIT 1")."\n";
} else {
  $log=$db->query("SELECT id,match_status,applied_at,amount,spent_of_log_id FROM qris_notif_log WHERE id IN (918,919,920) ORDER BY id");
  $rows=$log->fetch_all(MYSQLI_ASSOC);
  echo "billing=deV2 log918=".json_encode($rows)." hash=".hash('sha256',json_encode($rows))."\n";
  echo "spent_total=".q1($db,"SELECT COUNT(*) FROM qris_spent_claims")."\n";
  echo "effect_outbox=".q1($db,"SELECT COUNT(*) FROM qris_effect_outbox")." effect_status=".qstat($db,'qris_effect_outbox')
      ." alert_outbox=".q1($db,"SELECT COUNT(*) FROM qris_alert_outbox")." alert_status=".qstat($db,'qris_alert_outbox')
      ." alert_pending=".q1($db,"SELECT COUNT(*) FROM qris_alert_outbox WHERE status IN ('pending','sending')")
      ." prov=".q1($db,"SELECT COUNT(*) FROM qris_mikrotik_provisioning")
      ." alert_enabled=".q1($db,"SELECT enabled FROM qris_alert_config ORDER BY id ASC LIMIT 1")."\n";
}
