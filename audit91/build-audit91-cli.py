#!/usr/bin/env python3
"""Audit91 CLI: bangun final/ dari tree komposit audit90.

Basis: final/ audit91 gabungan saat build dijalankan
(release_authority + containment_release versi anchor
audit91 di atas audit90; containment_b audit89). Build ini
menerapkan perbaikan CLI DI ATAS versi anchor — jangan
jalankan build anchor saja sesudahnya (akan mengembalikan
regresi entry writer tree). Perbaikan regresi re-audit audit90 poin 1:
entry CLI release/closure/handoff = koneksi RO eksekutor
terpin dari config otoritas (executor_billing), BUKAN writer
billing tree hardcoded (bayarQR=v2new -> BLOCK_NON_EXECUTOR)
dan BUKAN db_config primer web. Destination eksplisit per
tree/flag, callback wajib dialek tujuan (BLOCK_DIALECT_
MISMATCH sebelum divergensi/writer/reservasi), writer tujuan
scoped dibuka otoritas, --list RO billing tree.
Assert jumlah penggantian; gagal = berhenti.
"""
import pathlib
import shutil
import sys

ROOT = pathlib.Path(__file__).resolve().parent
MVP = ROOT.parent
A89 = MVP / "audit89-work" / "final"
A90 = MVP / "audit90-work" / "final"
OUT = ROOT / "final"


def load(p):
    return p.read_text()


def save(p, s):
    p.parent.mkdir(parents=True, exist_ok=True)
    p.write_text(s)


def rep(s, old, new, n, label):
    c = s.count(old)
    if c != n:
        print(f"GAGAL {label}: count={c} wajib={n}")
        sys.exit(2)
    return s.replace(old, new)


# ---------- release_authority.php (identik kedua tree) ----------
auth = load(OUT / "bayarQR" / "release_authority.php")
assert auth == load(OUT / "paylist" / "release_authority.php")
assert "cli_executor_conn" not in auth, "CLI sudah diterapkan"

auth = rep(auth, "<?php\n// Audit91-anchor staging:",
    "<?php\n// Audit91 CLI staging: entry otoritas CLI = koneksi RO\n"
    "// eksekutor terpin config (executor_billing, scoped SELECT-\n"
    "// only/TLS/pin), bukan writer billing tree hardcoded dan\n"
    "// bukan db_config web; destination+callback dialek tujuan\n"
    "// divalidasi sebelum divergensi/writer/reservasi (mismatch\n"
    "// = BLOCK_DIALECT_MISMATCH nol kredit), writer tujuan\n"
    "// scoped dibuka otoritas, --list RO per tree. Pin eksekutor\n"
    "// tidak dilemahkan: entry non-eksekutor tetap\n"
    "// BLOCK_NON_EXECUTOR. Produksi tidak disentuh.\n"
    "// Audit91-anchor staging:", 1, "auth header")

