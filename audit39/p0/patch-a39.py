#!/usr/bin/env python3
# Patch Audit39 P0 (audit ChatGPT 7648648274) — staging saja.
import pathlib, shutil, hashlib
ROOT = pathlib.Path(__file__).parent

def read(p): return pathlib.Path(p).read_text()
def write(p, s):
    p = pathlib.Path(p); p.parent.mkdir(parents=True, exist_ok=True); p.write_text(s)
    print(p.relative_to(ROOT), hashlib.sha256(s.encode()).hexdigest())
def rep(s, old, new, label):
    assert old in s, f"NOT FOUND: {label}"
    assert s.count(old) == 1, f"NOT UNIQUE ({s.count(old)}): {label}"
    return s.replace(old, new)

# ---------- deV2 finance/in.php ----------
s = read(ROOT/'live-dev2/finance_in.php')
s = rep(s, """require_once(__DIR__ . "/../bayarQR/qris_match.php"); // Audit38: klaim manual-ledger
""",
"""require_once(__DIR__ . "/../bayarQR/qris_match.php"); // Audit38: klaim manual-ledger
require_once(__DIR__ . "/../csrf.php"); // Audit39 P0: CSRF wajib
""", 'csrf require')
s = rep(s, """header('Content-Type: application/json');

if (!isset($_SESSION['username'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}
""",
"""header('Content-Type: application/json');

// Audit39 P0 (audit 7648648274): mutasi uang manual HANYA POST +
// sesi + CSRF + izin finance eksplisit + scope router/tenant.
// Sesi username dan cek akses pelanggan saja BUKAN izin finance.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['success' => false, 'message' => 'Method not allowed: pembayaran manual hanya via POST.']);
    exit;
}
if (!isset($_SESSION['username'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}
if (!csrf_token_valid()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'csrf_invalid']);
    exit;
}
// Izin finance eksplisit dari DB (bukan dari sesi): kosakata role
// yang sama dengan menu Finance (super administrator/administrator/
// finance). Operator dan role lain ditolak fail-closed.
$finUser = rs_getUser($conn, (string)$_SESSION['username']);
if (!$finUser || !in_array($finUser['role'] ?? null, ['super administrator', 'administrator', 'finance'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'forbidden_finance_role']);
    exit;
}
""", 'post csrf role')
s = rep(s, """// Ambil data via POST (lebih aman) atau GET
$idPelanggan       = $_POST['id'] ?? $_GET['id'] ?? null;
$namaPelanggan     = $_POST['nama'] ?? $_GET['nama'] ?? null;
$layanan           = $_POST['layanan'] ?? $_GET['layanan'] ?? null;
$tagihanInput      = $_POST['tagihan'] ?? $_GET['tagihan'] ?? null;
$tagihan           = $tagihanInput ? str_replace(['Rp', ' ', '.'], '', $tagihanInput) : null;
$tanggalPembayaran = $_POST['tanggal_pembayaran'] ?? $_GET['tanggal_pembayaran'] ?? date('Y-m-d');
$metode            = "Manual";
$user              = $_SESSION['username'];

if (!$idPelanggan || !$namaPelanggan || !$layanan || !$tagihan) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Data tidak lengkap.']);
    exit;
}

// Pembatasan router (12 Nov 2026): pembayaran hanya boleh dicatat untuk
// pelanggan di router yang diizinkan bagi user ini.
rs_requireCustomerAccess($conn, $_SESSION['username'], (int)$idPelanggan, true);
""",
"""// Audit39 P0: klien HANYA menunjuk pelanggan. Nama, layanan,
// nominal, dan tanggal pembayaran DITURUNKAN SERVER dari baris
// proforma/pelanggan terkunci + tanggal server — nilai kiriman
// klien (termasuk backdate) diabaikan, sehingga nominal ledger
// tidak bisa dimanipulasi dan jendela ledger 7 hari tidak bisa
// dilewati dengan tanggal mundur.
$idPelangganRaw = $_POST['id'] ?? null;
if ((!is_string($idPelangganRaw) && !is_int($idPelangganRaw))
    || !preg_match('/^\\d+$/', (string)$idPelangganRaw)
    || (int)$idPelangganRaw <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Data tidak lengkap.']);
    exit;
}
$idPelanggan       = (int)$idPelangganRaw;
$tanggalPembayaran = date('Y-m-d');
$metode            = "Manual";
$user              = $_SESSION['username'];

// Pembatasan router/tenant (12 Nov 2026): pembayaran hanya boleh
// dicatat untuk pelanggan di router yang diizinkan bagi user ini;
// lintas router = 404 (tidak bisa dibedakan dari id tidak ada).
$routerScope = rs_requireCustomerAccess($conn, $_SESSION['username'], $idPelanggan, true);
""", 'server-derived input')
s = rep(s, """    SELECT id, idtrx, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik
""",
"""    SELECT id, idtrx, router, nama_pelanggan, layanan, tagihan, addon, biaya_instalasi, pajak, diskon, total_tagihan, kode_unik
""", 'proforma select')
s = rep(s, """$proformaIdMan   = (int)$dataProforma['id'];
$idtrxProforma   = $dataProforma['idtrx'];
$tagihanProforma = $dataProforma['tagihan'];
$biaya_instalasi = $dataProforma['biaya_instalasi'];
$diskon          = $dataProforma['diskon'];
""",
"""// Scope tenant baris proforma: router proforma (bila terisi) wajib
// sama dengan router pelanggan yang sudah lolos cek akses.
if (!empty($dataProforma['router']) && (string)$dataProforma['router'] !== (string)$routerScope) {
    $conn->rollback();
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Pelanggan tidak ditemukan']);
    exit;
}
$proformaIdMan   = (int)$dataProforma['id'];
$idtrxProforma   = $dataProforma['idtrx'];
$tagihanProforma = $dataProforma['tagihan'];
$biaya_instalasi = $dataProforma['biaya_instalasi'];
$diskon          = $dataProforma['diskon'];
// Nominal ledger turunan server: dasar proforma (total_tagihan /
// komponen), bukan tagihan kiriman klien.
$namaPelanggan   = (string)($dataProforma['nama_pelanggan'] ?? '');
$layanan         = (string)($dataProforma['layanan'] ?? '');
$tagihanInput    = (string)(int)ceil(qris_base_from_proforma_row($dataProforma));
""", 'tenant + derived amount')
write(ROOT/'patched-dev2/finance/in.php', s)

