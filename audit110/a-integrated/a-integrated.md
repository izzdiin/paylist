# Audit110 leg A — integrated exact-runtime (satu run disposable)

Tanggal: 20 Des 2026 10:08–10:15 WIB (run final `run3.log`).
Status tetap **NO-GO / RELEASE HOLD**. Produksi tidak
dimutasi/diprobe; staging live hanya schema-only read-only
(`--no-data --triggers --routines --events
--single-transaction --no-tablespaces`, WG di laptopgrt2,
deV2 di dalam `deV2-db-iso` stbjkt, password root hanya dari
env container, tidak dicetak). Nol baris pelanggan, nol
dispatch, tidak publish/posting PR, leg lain tidak disentuh.
Rotasi kredensial staging WG tetap owner, tidak dikerjakan.

Menjawab re-audit audit109 `7879239791` butir (1) saja:
satu targeted test runtime final terintegrasi — kandidat
config fail-closed audit109-A **digabung** composed
audit109-B dalam run yang sama (kemarin B jujur tidak memakai
kandidat A; sekarang non-executor deV2 benar-benar memakai
kandidat A persis). Suite yang sudah diterima tidak diulang
kecuali yang menjadi bagian integrasi (unlock-loss audit109
tidak diulang; perilaku wrapper tidak berubah).

Hasil final `run3.log` sha256
`fcf45a7d813aedba0a22c22f824d4df3f87675b998d4edfcc8518a0a1da10909`:
**PASS=113 FAIL=0 (runner 70/0 + harness 43/0)**.
Riwayat jujur: run1 gagal start fixture harness (chmod glob
mini-DB, bukan kandidat; cleanup bersih, `run1.log`), run2
PASS=112 FAIL=1 (`run2.log`): mini-DB cert kedaluwarsa tidak
siap dalam 300 dtk karena klien readiness ikut TLS, sehingga
kasus expired run2 **tidak** diklaim bersih; diperbaiki
readiness `--skip-ssl` + guard anti-vacuous (mini-DB gagal
siap = kasus NOT RUN tercatat FAIL, bukan pass diam), lalu
run3 penuh hijau termasuk expired bersih.

## Integrasi: apa yang digabung, re-pin terukur

- Kandidat audit109-A byte-identik: `candidate/env_loader.php`
  sha256 `8d09aae1…`, `candidate/db_config.php` `7251034e…`
  (sama persis audit109-work/a-config/candidate). Non-executor
  memasangnya sebagai `/srv/a110/html/{db_config,env_loader}.php`
  (hash di dalam container terverifikasi), `.env` di
  `/var/www/.env` mode 640 `phase2-final`/`notify`/
  `qris_notify_v2`/`require-verify`, CA di
  `/var/www/tls/deV2-db-ca.pem`. `.env` tanpa
  writer/ro/legacy/plaintext (tercek grep). Notify deV2
  composed benar-benar lewat pin kandidat
  `172.20.0.1:3307`: proxy penghitung attempt mencatat delta
  **8 attempt** selama harness (sebelum 9, sesudah 17).
- Agar pin kandidat berlaku apa adanya, iso disesuaikan ke
  pin, bukan sebaliknya: network `172.20.0.0/16` gateway
  `172.20.0.1`, proxy TCP penghitung attempt di host
  `172.20.0.1:3307` → DB deV2 `172.20.0.12:3306` (target bisa
  diganti ke mini-DB varian cert/identitas), skema deV2
  bernama `deV2`, `server_id=1`. Sertifikat server deV2:
  CN `172.20.0.1`, SAN `172.20.0.1,172.20.0.12` (satu cert,
  jalur kandidat via proxy + jalur otoritas langsung).
- Composed audit109-B dipertahankan: tree kandidat final
  A102 (manifest 28 entri digest `68f0ea0a…` terverifikasi),
  wrapper `provision-a108.py` persis `399cb56c…` (salinan
  harness hanya re-pin terukur target/fingerprint/rendered
  iso a110: WG fresh `589161cf…`→provisioned `200a3fa5…`;
  deV2 fresh `f6484bba…`→`2fea0e1c…`; rendered delta WG
  `c799d249…`, deV2 `597e8ecf…` — pin iso, bukan pin staging
  apply), DDL topup/qris/marker, authority JSON restricted,
  genesis journal + checkpoint sink CAS, CLI operator aktual.
- Executor WG tetap `db_config` notify restricted TLS-verify
  (kandidat fail-closed audit109-A hanya deV2; config WG
  **tidak** diklaim kandidat fail-closed — residual di bawah).

## Runtime: persis vs terdekat (jujur)

