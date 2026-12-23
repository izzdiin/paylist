# Audit108 — containment fallback/kredensial + rehearsal versi persis + wrapper, minta re-audit

Menjawab re-audit audit107 PR #8 7878066769 / PR #7 7878068636.
Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Produksi tidak dimutasi; staging live tidak dimutasi (read-only
schema-only + iso disposable). Tidak ada cutover config, rotasi
kredensial, staging apply, merge, pilot, capture, replay, live
charge, atau dispatch dalam audit ini. Masing-masing butuh GO
eksplisit terpisah owner.

## A. Fallback cross-environment + insiden kredensial (a-config/)
- Kandidat fail-closed deV2 siap, belum terpasang: satu path
  `/var/www/.env` wajib, tanpa default/alternatif/process-env,
  allowlist pre-connect persis 172.20.0.1:3307/deV2/dev2_stg,
  satu call site koneksi, identitas terautentikasi
  DATABASE/CURRENT_USER/VERSION 11.4.14/port/server_id/Ssl_cipher
  diverifikasi sebelum query aplikasi. TLS mode eksplisit tanpa
  default: `require-verify` (CA terpin, verify cert, tanpa
  downgrade) atau `plaintext-staging-exception` tercatat.
  Config saat ini akan ditolak kandidat (belum ada DB_TLS_MODE)
  — disengaja; cutover wajib GO + hold + baris mode + `.bak`
  luar webroot + pengetatan .env. Gate #6/#12 tetap hard blocked
  sampai cutover itu.
- Harness disposable stub **PASS=70 FAIL=0**: missing/unreadable/
  malformed/wrong-target termasuk target produksi ditolak dengan
  nol percobaan koneksi; identitas mismatch ditolak; probe
  allowlist-output negative test secret sintetis tidak keluar.
  Jujur: validator Python + cek statis PHP; **eksekusi runtime
  PHP NOT RUN** (VM tanpa php), wajib php -l + fungsi murni di
  container iso sebelum cutover.
- Kredensial staging WG diperlakukan compromised. Proposal
  rotasi staging-only terpisah (`proposal-rotasi-wg-staging.md`):
  in-place warganet_stg@172.% menjaga definer 74 trigger, secret
  baru dibuat di box tanpa transit output agent, verifikasi auth
  baru + penolakan lama. **Belum dirotasi; butuh GO eksplisit
  terpisah, tidak menunggu seluruh MVP.** Probe berikutnya wajib
  allowlist-output, dump config mentah dilarang.

## B. Rehearsal versi/skema persis (b-rehearsal/)
Run3 **PASS=50 FAIL=0** (runner 41/0 + harness 9/0); run1 28/13
dan run2 42/6 fail tercatat, bukan bukti pass.
- Disposable WG MariaDB 11.8.9 + deV2 11.4.14 (build WG docker
  ubu2404 vs host deb13u1, versi persis; deV2 persis), schema-only
  aktual kedua staging 74 trigger tiap billing, nol INSERT/data,
  definer placeholder persis, trigger tidak dinonaktifkan.
  Fingerprint non-trigger identik staging; 74 body trigger
  semantik ternormalisasi identik (2 body hash mentah berubah
  normalisasi dump/import — plan wajib metode pin sama dua sisi).
- Pin raw vs rendered DDL terpisah tercatat; pin iso bukan pin
  staging apply (render+pin ulang nilai staging persis wajib).
- DDL: varchar preservation multiset identik di bawah trigger
  existing; qris tuple v2 94→96 tabel; marker 74→76 trigger,
  74 existing utuh. Provision locked-held → aktivasi iso,
  definer tetap terkunci, attempts dispatch 0/0.
- Hold/merchant/rematch harness 9/9: hold terikat nol kredit,
  duplikat rematch tepat 1 baris durabel terlihat, merchant
  EXPIRED-snapshot tanpa deadline route-hold durabel + duplikat
  tepat 1 baris nol kredit. Residual jujur: operator release di
  sini writer-SQL bukan CLI; duplikat sesudahnya HTTP 500 pada
  simulasi itu (ACK CLI tetap bukti audit106 scoped); cabang
  merchant yang terbukti route-hold deadline, bukan registry.

## C. Wrapper activation/recovery (c-wrapper/)
provision-a108.py koreksi sempit, harness in-memory
**36/36 PASS**: attempted dicatat sebelum unlock; --activate
wajib --gate-held + --external-hold-confirmed (flag penegasan
operator, bukan bukti hold aktual; plan final wajib keduanya);
failure/unknown/interruption → recover-park semua principal
terjangkau termasuk attempted/previously active; partial/unknown
dilaporkan jujur tanpa klaim kedua held; recover tetap mencoba
lock/drain sisanya bila satu langkah gagal, tak pernah unlock.
Bukti logika cabang kegagalan, bukan runtime MariaDB.

## Plan + gate
`staging-apply-plan-a108.md` menggantikan basis basi audit107:
identitas aktual A107 + bukti A108, snapshot rollback data/config
sesudah hold/drain sebelum DDL, smoke fixture sintetis bounded,
urutan GO terpisah: (1) rotasi WG, (2) cutover config deV2,
(3) staging apply. `gate-matrix-a108.md` memperbarui status.
Fakta owner #10–12/16 tetap outstanding sekali, worker OFF
menunggu konfirmasi owner. Backup #14 tidak diubah audit ini;
run terjadwal berikutnya dicatat pasif, cron tetap keputusan owner.

Residual sebelum GO staging apply: php-iso exec kandidat config,
GO rotasi + GO cutover config, fakta owner, hold/drain aktual
terbukti, render+pin staging persis, snapshot rollback, lalu GO
apply eksplisit. Tanpa itu nol mutasi staging.
