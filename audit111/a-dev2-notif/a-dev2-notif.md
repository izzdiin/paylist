# Audit111 leg A — kegagalan persistensi notifikasi deV2 + retry

Tanggal: 20 Des 2026 BLOCKED (laptopgrt2 tidak terjangkau,
rincian `run-blocked.log`); resume **22 Des 2026 13:23–13:29
WIB PASS**. Status keseluruhan tetap **NO-GO / RELEASE HOLD,
release OFF, checkout OFF**. Produksi tidak dimutasi/diprobe;
staging live hanya schema-only read-only deV2 + dump schema
WG di dalam runner iso. Nol dispatch. Rotasi kredensial
staging Warganet tidak dikerjakan/diklaim (owner).

Menjawab re-audit audit110 PR #8 `7879802005` / PR #7
`7879803778` butir 1: assertion analog T1 (kegagalan
persistensi notifikasi + retry) khusus deV2, karena
konfigurasi terintegrasi baru diuji di deV2 sedangkan T1 ada
di WG dan T2/T3 kegagalan apply operator.

## Hasil resume 22 Des 2026

1. **Skema aktual deV2 segar (read-only, stbjkt 13:23 WIB)**
   via `fetch-dev2-a111.sh` di dalam `deV2-db-iso` (password
   root hanya dari env container, tidak dicetak): MariaDB
   `11.4.14-MariaDB-ubu2404`, `server_id=1`, 94 tabel /
   74 trigger / 0 view / 0 rutin; dump `--no-data` 171779
   byte, INSERT 0, trigger 74, sha256 `eec17538…`;
   fingerprint kanonis `6fdd5beb…` 1174 baris (sama persis
   audit110); trghex `f523765f…` 74 baris. Temp stbjkt
   dibersihkan sisa 0, container staging tetap Up.
2. **Runner iso disposable laptopgrt2** (`/root/audit111a-work`,
   dibuat baru, mode 700/600; dihapus sesudah log diambil):
   satu run **`run1.log` PASS=48 FAIL=0** (runner 43/0 +
   harness 5/0), 13:25:07–13:29:19 WIB, rc=0. Manifest
   kandidat 28 entri hash cocok, wrapper `provision-a108.py`
   `399cb56c…` persis, kandidat config audit109-A
   byte-identik (`8d09aae1…`/`7251034e…`), skema aktual
   74 trigger tiap billing + fingerprint non-trigger +
   body trigger ternormalisasi identik staging, DDL kandidat
   + marker (96 tabel/76 trigger tiap billing), provision
   locked-held → aktivasi external-hold iso, non-executor
   kandidat phase2-final notify require-verify pin proxy
   172.20.0.1:3307 (delta attempt harness = 4), 74 trigger
   existing utuh akhir run, outbox attempts 0/0, cleanup
   container/network/berkas sisa 0 terverifikasi (dicek ulang
   sesudah run: container a111a 0, network a111a 0).
   Suite terkait tidak diulang: probe config, privilege
   boundary, CLI release/duplikat ACK, merchant route-hold,
   T1/T2/T3, varchar, unlock-loss.
3. **Harness D0–D4 PASS=5 FAIL=0** (`harness-a111a.php`
   `02c773dd…`), fixture sintetis pelanggan 999911021 kode
   213, tanpa CLI release:
   - D0 trigger `a111_fail_log_ins` BEFORE INSERT
     `qris_notif_log` SIGNAL 45000 terpasang + terkonfirmasi
     `information_schema` (injeksi benar-benar aktif);
   - D1 notify saat persistensi gagal: http=500
     `{"ok":false,"error":"insert_failed"}` bukan ACK, nol
     baris log, nol efek ekonomis (UNPAID, poin7/masa5,
     ledger0, outbox effect/alert 0);
   - D2 redeliver selagi masih gagal: tetap http=500
     `insert_failed`, nol baris, nol efek;
   - D3 trigger dilepas, retry identik: http=200 ambiguous
     (candidates=1, quarantined), tepat 1 event durable
     terikat proforma/pelanggan persis, `applied_at` kosong,
     nol efek ekonomis;
   - D4 duplikat sesudah retry: http=200
     ambiguous/duplicate/durable, tetap tepat 1 event
     durable, nol efek kedua.

## NOT RUN jujur

- Valid-connect PHP persis deV2 8.4.27 arm64: NOT RUN
  (iso terdekat 8.4.28 x86_64 di laptopgrt2, kandidat
  byte-identik).
- Kill-koneksi/ack-commit-hilang: NOT RUN (di luar butir ini).
- Rotasi kredensial staging WG (GO1): owner, belum
  terverifikasi agent, tidak dikerjakan/diklaim.
- GO1/GO2/GO3 belum diotorisasi; tidak ada staging apply,
  cutover, merge, pilot, atau mutasi produksi.

Artefak leg ini: `a-dev2-notif.md`, `run1.log`,
`run-blocked.log` (riwayat BLOCKED 20 Des), `run-a111a.sh`,
`harness-a111a.php`, `fetch-dev2-a111.sh`,
`provision-a108.py` (persis audit110), `canonical-fp.sql`,
`normalize-triggers.py`, `proxy.py`,
`candidate/{env_loader,db_config}.php` (byte-identik
audit109-A). Semua sanitized: tanpa secret/data
pelanggan/schema raw.
