<?php
// Audit58 Pekerja B — migrasi merchant identity + snapshot immutable +
// fence trigger luas. STAGING SAJA. Idempoten. Tanpa produksi/replay/
// kirim live. Fence tetap min=1 (aktivasi min=2 NOT RUN).
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
require '/var/www/html/db_config.php'; $db = $conn;
$db->query("SET @paylist_writer_version = 2");
function q1($db,$sql){$r=$db->query($sql); if(!$r) throw new RuntimeException(substr($db->error,0,200)); $row=$r->fetch_assoc(); $r->free(); return $row;}
function hasTable($db,$t){$r=$db->query("SHOW TABLES LIKE '".$db->real_escape_string($t)."'"); return $r && $r->num_rows>0;}
function hasCol($db,$t,$c){return (int)q1($db,"SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='".$db->real_escape_string($t)."' AND COLUMN_NAME='".$db->real_escape_string($c)."'")['n']>0;}
function execOrDie($db,$sql,$label){ if($db->query($sql)===false) throw new RuntimeException($label.': '.substr($db->error,0,240)); echo "OK $label\n"; }

// Deteksi billing: warganet payment.nama_mitra, deV2 proforma.router
$isWg = hasCol($db,'payment','nama_mitra');
$inv = $isWg ? 'payment' : 'proforma';
$nameCol = $isWg ? 'nama_mitra' : 'router';
echo "billing=".($isWg?'warganet':'deV2')." invoice=$inv name_col=$nameCol\n";
$snap918tbl = $isWg ? 'paylist_log' : 'qris_notif_log';
$r918 = $db->query("SELECT id,match_status,applied_at,amount,rematch_count FROM $snap918tbl WHERE id IN (918,919,920) ORDER BY id");
$s918=[]; while($x=$r918->fetch_assoc()) $s918[]=$x; echo "918awal=".json_encode($s918)."\n";