old_cli_conn = """// Audit90: koneksi CLI operator/backup dari config otoritas
// (RO untuk antrean, writer billing tree untuk release) —
// CLI tidak membaca db_config primer web, sehingga backup
// uid berbeda tidak perlu akses kredensial web dan web uid
// tidak bisa membuka koneksi ini (config tak terbaca web).
// [mysqli|null, errorNote|null]
function paylist_release_authority_cli_conn($billing, $kind) {
    if (php_sapi_name() !== 'cli') {
        return [null, 'koneksi CLI otoritas hanya CLI host eksekutor — BLOCK_CLI_ONLY (audit90)'];
    }
    [$cfg, $err] = paylist_release_authority_config(['allow_disabled' => true]);
    if ($cfg === null) return [null, $err];
    if (paylist_release_authority_euid() === (int)($cfg['_web_uid'] ?? -1)) {
        return [null, 'uid CLI adalah uid web terpin — koneksi otoritas ditolak (audit90)'];
    }
    if (!isset($cfg['billings'][$billing])) {
        return [null, 'billing CLI tidak terdaftar config — BLOCK (audit90)'];
    }
    [$conn, $schema, $cerr] = paylist_release_authority_billing_conn($cfg, $billing, $kind);
    if ($cerr !== null) return [null, $cerr];
    return [$conn, null];
}
"""
new_cli_conn = """// Audit91: dialek callback release dari nama fungsi tree.
// qris_* hanya untuk billing dialek qris, paylist_* hanya
// dialek paylist; closure/tidak dikenal = null (tanpa klaim
// dialek, jalur CLI selalu nama fungsi tree eksplisit).
function paylist_release_authority_callback_dialect($releaseFn) {
    if (!is_string($releaseFn)) return null;
    if (strpos($releaseFn, 'qris_') === 0) return 'qris';
    if (strpos($releaseFn, 'paylist_') === 0) return 'paylist';
    return null;
}
// Audit90/91: koneksi CLI operator/backup dari config
// otoritas — CLI tidak membaca db_config primer web, sehingga
// backup uid berbeda tidak perlu akses kredensial web dan
// web uid tidak bisa membuka koneksi ini (config tak terbaca
// web). Audit91: uid wajib operator/backup terdaftar (union,
// bukan hanya peran aktif — aktor peran non-aktif ditolak
// otoritas aktor, bukan di gerbang koneksi), bukan uid web.
// [mysqli|null, errorNote|null]
function paylist_release_authority_cli_conn($billing, $kind) {
    if (php_sapi_name() !== 'cli') {
        return [null, 'koneksi CLI otoritas hanya CLI host eksekutor — BLOCK_CLI_ONLY (audit90)'];
    }
    [$cfg, $err] = paylist_release_authority_config(['allow_disabled' => true]);
    if ($cfg === null) return [null, $err];
    $uid91 = paylist_release_authority_euid();
    if ($uid91 === (int)($cfg['_web_uid'] ?? -1)) {
        return [null, 'uid CLI adalah uid web terpin — koneksi otoritas ditolak (audit90)'];
    }
    $union91 = array_merge(
        $cfg['cli_actor_uids'][$cfg['actors']['operator']] ?? [],
        $cfg['cli_actor_uids'][$cfg['actors']['backup']] ?? []);
    if ($uid91 <= 0 || !in_array($uid91, $union91, true)) {
        return [null, 'uid CLI bukan operator/backup terdaftar — koneksi otoritas ditolak (audit91)'];
    }
    if (!isset($cfg['billings'][$billing])) {
        return [null, 'billing CLI tidak terdaftar config — BLOCK (audit90)'];
    }
    [$conn, $schema, $cerr] = paylist_release_authority_billing_conn($cfg, $billing, $kind);
    if ($cerr !== null) return [null, $cerr];
    return [$conn, null];
}
// Audit91: koneksi ENTRY otoritas CLI release/handoff/closure.
// Selalu billing eksekutor terpin config (executor_billing),
// kind RO scoped (SELECT-only skema eksekutor, TLS, pin
// schema/server_id/hostname, CURRENT_USER, sesi read-only):
// otoritas hanya membaca identitas pin dari entry, writer
// tujuan/origin scoped dibuka sendiri per destination/origin
// di bawah lock. Bukan writer billing tree (regresi audit90
// bayarQR=v2new -> BLOCK_NON_EXECUTOR), bukan db_config web,
// tidak bergantung peran aktif. Pin eksekutor tidak
// dilemahkan: entry billing lain tetap BLOCK_NON_EXECUTOR di
// run/closure, entry host/pin salah BLOCK di sini.
// [mysqli|null, executorBilling|null, errorNote|null, decision|null]
function paylist_release_authority_cli_executor_conn() {
    if (php_sapi_name() !== 'cli') {
        return [null, null, 'entry CLI otoritas hanya CLI host eksekutor — BLOCK_CLI_ONLY (audit91)', 'BLOCK_CLI_ONLY'];
    }
    [$cfg, $err] = paylist_release_authority_config(['allow_disabled' => true]);
    if ($cfg === null) return [null, null, $err, 'BLOCK_DISABLED'];
    $uid91 = paylist_release_authority_euid();
    if ($uid91 === (int)($cfg['_web_uid'] ?? -1)) {
        return [null, null, 'uid CLI adalah uid web terpin — entry otoritas ditolak (audit91)', 'BLOCK_ACTOR'];
    }
    $union91 = array_merge(
        $cfg['cli_actor_uids'][$cfg['actors']['operator']] ?? [],
        $cfg['cli_actor_uids'][$cfg['actors']['backup']] ?? []);
    if ($uid91 <= 0 || !in_array($uid91, $union91, true)) {
        return [null, null, 'uid CLI bukan operator/backup terdaftar — entry otoritas ditolak (audit91)', 'BLOCK_ACTOR'];
    }
    $executor91 = (string)$cfg['executor_billing'];
    [$conn, $schema, $cerr] = paylist_release_authority_billing_conn($cfg, $executor91, 'ro');
    if ($cerr !== null) {
        $dec91 = strpos((string)$cerr, 'pin') !== false
            ? 'BLOCK_PIN_MISMATCH' : 'BLOCK_UNVERIFIABLE';
        return [null, $executor91, $cerr, $dec91];
    }
    return [$conn, $executor91, null, null];
}
"""
auth = rep(auth, old_cli_conn, new_cli_conn, 1, "auth cli_conn+executor")

