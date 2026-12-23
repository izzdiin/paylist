<?php
// Audit58 fase 2: trigger immutability ledger generasi alokasi +
// binding callback. Argumen: genTable cbTable.
// Catatan jujur: user aplikasi memegang ALL PRIVILEGES (termasuk
// DROP TRIGGER) di staging, jadi trigger ini penghalang tulis
// aplikasi/jalur kode, BUKAN batas privilege terhadap user DB
// itu sendiri. Pemisahan privilege sejati butuh restrukturisasi
// grant (residual owner, dicatat di bukti).
require '/var/www/html/db_config.php';
$db = $conn;
$gen = $argv[1] ?? ''; $cb = $argv[2] ?? '';
$allowed = [['qris_allocation_generations','qris_callback_allocations'],
            ['paylist_allocation_generations','paylist_callback_allocations']];
if (!in_array([$gen,$cb], $allowed, true)) { fwrite(STDERR,"tabel tidak dikenal\n"); exit(1); }
$stmts = [
 "DROP TRIGGER IF EXISTS trg_a58_gen_upd",
 "CREATE TRIGGER trg_a58_gen_upd BEFORE UPDATE ON $gen FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ledger generasi alokasi append-only: UPDATE ditolak'",
 "DROP TRIGGER IF EXISTS trg_a58_gen_del",
 "CREATE TRIGGER trg_a58_gen_del BEFORE DELETE ON $gen FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ledger generasi alokasi append-only: DELETE ditolak'",
 "DROP TRIGGER IF EXISTS trg_a58_cb_del",
 "CREATE TRIGGER trg_a58_cb_del BEFORE DELETE ON $cb FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'binding alokasi callback immutable: DELETE ditolak'",
 "DROP TRIGGER IF EXISTS trg_a58_cb_upd",
 "CREATE TRIGGER trg_a58_cb_upd BEFORE UPDATE ON $cb FOR EACH ROW
  BEGIN
    IF OLD.state = 'settled' AND (NEW.state <> OLD.state OR NOT (NEW.amount_paid <=> OLD.amount_paid)) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'binding callback settled immutable';
    END IF;
    IF NEW.account <> OLD.account OR NEW.provider <> OLD.provider
       OR NEW.provider_ref <> OLD.provider_ref OR NEW.provider_ref_hash <> OLD.provider_ref_hash
       OR NEW.origin <> OLD.origin OR NEW.currency <> OLD.currency
       OR NOT (NEW.merchant_account <=> OLD.merchant_account)
       OR (OLD.target_id IS NOT NULL AND NOT (NEW.target_id <=> OLD.target_id))
       OR (OLD.id_pelanggan IS NOT NULL AND NOT (NEW.id_pelanggan <=> OLD.id_pelanggan))
       OR (OLD.amount_base IS NOT NULL AND NOT (NEW.amount_base <=> OLD.amount_base))
       OR (OLD.amount_expected IS NOT NULL AND NOT (NEW.amount_expected <=> OLD.amount_expected))
       OR NEW.created_at <> OLD.created_at THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'field immutable binding callback tidak dapat diubah';
    END IF;
  END",
];
foreach ($stmts as $s) {
    if (!$db->query($s)) { fwrite(STDERR, "gagal: " . $db->error . "\n$s\n"); exit(1); }
}
$r = $db->query("SELECT TRIGGER_NAME, EVENT_MANIPULATION, EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME LIKE 'trg_a58%' ORDER BY TRIGGER_NAME");
while ($x = $r->fetch_assoc()) echo json_encode($x), "\n";
echo "TRIGGERS-A58-OK\n";