# ---------- stub 410 writer lama ----------
def stub(jalur, kanonis):
    return f"""<?php
// Audit39 P0 (audit ChatGPT 7648648274): jalur penulis manual lama
// {jalur} DINONAKTIFKAN eksplisit untuk MVP. Jalur lama menerima
// GET, nominal dari klien, tanpa CSRF/izin finance/scope tenant,
// tanpa transaksi ledger/klaim spent, dan mengirim efek luar
// langsung — bypass settlement manual tanpa log. Tidak ada tulis
// apa pun di berkas ini. {kanonis}
http_response_code(410);
header('Content-Type: application/json');
echo json_encode(['success' => false, 'message' => 'Jalur pembayaran manual lama dinonaktifkan untuk MVP (Audit39 P0).']);
"""
write(ROOT/'patched-dev2/cust/in.php', stub('cust/in.php',
    'Jalur kanonis deV2: POST /finance/in.php (CSRF + izin finance + scope router + klaim manual-ledger).'))
write(ROOT/'patched-dev2/finance/status.php', stub('finance/status.php',
    'Jalur kanonis deV2: POST /finance/in.php; baris tertahan dilepas operator berbukti via rematch.'))
write(ROOT/'patched-wg/cust/in.php', stub('cust/in.php',
    'Baris tertahan warganet dilepas operator berbukti via paylist_rematch.php (manual-release).'))
write(ROOT/'patched-wg/finance/in.php', stub('finance/in.php warganet',
    'Belum ada jalur manual tunai transaksional+ klaim di warganet; baris tertahan dilepas operator berbukti via paylist_rematch.php (manual-release). Pencatatan manual tunai warganet menunggu keputusan owner (bangun jalur kanonis atau tetap nonaktif).'))

# ---------- deV2 UI: index.php + ajax/index2.php CSRF ----------
for rel, csrfpath in [('index.php', "require_once('csrf.php');"),
                      ('ajax/index2.php', "require_once('../csrf.php');")]:
    s = read(ROOT/'live-dev2/ui'/rel)
    if rel == 'index.php':
        s = rep(s, "require_once('db_config.php');\n",
                "require_once('db_config.php');\n" + csrfpath + " // Audit39 P0\n", rel+' csrf require')
    else:
        s = rep(s, "require_once('../functions/router_scope.php');\n",
                "require_once('../functions/router_scope.php');\n" + csrfpath + " // Audit39 P0\n", rel+' csrf require')
    # sisipkan token ke data AJAX finance/in.php
    s = rep(s, """                tanggal_pembayaran: getJakartaDate()
            },""" if rel=='index.php' else """                    tanggal_pembayaran: tglSekarang
                },""",
            ("""                tanggal_pembayaran: getJakartaDate(),
                csrf_token: <?= json_encode(csrf_token()) ?>
            },""" if rel=='index.php' else """                    tanggal_pembayaran: tglSekarang,
                    csrf_token: <?= json_encode(csrf_token()) ?>
                },"""), rel+' csrf data')
    write(ROOT/'patched-dev2'/rel, s)

