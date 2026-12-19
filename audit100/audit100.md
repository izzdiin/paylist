# Audit100 — Topup string persis kandidat A95, backup permission

Atas re-audit audit99 PR #8 7862007817 / PR #7 7862009903.
Status keseluruhan **NO-GO / RELEASE HOLD, release OFF**.
Produksi tidak dimutasi. Tanpa merge/deploy/pilot/DDL produksi/
capture/replay/charge/kirim live.

## A — Topup (detail `topup.md`)

Baseline composed A95 direproduksi: harness 13 PASS / 11 FAIL,
karantina topup tidak durable karena `matched_id_pelanggan`
bigint memotong nol depan, nol kredit.

Patch minimal iso: kolom WG VARCHAR(20) persis
`payment.id_pelanggan`, perbandingan BINARY byte-exact,
recipient tepat satu baris, update per id_mitra.
Patched harness **23 PASS / 1 FAIL**: nol depan dan >32-bit
lestari, `08…` vs `8…` distinct, notify ACK + duplikat,
release tepat sekali, UNKNOWN nol efek kedua, recipient
duplikat ditolak, trigger byte-exact, invarian 918/919/920.
Regresi v2 MariaDB 10.5.28 PASS, skema v2 tidak berubah.

FAIL R8 tersisa: duplikat notify sesudah settlement → 500 park,
nol kredit kedua; principal notify tanpa akses ops/bindings.
Butuh keputusan auditor/owner. Karantina terikat via notify
HTTP BLOCKED gap grant principal matcher.

## B — Backup (detail `backup.md`)

Patch permission minimal teruji iso **42 PASS / 0 FAIL**:
umask 077, stage 700, berkas 600, nol perubahan logika.
Belum diterapkan ke standby, butuh izin owner terpisah.

Writer eksklusif tetap **BLOCK**: tiga box penulis scope drive
penuh, backend tanpa object-lock/versioning. Publish remote
STOP/NOT RUN, arsip lestari, RPO off-host terverifikasi tidak ada.

Minta re-audit.
