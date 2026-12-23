<?php
// Pembatasan akses berbasis router (DEV deV2 — 12 Nov 2026).
//
// Model data:
// - users.router berisi daftar nama router dipisah koma, atau 'All'.
//   'All' mengembang ke semua nama router di tabel router.
//   Kosong/NULL/tidak ada user = tidak ada akses (fail-closed).
// - Role 'super administrator' TIDAK otomatis bebas: kebebasannya berasal
//   dari users.router='All' yang disetel eksplisit di DB. Aksi super admin
//   atas pelanggan/router/role dicatat ke audit_log (rs_audit).
// - ID pelanggan per router: blok 4 digit dari router.id_prefix
//   (mis. 1100 -> 11000001..11009999). rs_nextCustomerId() WAJIB dipanggil
//   di dalam transaksi (SELECT ... FOR UPDATE) dan melempar Exception bila
//   router tidak punya blok atau bloknya penuh (tidak pernah tumpah ke
//   blok router lain).
//
// Semua fungsi memakai koneksi mysqli $conn dari db_config.php.

function rs_getUser(mysqli $conn, string $username): ?array
{
    $stmt = $conn->prepare("SELECT id, role, router FROM users WHERE username = ?");
    if (!$stmt) {
        throw new Exception("rs_getUser prepare gagal: " . $conn->error);
    }
    $stmt->bind_param("s", $username);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function rs_allRouterNames(mysqli $conn): array
{
    $names = [];
    $res = $conn->query("SELECT router FROM router ORDER BY router");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $names[] = $row['router'];
        }
    }
    return $names;
}

// Daftar nama router yang boleh diakses user ini.
function rs_allowedRouters(mysqli $conn, string $username): array
{
    $user = rs_getUser($conn, $username);
    if (!$user || empty($user['router'])) {
        return [];
    }
    $list = array_map('trim', explode(',', (string)$user['router']));
    $list = array_values(array_filter($list, fn($v) => $v !== ''));
    if (in_array('All', $list, true)) {
        return rs_allRouterNames($conn);
    }
    return $list;
}

function rs_isSuperAdmin(mysqli $conn, string $username): bool
{
    $user = rs_getUser($conn, $username);
    return $user !== null && $user['role'] === 'super administrator';
}

function rs_canAccessRouter(mysqli $conn, string $username, ?string $routerName): bool
{
    if ($routerName === null || $routerName === '') {
        return false;
    }
    return in_array($routerName, rs_allowedRouters($conn, $username), true);
}

// Router milik satu pelanggan (null bila pelanggan tidak ada).
function rs_customerRouter(mysqli $conn, int $idPelanggan): ?string
{
    $stmt = $conn->prepare("SELECT router FROM pelanggan WHERE id_pelanggan = ?");
    if (!$stmt) {
        throw new Exception("rs_customerRouter prepare gagal: " . $conn->error);
    }
    $stmt->bind_param("i", $idPelanggan);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? $row['router'] : null;
}

// Keluar dengan 404. Dipakai untuk akses lintas router (dan untuk id yang
// tidak ada) agar keduanya tidak bisa dibedakan dari luar.
function rs_deny404(string $username, string $what, bool $json): void
{
    error_log("[router_scope] akses ditolak: user='$username' $what");
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code(404);
    if ($json) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Pelanggan tidak ditemukan']);
    } else {
        echo "404 Not Found";
    }
    exit;
}

// Pastikan user boleh menyentuh pelanggan ini; kembalikan nama routernya.
function rs_requireCustomerAccess(mysqli $conn, string $username, int $idPelanggan, bool $json = false): string
{
    $router = rs_customerRouter($conn, $idPelanggan);
    if ($router === null || !rs_canAccessRouter($conn, $username, $router)) {
        rs_deny404($username, "pelanggan id=$idPelanggan", $json);
    }
    return $router;
}

// Pastikan user boleh menyentuh router ini (untuk tambah pelanggan,
// connect router, dsb).
function rs_requireRouterAccess(mysqli $conn, string $username, ?string $routerName, bool $json = false): void
{
    if (!rs_canAccessRouter($conn, $username, $routerName)) {
        rs_deny404($username, "router='" . ($routerName ?? '') . "'", $json);
    }
}

