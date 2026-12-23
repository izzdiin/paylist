#!/usr/bin/env python3
# Audit59 B patch: D36 merchant ID otoritatif + alias terpenjaga +
# config version/deadline snapshot. Staging saja.
import re, sys, pathlib
base = pathlib.Path(__file__).parent

def replace_fn(src, name, new):
    m = re.search(r'function ' + re.escape(name) + r'\(', src)
    assert m, name
    i = src.index('{', m.start()); depth = 0; j = i
    while True:
        c = src[j]
        if c == '{': depth += 1
        elif c == '}':
            depth -= 1
            if depth == 0: break
        j += 1
    return src[:m.start()] + new.rstrip() + src[j+1:]

def build(P, INV, NAMECOL):
    # P=paylist/qris
    new_fns = r'''
// ===== Audit59 D36: ID merchant otoritatif, label bukan identitas =====
// Identitas = merchant_id opaque yang dibuat eksplisit
// (create_merchant) dan dibawa invoice lewat snapshot_by_id.
// Nama/display/alias HANYA label: resolve nama tidak lagi membuat
// ID baru (auto-create audit58 dihapus) dan fail-closed bila nama
// tidak dikenal, sudah di-rename pergi (alias tertutup), atau pernah
// dipakai merchant lain (reuse/ambigu). Rename menutup alias lama
// dan membuka alias baru untuk merchant_id yang SAMA. Reuse nama
// lama oleh merchant baru wajib create eksplisit + snapshot_by_id;
// resolve nama lama sesudah reuse tetap fail-closed (ambigu historis).
// Semantik konfigurasi/deadline: set_retention menaikkan
// config_version monoton per merchant, effective_from_utc = waktu
// commit UTC. Deadline baris = expired_at + retention_days versi
// yang efektif saat transisi EXPIRED kanonis, di-snapshot immutable
// (retention_days_snapshot/config_version_snapshot/deadline_utc).
// Perubahan konfigurasi sesudah expiry TIDAK memendekkan/
// memanjangkan deadline baris itu dan tidak menghidupkan retired;
// ia berlaku untuk baris yang expire sesudah effective_from.
// Eligible/held/retire membaca deadline snapshot; EXPIRED berkode
// tanpa deadline snapshot = fail-closed held, tidak eligible/retire.
function P_d36_alias_hash($raw) {
    return hash('sha256', "paylist-merchant-alias-v1\0" . trim((string)$raw));
}
function P_d36_create_merchant($db, $displayName, $provenance = 'create-a59') {
    $db->query("SET @paylist_writer_version = 2");
    $name = trim((string)$displayName);
    if ($name === '' || mb_strlen($name) > 512) return null;
    $hash = P_d36_alias_hash($name);
    try {
        $db->begin_transaction();
        $st = $db->prepare("SELECT COUNT(*) n FROM paylist_merchant_alias WHERE alias_hash = ? AND valid_to_utc IS NULL FOR UPDATE");
        $st->bind_param('s', $hash); $st->execute();
        $n = (int)$st->get_result()->fetch_assoc()['n']; $st->close();
        if ($n > 0) { $db->rollback(); return null; } // nama sedang aktif milik merchant lain
        $id = 'mid_' . bin2hex(random_bytes(16));
        $nameHash = hash('sha256', 'paylist-merchant-id-v2' . "\0" . $id);
        $prov = mb_substr((string)$provenance, 0, 64);
        $ins = $db->prepare("INSERT INTO paylist_merchant_registry (merchant_id, name_hash, display_name, is_default, created_at_utc, provenance) VALUES (?, ?, ?, 0, UTC_TIMESTAMP(), ?)");
        $ins->bind_param('ssss', $id, $nameHash, $name, $prov); $ins->execute(); $ins->close();
        $al = $db->prepare("INSERT INTO paylist_merchant_alias (merchant_id, alias_name, alias_hash, kind, valid_from_utc, valid_to_utc, provenance) VALUES (?, ?, ?, 'created', UTC_TIMESTAMP(), NULL, ?)");
        $al->bind_param('ssss', $id, $name, $hash, $prov); $al->execute(); $al->close();
        $db->commit();
        return $id;
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $x) {}
        error_log('D36 create merchant GAGAL: ' . get_class($e));
        return null;
    }
}
function P_d36_add_alias($db, $merchantId, $alias, $provenance = 'alias-a59') {
    $db->query("SET @paylist_writer_version = 2");
    $name = trim((string)$alias);
    if ($name === '' || mb_strlen($name) > 512) return false;
    if (!preg_match('/^mid_[0-9a-f]{32}$/', (string)$merchantId)) return false;
    $hash = P_d36_alias_hash($name);
    try {
        $db->begin_transaction();
        $st = $db->prepare("SELECT merchant_id FROM paylist_merchant_alias WHERE alias_hash = ? FOR UPDATE");
        $st->bind_param('s', $hash); $st->execute();
        $res = $st->get_result(); $owners = [];
        while ($r = $res->fetch_assoc()) $owners[$r['merchant_id']] = true;
        $st->close();
        if (count($owners) > 0 && !isset($owners[$merchantId])) { $db->rollback(); return false; }
        if (count($owners) > 1) { $db->rollback(); return false; }
        $prov = mb_substr((string)$provenance, 0, 64);
        $al = $db->prepare("INSERT INTO paylist_merchant_alias (merchant_id, alias_name, alias_hash, kind, valid_from_utc, valid_to_utc, provenance) VALUES (?, ?, ?, 'alias', UTC_TIMESTAMP(), NULL, ?)");
        $al->bind_param('ssss', $merchantId, $name, $hash, $prov); $al->execute(); $al->close();
        $db->commit();
        return true;
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $x) {}
        return false;
    }
}
function P_d36_snapshot_merchant_by_id($db, $invoiceId, $merchantId, $source = 'by-id-a59') {
    $db->query("SET @paylist_writer_version = 2");
    $invoiceId = (int)$invoiceId;
    if ($merchantId !== '__default__' && !preg_match('/^mid_[0-9a-f]{32}$/', (string)$merchantId)) return null;
    try {
        $st = $db->prepare("SELECT merchant_id FROM paylist_merchant_registry WHERE merchant_id = ?");
        $st->bind_param('s', $merchantId); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r) return null; // ID tidak terdaftar: fail-closed
        $src = mb_substr((string)$source, 0, 32);
        $upd = $db->prepare("UPDATE INV SET merchant_id_snapshot = ?, merchant_snapshot_at_utc = UTC_TIMESTAMP(), merchant_snapshot_source = ? WHERE id = ? AND merchant_id_snapshot IS NULL");
        $upd->bind_param('ssi', $merchantId, $src, $invoiceId);
        $upd->execute(); $n = $upd->affected_rows; $upd->close();
        if ($n === 1) return $merchantId;
        return P_d36_merchant_id_for_row($db, ['id' => $invoiceId]);
    } catch (Throwable $e) {
        error_log('D36 snapshot by-id GAGAL: ' . get_class($e));
        return null;
    }
}
function P_d36_retention_config_for($db, $merchantId) {
    if (!is_string($merchantId) || !preg_match('/^(__default__|mid_[0-9a-f]{32})$/', $merchantId)) return null;
    try {
        foreach (array_unique([$merchantId, '__default__']) as $key) {
            $st = $db->prepare("SELECT retention_days, config_version, effective_from_utc FROM paylist_retention_config WHERE merchant_id = ?");
            if ($st === false) return null;
            $st->bind_param('s', $key);
            if (!$st->execute()) { $st->close(); return null; }
            $row = $st->get_result()->fetch_assoc(); $st->close();
            if ($row) {
                $d = $row['retention_days'];
                if (!is_numeric($d) || (int)$d != $d || (int)$d < 1 || (int)$d > 3650) return null;
                return ['days' => (int)$d, 'version' => (int)($row['config_version'] ?? 1),
                        'effective_from_utc' => $row['effective_from_utc'] ?? null, 'merchant_id' => $key];
            }
        }
        return ['days' => 30, 'version' => 0, 'effective_from_utc' => null, 'merchant_id' => '__default__'];
    } catch (Throwable $e) { return null; }
}
function P_d36_deadline_for_row($db, $row) {
    $dl = $row['retention_deadline_utc'] ?? null;
    if ($dl !== null && $dl !== '') return P_d36_parse_utc($dl);
    $id = isset($row['id']) ? (int)$row['id'] : 0;
    if ($id <= 0) return null;
    try {
        $st = $db->prepare("SELECT retention_deadline_utc FROM INV WHERE id = ?");
        if ($st === false) return null;
        $st->bind_param('i', $id); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r || $r['retention_deadline_utc'] === null || $r['retention_deadline_utc'] === '') return null;
        return P_d36_parse_utc($r['retention_deadline_utc']);
    } catch (Throwable $e) { return null; }
}
'''.replace('P_d36', P+'_d36').replace('INV', INV)

    resolve = r'''
function P_d36_resolve_merchant_id($db, $rawName, $provenance = 'resolve-a59') {
    // Audit59: label -> ID hanya lewat alias terbuka yang tidak ambigu
    // historis. Tidak pernah membuat merchant/ID baru dari nama.
    $m = trim((string)($rawName ?? ''));
    if ($m === '') return '__default__';
    if (mb_strlen($m) > 512) return null;
    $hash = P_d36_alias_hash($m);
    try {
        $st = $db->prepare("SELECT merchant_id, valid_to_utc FROM paylist_merchant_alias WHERE alias_hash = ?");
        if ($st === false) return null;
        $st->bind_param('s', $hash); $st->execute();
        $res = $st->get_result(); $owners = []; $open = [];
        while ($r = $res->fetch_assoc()) {
            $owners[$r['merchant_id']] = true;
            if ($r['valid_to_utc'] === null) $open[$r['merchant_id']] = true;
        }
        $st->close();
        if (count($owners) !== 1 || count($open) !== 1) return null;
        return (string)array_key_first($open);
    } catch (Throwable $e) {
        error_log('D36 resolve merchant GAGAL: ' . get_class($e));
        return null;
    }
}
'''.replace('P_d36', P+'_d36')

    rename = r'''
function P_d36_rename_merchant($db, $merchantId, $newDisplayName) {
    $db->query("SET @paylist_writer_version = 2");
    $name = trim((string)$newDisplayName);
    if ($name === '' || mb_strlen($name) > 512) return false;
    if (!preg_match('/^mid_[0-9a-f]{32}$/', (string)$merchantId)) return false;
    $newHash = P_d36_alias_hash($name);
    try {
        $db->begin_transaction();
        $st = $db->prepare("SELECT display_name FROM paylist_merchant_registry WHERE merchant_id = ? AND is_default = 0 FOR UPDATE");
        $st->bind_param('s', $merchantId); $st->execute();
        $cur = $st->get_result()->fetch_assoc(); $st->close();
        if (!$cur) { $db->rollback(); return false; }
        $oldName = trim((string)($cur['display_name'] ?? ''));
        if ($oldName === $name) { $db->commit(); return true; }
        // Nama baru tidak boleh pernah dipakai merchant lain / sedang terbuka di lain.
        $st = $db->prepare("SELECT merchant_id, valid_to_utc FROM paylist_merchant_alias WHERE alias_hash = ? FOR UPDATE");
        $st->bind_param('s', $newHash); $st->execute();
        $res = $st->get_result(); $bad = false;
        while ($r = $res->fetch_assoc()) { if ($r['merchant_id'] !== $merchantId) $bad = true; }
        $st->close();
        if ($bad) { $db->rollback(); return false; }
        if ($oldName !== '') {
            $oldHash = P_d36_alias_hash($oldName);
            $cl = $db->prepare("UPDATE paylist_merchant_alias SET valid_to_utc = UTC_TIMESTAMP() WHERE merchant_id = ? AND alias_hash = ? AND valid_to_utc IS NULL");
            $cl->bind_param('ss', $merchantId, $oldHash); $cl->execute(); $cl->close();
        }
        $up = $db->prepare("UPDATE paylist_merchant_registry SET display_name = ? WHERE merchant_id = ? AND is_default = 0");
        $up->bind_param('ss', $name, $merchantId);
        $ok = $up->execute() && $up->affected_rows === 1; $up->close();
        if (!$ok) { $db->rollback(); return false; }
        $al = $db->prepare("INSERT INTO paylist_merchant_alias (merchant_id, alias_name, alias_hash, kind, valid_from_utc, valid_to_utc, provenance) VALUES (?, ?, ?, 'rename_to', UTC_TIMESTAMP(), NULL, 'rename-a59')");
        $al->bind_param('sss', $merchantId, $name, $newHash); $al->execute(); $al->close();
        $db->commit();
        return true;
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $x) {}
        return false;
    }
}
'''.replace('P_d36', P+'_d36')

    setret = r'''
function P_d36_set_retention($db, $merchant, $days, $oleh) {
    $db->query("SET @paylist_writer_version = 2");
    $merchant = trim((string)$merchant);
    if ($merchant === '' || mb_strlen($merchant) > 512) return ['ok' => false, 'note' => 'merchant tidak valid (default wajib __default__)'];
    if (!is_numeric($days) || (int)$days != $days || (int)$days < 1 || (int)$days > 3650) return ['ok' => false, 'note' => 'retention_days harus bilangan bulat 1..3650'];
    $days = (int)$days;
    if ($merchant === '__default__') {
        $mid = '__default__'; $display = '__default__';
    } elseif (preg_match('/^mid_[0-9a-f]{32}$/', $merchant)) {
        $mid = $merchant;
        try {
            $st = $db->prepare("SELECT display_name FROM paylist_merchant_registry WHERE merchant_id = ?");
            $st->bind_param('s', $mid); $st->execute();
            $r = $st->get_result()->fetch_assoc(); $st->close();
            if (!$r) return ['ok' => false, 'note' => 'merchant_id tidak terdaftar'];
            $display = (string)($r['display_name'] ?? $mid);
        } catch (Throwable $e) { return ['ok' => false, 'note' => 'registry tidak terbaca']; }
    } else {
        // Nama hanya label alias terbuka tak-ambigu; tidak auto-create.
        $mid = P_d36_resolve_merchant_id($db, $merchant, 'config-a59');
        if ($mid === null) return ['ok' => false, 'note' => 'nama merchant tidak dikenal/ambigu/tertutup — pakai merchant_id'];
        $display = $merchant;
    }
    $nowUtc = gmdate('Y-m-d H:i:s', time());
    $oleh = mb_substr((string)$oleh, 0, 64);
    try {
        $db->begin_transaction();
        $st = $db->prepare("INSERT INTO paylist_retention_config (merchant_id, merchant_key, retention_days, updated_at_utc, updated_by, config_version, effective_from_utc) VALUES (?, ?, ?, ?, ?, 1, ?) ON DUPLICATE KEY UPDATE merchant_key = VALUES(merchant_key), retention_days = VALUES(retention_days), updated_at_utc = VALUES(updated_at_utc), updated_by = VALUES(updated_by), config_version = config_version + 1, effective_from_utc = VALUES(effective_from_utc)");
        if ($st === false) { $db->rollback(); return ['ok' => false, 'note' => 'prepare gagal']; }
        $st->bind_param('ssisss', $mid, $display, $days, $nowUtc, $oleh, $nowUtc);
        $ok = $st->execute(); $st->close();
        if (!$ok) { $db->rollback(); return ['ok' => false, 'note' => 'tulis gagal']; }
        $cfg = P_d36_retention_config_for($db, $mid);
        $db->commit();
        return ['ok' => true, 'merchant_id' => $mid, 'merchant_key' => $mid, 'retention_days' => $days,
                'config_version' => $cfg['version'] ?? null, 'effective_from_utc' => $cfg['effective_from_utc'] ?? $nowUtc];
    } catch (Throwable $e) {
        try { $db->rollback(); } catch (Throwable $x) {}
        return ['ok' => false, 'note' => 'gagal: ' . get_class($e)];
    }
}
'''.replace('P_d36', P+'_d36')

    eligible = r'''
function P_d36_row_eligible($db, $row, $now = null) {
    if (($row['kode_unik'] ?? null) === null) return false;
    $status = (string)($row['status'] ?? '');
    if ($status === 'UNPAID' || $status === 'PENDING') return true;
    if ($status !== 'EXPIRED') return false;
    if (!empty($row['code_retired_at'])) return false;
    if ($now === null) $now = P_d36_now_ts();
    if ($now === null) return false;
    $expired = P_d36_parse_utc($row['expired_at'] ?? null);
    if ($expired === null || $expired > $now) return false;
    $mid = P_d36_merchant_id_for_row($db, $row);
    if ($mid === null) return false;
    $deadline = P_d36_deadline_for_row($db, $row);
    if ($deadline === null) return false; // tanpa deadline snapshot: fail-closed
    return $now < $deadline;
}
'''.replace('P_d36', P+'_d36')
    held = r'''
function P_d36_row_held($db, $row, $now = null) {
    if (($row['kode_unik'] ?? null) === null) return false;
    $status = (string)($row['status'] ?? '');
    if ($status === 'UNPAID' || $status === 'PENDING') return true;
    if ($status !== 'EXPIRED') return false;
    if (!empty($row['code_retired_at'])) return false;
    if ($now === null) $now = P_d36_now_ts();
    if ($now === null) return true;
    $expired = P_d36_parse_utc($row['expired_at'] ?? null);
    if ($expired === null) return true;
    $mid = P_d36_merchant_id_for_row($db, $row);
    if ($mid === null) return true;
    $deadline = P_d36_deadline_for_row($db, $row);
    if ($deadline === null) return true;
    return $now < $deadline;
}
'''.replace('P_d36', P+'_d36')

    mark = r'''
function P_d36_mark_expired($db, $invoiceId) {
    $db->query("SET @paylist_writer_version = 2");
    $mid = P_d36_snapshot_merchant($db, $invoiceId, 'expired-transition');
    if ($mid === null) return false;
    $cfg = P_d36_retention_config_for($db, $mid);
    if ($cfg === null) return false;
    $now = time();
    $expiredUtc = gmdate('Y-m-d H:i:s', $now);
    $deadlineUtc = gmdate('Y-m-d H:i:s', $now + $cfg['days'] * 86400);
    $st = $db->prepare("UPDATE INV SET status = 'EXPIRED', expired_at = ?, retention_days_snapshot = ?, retention_config_version_snapshot = ?, retention_deadline_utc = ?, retention_snapshot_source = 'expired-transition-a59' WHERE id = ? AND status IN ('UNPAID','PENDING') AND retention_deadline_utc IS NULL");
    if ($st === false) return false;
    $invoiceId = (int)$invoiceId;
    $st->bind_param('siisi', $expiredUtc, $cfg['days'], $cfg['version'], $deadlineUtc, $invoiceId);
    $ok = $st->execute() && $st->affected_rows === 1;
    $st->close();
    return (bool)$ok;
}
'''.replace('P_d36', P+'_d36').replace('INV', INV)
    return new_fns, resolve, rename, setret, eligible, held, mark

