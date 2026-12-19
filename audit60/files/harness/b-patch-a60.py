#!/usr/bin/env python3
# Audit60 B patch D36: riwayat config efektif, deadline at-expiry,
# backfill tanpa perpanjangan retroaktif, tenant binding/propagasi.
import pathlib, re, sys
base = pathlib.Path(__file__).parent
jobs = [
    ("orig/wg-kode_unik_alloc.php", "patched-wg.php", "paylist", "payment", "nama_mitra"),
    ("orig/dev2-qris_match.php", "patched-dev2.php", "qris", "proforma", "router"),
]
NEW = r'''
// ===== Audit60 D36: config efektif saat expiry + tenant =====
// Riwayat config append-only paylist_retention_config_history:
// set_retention menulis baris riwayat dalam transaksi yang sama.
// Deadline = expired_at UTC + days versi yang efektif PADA
// expired_at (effective_from_utc <= expired_at, versi tertinggi),
// bukan config terkini saat transisi tertunda/backfill dijalankan.
// Tanpa riwayat yang menutupi expired_at dan tanpa config yang
// sudah efektif saat itu: null fail-closed, baris held lestari
// (tidak ada perpanjangan retroaktif dari config yang lebih baru).
// Tenant: paylist_merchant_tenant mengikat merchant_id ke
// tenant_key dari konfigurasi billing terautentikasi (sesi/router/
// mitra yang sudah diautentikasi pemanggil, bukan input pelanggan).
// Propagasi pembuat invoice hanya lewat binding itu; label invoice
// yang resolve ke merchant lain = tolak lintas-tenant.
function __P___d36_retention_config_at($db, $merchantId, $tsUtc) {
    if (!is_string($merchantId) || !preg_match('/^(__default__|mid_[0-9a-f]{32})$/', $merchantId)) return null;
    if (!is_int($tsUtc) || $tsUtc <= 0) return null;
    $atUtc = gmdate('Y-m-d H:i:s', $tsUtc);
    try {
        // Merchant yang punya config sendiri (kapan pun) tidak jatuh
        // ke default untuk masa sebelum config pertamanya efektif:
        // baris lama held lestari, bukan deadline default karangan.
        if ($merchantId !== '__default__') {
            $st = $db->prepare("SELECT (SELECT COUNT(*) FROM paylist_retention_config_history WHERE merchant_id = ?) + (SELECT COUNT(*) FROM paylist_retention_config WHERE merchant_id = ?) AS n, (SELECT COUNT(*) FROM paylist_retention_config_history WHERE merchant_id = ? AND effective_from_utc <= ?) AS covered");
            if ($st === false) return null;
            $st->bind_param('ssss', $merchantId, $merchantId, $merchantId, $atUtc);
            if (!$st->execute()) { $st->close(); return null; }
            $chk = $st->get_result()->fetch_assoc(); $st->close();
            if ((int)($chk['n'] ?? 0) > 0 && (int)($chk['covered'] ?? 0) === 0) {
                // Masih mungkin config terkini sudah efektif saat itu
                // walau riwayat belum ada; periksa di bawah tanpa default.
                $st = $db->prepare("SELECT retention_days, config_version, effective_from_utc FROM paylist_retention_config WHERE merchant_id = ?");
                if ($st === false) return null;
                $st->bind_param('s', $merchantId);
                if (!$st->execute()) { $st->close(); return null; }
                $row = $st->get_result()->fetch_assoc(); $st->close();
                $eff = $row ? __P___d36_parse_utc($row['effective_from_utc'] ?? null) : null;
                if ($row && $eff !== null && $eff <= $tsUtc) {
                    $d = $row['retention_days'];
                    if (!is_numeric($d) || (int)$d != $d || (int)$d < 1 || (int)$d > 3650) return null;
                    return ['days' => (int)$d, 'version' => (int)($row['config_version'] ?? 1),
                            'effective_from_utc' => $row['effective_from_utc'], 'merchant_id' => $merchantId, 'source' => 'current-effective-a60'];
                }
                return null;
            }
        }
        foreach (array_unique([$merchantId, '__default__']) as $key) {
            $st = $db->prepare("SELECT retention_days, config_version, effective_from_utc FROM paylist_retention_config_history WHERE merchant_id = ? AND effective_from_utc <= ? ORDER BY effective_from_utc DESC, config_version DESC LIMIT 1");
            if ($st === false) return null;
            $st->bind_param('ss', $key, $atUtc);
            if (!$st->execute()) { $st->close(); return null; }
            $row = $st->get_result()->fetch_assoc(); $st->close();
            if ($row) {
                $d = $row['retention_days'];
                if (!is_numeric($d) || (int)$d != $d || (int)$d < 1 || (int)$d > 3650) return null;
                return ['days' => (int)$d, 'version' => (int)$row['config_version'],
                        'effective_from_utc' => $row['effective_from_utc'], 'merchant_id' => $key, 'source' => 'history-a60'];
            }
        }
        // Belum ada riwayat menutupi: config terkini hanya sah bila
        // sudah efektif pada/ sebelum expired_at. Config yang baru
        // efektif sesudah expiry tidak boleh dipakai retroaktif.
        $anyConfig = false;
        foreach (array_unique([$merchantId, '__default__']) as $key) {
            $st = $db->prepare("SELECT retention_days, config_version, effective_from_utc FROM paylist_retention_config WHERE merchant_id = ?");
            if ($st === false) return null;
            $st->bind_param('s', $key);
            if (!$st->execute()) { $st->close(); return null; }
            $row = $st->get_result()->fetch_assoc(); $st->close();
            if (!$row) continue;
            $anyConfig = true;
            $eff = __P___d36_parse_utc($row['effective_from_utc'] ?? null);
            if ($eff !== null && $eff <= $tsUtc) {
                $d = $row['retention_days'];
                if (!is_numeric($d) || (int)$d != $d || (int)$d < 1 || (int)$d > 3650) return null;
                return ['days' => (int)$d, 'version' => (int)($row['config_version'] ?? 1),
                        'effective_from_utc' => $row['effective_from_utc'], 'merchant_id' => $key, 'source' => 'current-effective-a60'];
            }
            return null; // config ada tetapi belum efektif saat expiry: held
        }
        if (!$anyConfig) return ['days' => 30, 'version' => 0, 'effective_from_utc' => null,
                                 'merchant_id' => '__default__', 'source' => 'default-owner-a60'];
        return null;
    } catch (Throwable $e) { return null; }
}
function __P___d36_bind_merchant_tenant($db, $merchantId, $tenantKey, $provenance = 'tenant-a60') {
    $db->query("SET @paylist_writer_version = 2");
    $tenant = trim((string)$tenantKey);
    if ($tenant === '' || mb_strlen($tenant) > 191) return false;
    if ($merchantId !== '__default__' && !preg_match('/^mid_[0-9a-f]{32}$/', (string)$merchantId)) return false;
    try {
        $st = $db->prepare("SELECT merchant_id FROM paylist_merchant_registry WHERE merchant_id = ?");
        $st->bind_param('s', $merchantId); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r) return false;
        $prov = mb_substr((string)$provenance, 0, 64);
        $ins = $db->prepare("INSERT INTO paylist_merchant_tenant (merchant_id, tenant_key, provenance, created_at_utc) VALUES (?, ?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE merchant_id = merchant_id");
        $ins->bind_param('sss', $merchantId, $tenant, $prov);
        $ok = $ins->execute(); $ins->close();
        return (bool)$ok;
    } catch (Throwable $e) { return false; }
}
function __P___d36_merchant_id_from_billing_config($db, $tenantKey) {
    $tenant = trim((string)$tenantKey);
    if ($tenant === '' || mb_strlen($tenant) > 191) return null;
    try {
        $st = $db->prepare("SELECT merchant_id FROM paylist_merchant_tenant WHERE tenant_key = ?");
        if ($st === false) return null;
        $st->bind_param('s', $tenant); $st->execute();
        $res = $st->get_result(); $ids = [];
        while ($r = $res->fetch_assoc()) $ids[$r['merchant_id']] = true;
        $st->close();
        if (count($ids) !== 1) return null; // tak terikat / ambigu: fail-closed
        return (string)array_key_first($ids);
    } catch (Throwable $e) { return null; }
}
function __P___d36_propagate_invoice_merchant($db, $invoiceId, $tenantKey, $source = 'invoice-creator-a60') {
    $db->query("SET @paylist_writer_version = 2");
    $mid = __P___d36_merchant_id_from_billing_config($db, $tenantKey);
    if ($mid === null) return null;
    $invoiceId = (int)$invoiceId;
    try {
        $st = $db->prepare("SELECT __LABEL__ AS nm, merchant_id_snapshot FROM __INV__ WHERE id = ?");
        if ($st === false) return null;
        $st->bind_param('i', $invoiceId); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r) return null;
        if ($r['merchant_id_snapshot'] !== null && $r['merchant_id_snapshot'] !== '') {
            return $r['merchant_id_snapshot'] === $mid ? $mid : null; // beda tenant: tolak, tak ditimpa
        }
        $label = trim((string)($r['nm'] ?? ''));
        if ($label !== '') {
            $labelMid = __P___d36_resolve_merchant_id($db, $label, 'tenant-check-a60');
            if ($labelMid !== null && $labelMid !== $mid && $labelMid !== '__default__') return null; // lintas-tenant
        }
        return __P___d36_snapshot_merchant_by_id($db, $invoiceId, $mid, $source);
    } catch (Throwable $e) { return null; }
}
function __P___d36_snapshot_merchant_by_id_tenant($db, $invoiceId, $merchantId, $tenantKey, $source = 'by-id-tenant-a60') {
    $cfgMid = __P___d36_merchant_id_from_billing_config($db, $tenantKey);
    if ($cfgMid === null || $cfgMid !== $merchantId) return null; // otorisasi tenant
    return __P___d36_propagate_invoice_merchant($db, $invoiceId, $tenantKey, $source);
}
// Backfill deadline baris EXPIRED lama tanpa deadline: hanya dari
// config efektif pada expired_at baris itu. Tanpa bukti riwayat:
// false, baris held lestari tanpa deadline (tidak diarang).
function __P___d36_backfill_deadline($db, $invoiceId) {
    $db->query("SET @paylist_writer_version = 2");
    $invoiceId = (int)$invoiceId;
    try {
        $st = $db->prepare("SELECT status, expired_at, merchant_id_snapshot, retention_deadline_utc FROM __INV__ WHERE id = ?");
        if ($st === false) return false;
        $st->bind_param('i', $invoiceId); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r || $r['status'] !== 'EXPIRED') return false;
        if ($r['retention_deadline_utc'] !== null && $r['retention_deadline_utc'] !== '') return false;
        $expired = __P___d36_parse_utc($r['expired_at'] ?? null);
        if ($expired === null) return false;
        $mid = ($r['merchant_id_snapshot'] !== null && $r['merchant_id_snapshot'] !== '')
            ? (string)$r['merchant_id_snapshot']
            : __P___d36_snapshot_merchant($db, $invoiceId, 'backfill-a60');
        if ($mid === null) return false;
        $cfg = __P___d36_retention_config_at($db, $mid, $expired);
        if ($cfg === null) return false; // held lestari
        $deadlineUtc = gmdate('Y-m-d H:i:s', $expired + $cfg['days'] * 86400);
        $upd = $db->prepare("UPDATE __INV__ SET retention_days_snapshot = ?, retention_config_version_snapshot = ?, retention_deadline_utc = ?, retention_snapshot_source = 'backfill-a60' WHERE id = ? AND status = 'EXPIRED' AND retention_deadline_utc IS NULL");
        if ($upd === false) return false;
        $upd->bind_param('iisi', $cfg['days'], $cfg['version'], $deadlineUtc, $invoiceId);
        $ok = $upd->execute() && $upd->affected_rows === 1;
        $upd->close();
        return (bool)$ok;
    } catch (Throwable $e) { return false; }
}
'''
MARK = r'''
function __P___d36_mark_expired($db, $invoiceId, $expiredAtUtc = null, $merchantId = null) {
    $db->query("SET @paylist_writer_version = 2");
    // Audit60: $expiredAtUtc = instant expiry sebenarnya (UTC) untuk
    // transisi tertunda; null = sekarang. Masa depan/invalid ditolak.
    // $merchantId = ID otoritatif pembuat invoice (by-ID); null =
    // snapshot label terpenjaga lama. Deadline dari config efektif
    // PADA expired_at, bukan config terkini saat transisi berjalan.
    if ($expiredAtUtc === null) { $expired = time(); }
    elseif (is_int($expiredAtUtc)) { $expired = $expiredAtUtc; }
    else { $expired = __P___d36_parse_utc((string)$expiredAtUtc); }
    if ($expired === null || $expired > time()) return false;
    $mid = $merchantId !== null
        ? __P___d36_snapshot_merchant_by_id($db, $invoiceId, $merchantId, 'expired-by-id-a60')
        : __P___d36_snapshot_merchant($db, $invoiceId, 'expired-transition');
    if ($mid === null) return false;
    if ($merchantId !== null && $mid !== $merchantId) return false;
    $cfg = __P___d36_retention_config_at($db, $mid, $expired);
    if ($cfg === null) return false; // tanpa bukti config saat expiry: tak transisi, held
    $expiredUtc = gmdate('Y-m-d H:i:s', $expired);
    $deadlineUtc = gmdate('Y-m-d H:i:s', $expired + $cfg['days'] * 86400);
    $st = $db->prepare("UPDATE __INV__ SET status = 'EXPIRED', expired_at = ?, retention_days_snapshot = ?, retention_config_version_snapshot = ?, retention_deadline_utc = ?, retention_snapshot_source = 'expired-transition-a60' WHERE id = ? AND status IN ('UNPAID','PENDING') AND retention_deadline_utc IS NULL");
    if ($st === false) return false;
    $invoiceId = (int)$invoiceId;
    $st->bind_param('siisi', $expiredUtc, $cfg['days'], $cfg['version'], $deadlineUtc, $invoiceId);
    $ok = $st->execute() && $st->affected_rows === 1;
    $st->close();
    return (bool)$ok;
}
'''
for src, dst, P, INV, LABEL in jobs:
    s = (base / src).read_bytes().decode('utf-8', 'surrogateescape')
    orig = s
    # 1) set_retention: tulis riwayat dalam transaksi sama
    needle = f"        $cfg = {P}_d36_retention_config_for($db, $mid);\n        $db->commit();"
    assert s.count(needle) == 1, (src, 'set_retention needle', s.count(needle))
    hist = (f"        $cfg = {P}_d36_retention_config_for($db, $mid);\n"
            "        $hist = $db->prepare(\"INSERT INTO paylist_retention_config_history (merchant_id, config_version, retention_days, effective_from_utc, updated_by) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE retention_days = VALUES(retention_days), effective_from_utc = VALUES(effective_from_utc), updated_by = VALUES(updated_by)\");\n"
            "        if ($hist === false) { $db->rollback(); return ['ok' => false, 'note' => 'riwayat config prepare gagal']; }\n"
            "        $histVer = (int)($cfg['version'] ?? 1);\n"
            "        $hist->bind_param('siiss', $mid, $histVer, $days, $nowUtc, $oleh);\n"
            "        $histOk = $hist->execute(); $hist->close();\n"
            "        if (!$histOk) { $db->rollback(); return ['ok' => false, 'note' => 'riwayat config tulis gagal']; }\n"
            "        $db->commit();")
    s = s.replace(needle, hist)
    # 2) ganti mark_expired + sisip fungsi baru sesudahnya
    pat = re.compile(r"\nfunction " + P + r"_d36_mark_expired\(\$db, \$invoiceId\) \{.*?\n\}\n", re.S)
    m = pat.findall(s)
    assert len(m) == 1, (src, 'mark_expired', len(m))
    new = (MARK + NEW).replace('__P__', P).replace('__INV__', INV).replace('__LABEL__', LABEL)
    s = pat.sub(lambda _: "\n" + new.strip() + "\n", s, count=1)
    assert s != orig and f"{P}_d36_retention_config_at" in s and f"{P}_d36_backfill_deadline" in s
    (base / dst).write_bytes(s.encode('utf-8', 'surrogateescape'))
    print(dst, len(s), 'ok')
