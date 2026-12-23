#!/usr/bin/env python3
import pathlib, sys
W = pathlib.Path.home()/"workspace/pl28d-work/mvp-p1/audit58-work/patched"
def rep(path, old, new, n=1):
    s = path.read_text(); c = s.count(old)
    if c != n:
        print(f"FAIL {path} count={c} expect={n} :: {old[:110]!r}"); sys.exit(1)
    path.write_text(s.replace(old, new)); print(f"OK {path.name} :: {old[:60]!r}")

BIND_DEV2 = """
    // Audit58: binding alokasi checkout immutable SEBELUM token
    // Snap dibuat. Nilai target/nominal/akun dari server (proforma
    // + konfigurasi merchant), bukan POST; POST hanya membawa
    // referensi order yang wajib berawalan idtrx server ini.
    // Binding gagal/konflik = token tidak dibuat (fail-closed),
    // karena callback tanpa binding checkout akan dikarantina.
    if ((string)$idtrx_post !== (string)$idtrx
        || (string)$id_pelanggan_post !== (string)$data_pelanggan['id_pelanggan']
        || (int)$tagihan_post !== (int)ceil($total_tagihan_keseluruhan)
        || !preg_match('/^' . preg_quote($idtrx_clean, '/') . '-MidRef\\d+$/', (string)$midtransReff_post)) {
        http_response_code(400);
        echo json_encode(['error' => 'Data checkout tidak cocok tagihan']);
        exit;
    }
    require_once __DIR__ . '/bayarQR/callback_alloc.php';
    try {
        [$bindSt, $bindWhy] = \\qris_cb_checkout_bind($conn, 'midtrans', (string)$midtransReff_post,
            (int)$proformaData['id'], (string)$data_pelanggan['id_pelanggan'],
            (int)ceil($total_tagihan_keseluruhan), (int)ceil($total_tagihan_keseluruhan),
            'IDR', (string)($keyData['idMerchant'] ?? ''));
    } catch (\\Throwable $e) { $bindSt = 'conflict'; $bindWhy = 'binding checkout gagal dicatat'; }
    if ($bindSt !== 'bound') {
        http_response_code(409);
        echo json_encode(['error' => 'Checkout ditahan: ' . (string)$bindWhy]);
        exit;
    }
"""
for rel, prefix in [("dev2/bayar.php", ""), ("dev2/member/payment.php", "../")]:
    p = W/rel
    rep(p, 'SELECT clientKey, serverKey FROM midtrans LIMIT 1',
           'SELECT clientKey, serverKey, idMerchant FROM midtrans LIMIT 1')
    bind = BIND_DEV2.replace("__DIR__ . '/bayarQR/", f"__DIR__ . '/{prefix}bayarQR/")
    rep(p, """    Config::$serverKey = $keyData['serverKey'];""",
           bind + """    Config::$serverKey = $keyData['serverKey'];""")

# wg checkout.php (namespace Midtrans)
p = W/"wg/payment/checkout.php"
rep(p, '$sql = "SELECT clientKey, serverKey FROM midtrans LIMIT 1";',
       '$sql = "SELECT clientKey, serverKey, idMerchant FROM midtrans LIMIT 1";')
rep(p, """    $clientKey = $row['clientKey'];
    $serverKey = $row['serverKey'];""",
"""    $clientKey = $row['clientKey'];
    $serverKey = $row['serverKey'];
    $midtransMerchantId = $row['idMerchant'] ?? null;""")
rep(p, """// Tutup koneksi
$conn->close();""",
"""// Audit58: binding alokasi checkout immutable sebelum token Snap
// dibuat (order_id = idtrx, nominal persis = tagihan server,
// akun = idMerchant terkonfigurasi). Idempoten untuk render
// ulang checkout yang sama; konflik = checkout ditahan
// fail-closed karena callback tanpa binding akan dikarantina.
try {
    require_once __DIR__ . '/../paylist/callback_alloc.php';
    [$bindSt, $bindWhy] = \\paylist_cb_checkout_bind($conn, 'midtrans', (string)$idtrx,
        (int)$trx['id'], (string)$trx['id_pelanggan'], (int)$amount, (int)$amount,
        'IDR', (string)($midtransMerchantId ?? ''));
} catch (\\Throwable $e) { $bindSt = 'conflict'; $bindWhy = 'binding checkout gagal dicatat'; }
if ($bindSt !== 'bound' && $bindSt !== 'duplicate') {
    die("Checkout ditahan: " . htmlspecialchars((string)$bindWhy, ENT_QUOTES, 'UTF-8'));
}

// Tutup koneksi
$conn->close();""")
print("CHECKOUT OK")
