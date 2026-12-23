# Audit91 bagian anchor — freshness recovery, staging saja

Status: **PASS staging terisolasi bagian anchor; keseluruhan
Paylist tetap NO-GO/HOLD, RELEASE HOLD.** Bukan izin merge/
release/deploy/pilot/membuka jendela, bukan GO. Produksi,
deV2 live, dan device tidak disentuh; tidak publish/post.
Menjawab re-audit audit90 `review-7839601958.txt` poin 2
saja. Basis patch: tree final audit90 (authority
`14400098…4025` kedua tree, containment bayarQR
`c0acb170…c98c`, paylist `58436176…832bf4`).

Hasil run 18 Des 2026 19:09–19:13 WIB laptopgrt2:
runner 6/0 + harness 65/0 (total 71/0), cleanup
container/network/secret iso sisa 0
(`audit91-anchor-run1.log`). Percobaan pertama berhenti
sebelum DB karena subnet iso 172.26 bentrok network bagian
lain; diganti 172.28.0.0/16, bukan temuan kode.

## Celah audit90 yang ditutup

Audit90 `journal-reconcile` memanggil anchor verify dengan
`allowMissing=true, allowBehind=true`, lalu menulis anchor
baru sesudah scan divergensi DB lulus, tanpa mewajibkan
`release_enabled=false`. Journal yang dipotong in-place ke
prefix valid + anchor hilang, dengan reservasi/keputusan
journal-only yang belum jadi marker DB, menghasilkan rantai
valid dan scan lulus — reconcile memberkati head lama.
Scan DB tidak pernah membuktikan freshness.

## Perubahan kode (4 berkas, patch `audit91-anchor.patch`)

Build reproduksibel `build-audit91-anchor.py` (assert hash
basis + jumlah penggantian) dari final audit90 menghasilkan
authority `b37b2786…d2d85` (kedua tree identik),
containment bayarQR `dc0729fe…ad43`, paylist
`707f0d3b…baa5`. Harness menguji tree final komposit
audit91 yang memuat patch anchor ini (hash persis tercatat
di log run), bukan tree anchor-saja.

1. **Provisioning satu kali vs recovery established dipisah
   total** lewat config `journal_anchor_provisioned`
   (bool; absen = belum provisioning, config A89/A90 lama;
   non-bool = BLOCK):
   - `--journal-anchor-provision`: hanya flag belum true
     DAN anchor absen. Anchor sudah ada (exact/behind/
     ahead/korup) = ditolak, tidak ditulis ulang.
   - `--journal-anchor-recover`: hanya flag `true` terpin
     owner DAN anchor missing/behind/corrupt. Anchor exact
     = tidak diperlukan, tidak ditulis ulang; ahead/
     diverged = BLOCK tail-loss, repair dilarang
     memberkati prefix terpotong.
   - `release_enabled=true` tanpa flag `true` = BLOCK di
     jalur release (config tanpa `allow_disabled`).
     Reconcile read-only, backup, dan repair disabled
     tetap tersedia untuk diagnosis/provisioning.
   - Init genesis: anchor yatim sebelum genesis terpin
     atau flag `true` dengan genesis belum terpin = BLOCK;
     owner pin `journal_identity` + `lock_identity` +
     `journal_anchor_provisioned=true` sebelum enable.
2. **Reconcile read-only murni.** `--journal-reconcile`
   (operator/backup CLI) melaporkan `anchor_status`
   exact|missing|behind|ahead|diverged|corrupt + seq/head
   journal dan anchor + scan divergensi, dan tidak pernah
   menulis journal/anchor/config/DB. Missing/behind/corrupt
   tetap di-scan untuk diagnosis, tetapi scan lulus tidak
   memberkati freshness: hasil BLOCK_JOURNAL_STALE.
   `--journal-identity` juga read-only, boleh release
   disabled, melaporkan status yang sama.
   `allowMissing`/`allowBehind` dihapus dari kode; verify
   strict hanya anchor persis tail.
3. **Anchor repair wajib disabled + trusted record.**
   Provision/recover hanya CLI operator (backup/web
   ditolak), `release_enabled=false` sebelum repair dan
   dicek ulang di bawah lock bersama digest config + flag,
   `--trusted-recorded-seq` + `--trusted-recorded-head`
   wajib persis tail journal, divergensi tuntas lulus.
   Tanpa trusted, trusted tertinggal, atau trusted di
   depan journal (tail-loss) = BLOCK tanpa re-anchor,
   journal+anchor dipreservasi. Anchor korup dikarantina
   (`.corrupt-<ts>-<pid>`), tidak ditimpa diam-diam.
   Gagal tulis anchor = BLOCK, journal utuh, release tetap
   disabled, retry repair yang sama sesudah sebab
   diperbaiki. Provenance establishment (via/aktor/waktu/
   trusted seq/head) tercatat di anchor dan dipertahankan
   lintas append; informasional, bukan bukti freshness.
4. **Restore freshness diperketat.** Restore tetap operator
   + `release_enabled=false`. Trusted record yang disuplai
   wajib persis tail kandidat. Tanpa anchor sah
   (hilang/korup), restore wajib trusted record independen
   persis kandidat — termasuk saat journal aktif masih
   valid (sebelumnya anchor hilang diterima). Dengan anchor
   sah, aturan lama tetap: kandidat memuat anchor head;
   journal aktif hilang/korup wajib kandidat persis anchor.
   Anchor korup dikarantina sebelum anchor hasil restore
   ditulis; gagal verifikasi/tulis anchor post-swap = BLOCK,
   release tetap disabled, bukti dipreservasi, ulangi
   restore kandidat+trusted yang sama atau anchor-recover.
