# Audit111-B — Finite MVP exit checklist terkonsolidasi

Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Basis: audit110 head `7d8d17f2`, re-audit PR #8 `7879802005` /
PR #7 `7879803778` (accept scoped integration 113/0, RELEASE
HOLD; checklist terkonsolidasi diterima pada prinsipnya).
Leg B ini hanya dokumentasi/checklist sesuai rekomendasi
auditor butir 2–4; butir 1 (asersi notifikasi deV2) adalah leg
terpisah dan statusnya tidak diklaim di sini. **Tidak ada probe
live baru di leg ini** dan tidak ada re-audit menyeluruh.
Produksi tidak dimutasi, staging live tidak dimutasi, backup
tidak diubah (cron kebijakan owner tetap, publish STOP hanya
agent). Tanpa merge/pilot/live/capture/dispatch/aktivasi.
Rotasi kredensial staging Warganet diambil alih owner.

Perubahan terhadap audit110-B hanya tiga klarifikasi berikut;
status gerbang lain tidak dinaikkan oleh leg ini:

1. Koneksi sukses exact-runtime ditandai eksplisit **NOT RUN**
   pada baris GO2 #7 (lihat §1).
2. #14 backup dinyatakan di luar urutan exit MVP dan bukan gate
   tersirat lewat rentang #17; kesiapan restore snapshot apply
   masuk GO3 (lihat #14, #17, §2).
3. Enam konfirmasi owner tertunda dikonsolidasikan sekali saja
   di §4, dengan TLS terverifikasi diutamakan sejak GO2 tanpa
   pengecualian tersirat.

Urutan GO tidak bisa dilompati: **GO1 → GO2 → GO3**, masing-masing
GO eksplisit terpisah owner. Menjawab fakta owner bukan GO.
Diam/bukti iso/implementasi bukan GO. Persetujuan eksplisit
terpisah per GO dan postcondition aktual pada target tetap
wajib; sukses fixture iso bukan penerimaan deployment dan tidak
menggantikan postcondition aktual.

- **GO1** rotasi kredensial staging Warganet: diambil alih owner,
  **belum terverifikasi agent** — agent tidak mengerjakan dan
  tidak mengklaim selesai.
- **GO2** cutover config fail-closed deV2: butuh koneksi sukses
  exact-runtime terverifikasi sebelum cutover lewat
  disposable/preflight (#7, kini **NOT RUN**), hold/drain
  terverifikasi, keputusan TLS (terverifikasi diutamakan sejak
  GO2, §3), lalu GO eksplisit terpisah.
- **GO3** staging apply: butuh fakta owner #10–12/16, worker
  OFF/manual terkonfirmasi, hold/drain aktual, render+pin ulang
  staging persis (`--comments`, prosedur raw fingerprint
  dipertahankan), snapshot data+config sesudah drain +
  kesiapan restore snapshot teruji ke iso di bawah proteksi
  disepakati, lalu GO eksplisit terpisah dan postcondition
  aktual (batas role terinstal + smoke caller yang diizinkan).

## 1. Checklist exit MVP terkonsolidasi (audit103–110)

PASS scoped = terbukti iso/disposable pada scope tertulis dan
diterima re-audit; bukan bukti target aktual, bukan GO.
Pemilik = siapa yang harus memutuskan/menyediakan berikutnya.

| # | Gerbang | Status bukti | Pemilik | GO | Prasyarat persis berikutnya |
|---|---|---|---|---|---|
| 1 | R1 hash tuple candidates | PASS scoped iso (a103–106 diterima) | agent | — | Regresi terarah saja bila kode/role berubah; tidak rerun |
| 2 | R2 poisoning watch / anchor prosedur | PASS scoped iso | agent | — | Custody principal = fakta #10 |
| 3 | Paritas v2 duplicate-ACK + revoke raw-key | PASS scoped iso | agent | GO3 | Ulang hanya sebagai postcondition provisi aktual GO3 |
| 4 | Suite satu kandidat composed | PASS scoped iso (a105 91/0, a106 109/0 diterima) | agent | — | Hanya jalur terdampak bila berubah |
| 5 | M1 migrasi state-aware + entrypoint terkunci | PASS scoped iso (a103 71/0; a107 entrypoint 41/0; a108 wrapper 36/36 logika) | agent | GO3 | Render+pin sebelum mutasi pertama di GO3; akun terkunci sampai postcondition dua target |
| 6 | Target-version + fingerprint skema aktual | PASS scoped iso (a104 80/0; a108 rehearsal 50/0; a109 raw fp 132/0, import `--comments` 74/74 identik raw) / **aktual BLOCKED** | agent+owner | GO3 | Render+pin ulang nilai staging persis sesudah drain (pin iso bukan pin apply); drift = hard stop; prosedur raw fingerprint yang berlaku dipertahankan apa adanya saat apply |
| 7 | Least-privilege composed + config runtime fail-closed | PASS scoped iso (a104 135/0; a109 config lokal 34/0, image persis 4/0, iso 37/0) / **cutover aktual NOT RUN; koneksi sukses exact-runtime (PHP 8.4.27 arm64 valid-connect) NOT RUN** | owner | GO2 | Sebelum cutover: verifikasi koneksi sukses exact-runtime lewat jalur disposable/preflight yang sudah ada, bukan proyek infra baru; lalu hold/drain terverifikasi + keputusan TLS (lihat §3) + GO2 eksplisit; pool legacy/direct-origin ikut ditutup di cutover. Batas role yang benar-benar terinstal diverifikasi sebagai postcondition provisi GO3 (#13/#3) dan smoke caller yang diizinkan pada smoke fixture bounded GO3 (#21) — gate existing masing-masing, bukan gate baru; sukses fixture iso bukan penerimaan deployment |
| 8 | Receipt claims restricted | WG PASS scoped iso; v2 economic PASS scoped iso; **v2 exact receipt claim NOT RUN** | owner→agent | GO3 | Hanya bila fakta #10 menyatakan rute receipt Shopee v2 enabled; bila dikecualikan eksplisit, tutup sebagai excluded |
| 9 | Topup WG varchar + preservasi nilai | PASS scoped iso rehearsal skema aktual / **DDL aktual NOT RUN** | agent | GO3 | DDL di GO3 dengan pin raw termasuk 74 trigger + preservasi multiset terverifikasi |
| 10 | Custody g57 (pkg, rute→provider/account/target, Shopee receipt, notif/battery, antrean) | **UNKNOWN/BLOCKED** | owner | pra-GO3 | Jawaban sekali §4; tanpa secret/payload |
| 11 | Midtrans callback custody + checkout OFF | Checkout OFF terbukti segar a107/a109; custody callback **UNKNOWN** | owner | pra-GO3 | URL callback + retry + pemegang custody (tanpa keys) §4 |
| 12 | Ingress/drain aktual (tunnel/NAT/direct-origin, cara hold+drain callback+worker) | **BLOCKED** (listen 0.0.0.0 bukan bukti paparan/drain; flag gate-held bukan bukti hold) | owner | GO2+GO3 | Ekspor teredaksi + cara hold/drain yang bisa dieksekusi dan diverifikasi §4; "belum ada" = tetap BLOCKED |
| 13 | Principal/marker/sink/checkpoint aktual staging | **BLOCKED** (nol principal kandidat terpasang; model PASS iso) | agent | GO3 | Provisi terkunci GO3 + checker exact dua target sebelum aktivasi |
| 14 | Backup standby | Permission + restore arsip lama PASS scoped terpisah (a105); writer eksklusif/immutability **BLOCKED**, publish STOP hanya agent | owner | di luar urutan exit MVP | Bukan bagian urutan exit MVP dan bukan gate tersirat bagi GO1–GO3 maupun #17 (rentang #17 mengecualikannya secara eksplisit); keputusan backup terdahulu dipertahankan, cron kebijakan owner tetap, agent tidak mengubah backup; snapshot GO3 adalah snapshot apply tersendiri (§2), bukan penerimaan backup standby |
| 15 | Migrasi produksi + DDL/port produksi | **BLOCKED** | owner | sesudah GO3 | Staging GO3 lulus + GO produksi terpisah; jendela malam tidak dikejar |
| 16 | Operator/SLA manual_review + worker OFF/manual | **BLOCKED ratifikasi** (penunjukan owner+Ridwan mapan; SLA/resume/worker OFF belum terkonfirmasi) | owner | pra-GO3 | Konfirmasi sekali §4; bila notifikasi otomatis diwajibkan → uji worker no-send jadi prasyarat, worker tetap OFF sampai lulus |
| 17 | Merge/pilot/capture/release | **BLOCKED** | owner | sesudah 5–13, 15–16 (**#14 dikecualikan eksplisit**) | Satu SHA terbukti + GO eksplisit terpisah + postcondition aktual; `release_enabled=false` sampai itu. #14 backup di luar urutan exit MVP, jadi tidak menjadi prasyarat #17 lewat rentang nomor |
| 18 | Kredensial staging WG compromised (GO1) | Proposal siap (a108); rotasi **diambil alih owner, belum terverifikasi agent** | owner | GO1 | Konfirmasi status §4 (tanpa secret); verifikasi agent hanya bila owner meminta + mengizinkan probe auth read-only |
| 19 | Merchant EXPIRED/rematch park durabel+terlihat | Route-hold deadline PASS scoped iso (a108 9/9, a109 composed 63/0); registry operator **NOT RUN** | agent/owner | GO3 | Smoke fixture GO3 membuktikan antrean operator terlihat; registry tidak diklaim |
| 20 | Worker E2E no-send | **NOT RUN** (claim SQL saja) | owner→agent | pra-aktivasi worker | Tidak memblokir GO3 bila worker OFF/manual terkonfirmasi #16; memblokir penyalaan worker |
| 21 | Composed CLI release + unlock-loss recover-park | PASS scoped iso (a109 63/0; CLI aktual WG+deV2, ledger tepat 1, duplikat ACK tepat 1, recover-park 12/12) | agent | GO3 | Diulang hanya sebagai smoke fixture sintetis bounded di GO3, bukan rerun suite |
| 22 | Penutupan dua insiden terdahulu (re-audit a109) | **BLOCKED verifikasi penutupan** — belum dinyatakan tertutup oleh re-audit | owner/auditor | pra-#17 | Bukti penutupan eksplisit diterima auditor; leg ini tidak mengklaimnya |
| 23 | TLS DB staging aktual | **NOT RUN** (kandidat require-verify PASS iso; staging aktual plaintext) | owner | GO2 | TLS terverifikasi diutamakan sejak GO2 (§3); plaintext fase 1 hanya pengecualian eksplisit tercatat, bukan final, bukan implisit/tersirat |

Keluar staging (finite, tidak ada butir lain): GO1 terkonfirmasi
→ fakta #10–12/16 terkumpul → verifikasi koneksi sukses
exact-runtime (#7, masih NOT RUN) lewat disposable/preflight →
keputusan TLS + GO2 cutover di bawah hold/drain → render+pin
ulang + snapshot sesudah drain + kesiapan restore snapshot →
GO3 eksplisit → postcondition aktual (batas role terinstal,
smoke caller yang diizinkan, smoke fixture bounded) lulus +
restore disabled state. #14 backup standby berada di luar
urutan ini. Fitur kondisional (#8 rute receipt Shopee v2,
#20 worker/notifikasi otomatis, dan sejenisnya) tetap
dikecualikan/off kecuali owner mewajibkannya secara eksplisit;
bila diwajibkan, uji terkaitnya menjadi prasyarat pada gate
existing yang menaunginya, bukan tambahan re-audit menyeluruh.
Produksi/pilot/merge tetap gerbang terpisah sesudahnya.

## 2. Rollback readiness — terverifikasi vs belum

Prinsip mengikat: rollback **fail-closed/held**. Tidak pernah
memulihkan pasangan config lama ber-fallback produksi selagi
ingress terbuka; tidak pernah unlock principal sebagai jalan
keluar; kegagalan/unknown/interupsi = hold dipertahankan +
recover-park + partial dinyatakan eksplisit, atau park menunggu
keputusan owner.

| Aspek | Bukti yang ada | Status |
|---|---|---|
| Config rollback fail-closed | Kandidat a109: fase/role silang, missing/malformed/wrong-target ditolak pre-connect nol-connect (lokal 34/0, iso 37/0); rollback = perbaiki `.env`/pasangan kandidat di bawah hold sama, bukan restore fallback produksi | PASS scoped iso; **cutover+rollback aktual NOT RUN** (menunggu GO2) |
| Recover-park principal | a107 entrypoint 41/0 (park per billing tanpa unlock, rc=3 partial eksplisit, drain sesi); a108 wrapper 36/36 (attempted dicatat sebelum unlock, failure→park semua terjangkau); a109 unlock-loss DB nyata recover-park + aktivasi ulang sukses | PASS scoped iso/logika; **kegagalan jaringan nyata NOT RUN** |
| Rollback-park migrasi | a103–106: cabut SELECT view + EXECUTE prosedur (bukan view/grant lama), rerun pulih ACK 200 ledger tetap 1 | PASS scoped iso |
| Snapshot data+config sesudah drain | Rencana a108: snapshot **data+config** sesudah hold/drain sebelum DDL (schema-only tidak memulihkan baris); `.bak` di luar webroot | **NOT RUN** — belum pernah diambil untuk apply; wajib di GO3 sebelum DDL pertama, sesudah drain terbukti, bukan sebelumnya. Ini snapshot apply GO3, terpisah dari #14 backup standby yang di luar urutan exit MVP |
| Kesiapan restore snapshot apply | Restore iso arsip backup lama PASS (a105, arsip 18 Des) — itu bukti restore arsip, **bukan** bukti restore snapshot GO3 | **NOT RUN** untuk snapshot apply; kesiapan restore snapshot masuk **GO3** di bawah proteksi yang sudah disepakati (hold/drain terbukti, fail-closed/held, snapshot data+config sesudah drain, `.bak` di luar webroot, hard stop bila drift/ambigu): uji restore snapshot GO3 ke iso sebelum DDL pertama, dan kegagalan/unknown = hold dipertahankan, DDL tidak jalan |
| Urutan GO1→GO2→GO3 | GO1 owner (belum terverifikasi agent); GO2 butuh exact-runtime valid-connect (NOT RUN)+hold/drain+TLS+GO terpisah; GO3 butuh fakta+worker OFF+hold/drain aktual+pin ulang+snapshot+GO terpisah | Urutan terkunci; **nol dari tiga GO terbukti selesai** di leg ini |
| Hard stop | Drift pin/fingerprint, target ambigu/produksi, hold/drain tak terbukti, checkout ON, attempts >0, kredit ganda/hilang, P0 material → berhenti, hold dipertahankan | Aturan siap; belum pernah terpicu aktual |
| Keadaan akhir GO3 | Smoke fixture sintetis bounded (hold/duplikat/merchant park/release tepat sekali, nol dispatch, checkout OFF) lalu restore disabled state; hold eksternal tidak dilepas oleh smoke | **NOT RUN** |

Jujur belum terbukti: cutover config aktual + rollback aktualnya,
TLS staging aktual, smoke aplikasi terpasang, valid-connect image
persis 8.4.27 arm64, snapshot+restore apply, hold/drain eksternal
aktual, worker E2E, registry merchant, v2 exact receipt claim,
penutupan dua insiden. Semua NOT RUN/BLOCKED di atas, bukan PASS.

## 3. Keputusan TLS (untuk GO2)

Rekomendasi leg ini mengikuti re-audit: **TLS terverifikasi
(require-verify: CA terpin, verify cert, tanpa downgrade) sejak
GO2** sebagai keadaan yang diutamakan; kandidat a109 sudah
menolak legacy/plaintext di fase 2 final pre-connect. Plaintext
fase 1 (containment `dev2_stg`) hanya sah bila owner
menyatakannya eksplisit sebagai pengecualian tercatat terbatas
fase, dengan residual tertulis — tidak pernah dianggap
disetujui secara implisit/tersirat, dan bukan keadaan final.
Tanpa jawaban eksplisit pada konfirmasi §4 butir 6, tidak ada
pengecualian plaintext. Provisioning CA/cert staging bila
require-verify dipilih adalah pekerjaan GO2 tersendiri sebelum
cutover, bukan sesudahnya.

## 4. Enam konfirmasi owner tertunda — dikonsolidasikan SEKALI

Daftar ini adalah satu-satunya permintaan konfirmasi owner
terkonsolidasi untuk exit MVP (belum dijawab — jangan diklaim
sudah); butir yang sama tidak ditanyakan ulang di tempat lain,
baris checklist hanya merujuk ke sini. Pertanyaan terkecil,
tanpa secret (tanpa keys/token/password/payload/isi pesan).
"Belum tahu/belum ada" jawaban sah, dicatat UNKNOWN/BLOCKED apa
adanya. Menjawab bukan GO apa pun.

1. **GO1 rotasi staging WG**: sudah selesai, sedang berjalan,
   atau belum? Bila selesai: tanggal/jam + apakah auth lama
   sudah ditolak (ya/tidak/belum dicek). Tanpa nilai kredensial.
2. **#10 custody g57**: package persis GoPay Merchant /
   ShopeePay Merchant / myBCA; 4 rute aktif (provider + label
   account/merchant + target warganet/v2New/recorder-only);
   rute receipt Shopee ke billing mana + enabled/dikecualikan
   di MVP; akses notifikasi aktif? battery optimisation
   dikecualikan? jumlah+status antrean kini.
3. **#11 Midtrans**: URL callback terdaftar merchant warganet
   dan v2New (URL saja); retry callback aktif/horizon; pemegang
   custody keys (nama/peran saja).
4. **#12 ingress/drain**: hostname tunnel → service lokal untuk
   staging WG + deV2 (teredaksi, tanpa token); port-forward/NAT
   ke host staging + pembatasan direct-origin; cara memasang
   hold eksternal + drain (siapa, lewat apa, callback+worker
   ikut ter-drain bagaimana) — atau nyatakan belum ada.
5. **#16 operator/worker**: kesiapan owner+Ridwan SLA ≤24 jam
   manual_review (atau koreksi persis); prosedur resume/eskalasi
   + kapan Ridwan mengambil alih; konfirmasi worker/dispatch
   OFF + tindak lanjut manual untuk MVP — atau nyatakan
   notifikasi otomatis wajib (konsekuensi: uji no-send jadi
   prasyarat, worker tetap OFF sampai lulus).
6. **TLS sejak GO2**: TLS terverifikasi (require-verify) sejak
   GO2 — pilihan yang diutamakan — atau pengecualian plaintext
   fase 1 eksplisit tercatat (dengan batas fase + residual)?
   Tanpa jawaban eksplisit, plaintext tidak dianggap disetujui;
   tidak ada pengecualian tersirat.

Sesudah jawaban terkumpul: persetujuan GO2 dan GO3 tetap
diminta eksplisit dan terpisah, per butir, dengan jendela owner,
dan postcondition aktual pada target (termasuk batas role
terinstal, smoke caller yang diizinkan, pin raw fingerprint,
kesiapan restore snapshot GO3) tetap wajib diverifikasi —
jawaban owner maupun sukses fixture iso tidak menggantikannya.
#14 backup tidak dibundel ke daftar ini, berada di luar urutan
exit MVP, dan tidak diubah leg ini. Laporan berikutnya hanya
perubahan pada checklist exit finite ini, bukan paket bukti
omnibus baru dan bukan re-audit menyeluruh.
