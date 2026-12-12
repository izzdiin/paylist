#!/usr/bin/env python3
# Perbaikan regresi Audit40 (ditemukan rerun audit39-p0 wg, 12 Des 2026):
# penjaga ledger manual di apply menjalankan SELECT polos di dalam
# transaksi sebelum klaim spent; snapshot baca itu membuat INSERT
# IGNORE baris kunci nominal yang lahir bersamaan berakhir errno 1020
# (ER_CHECKREAD "Record has changed since last read; try restarting
# transaction") sesudah pemegang kunci commit, bukan 1205. Klasifikasi
# lama hanya 1213/1205, jadi retry transaksi utuh tidak jalan dan
# apply kalah lomba / retry deadlock gagal generik
# ("tabel klaim tidak tersedia"). 1020 secara eksplisit meminta
# restart transaksi: klasifikasikan sama seperti 1213/1205 di klaim
# spent, loop retry apply, dan retry manual_in (plant klaim manual
# punya pola insert/select kunci yang sama).
import pathlib, sys
B = pathlib.Path(__file__).parent / "patched-wg"
def edit(rel, pairs):
    p = B / rel; s = p.read_text()
    for old, new in pairs:
        if old not in s:
            print(f"GAGAL {rel}: pola tidak ditemukan: {old[:100]!r}"); sys.exit(1)
        s = s.replace(old, new, 1)
    p.write_text(s); print("OK", rel)

edit("paylist/paylist_match.php", [
    ("""        // Audit39 P0: deadlock 1213 / lock-wait 1205 saat baris kunci
        // nominal pertama kali lahir bersamaan BUKAN tabel hilang.""",
     """        // Audit39 P0: deadlock 1213 / lock-wait 1205 saat baris kunci
        // nominal pertama kali lahir bersamaan BUKAN tabel hilang.
        // Audit40: errno 1020 (ER_CHECKREAD) juga retryable — SELECT
        // penjaga ledger manual di apply membuka snapshot baca sebelum
        // klaim, jadi INSERT kunci yang menunggu pemegang lain commit
        // berakhir "Record has changed since last read; try restarting
        // transaction", bukan 1205."""),
    ("        if ($errnoDl === 1213 || $errnoDl === 1205) {",
     "        if ($errnoDl === 1213 || $errnoDl === 1205 || $errnoDl === 1020) {"),
])
edit("paylist/paylist_apply.php", [
    ("""            && (strpos($note, 'deadlock-1213') !== false
                || strpos($note, 'deadlock-1205') !== false""",
     """            && (strpos($note, 'deadlock-1213') !== false
                || strpos($note, 'deadlock-1205') !== false
                || strpos($note, 'deadlock-1020') !== false"""),
    ("                    . ' percobaan apply gagal (1213/1205), pembayaran TIDAK hilang — '",
     "                    . ' percobaan apply gagal (1213/1205/1020), pembayaran TIDAK hilang — '"),
])
edit("finance/manual_in.php", [
    ("        if ($errno === 1213 || $errno === 1205) {",
     "        if ($errno === 1213 || $errno === 1205 || $errno === 1020) {"),
])