for fname, P, INV, NAMECOL in [('kode_unik_alloc.php','paylist','payment','nama_mitra'),
                                ('qris_match.php','qris','proforma','router')]:
    src = (base/'orig'/fname).read_text(errors='surrogateescape')
    new_fns, resolve, rename, setret, eligible, held, mark = build(P, INV, NAMECOL)
    # sisipkan fungsi baru sebelum resolve lama, lalu ganti badan fungsi lama
    src = src.replace(f'function {P}_d36_resolve_merchant_id', new_fns.strip() + '\nfunction ' + P + '_d36_resolve_merchant_id', 1)
    src = replace_fn(src, f'{P}_d36_resolve_merchant_id', resolve)
    src = replace_fn(src, f'{P}_d36_rename_merchant', rename)
    src = replace_fn(src, f'{P}_d36_set_retention', setret)
    src = replace_fn(src, f'{P}_d36_row_eligible', eligible)
    src = replace_fn(src, f'{P}_d36_row_held', held)
    src = replace_fn(src, f'{P}_d36_mark_expired', mark)
    # retire_one: baca deadline+days snapshot, bukan config terkini
    src = src.replace(
        f"    $days = {P}_d36_retention_days($db, $merchant);\n    if ($days === null) return false;\n    if ($now < $expired + $days * 86400) return false;",
        f"    $deadline = {P}_d36_deadline_for_row($db, $row);\n    if ($deadline === null) return false; // tanpa deadline snapshot: held\n"
        f"    $days = isset($row['retention_days_snapshot']) && $row['retention_days_snapshot'] !== null ? (int)$row['retention_days_snapshot'] : (int)round(($deadline - $expired) / 86400);\n"
        f"    if ($now < $deadline) return false;", 1)
    # retire SELECT tambah kolom snapshot
    src = src.replace("merchant_id_snapshot FROM " + INV + " WHERE id = ? FOR UPDATE",
                      "merchant_id_snapshot, retention_days_snapshot, retention_config_version_snapshot, retention_deadline_utc FROM " + INV + " WHERE id = ? FOR UPDATE", 1)
    assert 'deadline_for_row($db, $row)' in src and 'create_merchant' in src, fname
    (base/'patched'/fname).write_text(src, errors='surrogateescape')
    print(fname, len(src))
