# Audit115-C — Permintaan GO staging terbatas (bounded staging GO request)

Status **NO-GO / RELEASE HOLD, `release_enabled=false`, checkout OFF,
worker OFF/manual**. Dokumen ini **permintaan/formulir keputusan saja**:
belum ada GO yang diberikan, dan dokumen ini tidak mengotorisasi
eksekusi apa pun. Nol eksekusi/mutasi staging/produksi, nol publish
pada leg ini.

Basis: re-audit audit114 `review-7977886126.txt` (RELEASE HOLD;
perbaikan provenance + recorder diterima pada scope uji, belum masuk
kandidat final termanifest, belum terdeploy), rencana hold/drain
audit113-B, exit checklist audit111-B (GO1→GO2→GO3, masing-masing GO
eksplisit terpisah), konfirmasi owner 22 Des 2026. Suite yang sudah
diterima tidak diulang; hanya jalur terdampak + postcondition aktual
yang diverifikasi di gerbangnya.

Urutan terkunci, tidak bisa dibundel: **prasyarat §2 terbukti →
GO2 (§3) → postcondition GO2 lulus → GO3 (§4) terpisah →
postcondition GO3 lulus → kembali ke keadaan disabled/held**.
Menjawab fakta owner, menyetujui rekomendasi hold/drain, diam, atau
sukses fixture iso **bukan** GO2/GO3.

## 1. Cakupan dua GO (terpisah)

### GO2 — Cutover config fail-closed + TLS (deV2 staging saja)

Hanya: memasang pasangan config kandidat terpin pada deV2 staging
dengan **TLS DB require-verify** (CA terpin, verifikasi sertifikat,
tanpa downgrade; keputusan owner 22 Des — plaintext fase 1 tidak
dipakai dan tidak ditanyakan ulang), menutup pool legacy/direct-origin
staging deV2 dalam cutover yang sama, di bawah hold/drain yang sudah
terbukti (§2). Termasuk provisioning CA/cert staging yang dibutuhkan
sebelum cutover. Bukan GO3: tidak ada DDL apply, provisi principal,
atau aktivasi apa pun di GO2.

### GO3 — Staging apply (deV2 + staging Warganet)

Hanya, sesudah GO2 lulus: render+pin ulang nilai staging persis,
snapshot data+config sesudah drain + uji restore snapshot ke iso,
lalu apply kandidat termanifest yang sama (migrasi state-aware,
provisi principal/marker/sink/checkpoint terkunci, grant peran
terbatas termasuk recorder append-only, DDL topup WG) pada kedua
staging, smoke fixture sintetis bounded, lalu **restore disabled
state** (akun terkunci/disabled, worker tetap OFF, checkout OFF,
release OFF, hold eksternal tidak dilepas oleh smoke).

## 2. Prasyarat bersama (wajib terbukti sebelum GO terkait diminta)

1. **Kandidat final satu versi terpin.** Perbaikan provenance +
   recorder audit114 terintegrasi ke satu kandidat berversi;
   artefak/config/rendered grants terpin SHA-256 persis; delta
   terinspeksi; hanya jalur terdampak diuji di lingkungan disposable
   (termasuk: klasifikasi provider/package exact identifier +
   canonical receipt konsisten, bukan substring; bukti
   unknown/conflicting → held; recorder strict INSERT — hanya
   duplikat dedupe-unique terverifikasi yang idempoten, kegagalan
   persistensi nonduplikat nyata → non-2xx + retry dengan data asli
   utuh, tanpa hak settlement). Tanpa pin ini GO2/GO3 tidak diminta.
2. **Hold/drain aktual terbukti**, bukan rencana: demonstrasi
   audit113-B Fase 0–4 lulus matriks buktinya — ingress
   `dev2.netter.my.id` + `warganet.netter.my.id` membalas 503 +
   `Retry-After` (bukan 2xx/3xx/404/500), direct-origin staging
   (`:4600` stbjkt; `:3110`/`:3306` laptopgrt2) tertutup dari
   LAN/internet, antrean staging berhenti bergerak dan durabel
   (pending tidak dihapus, tidak di-ACK), checkout OFF segar,
   diff config hanya dua hostname staging + rule ter-tag, kontrol
   produksi normal. Satu FAIL = tetap BLOCKED, rollback rencana.
