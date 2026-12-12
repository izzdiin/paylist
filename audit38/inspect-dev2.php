<?php
require '/var/www/html/db_config.php'; $db=$conn??($mysqli??null);
function show($db,$label,$sql){ echo "== $label ==\n"; $r=$db->query($sql); if(!$r){echo "ERR ".$db->error."\n";return;} while($row=$r->fetch_assoc()) echo json_encode($row)."\n"; }
show($db,'show create spent',"SHOW CREATE TABLE qris_spent_claims");
show($db,'pemasukan cols',"SHOW COLUMNS FROM pemasukan");
show($db,'pemasukan metode',"SELECT metode, COUNT(*) n, MIN(tanggal_pembayaran) mn, MAX(tanggal_pembayaran) mx FROM pemasukan GROUP BY metode");
show($db,'proforma cols',"SHOW COLUMNS FROM proforma");
show($db,'applied vs claim',"SELECT COUNT(*) applied_logs, COUNT(DISTINCT amount) distinct_amount FROM qris_notif_log WHERE applied_at IS NOT NULL AND amount>0");
show($db,'claims',"SELECT claim_kind, COUNT(*) n, COUNT(DISTINCT amount) da FROM qris_spent_claims GROUP BY claim_kind");
show($db,'uncovered applied amount',"SELECT COUNT(DISTINCT l.amount) n FROM qris_notif_log l WHERE l.applied_at IS NOT NULL AND l.amount>0 AND NOT EXISTS (SELECT 1 FROM qris_spent_claims c WHERE c.account='qris-pool' AND c.amount=l.amount AND c.claim_kind IN ('backfill','amount'))");
show($db,'collision amounts',"SELECT COUNT(*) n FROM (SELECT amount FROM qris_notif_log WHERE applied_at IS NOT NULL AND amount>0 GROUP BY amount HAVING COUNT(*)>1) t");
show($db,'collision max',"SELECT COALESCE(MAX(c),0) mx, COALESCE(SUM(c),0) logs_in_collision FROM (SELECT COUNT(*) c FROM qris_notif_log WHERE applied_at IS NOT NULL AND amount>0 GROUP BY amount HAVING COUNT(*)>1) t");
show($db,'manual recent counts',"SELECT COUNT(*) n FROM pemasukan WHERE metode='Manual' AND tanggal_pembayaran >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)");
show($db,'receipt claims',"SHOW CREATE TABLE qris_receipt_claims");
show($db,'evidence bindings',"SHOW CREATE TABLE qris_evidence_bindings");
show($db,'users roles',"SELECT role, COUNT(*) n FROM users GROUP BY role");
show($db,'918',"SELECT id,match_status,applied_at FROM qris_notif_log WHERE id IN (918,919,920)");
show($db,'outbox',"SELECT COUNT(*) n FROM qris_effect_outbox");