// Fragmen WHERE untuk daftar (dipakai dengan prepared statement).
// Mengembalikan '1=0' bila user tidak punya router (fail-closed) dan
// menambahkan nilai IN (...) ke $params.
function rs_scopeWhere(array $allowed, string $field, array &$params): string
{
    if (empty($allowed)) {
        return '1=0';
    }
    $params = array_merge($params, $allowed);
    return $field . ' IN (' . implode(',', array_fill(0, count($allowed), '?')) . ')';
}

// ID pelanggan berikutnya untuk satu router, dari blok id_prefix-nya.
// WAJIB dipanggil di dalam transaksi (SELECT ... FOR UPDATE).
function rs_nextCustomerId(mysqli $conn, string $routerName): int
{
    $stmt = $conn->prepare("SELECT id_prefix FROM router WHERE router = ? LIMIT 1");
    if (!$stmt) {
        throw new Exception("rs_nextCustomerId prepare gagal: " . $conn->error);
    }
    $stmt->bind_param("s", $routerName);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $prefix = $row['id_prefix'] ?? null;
    if ($prefix === null || $prefix === '' || !preg_match('/^\d{4}$/', (string)$prefix)) {
        throw new Exception("Router '$routerName' tidak punya blok ID (id_prefix).");
    }

    // $start/$end adalah integer dari prefix tervalidasi -> aman di SQL.
    $start = (int)($prefix . '0001');
    $end = (int)($prefix . '9999');
    $res = $conn->query(
        "SELECT MAX(id_pelanggan) AS max_id FROM pelanggan "
        . "WHERE id_pelanggan BETWEEN $start AND $end FOR UPDATE"
    );
    if (!$res) {
        throw new Exception("rs_nextCustomerId query gagal: " . $conn->error);
    }
    $maxRow = $res->fetch_assoc();
    $max = $maxRow['max_id'];
    $next = ($max === null) ? $start : ((int)$max + 1);
    if ($next > $end) {
        throw new Exception("Blok ID router '$routerName' ($prefix) sudah penuh.");
    }
    return $next;
}

// Catat aksi ke audit_log. Sejak fase 1 log audit (13 Des 2026)
// SEMUA role tercatat — gerbang super-administrator lama dicabut —
// dan penulisan didelegasikan ke audit_event() di functions/audit.php
// (masking, deny-list, waktu Asia/Jakarta, fail-open). Tanda tangan
// dipertahankan agar 11 pemanggil lama tidak berubah.
require_once(__DIR__ . '/audit.php');
function rs_audit(mysqli $conn, string $username, string $action, ?string $router, $targetId, ?string $detail): void
{
    $entity = null;
    if (substr($action, -10) === '_pelanggan') {
        $entity = 'pelanggan';
    } elseif (substr($action, -9) === '_proforma') {
        $entity = 'proforma';
    } elseif ($action === 'ubah_role') {
        $entity = 'user';
    } elseif ($action === 'router_connect') {
        $entity = 'router';
    } elseif ($action === 'catat_pembayaran') {
        $entity = 'pemasukan';
    }
    audit_event($conn, $action, $entity, $targetId, null, [
        'username' => $username,
        'router' => $router,
        'detail' => $detail,
        'source' => 'web',
    ]);
}

// Guard per-request untuk halaman router/* + ajax/* (13 Nov 2026).
// (1) Wajib login — beberapa halaman di direktori ini tidak punya cek
// login sama sekali. (2) Bila sesi menunjuk satu router, user wajib
// diizinkan atas router itu — menutup sesi basi (hak akses user berubah
// sesudah connect) dan sesi yang dibentuk sebelum pembatasan ada.
// Halaman tanpa sesi router lolos: halaman itu menampilkan status
// 'belum connect' masing-masing. $json=true untuk endpoint JSON.
function rs_requireSessionRouter(mysqli $conn, bool $json = false): void
{
    $username = $_SESSION['username'] ?? null;
    if ($username === null || $username === '') {
        if ($json) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        } else {
            header('Location: /login.php');
        }
        exit;
    }
    $routerName = $_SESSION['router_name'] ?? null;
    if ($routerName !== null && $routerName !== '') {
        rs_requireRouterAccess($conn, $username, $routerName, $json);
    }
}

