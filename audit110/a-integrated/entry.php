<?php
// Harness entry (iso saja): require db_config kandidat persis seperti
// pemanggil aplikasi, lalu buktikan koneksi hidup + fase/peran.
// Tidak mencetak password/host mentah di luar literal terpin.
require_once(__DIR__ . '/db_config.php');
$r = @mysqli_query($conn, 'SELECT 1 AS one');
$row = $r ? @mysqli_fetch_assoc($r) : null;
$ok = ($row && (int) $row['one'] === 1);
echo 'ENTRY_OK=' . ($ok ? '1' : '0')
    . ' phase=' . DB_CONFIG_PHASE
    . ' role=' . DB_ROLE
    . ' user=' . DB_USERNAME
    . ' schema=' . DB_NAME . "\n";
exit($ok ? 0 : 2);
