<?php
// Audit59 B migrasi D36: alias merchant, config version, deadline
// snapshot, fence alias. STAGING SAJA, idempoten, fence tetap min=1.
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

// 1) Tabel alias (label, bukan identitas; tidak unik per nama)
execOrDie($db,"CREATE TABLE IF NOT EXISTS paylist_merchant_alias (
  id BIGINT NOT NULL AUTO_INCREMENT,
  merchant_id VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  alias_name VARCHAR(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  alias_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  kind VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'alias',
  valid_from_utc DATETIME NULL,
  valid_to_utc DATETIME NULL,
  provenance VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  PRIMARY KEY (id),
  KEY idx_alias_hash (alias_hash),
  KEY idx_alias_merchant (merchant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",'alias table');

// 2) name_hash registry bukan lagi kunci identitas: lepas UNIQUE
$uq=q1($db,"SELECT COUNT(*) n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='paylist_merchant_registry' AND INDEX_NAME='uq_merchant_name_hash'");
if((int)$uq['n']>0){
    execOrDie($db,"ALTER TABLE paylist_merchant_registry DROP INDEX uq_merchant_name_hash, ADD INDEX idx_merchant_name_hash (name_hash)",'registry name_hash non-unique');
} else echo "OK registry name_hash sudah non-unique\n";

// 3) Backfill alias terbuka dari display_name registry saat ini (observed)
$rows=[]; $res=$db->query("SELECT merchant_id,display_name FROM paylist_merchant_registry WHERE is_default=0 AND display_name IS NOT NULL AND display_name<>''");
while($x=$res->fetch_assoc()) $rows[]=$x;
$backfilled=0;
foreach($rows as $row){
    $hash=hash('sha256',"paylist-merchant-alias-v1\0".trim($row['display_name']));
    $st=$db->prepare("SELECT COUNT(*) n FROM paylist_merchant_alias WHERE merchant_id=? AND alias_hash=? AND valid_to_utc IS NULL");
    $st->bind_param('ss',$row['merchant_id'],$hash); $st->execute();
    $n=(int)$st->get_result()->fetch_assoc()['n']; $st->close();
    if($n>0) continue;
    $st=$db->prepare("INSERT INTO paylist_merchant_alias (merchant_id,alias_name,alias_hash,kind,valid_from_utc,valid_to_utc,provenance) VALUES (?,?,?,'observed-a59',UTC_TIMESTAMP(),NULL,'observed-migration-a59')");
    $st->bind_param('sss',$row['merchant_id'],$row['display_name'],$hash); $st->execute(); $st->close();
    $backfilled++;
}
echo "alias backfill=$backfilled dari registry=".count($rows)."\n";

// 4) Config version + effective_from
if(!hasCol($db,'paylist_retention_config','config_version'))
    execOrDie($db,"ALTER TABLE paylist_retention_config ADD COLUMN config_version INT NOT NULL DEFAULT 1",'config_version col');
if(!hasCol($db,'paylist_retention_config','effective_from_utc'))
    execOrDie($db,"ALTER TABLE paylist_retention_config ADD COLUMN effective_from_utc DATETIME NULL",'effective_from col');
execOrDie($db,"UPDATE paylist_retention_config SET effective_from_utc=updated_at_utc WHERE effective_from_utc IS NULL",'effective_from backfill');

// 5) Deadline snapshot kolom invoice
foreach([['retention_days_snapshot',"INT NULL"],
         ['retention_config_version_snapshot',"INT NULL"],
         ['retention_deadline_utc',"DATETIME NULL"],
         ['retention_snapshot_source',"VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL"]] as [$c,$def]){
    if(!hasCol($db,$inv,$c)) execOrDie($db,"ALTER TABLE $inv ADD COLUMN $c $def","invoice $c");
    else echo "OK invoice $c sudah ada\n";
}

// 6) Backfill deadline EXPIRED berkode bersnapshot merchant (observed:
//    deadline = expired_at + retensi config saat migrasi; sesudah ini
//    perubahan config tidak menggeser deadline baris tersebut)
$exp=[]; $res=$db->query("SELECT id,expired_at,merchant_id_snapshot FROM $inv WHERE status='EXPIRED' AND kode_unik IS NOT NULL AND merchant_id_snapshot IS NOT NULL AND retention_deadline_utc IS NULL AND expired_at IS NOT NULL");
while($x=$res->fetch_assoc()) $exp[]=$x;
$bf=0;
foreach($exp as $row){
    $cfg=null;
    foreach(array_unique([$row['merchant_id_snapshot'],'__default__']) as $key){
        $st=$db->prepare("SELECT retention_days,config_version FROM paylist_retention_config WHERE merchant_id=?");
        $st->bind_param('s',$key); $st->execute(); $c=$st->get_result()->fetch_assoc(); $st->close();
        if($c){ $cfg=$c; break; }
    }
    $days=$cfg?(int)$cfg['retention_days']:30; $ver=$cfg?(int)$cfg['config_version']:0;
    $expTs=strtotime($row['expired_at'].' UTC');
    if($expTs===false) continue;
    $dl=gmdate('Y-m-d H:i:s',$expTs+$days*86400);
    $st=$db->prepare("UPDATE $inv SET retention_days_snapshot=?,retention_config_version_snapshot=?,retention_deadline_utc=?,retention_snapshot_source='observed-a59' WHERE id=? AND retention_deadline_utc IS NULL");
    $st->bind_param('iisi',$days,$ver,$dl,$row['id']); $st->execute();
    if($st->affected_rows===1) $bf++;
    $st->close();
}
echo "deadline backfill=$bf dari expired berkode tanpa deadline=".count($exp)."\n";
$q=q1($db,"SELECT COUNT(*) total, SUM(retention_deadline_utc IS NOT NULL) with_deadline FROM $inv WHERE status='EXPIRED' AND kode_unik IS NOT NULL");
echo "expired berkode total={$q['total']} with_deadline={$q['with_deadline']}\n";

// 7) Trigger immutable deadline + fence alias (min>=2)
$trg=q1($db,"SELECT COUNT(*) n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_a59_deadline_immutable'");
if((int)$trg['n']===0){
    execOrDie($db,"CREATE TRIGGER trg_a59_deadline_immutable BEFORE UPDATE ON $inv FOR EACH ROW BEGIN
      IF OLD.retention_deadline_utc IS NOT NULL AND NOT (NEW.retention_deadline_utc <=> OLD.retention_deadline_utc
         AND NEW.retention_days_snapshot <=> OLD.retention_days_snapshot
         AND NEW.retention_config_version_snapshot <=> OLD.retention_config_version_snapshot) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='RETENTION-DEADLINE-IMMUTABLE';
      END IF; END",'deadline immutable trigger');
} else echo "OK deadline trigger sudah ada\n";
$fenceBody="BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END";
foreach(['ins'=>'INSERT','upd'=>'UPDATE','del'=>'DELETE'] as $sfx=>$ev){
    $name="trg_a59_f_alias_$sfx";
    $trg=q1($db,"SELECT COUNT(*) n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='$name'");
    if((int)$trg['n']===0) execOrDie($db,"CREATE TRIGGER $name BEFORE $ev ON paylist_merchant_alias FOR EACH ROW $fenceBody","fence alias $ev");
    else echo "OK fence alias $ev sudah ada\n";
}
$f=q1($db,"SELECT min_writer_version,fence_epoch FROM paylist_writer_fence WHERE id=1");
echo "fence akhir min={$f['min_writer_version']} epoch={$f['fence_epoch']} (aktivasi steady-state NOT RUN)\n";
$r=$db->query("SELECT id,match_status,applied_at,amount,rematch_count FROM $logTbl WHERE id IN (918,919,920) ORDER BY id");
$s=[]; while($x=$r->fetch_assoc()) $s[]=$x; echo "918akhir=".json_encode($s)."\n";
echo "MIGRATE-A59-SELESAI\n";