// Audit72 (review Audit71 7754730891): scope otorisasi registrasi
// server-side. Kebijakan yang terverifikasi dari kode/konfigurasi
// staging deV2: registrasi publik memang jalur yang dimaksudkan
// (regist/index.php: pengunjung publik memilih router dari dropdown,
// gerbang reCAPTCHA + persetujuan syarat, task "Wait for response"),
// tetapi TIDAK ada konfigurasi yang membatasi router mana yang boleh
// didaftari publik — pilihan POST publik atas router yang ada di
// tabel otomatis diterima. Pilihan klien bukan otorisasi tenant.
// Perbaikan: scope publik adalah allowlist server-side eksplisit
// REGISTRASI_PUBLIK_ROUTER (env proses, fallback .env via v2_env),
// daftar nama router dipisah koma. Kosong/tidak diset = registrasi
// publik ditolak fail-closed untuk semua router; router baru di
// tabel TIDAK otomatis terbuka untuk publik. Super admin dibatasi
// daftar izinnya sendiri (users.router; 'All' mengembang ke semua
// router, daftar eksplisit membatasi) — sebelumnya super admin bisa
// memilih router apa pun di tabel melewati daftar izinnya.
// Kedua caller registrasi memakai helper yang sama persis.
function rs_publicRegistrationRouters(mysqli $conn): array
{
    $raw = getenv('REGISTRASI_PUBLIK_ROUTER');
    if ($raw === false && function_exists('v2_env')) {
        $raw = v2_env('REGISTRASI_PUBLIK_ROUTER', null);
    }
    if ($raw === false || $raw === null || trim((string)$raw) === '') {
        return [];
    }
    $wanted = array_values(array_filter(
        array_map('trim', explode(',', (string)$raw)),
        static function ($v) { return $v !== ''; }
    ));
    // Hanya nama persis yang ada di tabel router (case-sensitive);
    // entri allowlist yang tidak dikenal diabaikan, bukan diterima.
    return array_values(array_intersect($wanted, rs_allRouterNames($conn)));
}