old_dest = """        if (!isset($cfg['billings'][$destination])) {
            return paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE',
                'destination_billing tidak terdaftar config — BLOCK (audit87)');
        }
        if (empty($cfg['destination_release_enabled'][$destination])) {"""
new_dest = """        if (!isset($cfg['billings'][$destination])) {
            return paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE',
                'destination_billing tidak terdaftar config — BLOCK (audit87)');
        }
        // Audit91: callback wajib dialek billing tujuan persis.
        // Tree bayarQR (qris_*) tidak boleh menjalankan tabel
        // qris atas writer warganet dan sebaliknya; mismatch
        // ditolak sebelum divergensi/writer/prepare/reservasi,
        // nol kredit, journal tidak bergerak. Gunakan CLI tree
        // dialek tujuan di host eksekutor yang sama.
        $cbDialect91 = trim((string)($ctx['callback_dialect'] ?? ''));
        if ($cbDialect91 !== ''
            && $cbDialect91 !== paylist_release_authority_dialect($cfg, $destination)) {
            $out = paylist_release_authority_fail($ctx, 'BLOCK_DIALECT_MISMATCH',
                "callback dialek '$cbDialect91' tidak persis dialek billing tujuan '$destination' — gunakan CLI tree dialek tujuan di host eksekutor, nol kredit (audit91)");
            $out['destination_billing'] = $destination;
            $out['authority_lock_wait_ms'] = $waitMs;
            return $out;
        }
        if (empty($cfg['destination_release_enabled'][$destination])) {"""
auth = rep(auth, old_dest, new_dest, 1, "auth dialect gate")

auth = rep(auth, """        'action' => 'handoff-reconcile', 'prepare' => $prepare,
        'result_base' => $out,""",
    """        'action' => 'handoff-reconcile', 'prepare' => $prepare,
        'callback_dialect' => paylist_release_authority_callback_dialect($releaseFn),
        'result_base' => $out,""", 1, "auth handoff callback_dialect")

auth = rep(auth, """        'destination_billing' => trim((string)$destinationBilling),
        'action' => 'destination-direct', 'result_base' => $out,""",
    """        'destination_billing' => trim((string)$destinationBilling),
        'callback_dialect' => paylist_release_authority_callback_dialect($releaseFn),
        'action' => 'destination-direct', 'result_base' => $out,""", 1, "auth direct callback_dialect")


# Anchor diganti atomik tiap append: owner = aktor yang
# menulis (operator/backup uid berbeda). Baca anchor wajib
# menerima owner operator ATAU backup terdaftar (grup
# authority 0660 tanpa other), bukan hanya trusted_owner —
# tanpa ini takeover backup membuat anchor "korup" bagi
# operator berikutnya (temuan run3 audit91 CLI).
auth = rep(auth, """function paylist_release_journal_anchor_read(array $cfg) {""",
    """function paylist_release_journal_anchor_file_ok(array $cfg, $path) {
    if (is_link($path) || !is_file($path)) return false;
    $st = @stat($path);
    if ($st === false || (($st['mode'] & 0007)) !== 0) return false;
    if ((int)$st['gid'] !== (int)$cfg['trusted_group_gid']
        || ((($st['mode'] & 0070)) & ~0060) !== 0) return false;
    $owners91 = array_merge(
        [(int)$cfg['trusted_owner_uid']],
        $cfg['cli_actor_uids'][$cfg['actors']['operator']] ?? [],
        $cfg['cli_actor_uids'][$cfg['actors']['backup']] ?? []);
    return in_array((int)$st['uid'], $owners91, true);
}
function paylist_release_journal_anchor_read(array $cfg) {""", 1, "auth anchor owner helper")
auth = rep(auth,
    "|| !paylist_release_authority_file_ok($path, $cfg['trusted_owner_uid'], true, $cfg['trusted_group_gid'], true)) {\n        return [null, 'anchor head journal ownership/mode/symlink/parent tidak aman",
    "|| !paylist_release_journal_anchor_file_ok($cfg, $path)) {\n        return [null, 'anchor head journal ownership/mode/symlink/parent tidak aman",
    1, "auth anchor read owner operator/backup")

