<?php
error_reporting(E_ALL & ~E_DEPRECATED);
require '/var/www/html/db_config.php'; $db=$conn??($mysqli??null);
if(!($db instanceof mysqli)){echo "DB TIDAK TERSEDIA\n";exit(1);}
require '/var/www/html/bayarQR/qris_match.php';
function ex($db,$label,$sql){echo "EXPLAIN $label\n";$r=$db->query("EXPLAIN ".$sql);if(!$r){echo "gagal: ".$db->error."\n";return;}while($row=$r->fetch_assoc())echo json_encode($row)."\n";}
function cnt($db,$sql){return (int)$db->query($sql)->fetch_assoc()['n'];}
echo "counts qris_notif_log=".cnt($db,"SELECT COUNT(*) n FROM qris_notif_log")." qris_spent_claims=".cnt($db,"SELECT COUNT(*) n FROM qris_spent_claims")." pemasukan_manual=".cnt($db,"SELECT COUNT(*) n FROM pemasukan WHERE metode='Manual'")."\n";
echo "log918_919_920=".json_encode($db->query("SELECT id,match_status FROM qris_notif_log WHERE id IN (918,919,920) ORDER BY id")->fetch_all(MYSQLI_ASSOC))."\n";
$sample=$db->query("SELECT amount FROM qris_notif_log WHERE applied_at IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch_assoc();
$amt=(int)$sample['amount']; $key=qris_spent_claim_key('qris-pool',$amt);
ex($db,"klaim-spent-PK","SELECT log_id, claim_kind, proforma_id FROM qris_spent_claims WHERE account='qris-pool' AND claim_key='$key' LIMIT 1");
ex($db,"matcher-spent-sidik","SELECT id FROM qris_notif_log WHERE id<>0 AND amount=$amt AND raw_title='x' AND raw_text='y' AND match_status='matched' AND applied_at IS NOT NULL ORDER BY applied_at DESC LIMIT 1");
ex($db,"matcher-receipt-ref","SELECT id FROM qris_notif_log WHERE id<>0 AND receipt_ref='x' AND match_status='matched' AND applied_at IS NOT NULL ORDER BY applied_at DESC LIMIT 1");
ex($db,"manual-ledger-scan-7hari","SELECT m.id_pembayaran, m.idtrx FROM pemasukan m LEFT JOIN proforma p ON p.idtrx = REPLACE(m.idtrx, 'INV-', 'PRO-') WHERE m.metode='Manual' AND m.tanggal_pembayaran BETWEEN DATE_SUB(CURDATE(), INTERVAL 7 DAY) AND DATE_ADD(CURDATE(), INTERVAL 1 DAY) AND (CAST(m.tagihan AS DECIMAL(14,2))=$amt OR CAST(m.tagihan AS DECIMAL(14,2))=100000 OR m.id_pelanggan=0 OR p.kode_unik IS NOT NULL) ORDER BY m.tanggal_pembayaran DESC, m.id_pembayaran DESC");
foreach(['qris_spent_claims','qris_notif_log','pemasukan'] as $t){echo "SHOW INDEX $t\n";$r=$db->query("SHOW INDEX FROM $t");while($row=$r->fetch_assoc())echo $row['Key_name']." seq=".$row['Seq_in_index']." col=".$row['Column_name']." card=".($row['Cardinality']??'')."\n";}
$t0=microtime(true);for($i=0;$i<200;$i++)$res=qris_spent_claim_lookup($db,'qris-pool',$amt);printf("timing klaim_lookup iters=200 per_call_ms=%.3f hasil=%s\n",(microtime(true)-$t0)*1000/200,json_encode($res!==null));
