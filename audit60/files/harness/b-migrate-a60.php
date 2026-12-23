<?php
// Audit60 B migrasi D36: riwayat config + tenant binding. STAGING
// SAJA, idempoten, fence tetap min=1 (aktivasi min=2 NOT RUN).
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
require '/var/www/html/db_config.php'; $db = $conn;
$db->query("SET @paylist_writer_version = 2");
function q1($db,$sql){$r=$db->query($sql); if($r===false) throw new RuntimeException(substr($db->error,0,240)); $row=$r->fetch_assoc(); $r->free(); return $row;}
function hasCol($db,$t,$c){return (int)q1($db,"SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='".$db->real_escape_string($t)."' AND COLUMN_NAME='".$db->real_escape_string($c)."'")['n']>0;}
function execOrDie($db,$sql,$label){ if($db->query($sql)===false) throw new RuntimeException($label.': '.substr($db->error,0,240)); echo "OK $label\n"; }
$isWg = hasCol($db,'payment','nama_mitra');
$inv = $isWg ? 'payment' : 'proforma';
$logTbl = $isWg ? 'paylist_log' : 'qris_notif_log';
echo "billing=".($isWg?'warganet':'deV2')." invoice=$inv\n";
$r=$db->query("SELECT id,match_status,applied_at,amount,rematch_count FROM $logTbl WHERE id IN (918,919,920) ORDER BY id");
$s=[]; while($x=$r->fetch_assoc()) $s[]=$x; echo "918awal=".json_encode($s)."\n";
$f=q1($db,"SELECT min_writer_version,fence_epoch FROM paylist_writer_fence WHERE id=1");
echo "fence awal min={$f['min_writer_version']} epoch={$f['fence_epoch']}\n";

execOrDie($db,"CREATE TABLE IF NOT EXISTS paylist_retention_config_history (
  id BIGINT NOT NULL AUTO_INCREMENT,
  merchant_id VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  config_version INT NOT NULL,
  retention_days INT NOT NULL,
  effective_from_utc DATETIME NOT NULL,
  updated_by VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hist_merchant_version (merchant_id, config_version),
  KEY idx_hist_lookup (merchant_id, effective_from_utc, config_version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",'history table');
execOrDie($db,"CREATE TABLE IF NOT EXISTS paylist_merchant_tenant (
  id BIGINT NOT NULL AUTO_INCREMENT,
  merchant_id VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  tenant_key VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  provenance VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  created_at_utc DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tenant_merchant (tenant_key, merchant_id),
  KEY idx_tenant_merchant (merchant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",'tenant table');

// Seed riwayat dari config kini SAJA (effective_from apa adanya;
// tidak mengarang riwayat masa lalu sebelum effective itu).
execOrDie($db,"INSERT IGNORE INTO paylist_retention_config_history (merchant_id, config_version, retention_days, effective_from_utc, updated_by)
  SELECT merchant_id, config_version, retention_days, COALESCE(effective_from_utc, updated_at_utc, UTC_TIMESTAMP()), updated_by
  FROM paylist_retention_config",'history seed dari config kini');
echo "history=".q1($db,"SELECT COUNT(*) n FROM paylist_retention_config_history")['n']
   ." tenant=".q1($db,"SELECT COUNT(*) n FROM paylist_merchant_tenant")['n']."\n";

// Fence trigger tabel baru (pola audit58/59; min tetap 1).
$fenceBody="BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END";
foreach(['paylist_retention_config_history'=>'hist','paylist_merchant_tenant'=>'tenant'] as $tbl=>$tag){
  foreach(['ins'=>'INSERT','upd'=>'UPDATE','del'=>'DELETE'] as $sfx=>$ev){
    $name="trg_a60_f_{$tag}_$sfx";
    $trg=q1($db,"SELECT COUNT(*) n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='$name'");
    if((int)$trg['n']===0) execOrDie($db,"CREATE TRIGGER $name BEFORE $ev ON $tbl FOR EACH ROW $fenceBody","fence $tbl $ev");
    else echo "OK fence $tbl $ev sudah ada\n";
  }
}
$q=q1($db,"SELECT COUNT(*) total, SUM(retention_deadline_utc IS NOT NULL) with_deadline FROM $inv WHERE status='EXPIRED' AND kode_unik IS NOT NULL");
echo "expired berkode total={$q['total']} with_deadline={$q['with_deadline']} (held tanpa deadline dilestarikan)\n";
$f=q1($db,"SELECT min_writer_version,fence_epoch FROM paylist_writer_fence WHERE id=1");
echo "fence akhir min={$f['min_writer_version']} epoch={$f['fence_epoch']} (aktivasi steady-state NOT RUN)\n";
$r=$db->query("SELECT id,match_status,applied_at,amount,rematch_count FROM $logTbl WHERE id IN (918,919,920) ORDER BY id");
$s=[]; while($x=$r->fetch_assoc()) $s[]=$x; echo "918akhir=".json_encode($s)."\n";
echo "MIGRATE-A60-SELESAI\n";