// Audit71 item 3 + Audit72 scope: router/tenant registrasi
// terverifikasi, dipakai kedua caller registrasi
// (regist/index.php + regist/proses_registrasi.php) agar propagasi
// ke pelanggan.router dan proforma.router tidak berbeda antar jalur.
// Aturan:
// - User login non-super-admin: router terkunci ke sesi router-nya
//   bila termasuk daftar yang diizinkan, selain itu router pertama
//   yang diizinkan; nilai POST diabaikan total (anti-tamper). Akun
//   tanpa router yang diizinkan ditolak.
// - Super admin: router POST wajib termasuk daftar izinnya
//   (rs_allowedRouters) DAN persis ada di tabel router.
// - Publik (tanpa sesi): router POST wajib termasuk allowlist
//   server-side rs_publicRegistrationRouters(); memilih router yang
//   ada di tabel saja tidak cukup. Allowlist kosong = semua ditolak.
// - '__default__' tidak pernah menjadi router registrasi: sentinel
//   default hanya sah bila terotorisasi eksplisit untuk tenant itu,
//   dan tidak ada otorisasi semacam itu di jalur registrasi —
//   registrasi tanpa tenant terverifikasi ditolak, bukan diam-diam
//   jatuh ke '__default__' atau ke merchant mana pun (mis. BANGKA).
// - Label router wajib resolve ke tepat satu merchant terdaftar
//   (qris_d36_resolve_merchant_id): tidak dikenal atau ambigu
//   (alias dimiliki lebih dari satu merchant) ditolak sebelum
//   INSERT apa pun, sehingga alokasi invoice tidak mensnapshot
//   tenant yang salah. Baris lama tidak di-backfill oleh fungsi ini.
// Mengembalikan ['ok'=>bool,'router'=>?string,'merchant_id'=>?string,
// 'scope'=>?string,'error'=>string].
function rs_verifiedRegistrationRouter(mysqli $conn, ?string $username, ?string $sessionRouter, ?string $postRouter): array
{
    $reject = static function (string $msg): array {
        return ['ok' => false, 'router' => null, 'merchant_id' => null, 'scope' => null, 'error' => $msg];
    };
    $allRouters = rs_allRouterNames($conn);
    if ($username !== null && $username !== '' && !rs_isSuperAdmin($conn, $username)) {
        $scope = 'operator';
        $allowed = rs_allowedRouters($conn, $username);
        $router = ($sessionRouter !== null && in_array($sessionRouter, $allowed, true))
            ? $sessionRouter
            : ($allowed[0] ?? null);
        if ($router === null || !in_array($router, $allRouters, true)) {
            return $reject('Akun Anda tidak memiliki router. Hubungi super administrator.');
        }
    } elseif ($username !== null && $username !== '') {
        $scope = 'super';
        $router = trim((string)($postRouter ?? ''));
        $allowed = array_values(array_intersect(rs_allowedRouters($conn, $username), $allRouters));
        if ($router === '' || !in_array($router, $allowed, true)) {
            return $reject('Router tidak valid atau di luar izin akun Anda. Silakan pilih router dari daftar.');
        }
    } else {
        $scope = 'publik';
        $router = trim((string)($postRouter ?? ''));
        if ($router === '' || !in_array($router, rs_publicRegistrationRouters($conn), true)) {
            return $reject('Router tidak tersedia untuk registrasi publik. Silakan pilih router dari daftar.');
        }
    }
    if ($router === '__default__') {
        return $reject('Router tidak valid. Silakan pilih router dari daftar.');
    }
    require_once __DIR__ . '/../bayarQR/qris_match.php';
    $merchantId = qris_d36_resolve_merchant_id($conn, $router, 'registrasi-a72');
    if ($merchantId === null || $merchantId === '__default__') {
        return $reject('Tenant router tidak dikenal atau ambigu. Hubungi super administrator.');
    }
    return ['ok' => true, 'router' => $router, 'merchant_id' => $merchantId, 'scope' => $scope, 'error' => ''];
}

// Audit72: satu INSERT terparameter dengan pemeriksaan eksplisit
// prepare/bind/execute/affected_rows. mysqli PHP 7.4 (dan mode
// MYSQLI_REPORT_OFF) mengembalikan false tanpa melempar exception;
// tanpa cek ini kegagalan INSERT kedua bisa ter-commit diam-diam
// (pelanggan tanpa proforma atau sebaliknya). Melempar
// RuntimeException pada kegagalan apa pun; pemanggil wajib
// rollback. Mengembalikan insert_id (0 bila tabel tanpa auto-inc).
function rs_stmt_insert_or_throw(mysqli $conn, string $sql, string $types, array $params, string $label): int
{
    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        throw new RuntimeException("Insert $label gagal (prepare): " . $conn->error);
    }
    $refs = [];
    foreach ($params as $k => $v) {
        $refs[$k] = &$params[$k];
    }
    if ($stmt->bind_param($types, ...$refs) === false) {
        $err = $stmt->error;
        $stmt->close();
        throw new RuntimeException("Insert $label gagal (bind): " . $err);
    }
    if ($stmt->execute() === false) {
        $err = $stmt->error;
        $stmt->close();
        throw new RuntimeException("Insert $label gagal (execute): " . $err);
    }
    if ($stmt->affected_rows !== 1) {
        $affected = $stmt->affected_rows;
        $stmt->close();
        throw new RuntimeException("Insert $label gagal (affected_rows=$affected, wajib 1)");
    }
    $insertId = (int)$conn->insert_id;
    $stmt->close();
    return $insertId;
}