5. **Backup = trusted record hanya bila dicatat terpisah.**
   Manifest backup kini membawa `trusted_record`
   {seq, head_sha256, source} yang divalidasi persis
   seq/head manifest bila ada. Anchor+backup yang disalin
   dari snapshot basi yang sama tidak membuktikan freshness
   satu sama lain: seq/head manifest wajib dicatat off-host
   terpisah dari snapshot journal+anchor (mis. catatan
   identity/manifest di host lain saat sehat) dan itulah
   yang diatestasi operator sebagai trusted record.
   Backup tetap wajib anchor exact; backup dari journal
   belum terverifikasi freshness ditolak.

Tidak ada registry receipt umum baru; tidak ada DDL.

## Bukti harness iso (laptopgrt2)

Topologi: network baru `a91a-net` 172.28.0.0/16, container
`a91a-db` MariaDB 10.11.14 TLS server_id 9101 dua skema
sintetis `a91_wg_iso`/`a91_v2_iso`, `a91a-exec` tree audit89
dioverlay final komposit audit91 teruji (authority
`3a507f5a…d2d85` kedua tree, containment bayarQR
`ac383020…e2a4`, paylist `86795185…c119`; hash persis di
log). Operator uid1000, backup uid1001, web uid1002/gid1006
di luar grup authority gid1005, direktori authority 0770,
config 0640, journal/lock/anchor 0660. Secret acak per run
tidak dicetak, dibuang cleanup terverifikasi sisa 0.

Skenario yang diuji: provisioning (recover ditolak flag
belum true, tanpa/wrong trusted BLOCK, backup/web ditolak,
enabled BLOCK, gagal tulis anchor BLOCK lalu PASS, provision
ulang ditolak, release BLOCK sebelum pin flag); established
lost anchor + truncasi in-place prefix valid sesudah
reservasi journal-only R2 (inode terpin sama): reconcile
read-only BLOCK tanpa re-anchor, recover enabled/tanpa
trusted/trusted seq2 di depan prefix BLOCK, provision ulang
ditolak, retry konflik origin R2 ditolak journal utuh,
restore stale/tanpa trusted BLOCK, restore segar persis
trusted PASS karantina prefix; anchor behind dari gagal
tulis anchor sesudah append durabel (enabled/tanpa/wrong
trusted/gagal tulis BLOCK, recover PASS); anchor korup
(reconcile BLOCK, recover karantina+PASS); anchor ahead
truncasi (recover BLOCK, restore persis anchor+trusted
PASS); gagal tulis temp restore BLOCK journal utuh;
lock-loss inode baru saat release OFF (reconcile/repair/
identity BLOCK, lock asli dipulihkan PASS); invarian
918/919/920 kedua skema, provenance dipertahankan append.

## Runbook operator (release OFF)

1. Anchor hilang/tertinggal/korup atau lock hilang:
   set `release_enabled=false` (destination toggle bukan
   pengganti), jangan enable, jangan hapus journal/anchor/
   lock, jangan init genesis ulang.
2. Diagnosis read-only: `--journal-reconcile` +
   `--journal-identity` (operator/backup). Catat
   `anchor_status`, seq/head journal+anchor. Head yang
   dibaca sesudah insiden dari journal yang mungkin
   terpotong BUKAN trusted record.
3. Ambil trusted recorded head/seq dari catatan independen
   off-host yang dibuat saat sehat (manifest backup
   terpisah / catatan identity). Tidak ada catatan =
   BLOCK, eskalasi owner; jangan mengarang dari journal
   saat ini.
4. Provisioning satu kali (flag belum true, anchor absen):
   `--journal-anchor-provision --actor=<operator>
   --trusted-recorded-seq=N --trusted-recorded-head=SHA`,
   lalu owner pin `journal_anchor_provisioned=true`,
   reconcile read-only PASS, keputusan enable terpisah.
5. Recovery established (flag true, missing/behind/corrupt):
   `--journal-anchor-recover` dengan trusted yang sama.
   Trusted di depan journal / anchor ahead = tail-loss:
   jangan repair; restore backup persis anchor/trusted
   (`--journal-restore=<path> --trusted-recorded-*`),
   re-pin `journal_identity`, reconcile read-only PASS.
6. Gagal tulis anchor/restore: release tetap OFF, perbaiki
   sebab (izin/direktori authority 0770 grup authority,
   ruang disk), ulangi operasi yang sama dengan trusted
   yang sama; bukti karantina/temp gagal dipreservasi.
7. Lock hilang/diganti: release OFF, pastikan tidak ada
   proses eksekutor berjalan, jangan buat/pin lock baru
   diam-diam; pulihkan berkas lock asli terpin atau
   eskalasi owner untuk re-pin identitas lock sesudah
   verifikasi tidak ada writer bersamaan, lalu reconcile
   read-only PASS sebelum keputusan enable.

## Residual

- Provenance trusted record bersifat prosedural: kode
  memaksa atestasi eksplisit operator + disabled +
  divergensi + provenance tercatat, tetapi tidak bisa
  membuktikan head yang disuplai benar-benar berasal dari
  catatan independen, bukan dibaca dari journal terpotong
  saat insiden. Runbook di atas adalah kontrolnya; anchor
  behind (crash sesudah append) trusted-nya dari catatan
  pemanggil reservasi/reconcile + divergensi.
- Provisi OS produksi (user/group/pool web, direktori
  authority, pencatatan trusted record off-host berkala,
  backup journal off-host) belum ada — Fase 1 sesudah GO.
  Config komposit/produksi wajib
  `journal_anchor_provisioned=true` sesudah provisioning,
  selain itu release BLOCK by design.
- Marker legacy 85/86, scan snapshot konsisten, dan
  gerbang F0 lain di luar bagian anchor ini.