3. **Isolasi target/shared-resource terbukti per target** sebelum
   mutasi pertama: identitas host/container/DB/akun cocok pin
   (deV2 → DB iso-nya; staging WG → DB staging-nya), dan dibuktikan
   tidak menulis resource bersama produksi — DB produksi v2New
   (pengecualian D4: v2New berbagi DB produksi; staging tidak boleh
   menyentuhnya), container `v2New :4660` + MariaDB produksi
   `:3306` stbjkt, container produksi lain di laptopgrt2, tunnel/
   hostname produksi (`warga`, `bill`, `wa`, `wawarga`), callback
   Midtrans produksi, antrean/custody g57. Target ambigu, drift
   pin/fingerprint, atau hostname staging ternyata menunjuk layanan
   produksi = **hard stop**.
4. **Rollback aman siap sebelum mulai**: snapshot config yang diubah
   (ingress tunnel, ruleset firewall, `.env`/pasangan config) +
   hash, `.bak` di luar webroot; untuk GO3 snapshot data+config
   sesudah drain + restore-nya teruji ke iso sebelum DDL pertama.
   Rollback selalu fail-closed/held: perbaiki pasangan kandidat di
   bawah hold yang sama — **tidak pernah** memulihkan config lama
   ber-fallback produksi selagi ingress terbuka, tidak pernah unlock
   principal sebagai jalan keluar, tidak pernah membalas 2xx untuk
   mengosongkan antrean.
5. **Jendela waktu eksplisit** per GO (tanggal, jam mulai–selesai
   WIB, operator pelaksana + pendamping/backup Ridwan sesuai
   penunjukan owner), dicatat sebelum mulai beserta baseline hitungan
   (antrean, attempts, status checkout/release/worker).
6. **Timeout tidak membuka apa pun**: lewat jendela tanpa keputusan
   owner eksplisit → hold dipertahankan (fail-closed), worker tetap
   OFF, checkout/release tetap OFF, keadaan parsial dinyatakan
   eksplisit per hostname/box, park menunggu keputusan owner.
   Timeout tidak pernah memicu rollback-ke-fallback, pembukaan
   ingress/direct-origin, penyalaan worker, atau perpanjangan
   otomatis.

## 3. GO2 — postcondition wajib (aktual di target)

- Koneksi sukses exact-runtime terverifikasi lewat jalur
  disposable/preflight yang ada sebelum cutover (audit111 #7;
  bukan proyek infra baru).
- Config terpasang = pin persis; missing/malformed/wrong-target/
  plaintext/downgrade ditolak pre-connect (nol connect); koneksi
  sah hanya ke target staging terpin dengan TLS require-verify.
- Direct-origin/pool legacy staging deV2 tertutup; hold tetap
  terpasang; checkout OFF, `release_enabled=false`, worker OFF.
- Produksi tetangga tidak berubah (kontrol listen/log/hitungan
  agregat sebelum–sesudah identik selain baseline yang dicatat).
- Gagal/unknown/interupsi → §2.4/§2.6 (held, park), GO3 tidak
  diminta. Lulus GO2 bukan izin GO3.

## 4. GO3 — postcondition wajib (aktual di target)

- **Peran terinstal persis**: effective privileges + fingerprint
  grant kedua target cocok rendered grants terpin; recorder
  append-only minimal tanpa hak settlement; batas peran caller yang
  diizinkan terbukti, caller tak berizin ditolak; nol grant uji
  sementara tertinggal.
- **Fungsional bounded**: smoke fixture sintetis saja — hold/
  duplikat-ACK tepat sekali/merchant park terlihat di antrean
  operator/release tepat sekali, nol dispatch, checkout OFF;
  provenance: bukti honest/missing/mismatched berperilaku sesuai
  kandidat terpin, unknown/conflicting held, foreign-watch hanya
  untuk rekor yang terbukti unbound/unapplied (klaim settled/manual
  yang ada tidak dilemahkan).
- Snapshot apply + restore iso terbukti sebelum DDL; preservasi
  nilai/multiset + pin raw fingerprint (termasuk trigger, prosedur
  raw dipertahankan) cocok sesudah apply; drift = hard stop.