// Audit73 (review Audit72 7756404799): integritas harga registrasi.
// Sebelumnya kedua caller mempercaya POST layanan/tagihan/
// biaya_instalasi: publik bisa mendaftar paket apa pun dengan
// tagihan 1/0/negatif. Kini paket+harga di-lookup server-side dari
// katalog pppoe (comment = harga, sumber yang sama dengan
// get_tagihan.php dan dropdown) dan POST wajib sama persis dengan
// nilai server; tampered/unknown/negatif/format non-kanonis
// ditolak sebelum INSERT. Definisi paket jual publik mengikuti
// member/layanan.php: comment numerik > 0 dan bukan profil sistem
// (default/default-encryption/ISOLIR). Sesi terautentikasi
// (operator/super) boleh paket katalog berharga 0 yang sah (mis.
// Free/Partner Rp0) tetapi tetap bukan profil sistem dan tetap
// harga persis katalog. Biaya instalasi mengikuti aturan yang
// selama ini hanya ada di JS regist/index.php (Family 3Mbps
// 350000, selain itu 0), kini ditegakkan server-side kedua caller.
function rs_registrationPlanPrice(mysqli $conn, $layanan, string $scope, $postTagihan, $postBiaya): array
{
    $reject = static function (string $msg): array {
        return ['ok' => false, 'layanan' => null, 'tagihan' => null,
            'biaya_instalasi' => null, 'error' => $msg];
    };
    if (!is_string($layanan) || $layanan === '' || $layanan !== trim($layanan)) {
        return $reject('Layanan tidak valid. Silakan pilih layanan dari daftar.');
    }
    if (in_array($layanan, ['default', 'default-encryption', 'ISOLIR'], true)) {
        return $reject('Layanan tidak tersedia untuk registrasi. Silakan pilih layanan dari daftar.');
    }
    $stmt = $conn->prepare("SELECT name, comment FROM pppoe WHERE name = ?");
    if ($stmt === false) {
        return $reject('Katalog layanan tidak dapat diverifikasi. Coba lagi nanti.');
    }
    if ($stmt->bind_param("s", $layanan) === false || $stmt->execute() === false) {
        $stmt->close();
        return $reject('Katalog layanan tidak dapat diverifikasi. Coba lagi nanti.');
    }
    $res = $stmt->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : null;
    $stmt->close();
    if ($rows === null) {
        return $reject('Katalog layanan tidak dapat diverifikasi. Coba lagi nanti.');
    }
    if (count($rows) !== 1 || $rows[0]['name'] !== $layanan) {
        // Tidak dikenal, ambigu (nama ganda), atau case berbeda.
        return $reject('Layanan tidak dikenal. Silakan pilih layanan dari daftar.');
    }
    $comment = trim((string)($rows[0]['comment'] ?? ''));
    if (preg_match('/^(0|[1-9][0-9]*)$/', $comment) !== 1) {
        // Harga katalog kosong/bukan angka/negatif: fail-closed,
        // jangan menebak harga dari POST.
        return $reject('Harga layanan tidak terdaftar. Hubungi super administrator.');
    }
    $harga = (int)$comment;
    if ($scope === 'publik' && $harga <= 0) {
        return $reject('Layanan tidak tersedia untuk registrasi publik. Silakan pilih layanan dari daftar.');
    }
    $biaya = ($layanan === 'Family 3Mbps') ? 350000 : 0;
    $kanonis = static function ($v): bool {
        return is_string($v) && preg_match('/^(0|[1-9][0-9]*)$/', $v) === 1;
    };
    if (!$kanonis($postTagihan) || (int)$postTagihan !== $harga) {
        return $reject('Tagihan tidak sesuai harga layanan. Muat ulang halaman lalu coba lagi.');
    }
    if (!$kanonis($postBiaya) || (int)$postBiaya !== $biaya) {
        return $reject('Biaya instalasi tidak sesuai ketentuan layanan. Muat ulang halaman lalu coba lagi.');
    }
    return ['ok' => true, 'layanan' => $layanan, 'tagihan' => $harga,
        'biaya_instalasi' => $biaya, 'error' => ''];
}