// 1) Registry identitas merchant opaque
execOrDie($db, "CREATE TABLE IF NOT EXISTS paylist_merchant_registry (
  merchant_id VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  name_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  display_name VARCHAR(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
  is_default TINYINT NOT NULL DEFAULT 0,
  created_at_utc DATETIME NULL,
  provenance VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  PRIMARY KEY (merchant_id),
  UNIQUE KEY uq_merchant_name_hash (name_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", 'registry table');
$sentinelHash = hash('sha256', "paylist-default-sentinel-v1\0");
$st=$db->prepare("INSERT INTO paylist_merchant_registry (merchant_id,name_hash,display_name,is_default,created_at_utc,provenance) VALUES ('__default__',?,NULL,1,UTC_TIMESTAMP(),'audit58-sentinel') ON DUPLICATE KEY UPDATE merchant_id=merchant_id");
$st->bind_param('s',$sentinelHash); $st->execute(); $st->close(); echo "OK sentinel __default__\n";

function resolveId($db,$raw,$provenance){
    $m=trim((string)($raw??''));
    if($m==='') return '__default__';
    $hash=hash('sha256',"paylist-merchant-v1\0".$m);
    $st=$db->prepare("SELECT merchant_id FROM paylist_merchant_registry WHERE name_hash=?");
    $st->bind_param('s',$hash); $st->execute(); $row=$st->get_result()->fetch_assoc(); $st->close();
    if($row) return $row['merchant_id'];
    $id='mid_'.bin2hex(random_bytes(16));
    $disp=mb_substr($m,0,512);
    try{
        $st=$db->prepare("INSERT INTO paylist_merchant_registry (merchant_id,name_hash,display_name,is_default,created_at_utc,provenance) VALUES (?,?,?,0,UTC_TIMESTAMP(),?)");
        $st->bind_param('ssss',$id,$hash,$disp,$provenance); $st->execute(); $st->close();
        return $id;
    }catch(Throwable $e){
        $st=$db->prepare("SELECT merchant_id FROM paylist_merchant_registry WHERE name_hash=?");
        $st->bind_param('s',$hash); $st->execute(); $row=$st->get_result()->fetch_assoc(); $st->close();
        if($row) return $row['merchant_id'];
        throw $e;
    }
}

// 2) Retention config: merchant_id PK biner, merchant_key jadi display legacy
if(!hasCol($db,'paylist_retention_config','merchant_id')){
    execOrDie($db,"ALTER TABLE paylist_retention_config ADD COLUMN merchant_id VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER merchant_key",'retention add merchant_id');
}
$rows=[]; $res=$db->query("SELECT merchant_key,merchant_id,retention_days FROM paylist_retention_config");
while($x=$res->fetch_assoc()) $rows[]=$x;
foreach($rows as $row){
    if(!empty($row['merchant_id'])) continue;
    $mid = ($row['merchant_key']==='default') ? '__default__' : resolveId($db,$row['merchant_key'],'observed-migration-a58');
    $st=$db->prepare("UPDATE paylist_retention_config SET merchant_id=? WHERE merchant_key=? AND merchant_id IS NULL");
    $st->bind_param('ss',$mid,$row['merchant_key']); $st->execute(); $st->close();
    echo "retention backfill merchant_key=".substr(hash('sha256',$row['merchant_key']),0,12)." -> $mid days={$row['retention_days']}\n";
}
// PK swap bila belum
$pk=q1($db,"SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) cols FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='paylist_retention_config' AND INDEX_NAME='PRIMARY'");
if(($pk['cols']??'')!=='merchant_id'){
    execOrDie($db,"ALTER TABLE paylist_retention_config MODIFY merchant_key VARCHAR(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL, MODIFY merchant_id VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, DROP PRIMARY KEY, ADD PRIMARY KEY (merchant_id)",'retention PK merchant_id');
} else echo "OK retention PK sudah merchant_id\n";

// 3) Snapshot columns invoice + tombstone merchant_id
foreach([['merchant_id_snapshot',"VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL"],
         ['merchant_snapshot_at_utc',"DATETIME NULL"],
         ['merchant_snapshot_source',"VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL"]] as [$c,$def]){
    if(!hasCol($db,$inv,$c)) execOrDie($db,"ALTER TABLE $inv ADD COLUMN $c $def","$inv add $c");
}
if(!hasCol($db,'paylist_code_tombstone','merchant_id')){
    execOrDie($db,"ALTER TABLE paylist_code_tombstone ADD COLUMN merchant_id VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL",'tombstone add merchant_id');
}
$res=$db->query("SELECT id,merchant_key FROM paylist_code_tombstone WHERE merchant_id IS NULL");
$trows=[]; while($x=$res->fetch_assoc()) $trows[]=$x;
foreach($trows as $row){
    $mid=($row['merchant_key']==='default'||$row['merchant_key']==='__default__')?'__default__':resolveId($db,$row['merchant_key'],'observed-migration-a58');
    $st=$db->prepare("UPDATE paylist_code_tombstone SET merchant_id=? WHERE id=? AND merchant_id IS NULL");
    $st->bind_param('si',$mid,$row['id']); $st->execute(); $st->close();
}
echo "tombstone backfill n=".count($trows)."\n";

// 4) Backfill snapshot baris berkode aktif (observed-at-migration, provenance eksplisit)
$res=$db->query("SELECT id,$nameCol AS nm FROM $inv WHERE kode_unik IS NOT NULL AND status IN ('UNPAID','PENDING','EXPIRED') AND merchant_id_snapshot IS NULL ORDER BY id");
$irows=[]; while($x=$res->fetch_assoc()) $irows[]=$x;
foreach($irows as $row){
    $mid=resolveId($db,$row['nm'],'observed-migration-a58');
    $st=$db->prepare("UPDATE $inv SET merchant_id_snapshot=?,merchant_snapshot_at_utc=UTC_TIMESTAMP(),merchant_snapshot_source='observed-migration-a58' WHERE id=? AND merchant_id_snapshot IS NULL");
    $st->bind_param('si',$mid,$row['id']); $st->execute(); $st->close();
}
echo "snapshot backfill berkode aktif n=".count($irows)."\n";

// 5) Trigger snapshot immutable (selalu aktif) + registry identity immutable
execOrDie($db,"DROP TRIGGER IF EXISTS trg_a58_snapshot_immutable",'drop snapshot trg');
execOrDie($db,"CREATE TRIGGER trg_a58_snapshot_immutable BEFORE UPDATE ON $inv FOR EACH ROW BEGIN
  IF OLD.merchant_id_snapshot IS NOT NULL AND NOT (NEW.merchant_id_snapshot <=> OLD.merchant_id_snapshot) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='MERCHANT-SNAPSHOT-IMMUTABLE';
  END IF;
END",'create snapshot immutable trg');
execOrDie($db,"DROP TRIGGER IF EXISTS trg_a58_registry_immutable",'drop registry trg');
execOrDie($db,"CREATE TRIGGER trg_a58_registry_immutable BEFORE UPDATE ON paylist_merchant_registry FOR EACH ROW BEGIN
  IF NOT (NEW.merchant_id <=> OLD.merchant_id) OR NOT (NEW.name_hash <=> OLD.name_hash) OR NOT (NEW.is_default <=> OLD.is_default) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='MERCHANT-REGISTRY-IMMUTABLE';
  END IF;
END",'create registry immutable trg');

// 6) Fence trigger luas: tolak bila min>=2 dan sesi < min.
// Session version BUKAN security boundary (siapa pun pemilik sesi DB bisa
// menyetelnya) — ini guard rollback writer lama, bukan otorisasi.
$fenceBody = "BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END";
function fenceTrg($db,$name,$timingEv,$table,$body){
    if($db->query("DROP TRIGGER IF EXISTS $name")===false) throw new RuntimeException("drop $name: ".$db->error);
    $sql="CREATE TRIGGER $name BEFORE $timingEv ON $table FOR EACH ROW $body";
    if($db->query($sql)===false) throw new RuntimeException("create $name: ".substr($db->error,0,240));
    echo "OK fence $name $timingEv $table\n";
}
function fenceCondTrg($db,$name,$table,$cond){
    $body="BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
      IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v AND ($cond) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END";
    fenceTrg($db,$name,'UPDATE',$table,$body);
}
$prefix = $isWg ? 'paylist' : 'qris';
$logTbl = $isWg ? 'paylist_log' : 'qris_notif_log';
$plainTables = ['pemasukan','saldo_mitra','deposit','saldo_history',
  $prefix.'_event_claims',$prefix.'_spent_claims',$prefix.'_receipt_claims',
  $prefix.'_allocation_generations',$prefix.'_callback_allocations',
  'paylist_code_tombstone','paylist_legacy_tombstone_total',
  'paylist_retention_config','paylist_merchant_registry'];
if($isWg) $plainTables[]='pemasukan_hotspot';
foreach($plainTables as $t){
    if(!hasTable($db,$t)){ echo "SKIP tabel tidak ada $t\n"; continue; }
    foreach(['INSERT','UPDATE','DELETE'] as $ev){
        fenceTrg($db,'trg_a58_f_'.substr(md5($t.$ev),0,10),$ev,$t,$fenceBody);
    }
}
// Invoice utama + payment deV2
foreach(array_unique([$inv,'payment']) as $t){
    if(!hasTable($db,$t)) continue;
    fenceTrg($db,'trg_a58_f_'.substr(md5($t.'INSERT'),0,10),'INSERT',$t,$fenceBody);
    fenceTrg($db,'trg_a58_f_'.substr(md5($t.'DELETE'),0,10),'DELETE',$t,$fenceBody);
}
if($isWg){
    fenceCondTrg($db,'trg_a58_f_payment_upd','payment',
      "NOT (NEW.status <=> OLD.status) OR NOT (NEW.kode_unik <=> OLD.kode_unik) OR NOT (NEW.tagihan <=> OLD.tagihan) OR NOT (NEW.nama_mitra <=> OLD.nama_mitra) OR NOT (NEW.expired_at <=> OLD.expired_at) OR NOT (NEW.code_retired_at <=> OLD.code_retired_at) OR NOT (NEW.merchant_id_snapshot <=> OLD.merchant_id_snapshot)");
} else {
    fenceCondTrg($db,'trg_a58_f_proforma_upd','proforma',
      "NOT (NEW.status <=> OLD.status) OR NOT (NEW.kode_unik <=> OLD.kode_unik) OR NOT (NEW.tagihan <=> OLD.tagihan) OR NOT (NEW.total_tagihan <=> OLD.total_tagihan) OR NOT (NEW.router <=> OLD.router) OR NOT (NEW.expired_at <=> OLD.expired_at) OR NOT (NEW.code_retired_at <=> OLD.code_retired_at) OR NOT (NEW.merchant_id_snapshot <=> OLD.merchant_id_snapshot)");
    fenceCondTrg($db,'trg_a58_f_payment_upd','payment',
      "NOT (NEW.status <=> OLD.status) OR NOT (NEW.tagihan <=> OLD.tagihan)");
}
// Log notifikasi: insert matched / update binding / delete
fenceTrg($db,'trg_a58_f_log_del','DELETE',$logTbl,$fenceBody);
$logInsBody="BEGIN DECLARE v INT; SELECT min_writer_version INTO v FROM paylist_writer_fence WHERE id=1;
  IF v >= 2 AND COALESCE(@paylist_writer_version,0) < v AND (NEW.match_status='matched' OR NEW.applied_at IS NOT NULL) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK'; END IF; END";
fenceTrg($db,'trg_a58_f_log_ins','INSERT',$logTbl,$logInsBody);
$matchedCol = $isWg ? 'matched_id_payment' : 'matched_id_proforma';
if(!hasCol($db,$logTbl,$matchedCol)) $matchedCol = hasCol($db,$logTbl,'matched_id_payment') ? 'matched_id_payment' : 'matched_id_proforma';
fenceCondTrg($db,'trg_a58_f_log_upd',$logTbl,
  "NOT (NEW.match_status <=> OLD.match_status) OR NOT (NEW.applied_at <=> OLD.applied_at) OR NOT (NEW.amount <=> OLD.amount) OR NOT (NEW.$matchedCol <=> OLD.$matchedCol)");
// Pelanggan: entitlement moneter
fenceCondTrg($db,'trg_a58_f_pelanggan_upd','pelanggan',
  "NOT (NEW.masa_aktif <=> OLD.masa_aktif) OR NOT (NEW.poin <=> OLD.poin) OR NOT (NEW.status_pembayaran <=> OLD.status_pembayaran) OR NOT (NEW.tagihan <=> OLD.tagihan)");
fenceTrg($db,'trg_a58_f_pelanggan_del','DELETE','pelanggan',$fenceBody);
// Fence itu sendiri: menurunkan min butuh sesi >= min lama; insert/delete terfence
fenceTrg($db,'trg_a58_f_fence_ins','INSERT','paylist_writer_fence',$fenceBody);
fenceTrg($db,'trg_a58_f_fence_del','DELETE','paylist_writer_fence',$fenceBody);
execOrDie($db,"DROP TRIGGER IF EXISTS trg_a58_f_fence_upd",'drop fence upd trg');
execOrDie($db,"CREATE TRIGGER trg_a58_f_fence_upd BEFORE UPDATE ON paylist_writer_fence FOR EACH ROW BEGIN
  IF NEW.min_writer_version < OLD.min_writer_version AND COALESCE(@paylist_writer_version,0) < OLD.min_writer_version THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK';
  END IF;
END",'create fence lowering guard');

$f=q1($db,"SELECT min_writer_version,fence_epoch FROM paylist_writer_fence WHERE id=1");
echo "fence akhir min={$f['min_writer_version']} epoch={$f['fence_epoch']} (aktivasi min=2 NOT RUN)\n";
$n=q1($db,"SELECT COUNT(*) n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME LIKE 'trg_a58%'");
echo "trigger a58 n={$n['n']}\n";
$r918 = $db->query("SELECT id,match_status,applied_at,amount,rematch_count FROM $snap918tbl WHERE id IN (918,919,920) ORDER BY id");
$s918=[]; while($x=$r918->fetch_assoc()) $s918[]=$x; echo "918akhir=".json_encode($s918)."\n";
echo "MIGRASI A58 SELESAI\n";