# Tahap 2: urutan klaim -> penjaga ledger manual di apply.
# Klasifikasi 1020 saja tidak cukup: percobaan retry terakhir yang
# menunggu pemegang kunci commit tetap berakhir 1020 dan jatah
# 3 percobaan habis (terbukti rerun audit39-p0 wg run sesudah
# tahap 1: race sembuh, retry deadlock tetap held). Klaim spent
# DULU mengambil baris kunci nominal FOR UPDATE (menyerikan lomba
# manual vs otomatis pada kunci yang sama), baru pindai ledger
# manual membuka snapshot sesudah kunci dipegang: tidak ada lagi
# INSERT kunci yang menunggu commit pihak lain di bawah snapshot
# lama. Bila penjaga menahan, throw -> rollback membatalkan klaim
# + konsumsi pelepasan dalam transaksi yang sama, tanpa efek.
# Pelepasan berbukti dibaca sesudah klaim: klaim sudah
# mengonsumsinya untuk log+payment+idtrx ini, jadi consumed_at
# terisi idtrx ini diterima sebagai pelepasan sah yang sama.
edit("paylist/paylist_apply.php", [
    ("""        // Audit40: penegak ledger manual di apply (lomba matcher vs
        // settlement manual). Pelepasan manual berbukti yang belum
        // terkonsumsi untuk log+payment ini melewati penjaga;
        // selain itu rollback tanpa efek + catatan klaim.
        if (!function_exists('paylist_manual_ledger_hold')) {
            require_once __DIR__ . '/paylist_match.php';
        }
        $relA40 = function_exists('paylist_manual_release_row') ? paylist_manual_release_row($db, $logId) : null;
        $relA40Ok = $relA40 && (int)$relA40['payment_id'] === $payId
            && (int)$relA40['amount'] === (int)($log['amount'] ?? 0) && $relA40['consumed_at'] === null;
        if (!$relA40Ok) {
            $manualHoldA = paylist_manual_ledger_hold($db, (int)($log['amount'] ?? 0), (int)$idPelanggan, paylist_base_from_payment_row($pay), (string)$idtrx);
            if ($manualHoldA !== null) {
                throw new Exception('klaim spent: ledger manual ' . $manualHoldA['idtrx'] . ' (' . $manualHoldA['match_kind'] . ') — pelunasan otomatis ditahan, lepas manual berbukti bila memang pembayaran berbeda');
            }
        }
        // A37 P0: klaim spent durable ATOMIK di dalam transaksi apply""",
     """        // A37 P0: klaim spent durable ATOMIK di dalam transaksi apply"""),
    ("""        [$spentOk, $spentErr] = paylist_claim_spent($db, $logId, (int)($log['amount'] ?? 0), $refKlaim, $payId, $idtrx, (string)($log['raw_title'] ?? ''), (string)($log['raw_text'] ?? ''));
        if (!$spentOk) { throw new Exception($spentErr); }
        // Audit31-poin: baca pelanggan + poin DI DALAM transaksi,""",
     """        [$spentOk, $spentErr] = paylist_claim_spent($db, $logId, (int)($log['amount'] ?? 0), $refKlaim, $payId, $idtrx, (string)($log['raw_title'] ?? ''), (string)($log['raw_text'] ?? ''));
        if (!$spentOk) { throw new Exception($spentErr); }
        // Audit40: penegak ledger manual di apply (lomba matcher vs
        // settlement manual), SESUDAH klaim spent memegang baris
        // kunci nominal (lihat catatan fix1020 tahap 2: pindai
        // sebelum klaim membuka snapshot yang membuat INSERT kunci
        // berakhir errno 1020 sesudah pemegang lain commit).
        // Pelepasan manual berbukti untuk log+payment ini melewati
        // penjaga (klaim di atas sudah mengonsumsinya untuk idtrx
        // ini); selain itu throw -> rollback tanpa efek + catatan.
        if (!function_exists('paylist_manual_ledger_hold')) {
            require_once __DIR__ . '/paylist_match.php';
        }
        $relA40 = function_exists('paylist_manual_release_row') ? paylist_manual_release_row($db, $logId) : null;
        $relA40Ok = $relA40 && (int)$relA40['payment_id'] === $payId
            && (int)$relA40['amount'] === (int)($log['amount'] ?? 0)
            && ($relA40['consumed_at'] === null || (string)($relA40['idtrx'] ?? '') === (string)$idtrx);
        if (!$relA40Ok) {
            $manualHoldA = paylist_manual_ledger_hold($db, (int)($log['amount'] ?? 0), (int)$idPelanggan, paylist_base_from_payment_row($pay), (string)$idtrx);
            if ($manualHoldA !== null) {
                throw new Exception('klaim spent: ledger manual ' . $manualHoldA['idtrx'] . ' (' . $manualHoldA['match_kind'] . ') — pelunasan otomatis ditahan, lepas manual berbukti bila memang pembayaran berbeda');
            }
        }
        // Audit31-poin: baca pelanggan + poin DI DALAM transaksi,"""),
])
print("SELESAI")