// Opsi dropdown layanan = katalog yang sama persis dengan yang
// diterima rs_registrationPlanPrice(): publik hanya paket jual
// berharga > 0, sesi login juga paket Rp0 sah; profil sistem,
// harga katalog tidak valid, dan nama ganda (ambigu) tidak
// ditampilkan agar UI tidak menawarkan yang pasti ditolak POST.
function rs_registrationCatalogOptions(mysqli $conn, bool $publik): array
{
    $res = $conn->query("SELECT name, comment FROM pppoe ORDER BY id");
    if (!$res) {
        return [];
    }
    $rows = $res->fetch_all(MYSQLI_ASSOC);
    $counts = [];
    foreach ($rows as $r) {
        $counts[$r['name']] = ($counts[$r['name']] ?? 0) + 1;
    }
    $options = [];
    foreach ($rows as $r) {
        $name = (string)$r['name'];
        $comment = trim((string)($r['comment'] ?? ''));
        if ($counts[$name] !== 1
            || in_array($name, ['default', 'default-encryption', 'ISOLIR'], true)
            || preg_match('/^(0|[1-9][0-9]*)$/', $comment) !== 1
            || ($publik && (int)$comment <= 0)) {
            continue;
        }
        $options[] = $name;
    }
    return $options;
}

// Audit73: gerbang endpoint registrasi publik. regist/index.php
// sudah memakai reCAPTCHA yang sama untuk semua POST;
// regist/proses_registrasi.php sebelumnya tanpa captcha dan tanpa
// caller UI, sehingga publik bisa POST langsung. Kini kedua caller
// memakai gerbang yang sama: sesi terautentikasi (username sesi
// benar-benar ada di tabel users) ATAU reCAPTCHA valid. Username
// sesi palsu/tidak dikenal diperlakukan publik (wajib captcha dan
// scope publik), bukan operator. Tanpa arsitektur auth baru;
// signup publik lewat index.php tidak berubah (widget + secret +
// siteverify yang sama). Kegagalan jaringan/secret kosong =
// fail-closed untuk publik.
function rs_registrationCaptchaOrSession(mysqli $conn, ?string $username, $response): array
{
    if ($username !== null && $username !== '') {
        try {
            if (rs_getUser($conn, $username) !== null) {
                return ['ok' => true, 'authenticated' => true, 'error' => ''];
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'authenticated' => false,
                'error' => 'Verifikasi sesi gagal. Coba lagi nanti.'];
        }
    }
    $secret = function_exists('v2_env') ? (string)v2_env('RECAPTCHA_SECRET', '') : '';
    if ($secret === '' || !is_string($response) || $response === '') {
        return ['ok' => false, 'authenticated' => false,
            'error' => 'Verifikasi reCAPTCHA gagal. Silakan coba lagi.'];
    }
    $options = ['http' => [
        'header' => "Content-type: application/x-www-form-urlencoded\r\n",
        'method' => 'POST',
        'content' => http_build_query(['secret' => $secret, 'response' => $response]),
        'timeout' => 10,
        'ignore_errors' => true,
    ]];
    $result = @file_get_contents(
        'https://www.google.com/recaptcha/api/siteverify', false,
        stream_context_create($options));
    $json = ($result === false) ? null : json_decode($result, true);
    if (!is_array($json) || ($json['success'] ?? false) !== true) {
        return ['ok' => false, 'authenticated' => false,
            'error' => 'Verifikasi reCAPTCHA gagal. Silakan coba lagi.'];
    }
    return ['ok' => true, 'authenticated' => false, 'error' => ''];
}