- Keadaan akhir: disabled state dipulihkan, worker OFF/manual,
  checkout OFF, `release_enabled=false`, hold eksternal tetap,
  pending antrean tercatat jumlahnya untuk resume terpisah.
- Produksi tidak berubah selama seluruh jendela (kontrol agregat).

## 5. Keputusan owner konkret yang tersisa (hanya ini)

Sudah diputuskan owner 22 Des dan **tidak ditanyakan ulang**: custody
g57, retry Midtrans + v2New manual, hold/drain+tutup direct-origin
disetujui sebagai rekomendasi, operator owner + backup Ridwan SLA
≤24 jam + worker OFF/manual MVP, TLS require-verify sejak GO2.

1. **Penutupan GO1**: rotasi kredensial staging Warganet dianggap
   selesai sebagai keputusan owner, tetapi penutupan insiden belum
   terverifikasi. Dibutuhkan salah satu: pernyataan owner bahwa
   auth lama sudah ditolak (ya/tidak/belum dicek, tanpa nilai
   kredensial), atau izin probe auth read-only terbatas untuk
   verifikasi agent. Tanpa itu GO1 dinyatakan belum tertutup.
2. **Penerimaan residual human-review provenance manual**: argumen
   account pada rilis manual adalah asersi operator, bukan bukti
   merchant terautentikasi independen; string tujuan yang cocok
   bukan bukti. Bila MVP manual dipertahankan, owner menerima
   residual terbatas ini secara eksplisit dengan syarat mengikat:
   sebelum setiap rilis manual, verifikasi otoritatif
   transaksi/account/nominal/order, catat referensi bukti nonsecret
   di audit yang ada, ragu = hold. Alternatifnya: mewajibkan bukti
   terautentikasi (GO3 menunggu itu). Bukan proyek registry baru.
3. **Bukti mapping callback #11** (tanpa keys): ekspor/screenshot
   teredaksi Payment Notification URL per merchant (warganet dan
   v2New terpisah, nama merchant terlihat), atau pernyataan owner
   kedua merchant satu akun Midtrans yang sama + konvensi prefix
   order_id per billing. Sampai itu ada mapping tetap
   UNKNOWN/BLOCKED dan tidak diklaim benar.
4. **Jendela + pelaksana per GO**: tanggal/jam–jam WIB GO2, siapa
   memasang hold di Cloudflare, restart terkendali untuk bukti
   durabilitas antrean (ya/tidak); jendela GO3 diminta terpisah
   sesudah postcondition GO2 dilaporkan.
5. **GO2 eksplisit**, lalu **GO3 eksplisit terpisah**, masing-masing
   menyebut cakupan §1, jendela, dan pin kandidat. Bentuk sah GO2
   misalnya: *"GO2 cutover config+TLS deV2 staging audit115,
   kandidat [SHA/manifest], jendela [tanggal jam–jam WIB], di bawah
   hold/drain terbukti, timeout = held; produksi/checkout/release/
   worker tetap OFF/tidak disentuh; GO3 tidak termasuk."* GO3
   analog dengan cakupan §1 GO3. Persetujuan rekomendasi, jawaban
   fakta, atau diam bukan GO ini.

## 6. Yang TIDAK diotorisasi dokumen/permintaan ini

Merge, pilot, produksi (termasuk DDL/port produksi, callback
handler produksi, hostname/tunnel produksi), live payment, capture/
replay, dispatch/notifikasi otomatis, penyalaan worker, aktivasi
checkout/release (`release_enabled` tetap `false`), pelepasan hold
eksternal, pembersihan antrean/fence g57 atau staging, perubahan
backup standby (#14 di luar urutan exit MVP), rotasi kredensial
selain penutupan GO1 §5.1, dan perluasan scope/backup/infrastruktur
di luar kandidat terpin. Masing-masing butuh GO/keputusan terpisah
sesudah gerbangnya; tidak ada yang tersirat dari GO2/GO3.

Residual jujur saat dokumen ini ditulis: kandidat final termanifest
belum ada, hold/drain aktual NOT RUN, TLS staging aktual NOT RUN,
mapping callback UNKNOWN/BLOCKED, penutupan GO1 belum terverifikasi.
Karena itu status tetap **NO-GO / RELEASE HOLD** sampai prasyarat §2
terbukti dan owner memberi GO eksplisit per §5.5.
