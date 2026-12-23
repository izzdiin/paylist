# Audit110-B — Finite MVP exit checklist + rollback readiness

Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**.
Basis: audit109 head `6bb72036`, re-audit PR #8 `7879239791` /
PR #7 `7879241407` (accept scoped, RELEASE HOLD; suite diterima
tidak di-rerun; terenkripsi lebih disukai, tanpa pengecualian
implisit). Leg ini hanya konsolidasi + verifikasi kesiapan
rollback secara dokumen/iso yang sudah ada. **Tidak ada probe
live baru di leg ini** (keadaan staging segar = NOT RUN di sini;
angka terakhir audit107 20 Des pagi + audit109 read-only).
Produksi tidak dimutasi, staging live tidak dimutasi, backup
tidak diubah (cron kebijakan owner tetap, publish STOP hanya
agent). Tanpa merge/pilot/live/capture/dispatch/aktivasi.

Urutan GO tidak bisa dilompati: **GO1 → GO2 → GO3**, masing-masing
GO eksplisit terpisah owner. Menjawab fakta owner bukan GO.
Diam/bukti iso/implementasi bukan GO.

- **GO1** rotasi kredensial staging Warganet: diambil alih owner,
  **belum terverifikasi agent** — agent tidak mengerjakan dan
  tidak mengklaim selesai.
- **GO2** cutover config fail-closed deV2: butuh hold/drain
  terverifikasi + keputusan TLS/plaintext fase 1 + GO eksplisit.
- **GO3** staging apply: butuh fakta owner #10–12/16, worker
  OFF/manual terkonfirmasi, hold/drain aktual, render+pin ulang
  staging persis (`--comments`), backup data+config sesudah
  drain, lalu GO eksplisit terpisah.

## 1. Checklist exit MVP terkonsolidasi (audit103–109)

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
| 6 | Target-version + fingerprint skema aktual | PASS scoped iso (a104 80/0; a108 rehearsal 50/0; a109 raw fp 132/0, import `--comments` 74/74 identik raw) / **aktual BLOCKED** | agent+owner | GO3 | Render+pin ulang nilai staging persis sesudah drain (pin iso bukan pin apply); drift = hard stop |
| 7 | Least-privilege composed + config runtime fail-closed | PASS scoped iso (a104 135/0; a109 config lokal 34/0, image persis 4/0, iso 37/0) / **cutover aktual NOT RUN** | owner | GO2 | Hold/drain terverifikasi + keputusan TLS (lihat §3) + GO2 eksplisit; pool legacy/direct-origin ikut ditutup di cutover |
| 8 | Receipt claims restricted | WG PASS scoped iso; v2 economic PASS scoped iso; **v2 exact receipt claim NOT RUN** | owner→agent | GO3 | Hanya bila fakta #10 menyatakan rute receipt Shopee v2 enabled; bila dikecualikan eksplisit, tutup sebagai excluded |
| 9 | Topup WG varchar + preservasi nilai | PASS scoped iso rehearsal skema aktual / **DDL aktual NOT RUN** | agent | GO3 | DDL di GO3 dengan pin raw termasuk 74 trigger + preservasi multiset terverifikasi |
| 10 | Custody g57 (pkg, rute→provider/account/target, Shopee receipt, notif/battery, antrean) | **UNKNOWN/BLOCKED** | owner | pra-GO3 | Jawaban sekali §4; tanpa secret/payload |
| 11 | Midtrans callback custody + checkout OFF | Checkout OFF terbukti segar a107/a109; custody callback **UNKNOWN** | owner | pra-GO3 | URL callback + retry + pemegang custody (tanpa keys) §4 |
| 12 | Ingress/drain aktual (tunnel/NAT/direct-origin, cara hold+drain callback+worker) | **BLOCKED** (listen 0.0.0.0 bukan bukti paparan/drain; flag gate-held bukan bukti hold) | owner | GO2+GO3 | Ekspor teredaksi + cara hold/drain yang bisa dieksekusi dan diverifikasi §4; "belum ada" = tetap BLOCKED |
| 13 | Principal/marker/sink/checkpoint aktual staging | **BLOCKED** (nol principal kandidat terpasang; model PASS iso) | agent | GO3 | Provisi terkunci GO3 + checker exact dua target sebelum aktivasi |
| 14 | Backup standby | Permission + restore arsip lama PASS scoped terpisah (a105); writer eksklusif/immutability **BLOCKED**, publish STOP hanya agent | owner | terpisah | Tidak menggerbangi GO1–3; cron kebijakan owner tetap, agent tidak mengubah backup; snapshot GO3 adalah snapshot apply tersendiri (§2), bukan penerimaan backup |
| 15 | Migrasi produksi + DDL/port produksi | **BLOCKED** | owner | sesudah GO3 | Staging GO3 lulus + GO produksi terpisah; jendela malam tidak dikejar |
| 16 | Operator/SLA manual_review + worker OFF/manual | **BLOCKED ratifikasi** (penunjukan owner+Ridwan mapan; SLA/resume/worker OFF belum terkonfirmasi) | owner | pra-GO3 | Konfirmasi sekali §4; bila notifikasi otomatis diwajibkan → uji worker no-send jadi prasyarat, worker tetap OFF sampai lulus |
| 17 | Merge/pilot/capture/release | **BLOCKED** | owner | sesudah 5–16 | Satu SHA terbukti + GO eksplisit; `release_enabled=false` sampai itu |
| 18 | Kredensial staging WG compromised (GO1) | Proposal siap (a108); rotasi **diambil alih owner, belum terverifikasi agent** | owner | GO1 | Konfirmasi status §4 (tanpa secret); verifikasi agent hanya bila owner meminta + mengizinkan probe auth read-only |
| 19 | Merchant EXPIRED/rematch park durabel+terlihat | Route-hold deadline PASS scoped iso (a108 9/9, a109 composed 63/0); registry operator **NOT RUN** | agent/owner | GO3 | Smoke fixture GO3 membuktikan antrean operator terlihat; registry tidak diklaim |
| 20 | Worker E2E no-send | **NOT RUN** (claim SQL saja) | owner→agent | pra-aktivasi worker | Tidak memblokir GO3 bila worker OFF/manual terkonfirmasi #16; memblokir penyalaan worker |
| 21 | Composed CLI release + unlock-loss recover-park | PASS scoped iso (a109 63/0; CLI aktual WG+deV2, ledger tepat 1, duplikat ACK tepat 1, recover-park 12/12) | agent | GO3 | Diulang hanya sebagai smoke fixture sintetis bounded di GO3, bukan rerun suite |
| 22 | Penutupan dua insiden terdahulu (re-audit a109) | **BLOCKED verifikasi penutupan** — belum dinyatakan tertutup oleh re-audit | owner/auditor | pra-#17 | Bukti penutupan eksplisit diterima auditor; leg ini tidak mengklaimnya |
| 23 | TLS DB staging aktual | **NOT RUN** (kandidat require-verify PASS iso; staging aktual plaintext) | owner | GO2 | Keputusan §3; plaintext fase 1 hanya pengecualian eksplisit tercatat, bukan final, bukan implisit |

