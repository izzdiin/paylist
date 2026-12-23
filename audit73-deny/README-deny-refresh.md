# Audit73 — Orkestrasi deny-refresh ujung ke ujung

Menutup blocker operasional review audit72: cron lama hanya mengimpor
berkas snapshot tetap, jadi sesudah 24 jam kedua alokator fail-closed
walau cron impor sukses/noop. Orkestrasi ini melengkapi rantai minimal
tanpa infrastruktur baru:

```text
cron host tujuan (6 jam, flock non-overlap)
  -> SSH ketat (host-key terpin, BatchMode, IdentitiesOnly,
     kunci khusus terikat forced-command di host sumber)
  -> deny-export-serve.sh di sumber: deny_cli.php export segar
     (akun RO SELECT satu DB, host scope persis bukan @%,
      identitas DB terverifikasi) + tanda tangan HMAC-SHA256
  -> snapshot JSON via stdout SSH, ditulis temp + rename atomik
     mode 600 di /run/paylist-deny (dibuat ulang tiap run + tmpfiles)
  -> deny_cli.php refresh: verifikasi HMAC, validasi umur sumber
     <=24 jam, impor atomik CAS (generation naik tepat 1, epoch
     sumber wajib lebih baru; snapshot sama = noop)
  -> deny_cli.php status: FRESH/WARN/STALE dari umur sumber
```

## Berkas

| Berkas | Peran |
|---|---|
| `deny-refresh.sh` | Orkestrator host tujuan (ekspor→transport→impor→status) |
| `deny-export-serve.sh` | Forced-command host sumber (stdout murni JSON segar) |
| `deny-refresh.cron` | Template cron 6 jam + status jam-an per profile |
| `deny-refresh.env.example` | Config tujuan (produksi + varian staging docker) |
| `deny-export.env.example` | Config sumber (produksi + varian staging docker) |
| `deny-ro-grant.sql.template` | Akun RO scope host persis, anti pakai-ulang diam-diam |
| `paylist-deny.tmpfiles.conf` | `/run/paylist-deny` 0700 dibuat ulang saat boot |
| `deny_bootstrap.php`, `deny_cli.php` | Salinan byte-identik audit72 (ekspor/impor/status) |
| `harness-a73-deny-refresh.sh` | Harness stub lokal + uji staging terpasang |

## Semantik kegagalan

- Ekspor/transport gagal (sumber mati, host-key beda, kunci ditolak,
  ekspor RO gagal): exit 2, log `stage=transport`, **tanpa impor,
  tanpa bump `synced_at`/`source_epoch`**. Set lama menua dan
  fail-closed sesudah umur sumber >24 jam, sesuai desain reader TTL.
- Impor gagal (HMAC salah, snapshot basi/epoch tidak lebih baru, CAS
  gagal): exit 2 `stage=import`, set deny DB tidak berubah.
- Overlap: run kedua exit 3 `SKIP overlap` (flock), bukan sukses.
- Status sesudah refresh: FRESH exit 0, WARN (>12 jam) exit 1,
  STALE/INVALID exit 2. Status jam-an terpisah mencatat penuaan
  walau cron refresh terhapus; tanpa WA (D35 tetap mati).
- Kunci pull tidak bisa membuka shell/perintah lain di sumber
  (`restrict,command=...`); permintaan klien apa pun hanya memicu
  ekspor segar yang sama.
- Reboot: `/run` bersih tidak mematikan cron — tmpfiles membuat
  `/run/paylist-deny` saat boot dan kedua skrip `mkdir -p` + `chmod
  700` tiap run sebelum lock/snapshot.

## Batas

Config `*.env` root mode 600 di luar webroot adalah batas kepercayaan
operator (`IMPORT_CMD`/`STATUS_CMD`/`EXPORT_CMD` via `bash -c`).
Label snapshot `*-staging` + `A72_ALLOW_STAGING_SOURCE=1` hanya untuk
staging/rehearsal; produksi wajib label `*-prod` tanpa override itu,
akun RO + kunci HMAC + kunci pull dibuat di dalam jendela sesudah
DDL/bootstrap/reader-gate PASS. Orkestrasi ini bukan izin port,
merge, pilot, atau rilis.