# ---------- deV2 history_proforma: GET link -> POST form ----------
s = read(ROOT/'live-dev2/ui/finance/history_proforma.php')
s = rep(s, "require_once('../functions/router_scope.php');\n",
        "require_once('../functions/router_scope.php');\nrequire_once('../csrf.php'); // Audit39 P0\n", 'hist csrf require')
old_hist = """                    if ($show_bayar_link && $user_role == 'super administrator') {
                        echo "<a href='in.php?id=" . $customer_data['id_pelanggan'] . "&password=" . $customer_data['password'] . "&nama=" . $customer_data['nama_pelanggan'] . "&layanan=" . $payment_data['layanan'] . "&tagihan=" . $total_tagihan . "&tanggal_pembayaran=" . date('Y-m-d') . "' 
                              class='no-underline text-green-500' 
                              target='_blank' 
                              title='Klik saat pelanggan sudah bayar!'
                              onclick=\\"";"""
# bangun persis dari berkas (hindari beda spasi): potong blok if..Bayar</a>
start = s.index("                    if ($show_bayar_link && $user_role == 'super administrator') {")
end_marker = 'echo "\\"><i class=\'fas fa-solid fa-money-bill-wave\'></i> Bayar</a>";'
end = s.index(end_marker, start) + len(end_marker)
new_hist = """                    if ($show_bayar_link && $user_role == 'super administrator') {
                        // Audit39 P0: POST + CSRF, hanya id pelanggan;
                        // nominal/nama/layanan/tanggal diturunkan server
                        // di finance/in.php. Password TIDAK lagi di URL.
                        echo "<form method='POST' action='in.php' target='_blank' style='display:inline'>"
                            . csrf_field()
                            . "<input type='hidden' name='id' value='" . (int)$customer_data['id_pelanggan'] . "'>"
                            . "<button type='submit' class='no-underline text-green-500' title='Klik saat pelanggan sudah bayar!'><i class='fas fa-solid fa-money-bill-wave'></i> Bayar</button></form>";
                    }"""
# blok lama sudah memuat penutup if sesudah end_marker; buang sampai baris "                    }"
tail = s[end:]
assert tail.startswith("\n                    }"), repr(tail[:40])
s = s[:start] + new_hist + tail[len("\n                    }"):]
write(ROOT/'patched-dev2/finance/history_proforma.php', s)

# ---------- wg history_proforma: Bayar dinonaktifkan ----------
s = read(ROOT/'live-wg/ui/finance/history_proforma.php')
start = s.index("                    if ($show_bayar_link && $user_role == 'super administrator') {")
end_marker = 'echo "\\"><i class=\'fas fa-solid fa-money-bill-wave\'></i> Bayar</a>";'
end = s.index(end_marker, start) + len(end_marker)
new_wg_hist = """                    if ($show_bayar_link && $user_role == 'super administrator') {
                        // Audit39 P0: finance/in.php warganet dinonaktifkan
                        // untuk MVP (GET + nominal klien, tanpa klaim).
                        echo "<span class='text-gray-400' title='Pembayaran manual dinonaktifkan untuk MVP (Audit39 P0)'>Bayar manual nonaktif</span>";
                    }"""
tail = s[end:]
assert tail.startswith("\n                    }"), repr(tail[:40])
s = s[:start] + new_wg_hist + tail[len("\n                    }"):]
write(ROOT/'patched-wg/finance/history_proforma.php', s)

# ---------- wg paylist_match: deadlock marker di claim ----------
s = read(ROOT/'live-wg/paylist_paylist_match.php')
s = rep(s, """    } catch (Throwable $e) {
        return [false, 'klaim spent gagal: tabel klaim tidak tersedia (' . get_class($e) . ') — pelunasan ditahan, periksa manual'];
    }""",
"""    } catch (Throwable $e) {
        // Audit39 P0: deadlock 1213 / lock-wait 1205 saat baris kunci
        // nominal pertama kali lahir bersamaan BUKAN tabel hilang.
        // Tandai eksplisit agar apply mengulang transaksi utuh
        // (terbatas, idempoten) dan, bila tetap gagal, menahan baris
        // secara durable+terlihat — bukan pembayaran hilang.
        $errnoDl = (int)$e->getCode();
        if ($errnoDl === 1213 || $errnoDl === 1205) {
            return [false, 'klaim spent deadlock-' . $errnoDl . ': kunci nominal bertabrakan — pelunasan ditahan untuk retry terbatas'];
        }
        return [false, 'klaim spent gagal: tabel klaim tidak tersedia (' . get_class($e) . ') — pelunasan ditahan, periksa manual'];
    }""", 'wg claim deadlock marker')