// Audit73: race registrasi bersamaan. pelanggan hanya punya PK
// id_pelanggan (tanpa unique no_hp; data historis bahkan punya
// grup nomor ganda sehingga unique index tidak bisa dipasang tanpa
// membersihkan data lama), dan kedua caller sebelumnya menghitung
// ID (MAX+1 di index, acak di proses) serta mengecek nomor HP di
// luar transaksi. Perbaikan terarah: satu GET_LOCK bernama
// menserialkan cek-telepon + alokasi ID + INSERT + commit kedua
// caller; di dalam transaksi ID memakai pola produksi v2New yang
// sama dengan cust/add_cust.php (MAX+1 ... FOR UPDATE, karena
// tabel router produksi tidak punya id_prefix). PK tetap penjamin
// akhir ID unik dan kegagalan unik me-rollback utuh; lock
// dilepas sesudah commit/rollback dan otomatis lepas bila koneksi
// mati. Penulis di luar kedua caller ini (add_cust) tetap
// ter-serial ID lewat FOR UPDATE yang sama, tetapi cek teleponnya
// di luar lock ini (residual dicatat).
function rs_registrationAcquireLock(mysqli $conn): bool
{
    try {
        $res = $conn->query("SELECT GET_LOCK('paylist_registrasi_pelanggan', 10) AS got");
        if (!$res) {
            return false;
        }
        $row = $res->fetch_assoc();
        return $row !== null && (int)$row['got'] === 1;
    } catch (Throwable $e) {
        return false;
    }
}

function rs_registrationReleaseLock(mysqli $conn): void
{
    try {
        $conn->query("SELECT RELEASE_LOCK('paylist_registrasi_pelanggan')");
    } catch (Throwable $e) {
        // Koneksi mati juga melepas lock; tidak ada aksi lanjutan.
    }
}

// WAJIB di dalam transaksi registrasi dan sesudah
// rs_registrationAcquireLock(). Melempar pada kegagalan apa pun.
function rs_registrationNextCustomerId(mysqli $conn): int
{
    $res = $conn->query("SELECT MAX(id_pelanggan) AS max_id FROM pelanggan FOR UPDATE");
    if (!$res) {
        throw new RuntimeException('Alokasi ID pelanggan gagal: ' . $conn->error);
    }
    $row = $res->fetch_assoc();
    $next = ($row === null || $row['max_id'] === null) ? 11000 : ((int)$row['max_id'] + 1);
    if ($next > 2147483647) {
        throw new RuntimeException('Blok ID pelanggan penuh.');
    }
    return $next;
}

// Normalisasi nomor HP server-side sama dengan JS index.php
// (0... -> 62...), ditambah bentuk +62... dan pemisah spasi/strip,
// agar cek duplikat tidak bisa dilewati varian format nomor yang
// sama. Mengembalikan null untuk nomor tidak valid.
function rs_registrationNormalizePhone($raw): ?string
{
    if (!is_string($raw) && !is_int($raw)) {
        return null;
    }
    $s = preg_replace('/[\s\-\.()]/', '', trim((string)$raw));
    if (substr($s, 0, 3) === '+62') {
        $s = substr($s, 1);
    } elseif (preg_match('/^0[0-9]+$/', $s) === 1) {
        $s = '62' . substr($s, 1);
    }
    if (preg_match('/^62[0-9]{8,13}$/', $s) !== 1) {
        return null;
    }
    return $s;
}

// Cek duplikat terhadap bentuk ternormalisasi dan varian lama
// (0.../+62...) yang mungkin sudah tersimpan. WAJIB dipanggil di
// dalam lock+transaksi registrasi agar hasilnya tidak balapan
// dengan INSERT caller registrasi lain. Melempar pada error query
// (fail-closed, bukan menganggap nomor bebas).
function rs_registrationPhoneExists(mysqli $conn, string $normalized): bool
{
    $variants = [$normalized, '0' . substr($normalized, 2), '+' . $normalized];
    $stmt = $conn->prepare("SELECT COUNT(*) AS c FROM pelanggan WHERE no_hp IN (?, ?, ?)");
    if ($stmt === false) {
        throw new RuntimeException('Cek nomor HP gagal (prepare): ' . $conn->error);
    }
    if ($stmt->bind_param("sss", $variants[0], $variants[1], $variants[2]) === false
        || $stmt->execute() === false) {
        $err = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Cek nomor HP gagal: ' . $err);
    }
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    if ($row === null) {
        throw new RuntimeException('Cek nomor HP gagal: hasil tidak terbaca');
    }
    return (int)$row['c'] > 0;
}