- deV2 DB `mariadb:11.4.14` efektif `11.4.14-MariaDB-ubu2404`
  persis deV2-db-iso, `server_id=1` persis staging.
- WG DB `mariadb:11.8.9` efektif `11.8.9-MariaDB-ubu2404`,
  `server_id=11001` (staging WG host `11.8.9-MariaDB-0+deb13u1`;
  versi persis, build beda — residual sama audit108/109).
- PHP iso `html-v2-php8:latest` **8.4.28 x86_64**.
  **NOT RUN: valid-connect PHP persis deV2 8.4.27 arm64**
  (image persis `sha256:5670c236…` hanya ada di stbjkt
  aarch64, DB iso di laptopgrt2 x86_64, tanpa rute antar-box
  untuk satu run; tidak diklaim persis). Kandidat byte-identik
  audit109 yang lint + CLI-negatifnya sudah terbukti di image
  persis; connect/TLS/composed di sini 8.4.28 x86_64.

## Skema aktual 74 trigger tiap billing (segar, schema-only)

- WG `warganet_staging`: dump 173148 byte, INSERT 0, trigger
  74, definer `warganet_stg@172.%`; impor 96 tabel/74 trigger.
  Fingerprint kanonis staging `8354a7cf…` (1172 baris),
  non-trigger iso == staging persis (`cd5aec99…`), 74 body
  trigger semantik ternormalisasi identik (`c0a7dc94…`).
- deV2 `deV2`: dump 171779 byte, INSERT 0, trigger 74,
  definer `dev2_stg@%`; impor 94/74. Fingerprint staging
  segar `6fdd5beb…` (1174 baris, sama audit109), non-trigger
  iso == staging persis (`2336e264…`), body ternormalisasi
  identik (`4300b373…`).
- Sesudah DDL kandidat + marker: kedua billing 96 tabel /
  76 trigger (74 existing + 2 marker); inventaris 74 trigger
  existing (nama/event/timing/tabel/definer/body-hash) utuh
  sesudah DDL+marker, provision, dan akhir run. Counts akhir
  96/76/5 view/4 rutin tiap billing. Outbox attempts
  effect/alert 0/0 kedua billing (nol dispatch).

## Config final dedicated require-verify (probe + composed)

Probe container disposable (dihapus sebelum harness;
fixture peran termasuk cli ikut dihapus), attempt dihitung
proxy, error generik saja (tanpa host/user/driver bocor):

- Positif tepat 1 attempt: `notify`/`worker`/`cli`/`web`
  dedicated phase2-final connect TLS require-verify,
  identitas `CURRENT_USER` + versi + server_id lolos pin.
- Nol-connect (attempt=0, CLI rc=1 generik): `.env` hilang,
  wrong-target host, wrong-target skema, legacy `dev2_stg`
  di phase2-final, plaintext di phase2-final (tanpa
  pengecualian implisit), CA file hilang.
- Tepat 1 attempt tanpa retry/fallback: bad CA; cert
  identitas salah total (CN+SAN `172.20.0.99`, mini-DB
  11.4.14 server_id=1); cert kedaluwarsa (mini-DB sama);
  identitas `CURRENT_USER` mismatch (`@%` vs pin `@172.%`,
  mini-DB cert baik). Sesudah mini-DB, notify pulih ke DB
  utama tepat 1 attempt.
- Web SAPI `.env` hilang: 503 generik.
- Di composed: notify deV2 (V1–V5, M1–M2, T2) semua lewat
  kandidat ini (delta proxy 8 attempt di atas).

## Privilege boundary principal final (harness P1–P12)

Sebagai principal aktual via TLS (denied wajib errno grant
1142/1143/1227, bukan error lain), tiap principal mencoba
UPDATE payment/proforma→PAID, UPDATE pelanggan poin/masa,
INSERT pemasukan, DELETE payment/proforma:

- `paylist_notify_wg`, `qris_notify_v2`: semua tulis ekonomi
  langsung ditolak.
- `a106_web_wg`, `a106_web_v2`: baca pelanggan OK, semua
  tulis ekonomi ditolak (baca saja untuk ekonomi).
- `a106_worker_wg/v2`, `a106_ro_wg/v2`: tulis ekonomi
  ditolak (ro baca OK).
- Sesudah semua percobaan: poin17/masa35/ledger1 utuh kedua
  billing. Writer hanya CLI: CLI release sebagai web uid1002
  ditolak `BLOCK_DISABLED` (config otoritas tak terbaca),
  ledger tetap 1; web uid1002 tak bisa membaca authority
  JSON (X1); non-executor tanpa authority/tree paylist.

## CLI release tepat sekali + duplikat ACK (W/V/M)

