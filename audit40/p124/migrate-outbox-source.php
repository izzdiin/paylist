<?php
// Audit40: tambah kolom source outbox warganet (pola deV2
// qris_effect_outbox) + kunci unik (source, log_id, kind).
// Idempotent: sudah termigrasi = no-op terverifikasi.
require '/var/www/html/db_config.php';
$db = $conn;
function cols($db){$r=$db->query("SHOW COLUMNS FROM paylist_effect_outbox");$c=[];while($row=$r->fetch_assoc())$c[]=$row['Field'];return $c;}
function idx($db){$r=$db->query("SHOW INDEX FROM paylist_effect_outbox");$i=[];while($row=$r->fetch_assoc())$i[$row['Key_name']][]=$row['Column_name'];return $i;}
echo "sebelum cols=".implode(',',cols($db))." idx=".json_encode(idx($db))." n=".$db->query("SELECT COUNT(*) n FROM paylist_effect_outbox")->fetch_assoc()['n']."\n";
if (!in_array('source', cols($db), true)) {
    $db->query("ALTER TABLE paylist_effect_outbox ADD COLUMN source ENUM('qris','manual') NOT NULL DEFAULT 'qris' AFTER log_id");
    echo "kolom source ditambah\n";
}
$i = idx($db);
if (isset($i['uq_effect_log_kind'])) {
    $db->query("ALTER TABLE paylist_effect_outbox DROP INDEX uq_effect_log_kind");
    echo "indeks lama uq_effect_log_kind dihapus\n";
}
$i = idx($db);
if (!isset($i['uq_effect_source_log_kind'])) {
    $db->query("ALTER TABLE paylist_effect_outbox ADD UNIQUE KEY uq_effect_source_log_kind (source, log_id, kind)");
    echo "indeks uq_effect_source_log_kind ditambah\n";
}
echo "sesudah cols=".implode(',',cols($db))." idx=".json_encode(idx($db))." n=".$db->query("SELECT COUNT(*) n FROM paylist_effect_outbox")->fetch_assoc()['n']."\n";
$r=$db->query("SHOW CREATE TABLE paylist_effect_outbox"); echo $r->fetch_assoc()['Create Table']."\n";