Keluar staging (finite, tidak ada butir lain): GO1 terkonfirmasi
→ fakta #10–12/16 terkumpul → keputusan TLS + GO2 cutover di
bawah hold/drain → render+pin ulang + snapshot sesudah drain →
GO3 eksplisit → smoke fixture bounded lulus + restore disabled
state. Produksi/pilot/merge tetap gerbang terpisah sesudahnya.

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
| Snapshot data+config sesudah drain | Rencana a108: snapshot **data+config** sesudah hold/drain sebelum DDL (schema-only tidak memulihkan baris); `.bak` di luar webroot | **NOT RUN** — belum pernah diambil untuk apply; wajib di GO3 sebelum DDL pertama, sesudah drain terbukti, bukan sebelumnya |
| Restore dari snapshot apply | Restore iso arsip backup lama PASS (a105, arsip 18 Des) — itu bukti restore arsip, **bukan** bukti restore snapshot GO3 | **NOT RUN** untuk snapshot apply; uji restore snapshot GO3 ke iso sebelum DDL adalah prasyarat GO3 yang diusulkan leg ini |
| Urutan GO1→GO2→GO3 | GO1 owner (belum terverifikasi agent); GO2 butuh hold/drain+TLS+GO; GO3 butuh fakta+worker OFF+hold/drain aktual+pin ulang+snapshot+GO terpisah | Urutan terkunci; **nol dari tiga GO terbukti selesai** di leg ini |
| Hard stop | Drift pin/fingerprint, target ambigu/produksi, hold/drain tak terbukti, checkout ON, attempts >0, kredit ganda/hilang, P0 material → berhenti, hold dipertahankan | Aturan siap; belum pernah terpicu aktual |
| Keadaan akhir GO3 | Smoke fixture sintetis bounded (hold/duplikat/merchant park/release tepat sekali, nol dispatch, checkout OFF) lalu restore disabled state; hold eksternal tidak dilepas oleh smoke | **NOT RUN** |

Jujur belum terbukti: cutover config aktual + rollback aktualnya,
TLS staging aktual, smoke aplikasi terpasang, valid-connect image
persis 8.4.27 arm64, snapshot+restore apply, hold/drain eksternal
aktual, worker E2E, registry merchant, v2 exact receipt claim,
penutupan dua insiden. Semua NOT RUN/BLOCKED di atas, bukan PASS.

## 3. Keputusan TLS (untuk GO2)

Rekomendasi leg ini mengikuti re-audit: **require-verify**
(CA terpin, verify cert, tanpa downgrade) sebagai keadaan yang
dituju; kandidat a109 sudah menolak legacy/plaintext di fase 2
final pre-connect. Plaintext fase 1 (containment `dev2_stg`)
hanya sah bila owner menyatakannya eksplisit sebagai pengecualian
tercatat terbatas fase, dengan residual tertulis — tidak pernah
dianggap disetujui secara implisit, dan bukan keadaan final.
Provisioning CA/cert staging bila require-verify dipilih adalah
pekerjaan GO2 tersendiri sebelum cutover, bukan sesudahnya.

## 4. Konfirmasi owner SEKALI (belum dijawab — jangan diklaim)

Pertanyaan terkecil, tanpa secret (tanpa keys/token/password/
payload/isi pesan). "Belum tahu/belum ada" jawaban sah, dicatat
UNKNOWN/BLOCKED apa adanya. Menjawab bukan GO apa pun.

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
6. **TLS fase 1**: require-verify sejak GO2, atau pengecualian
   plaintext fase 1 eksplisit tercatat (dengan batas fase)?
   Tanpa jawaban eksplisit, plaintext tidak dianggap disetujui.

Sesudah jawaban terkumpul: GO2 dan GO3 tetap diminta terpisah,
per butir, dengan jendela owner. Backup tidak dibundel ke daftar
ini dan tidak diubah leg ini.