Pola audit109-B di dalam run terintegrasi ini: WG W1–W5 dan
deV2 V1–V5 hold ambiguous terikat persis → duplikat
pra-release 200 ambiguous 1 baris → CLI operator uid1000
ok/applied PAID ledger tepat 1 poin 7→17 masa 5→35 →
duplikat pasca-release **ACK 200 matched** nol efek kedua →
retry CLI tuple identik idempoten. Merchant EXPIRED tanpa
deadline M1–M4 route-hold durabel + duplikat 1 baris +
antrean operator terlihat (registry tidak diklaim terlatih).

## Kegagalan transaksi tidak pernah jadi ACK sukses (T1–T3)

Injeksi trigger `SIGNAL SQLSTATE '45000'` aktif saat operasi
(dikonfirmasi terpasang; bukan dilepas sebelum operasi):

- **T1 notify WG** (trigger BEFORE INSERT `paylist_log`):
  respons **500 `insert_failed_retry`**, bukan ACK
  matched/ambiguous; nol baris log, UNPAID, poin7/masa5,
  ledger0. Trigger dilepas → redeliver identik 200 ambiguous
  tepat 1 baris → CLI release tepat sekali (PAID, ledger1,
  poin17, masa35) → duplikat ACK 200 matched nol efek kedua.
- **T2 CLI release deV2** (trigger BEFORE INSERT
  `pemasukan`): CLI `ok:false/applied:false` rc=1
  ("GAGAL transaksi, rollback"), nol kredit parsial —
  proforma tetap UNPAID, poin7/masa5, ledger0, `applied_at`
  kosong. Duplikat notify sesudahnya tetap ambiguous/held,
  **bukan** ACK matched, ledger0. Trigger dilepas → retry
  CLI tuple sama tepat sekali (PAID, ledger1, poin17,
  masa35) → duplikat ACK 200 matched + retry CLI idempoten,
  ledger tetap 1.
- **T3 CLI release WG** (trigger sama di WG): `ok:false`
  rc=1, nol parsial (UNPAID/poin7/masa5/ledger0/applied
  kosong) → retry sesudah pulih tepat sekali → duplikat
  ACK 200 matched ledger tetap 1.

Label persis: kegagalan transaksi diinjeksi trigger SIGNAL
saat insert log/ledger dalam transaksi apply. Kill koneksi
di tengah commit / ack-commit hilang **NOT RUN** di leg ini
(bukti lama audit91/106 scoped, tidak diulang).

## Verifikasi akhir + cleanup

- Staging sesudah run read-only: WG tetap 96/74, nol user
  kandidat, container staging Up; deV2 tetap 94/74,
  `qris_release_operations` belum ada, nol user kandidat,
  `deV2`/`deV2-db-iso` Up. Temp stbjkt sisa 0.
- Cleanup disposable terverifikasi di log: container/network/
  berkas schema-secret-TLS sisa 0; `/root/audit110a-work`
  laptopgrt2 dihapus sesudah log diambil (sisa 0).

## Residual / NOT RUN jujur

1. **NOT RUN** valid-connect PHP persis deV2 8.4.27 arm64
   (di atas); composed PHP 8.4.28 x86_64 terdekat.
2. Config fail-closed kandidat hanya deV2; `db_config` WG
   executor masih stub notify restricted TLS-verify, bukan
   kandidat fail-closed WG.
3. Bukan GO staging apply/merge/pilot/capture/release: pin
   fingerprint/rendered di sini pin iso a110; staging apply
   wajib render+pin nilai staging persis + provisioning TLS
   CA/`REQUIRE SSL` + GO owner + hold/drain eksternal
   terverifikasi. Plaintext phase1/pool legacy staging tetap
   residual sampai phase2 terprovisi.
4. WG MariaDB build beda (`ubu2404` docker vs `deb13u1`
   host), versi persis 11.8.9. Normalisasi body trigger
   bukan bukti semantik sendiri.
5. Kill-koneksi/ack-commit-hilang, merchant registry,
   worker E2E no-send, Shopee route owner facts, rotasi
   kredensial WG (owner), konfirmasi owner + staged gates/
   rollback readiness (butir 2–3 re-audit): NOT RUN di leg
   ini, jalur lain/owner.

Artefak leg ini: `run-a110a.sh` (`363a65db…`),
`harness-a110a.php` (`bfdd3eda…`), `gen-config-a110.py`
(`53099deb…`), `proxy.py` (`f78124ca…`), `entry.php`
(`024b34fa…`), `candidate/{env_loader,db_config}.php`
(byte-identik audit109-A), `provision-a108.py` (`399cb56c…`),
`canonical-fp.sql`, `normalize-triggers.py`,
`fetch-dev2-a110.sh`, `run1.log`/`run2.log`/`run3.log`.