write(ROOT/'patched-wg/paylist/paylist_match.php', s)

# ---------- wg paylist_apply: retry terbatas + hold durable ----------
s = read(ROOT/'live-wg/paylist_paylist_apply.php')
s = rep(s, "function paylist_apply_payment(mysqli $db, $logId) {",
"""// Audit39 P0 (audit 7648648274): deadlock 1213/lock-wait 1205
// (terbukti Audit38 saat baris kunci nominal pertama lahir
// bersamaan) tidak boleh menjadi pembayaran hilang. Apply diulang
// sebagai TRANSAKSI UTUH maks 3 percobaan dengan jeda+jitter;
// idempoten karena percobaan gagal rollback penuh dan penjaga
// klaim spent/payment/applied_at yang sama menilai ulang. Bila
// tetap gagal: baris ditahan durable+terlihat (match_status
// 'logged' + apply_note tertahan, masuk antrean Perlu Tindakan,
// tombol Re-match memulihkan) — tidak ada settlement/outbox.
function paylist_apply_payment(mysqli $db, $logId) {
    $percobaan = 0;
    while (true) {
        $percobaan++;
        $hasil = paylist_apply_payment_once($db, $logId);
        $note = (string)($hasil['note'] ?? '');
        $deadlock = !empty($hasil['applied']) === false
            && (strpos($note, 'deadlock-1213') !== false
                || strpos($note, 'deadlock-1205') !== false
                || stripos($note, 'Deadlock found') !== false
                || stripos($note, 'Lock wait timeout') !== false);
        if (!$deadlock) {
            $hasil['attempts'] = $percobaan;
            return $hasil;
        }
        if ($percobaan >= 3) {
            try {
                $noteHold = mb_substr('tertahan deadlock: ' . $percobaan
                    . ' percobaan apply gagal (1213/1205), pembayaran TIDAK hilang — '
                    . 'tekan Re-match untuk memulihkan; ' . $note, 0, 255);
                $updHold = $db->prepare("UPDATE paylist_log SET match_status = 'logged', apply_note = ? WHERE id = ? AND applied_at IS NULL");
                $lidHold = (int)$logId;
                $updHold->bind_param('si', $noteHold, $lidHold);
                $updHold->execute();
                $updHold->close();
                $hasil['note'] = $noteHold;
            } catch (Throwable $ignored) { /* catatan best-effort; note asal tetap dikembalikan */ }
            $hasil['attempts'] = $percobaan;
            $hasil['held'] = true;
            return $hasil;
        }
        usleep((int)(50000 * $percobaan + random_int(0, 50000)));
    }
}
function paylist_apply_payment_once(mysqli $db, $logId) {""", 'wg apply retry wrapper')
write(ROOT/'patched-wg/paylist/paylist_apply.php', s)

# ---------- wg payment/index: label hold terlihat ----------
s = read(ROOT/'live-wg/ui/payment/index.php')
# antrean sudah memuat logged; hold deadlock menjadi logged. Tambah
# penanda teks agar operator membedakan hold deadlock dari logged biasa.
s = rep(s, """<td class="py-1 pr-3"><?= $spent ? '<b style="color:#b45309">SPENT</b>' : ($r['match_status'] === 'ambiguous' ? '<b style="color:#b91c1c">AMBIGU</b>' : '<span class="text-gray-500">LOGGED</span>') ?></td>""",
"""<td class="py-1 pr-3"><?= $spent ? '<b style="color:#b45309">SPENT</b>' : ($r['match_status'] === 'ambiguous' ? '<b style="color:#b91c1c">AMBIGU</b>' : (strpos((string)($r['apply_note'] ?? ''), 'tertahan deadlock') === 0 ? '<b style="color:#b45309">TERTAHAN-DEADLOCK</b>' : '<span class="text-gray-500">LOGGED</span>')) ?></td>""", 'wg payment hold label')
write(ROOT/'patched-wg/payment/index.php', s)
print("PATCH-SELESAI")
