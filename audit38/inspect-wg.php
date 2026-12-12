<?php
require '/var/www/html/db_config.php'; $db=$conn??($mysqli??null);
function show($db,$label,$sql){ echo "== $label ==\n"; $r=$db->query($sql); if(!$r){echo "ERR ".$db->error."\n";return;} while($row=$r->fetch_assoc()) echo json_encode($row)."\n"; }
show($db,'spent claims ddl',"SHOW CREATE TABLE paylist_spent_claims");
show($db,'amount locks ddl',"SHOW CREATE TABLE paylist_spent_amount_locks");
show($db,'manual releases ddl',"SHOW CREATE TABLE paylist_manual_releases");
show($db,'applied',"SELECT COUNT(*) applied_logs, COUNT(DISTINCT amount) distinct_amount FROM paylist_log WHERE match_status='matched' AND applied_at IS NOT NULL AND amount>0");
show($db,'applied any status',"SELECT match_status, COUNT(*) n FROM paylist_log WHERE applied_at IS NOT NULL GROUP BY match_status");
show($db,'claims by identity',"SELECT CASE WHEN identity_key='noref' THEN 'noref' WHEN identity_key LIKE 'ref:%' THEN 'ref' WHEN identity_key LIKE 'manual:%' THEN 'manual' ELSE 'other' END kind, COUNT(*) n, COUNT(DISTINCT amount) da FROM paylist_spent_claims GROUP BY kind");
show($db,'uncovered amount noref/ref',"SELECT COUNT(*) n FROM paylist_log l WHERE l.match_status='matched' AND l.applied_at IS NOT NULL AND l.amount>0 AND NOT EXISTS (SELECT 1 FROM paylist_spent_claims c WHERE c.account='warganet' AND c.amount=l.amount AND c.identity_key = CASE WHEN l.receipt_ref IS NULL OR l.receipt_ref='' THEN 'noref' ELSE CONCAT('ref:',l.receipt_ref) END)");
show($db,'collision histogram',"SELECT c logs_per_amount, COUNT(*) amounts FROM (SELECT COUNT(*) c FROM paylist_log WHERE match_status='matched' AND applied_at IS NOT NULL AND amount>0 GROUP BY amount) t GROUP BY c ORDER BY c");
show($db,'claims per amount max',"SELECT COALESCE(MAX(c),0) mx FROM (SELECT COUNT(*) c FROM paylist_spent_claims GROUP BY account,amount) t");
show($db,'manual releases',"SELECT COUNT(*) n, SUM(consumed_at IS NOT NULL) consumed FROM paylist_manual_releases");
show($db,'users roles',"SELECT role, COUNT(*) n FROM users GROUP BY role");
show($db,'918',"SELECT id,match_status,applied_at FROM paylist_log WHERE id IN (918,919,920)");
show($db,'outbox',"SELECT COUNT(*) n FROM paylist_effect_outbox");
show($db,'pemasukan metode',"SELECT metode, COUNT(*) n FROM pemasukan GROUP BY metode");