for tree in ("bayarQR", "paylist"):
    save(OUT / tree / "release_authority.php", auth)

# ---------- containment_b.php (destination eksplisit) ----------
for tree, billing, dialect in (("bayarQR", "v2new", "qris"),
                               ("paylist", "warganet", "paylist")):
    s = load(OUT / tree / "containment_b.php")
    if f"'destination_billing' => '{billing}'" in s:
        save(OUT / tree / "containment_b.php", s)
        continue
    s = rep(s, """            'target' => $targetIdPelanggan,
            'action' => 'containment', 'result_base' => $out,""",
        f"""            'target' => $targetIdPelanggan,
            // Audit91: destination eksplisit billing tree ini +
            // dialek callback; entry otoritas adalah eksekutor
            // terpin, writer tujuan scoped dibuka otoritas.
            'destination_billing' => '{billing}',
            'callback_dialect' => '{dialect}',
            'action' => 'containment', 'result_base' => $out,""",
        1, f"containment_b {tree}")
    save(OUT / tree / "containment_b.php", s)

# ---------- containment_release.php kedua tree ----------
for tree, billing, dialect, callback, payopt in (
        ("bayarQR", "v2new", "qris", "qris_containment_b_release", "proforma"),
        ("paylist", "warganet", "paylist", "paylist_containment_b_release", "payment")):
    s = load(OUT / tree / "containment_release.php")
    s = rep(s, f"""// Audit90: billing tree ini untuk koneksi CLI otoritas
// (RO antrean / writer release), bukan db_config web.
$treeBilling90 = '{billing}';""",
        f"""// Audit91: billing tree ini hanya untuk --list RO antrean
// tree + destination/origin default + dialek callback.
// Entry release/handoff/closure = koneksi RO eksekutor
// terpin config otoritas (bukan writer tree hardcoded
// audit90 yang memicu BLOCK_NON_EXECUTOR di bayarQR, bukan
// db_config primer web); writer tujuan scoped dibuka
// otoritas per destination.
$treeBilling91 = '{billing}';
$treeDialect91 = '{dialect}';
$treeCallback91 = '{callback}';""", 1, f"release tree vars {tree}")
    s = rep(s, "paylist_release_authority_cli_conn($treeBilling90, 'ro')",
        "paylist_release_authority_cli_conn($treeBilling91, 'ro')", 1,
        f"release list RO {tree}")
    old_entry = """if (!$journalMode90) {
    [$db, $connErr90] = paylist_release_authority_cli_conn($treeBilling90, 'writer');
    if (!($db instanceof mysqli)) {
        echo json_encode(['ok' => false, 'applied' => false,
            'authority_decision' => 'BLOCK_DISABLED', 'note' => $connErr90],
            JSON_UNESCAPED_SLASHES) . "\\n";
        exit(1);
    }
}"""
    new_entry = """if (!$journalMode90) {
    // Audit91: entry eksekutor terpin RO (executor_billing
    // config), apa pun tree CLI ini; destination/origin +
    // writer scoped ditentukan otoritas di bawah lock.
    [$db, $executor91, $connErr91, $connDec91] =
        paylist_release_authority_cli_executor_conn();
    if (!($db instanceof mysqli)) {
        echo json_encode(['ok' => false, 'applied' => false,
            'authority_decision' => $connDec91 ?? 'BLOCK_DISABLED',
            'note' => $connErr91],
            JSON_UNESCAPED_SLASHES) . "\\n";
        exit(1);
    }
}"""
    s = rep(s, old_entry, new_entry, 1, f"release entry {tree}")

    # handoff: destination default tree (bukan default eksekutor)
    s = rep(s, f"        '{callback}',\n        (string)($opts['destination-billing'] ?? ''),",
        f"        $treeCallback91,\n        (string)($opts['destination-billing'] ?? $treeBilling91),",
        1, f"release handoff destination default {tree}")
    save(OUT / tree / "containment_release.php", s)

print("build audit91 OK:", sorted(
    str(p.relative_to(OUT)) for p in OUT.rglob("*.php")))
