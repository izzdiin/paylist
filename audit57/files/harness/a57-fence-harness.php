<?php
// Audit57 fenced rollback harness (staging saja). Argumen: wg|dev2
$mode=$argv[1]??''; if(!in_array($mode,['wg','dev2'],true)){fwrite(STDERR,"mode salah\n");exit(2);}
require '/var/www/html/db_config.php'; $db=$conn??($mysqli??null);
mysqli_report(MYSQLI_REPORT_OFF);
$inv = $mode==='wg' ? 'payment' : 'proforma';
$claims = $mode==='wg' ? 'paylist_event_claims' : 'qris_event_claims';
$logT = $mode==='wg' ? 'paylist_log' : 'qris_notif_log';
$pass=0;$fail=0;
function ok($c,$name){global $pass,$fail; if($c){$pass++;echo "PASS $name\n";}else{$fail++;echo "FAIL $name\n";}}
function cnt($db,$t){$r=$db->query("SELECT COUNT(*) n FROM `$t`");return $r?(int)$r->fetch_assoc()['n']:-1;}
function log918($db,$logT){$r=$db->query("SELECT id,match_status,applied_at,amount FROM `$logT` WHERE id IN (918,919,920) ORDER BY id");$o=[];if($r)while($x=$r->fetch_assoc())$o[]=$x;return json_encode($o);}
$base=['claims'=>cnt($db,$claims),'tomb'=>cnt($db,'paylist_code_tombstone'),'legacy'=>cnt($db,'paylist_legacy_tombstone_total')];
$logBase=log918($db,$logT); echo "BASE ".json_encode($base)." LOG918 $logBase\n";
// Migrasi fence idempoten
$db->query("CREATE TABLE IF NOT EXISTS paylist_writer_fence (id TINYINT NOT NULL PRIMARY KEY, min_writer_version INT NOT NULL DEFAULT 1, fence_epoch BIGINT NOT NULL DEFAULT 0, updated_at_utc DATETIME NULL, updated_by VARCHAR(64) NULL) ENGINE=InnoDB");
$db->query("INSERT IGNORE INTO paylist_writer_fence (id,min_writer_version,fence_epoch,updated_at_utc,updated_by) VALUES (1,1,0,UTC_TIMESTAMP(),'audit57')");
$cond="(SELECT min_writer_version FROM paylist_writer_fence WHERE id=1)>=2 AND COALESCE(@paylist_writer_version,0)<(SELECT min_writer_version FROM paylist_writer_fence WHERE id=1)";
$sig="SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='FENCED-ROLLBACK writer lama ditolak: generasi writer < fence (klaim/tombstone-aware wajib)'";
$trgs=[
 "trg_a57_{$inv}_upd"=>"CREATE TRIGGER trg_a57_{$inv}_upd BEFORE UPDATE ON `$inv` FOR EACH ROW BEGIN IF (NEW.status='PAID' AND OLD.status<>'PAID') OR NOT (NEW.kode_unik <=> OLD.kode_unik) THEN IF $cond THEN $sig; END IF; END IF; END",
 "trg_a57_claims_del"=>"CREATE TRIGGER trg_a57_claims_del BEFORE DELETE ON `$claims` FOR EACH ROW BEGIN IF $cond THEN $sig; END IF; END",
 "trg_a57_tomb_del"=>"CREATE TRIGGER trg_a57_tomb_del BEFORE DELETE ON paylist_code_tombstone FOR EACH ROW BEGIN IF $cond THEN $sig; END IF; END",
 "trg_a57_legacy_del"=>"CREATE TRIGGER trg_a57_legacy_del BEFORE DELETE ON paylist_legacy_tombstone_total FOR EACH ROW BEGIN IF $cond THEN $sig; END IF; END",
];
foreach($trgs as $name=>$ddl){$db->query("DROP TRIGGER IF EXISTS `$name`"); if(!$db->query($ddl)){echo "TRIGGER GAGAL $name: ".$db->error."\n";exit(1);} echo "TRIGGER OK $name\n";}
// Fixture invoice + klaim + tombstone sintetis
$suf='A57'.substr((string)time(),-6);
if($mode==='wg') $db->query("INSERT INTO payment (nama_pelanggan,idtrx,status,id_pelanggan,layanan,tagihan,kode_unik,waktu) VALUES ('A57 Test','A57-TRX-$suf','UNPAID',999999997,'New Family 7Mbps',98765000,991,NOW())");
else $db->query("INSERT INTO proforma (idtrx,router,id_pelanggan,nama_pelanggan,layanan,tagihan,tanggal_terbit,total_tagihan,status,kode_unik) VALUES ('PRO-A57-$suf','A57-NONE',999999998,'A57 Test','A57-Profile',98765000,CURDATE(),98765000,'UNPAID',991)");
$invId=(int)$db->insert_id; ok($invId>0,"fixture invoice id=$invId");
$ek=hash('sha256','a57-fixture-'.$suf);
$db->query("INSERT INTO `$claims` (account,event_key,amount,log_id,target_id,fingerprint_hash,claim_kind) VALUES ('a57-fixture','$ek',98765991,0,$invId,'".hash('sha256','fp'.$suf)."','event')");
ok($db->affected_rows===1,'fixture klaim per-event tertanam');
$db->query("INSERT INTO paylist_code_tombstone (invoice_id,idtrx,merchant_key,kode_unik,expected_nominal,expired_at_utc,retired_at_utc,retention_days,reason) VALUES ($invId,'A57-$suf','default',991,98765991,UTC_TIMESTAMP(),UTC_TIMESTAMP(),30,'a57-fixture')");
$tombId=(int)$db->insert_id; ok($tombId>0,"fixture tombstone id=$tombId");
// Naikkan fence (langkah pertama rollback terfence, SEBELUM kode lama dipasang)
$db->query("UPDATE paylist_writer_fence SET min_writer_version=2, fence_epoch=fence_epoch+1, updated_at_utc=UTC_TIMESTAMP(), updated_by='audit57-test' WHERE id=1");
$r=$db->query("SELECT min_writer_version,fence_epoch FROM paylist_writer_fence WHERE id=1")->fetch_assoc();
echo "FENCE RAISED min={$r['min_writer_version']} epoch={$r['fence_epoch']}\n";
// Writer lama: sesi tanpa @paylist_writer_version (kode lama tidak pernah menyetelnya)
$db->query("SET @paylist_writer_version=NULL");
$old1=$db->query("UPDATE `$inv` SET status='PAID' WHERE id=$invId"); $e1=$db->error;
ok($old1===false && strpos($e1,'FENCED-ROLLBACK')!==false,"writer lama UPDATE PAID ditolak ($e1)");
$old2=$db->query("UPDATE `$inv` SET kode_unik=992 WHERE id=$invId"); $e2=$db->error;
ok($old2===false && strpos($e2,'FENCED-ROLLBACK')!==false,"writer lama ubah kode_unik ditolak");
$old3=$db->query("DELETE FROM `$claims` WHERE account='a57-fixture' AND event_key='$ek'"); $e3=$db->error;
ok($old3===false && strpos($e3,'FENCED-ROLLBACK')!==false,"writer lama hapus klaim ditolak");
$old4=$db->query("DELETE FROM paylist_code_tombstone WHERE id=$tombId"); $e4=$db->error;
ok($old4===false && strpos($e4,'FENCED-ROLLBACK')!==false,"writer lama hapus tombstone ditolak");
$row=$db->query("SELECT status,kode_unik FROM `$inv` WHERE id=$invId")->fetch_assoc();
ok($row['status']==='UNPAID' && (int)$row['kode_unik']===991,'state invoice utuh sesudah penolakan writer lama');
ok(cnt($db,$claims)===$base['claims']+1 && cnt($db,'paylist_code_tombstone')===$base['tomb']+1,'klaim+tombstone fixture utuh');
// Writer baru generasi 2
$db->query("SET @paylist_writer_version=2");
$new1=$db->query("UPDATE `$inv` SET kode_unik=993 WHERE id=$invId");
ok($new1===true && $db->affected_rows===1,'writer baru ubah kode_unik lolos fence');
$new2=$db->query("UPDATE `$inv` SET status='PAID' WHERE id=$invId");
ok($new2===true && $db->affected_rows===1,'writer baru UPDATE PAID lolos fence');
// Turunkan fence ke 1 (aktivasi steady-state menunggu inventaris writer lengkap; prosedur rollback menaikkan lagi sebelum kode lama)
$db->query("UPDATE paylist_writer_fence SET min_writer_version=1, updated_at_utc=UTC_TIMESTAMP(), updated_by='audit57-test-restore' WHERE id=1");
echo "FENCE RESTORED min=1 (epoch tetap {$r['fence_epoch']})\n";
// Cleanup fixture (writer gen2)
$db->query("DELETE FROM `$claims` WHERE account='a57-fixture' AND event_key='$ek'");
$db->query("DELETE FROM paylist_code_tombstone WHERE id=$tombId");
$db->query("DELETE FROM `$inv` WHERE id=$invId");
$after=['claims'=>cnt($db,$claims),'tomb'=>cnt($db,'paylist_code_tombstone'),'legacy'=>cnt($db,'paylist_legacy_tombstone_total')];
ok($after===$base,'hitungan klaim/tombstone kembali baseline '.json_encode($after));
ok(log918($db,$logT)===$logBase,'918/919/920 identik awal-akhir');
echo "HASIL $mode PASS=$pass FAIL=$fail\n"; exit($fail?1:0);
