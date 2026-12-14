# Audit57 (Pekerja D) — Fenced rollback + start_by + Tripay staging + rencana containment

**Tanggal:** 14 Desember 2026, ±21:16–21:36 WIB. **Status: PARTIAL /
RELEASE HOLD.** Staging saja: deV2 stbjkt :4600, warganet
laptopgrt2 :3110. Produksi tidak diakses/diubah/diinspeksi (D30
ditolak); kunci Tripay **tidak dirotasi** (belum otorisasi owner);
tidak ada publish/posting. Log 918/919/920 kedua billing
dilestarikan `logged`, `applied_at` NULL, amount NULL awal–akhir.
Acuan: audit ChatGPT PR #8 `7699301415`, bukti `audit56*.md`.
Rencana containment produksi terpisah: `audit57-containment.md`.

## 1) Fenced rollback — dirancang + diuji staging kedua billing

Masalah audit56: rehearsal rollback hanya membuktikan hash berkas
`.bak` cocok; kode lama yang dipasang ulang mengabaikan klaim
per-event/tombstone baru dan bisa settle/reuse kode secara tidak
aman. Perbaikan: **fence generasi writer yang ditegakkan DB**,
bukan sekadar prosedur.

**Desain.** Tabel singleton `paylist_writer_fence`
(`min_writer_version`, `fence_epoch`) + trigger BEFORE UPDATE
invoice (`payment` warganet / `proforma` deV2) untuk transisi
`→PAID` dan perubahan `kode_unik`, serta BEFORE DELETE pada klaim
per-event, `paylist_code_tombstone`, dan
`paylist_legacy_tombstone_total`. Bila fence dinaikkan
(`min_writer_version>=2`) dan sesi tidak menyetel
`@paylist_writer_version` ≥ fence, trigger `SIGNAL 45000
FENCED-ROLLBACK`. Kode lama tidak pernah menyetel variabel itu
(terverifikasi grep berkas `.bak` audit56: 0 kemunculan), jadi
writer lama ditolak DB walau berkasnya terpasang. Writer baru
generasi 2 menyetelnya di pintu masuk: warganet
`paylist_apply_payment`, `paylist_match_notification`,
`paylist_rematch_log`, `warganet_alokasi_kode_unik`,
`status-handler.php`, `Tripay::callBack`; deV2
`qris_apply_payment`, `qris_match_notification`,
`qris_rematch_log`, `qris_alokasi_kode_unik`.

**Prosedur rollback terfence:** (1) naikkan fence
`min_writer_version=2, fence_epoch+1` **sebelum** berkas lama
dipasang; (2) berkas lama boleh dipasang untuk diagnosis baca,
tetapi settlement/ubah kode/hapus klaim-tombstone ditolak DB;
(3) pemulihan tulisan hanya lewat forward fix generasi ≥ fence;
(4) menurunkan fence adalah keputusan operator tercatat, bukan
langkah rollback rutin; rollback DB menghapus klaim/tombstone
dilarang. Aktivasi steady-state `min=2` permanen menunggu
inventaris writer lengkap (manual finance, checkout lain, cron)
agar writer sah yang belum generasi 2 tidak tertolak mendadak —
sesudah uji, fence dikembalikan `min=1`, epoch tetap 1, trigger
tetap terpasang dan tidak aktif pada `min=1`.

**Deploy staging:** assert hash sebelum = final audit56 (abort
bila berubah), backup `.bak` di luar webroot
`backup-audit57-20261214/` kedua host, `php -l` bersih, mode 644,
smoke root 302 + notify GET 405 kedua billing. Hash sesudah
warganet apply `b5b5fc0f…`, match `9dbe90cd…`, alloc
`a03322c3…`, status-handler `6fe6fcba…`, callback `5e872589…`,
Tripay `b17c6e3e…`, `.htaccess` `004fd243…`; deV2 apply
`bb42edb6…`, match `fcff5311…`, `.htaccess` `8c600f06…`.
Catatan bersamaan: sesudah deploy saya, pekerja audit57 lain
mengubah `paylist_apply.php` warganet (akhir `c9f6a3f9…`) dan
hitungan tombstone/spent warganet bergerak 2→3 / 45→47 oleh
pekerjaan mereka; tidak ditimpa, provenance-nya bukan saya.

**Uji (`a57-fence-harness.php`, fixture sintetis dibersihkan):**
**warganet 13 PASS / 0 FAIL, deV2 13 PASS / 0 FAIL.** Fence
dinaikkan min=2 epoch=1, lalu writer lama (sesi tanpa variabel,
persis sesi kode lama): UPDATE `→PAID` **ditolak**, ubah
`kode_unik` **ditolak**, DELETE klaim per-event **ditolak**,
DELETE tombstone **ditolak** — semuanya `FENCED-ROLLBACK`, state
invoice/klaim/tombstone utuh. Writer generasi 2: ubah kode dan
UPDATE PAID lolos. Hitungan klaim/tombstone kembali baseline
(warganet 55/2/2, deV2 73/2/2 saat uji), 918/919/920 identik.
Batasan jujur: writer lama diuji pada predikat SQL persis yang
dieksekusi kode lama, bukan menjalankan berkas apply lama utuh;
trigger menjaga transisi PAID/kode dan hapus klaim/tombstone,
bukan setiap INSERT pemasukan/manual — inventaris writer itu
syarat aktivasi steady-state di atas.

## 2) start_by — ukur default di bawah beban sintetis + pemulihan

Tanpa override 120 detik harness audit56: job stub
`a44stub` lewat `prl_run_job` default (`start_by = now+20`) di
laptopgrt2 (2 CPU, RAM 1,8 GB), intent+flock single-writer,
fence/ack normal. Anak mulai = `start_by − sisa jendela`.

| Fase | Hasil | Wall | Anak mulai sesudah start_by ditetapkan | Load |
|---|---|---|---|---|
| idle ×2 | rc 0, fence absen | 5,0 / 4,9 dtk | 3 / 3 dtk | 1,9–2,0 |
| beban bebas ×2 (4 CPU hog + ±500 MB, tak terisolasi) | rc 0 | 7,2 / 6,6 dtk | 4 / 3 dtk | 2,9–3,2 |
| beban terisolasi ×2 (`systemd-run CPUQuota=100% MemoryMax=512M`) | rc 0 | 13,4 / 9,9 dtk | 6 / 5 dtk | 7,1–8,1* |

\* Fase terisolasi terkontaminasi beban pekerja bersamaan (load
naik terus, harness audit57 lain berjalan), jadi angka itu bukan
bukti isolasi memperlambat; yang terbukti: default 20 detik
lolos 6/6 pada beban sintetis ini dengan sisa jendela ≥14 detik,
tetapi audit56 membuktikan 39 detik saat build webapp Hermes
(RSS ±1,1 GB, load 8,14) — default **belum** terbukti cukup untuk
beban terburuk nyata. Kejadian jujur selama pengukuran: dua
percobaan awal stub ditolak allowlist supervisor (path/nama
salah) dan satu SSH putus meninggalkan fence kotor gen6159;
semuanya dipulihkan `clear-verify` operator tercatat (stub tanpa
efek, job exited), fence+intent akhir absen. Itu juga bukti
pemulihan aman yang ada sekarang: manual, bukan otomatis.

**Rancangan (belum diterapkan ke run-lib bersama):** (a) isolasi
beban — build/Hermes di scope systemd `CPUQuota`+`MemoryMax`
menyisakan ≥1 CPU untuk job/cron, bukan menaikkan deadline
membabi buta; (b) deadline terbatas — default dihitung dari
latensi antrean terukur (p99 anak-mulai + margin), dibatasi
atas (usulan 45 detik) dan dicatat per generation, bukan
override harness 120 detik; (c) tanpa overlap — fence
generation+flock yang ada dipertahankan, job yang melewati
deadline tidak dimulai (perilaku LATE-START sekarang benar);
(d) pemulihan aman — clear-verify otomatis **hanya** bila ack
absen + job container exited + penanda anak-tidak-dimulai
terbukti, selain itu operator; fence kotor tidak boleh
memblokir tick berikutnya diam-diam, wajib alert. Penerapan
(a)–(d) mengubah run-lib/cron bersama: keputusan owner/auditor,
NOT RUN di pekerjaan ini.

## 3) Kunci Tripay staging — rencana rotasi + logging teredaksi

**Tidak dirotasi, produksi tidak diinspeksi, nilai kunci tidak
dicatat.** Diterapkan di staging warganet saja: (1)
`payment/callback.php` ditulis ulang — tidak lagi membaca
`privateKey`/`apiKey` dan tidak meneruskannya sebagai argumen
`new Tripay(...)` (vektor stack-trace audit54); konstruktor
membaca DB sendiri; galat dicatat teredaksi (kelas + kode saja),
respons 500 `success:false`. (2) `display_errors=0`,
`log_errors=1`: `.htaccess` kedua staging (`php_flag`) +
`ini_set` di callback/status-handler; terverifikasi web
`display_errors=0 log_errors=1` kedua staging (probe sementara
dihapus), callback GET tanpa signature membalas `Signature tidak
valid` tanpa stack trace. CLI container masih default PHP
(display=1) — harness CLI wajib tidak mencetak argumen rahasia.

**Rencana rotasi tertulis (menunggu otorisasi owner):**
(1) owner menilai dari sisi provider apakah kunci staging sama
dengan produksi (tanpa membuka produksi dari sini); (2) buat
kunci baru di provider, pasang ke tabel `tripay` staging,
uji callback signature + checkout sandbox; (3) cabut kunci lama
di provider, anggap nilai lama terekspos ke output alat audit54;
(4) bila ternyata sama dengan produksi, rotasi produksi adalah
keputusan + jendela terpisah; (5) verifikasi tidak ada kunci di
log/bukti, grep berkas staging untuk pola argumen kunci.

## 4) Containment produksi

Rencana tertulis di `audit57-containment.md`: opsi A matikan
rematch otomatis event logged/loser lama, opsi B karantina semua
rematch, opsi C port P0 penuh — dampak, langkah, rollback,
verifikasi per opsi. **Menunggu otorisasi owner; tidak ada
eksekusi/akses produksi.**

## NOT RUN / residual

- Aktivasi fence steady-state min=2: NOT RUN (inventaris writer
  manual/checkout/cron belum lengkap). Apply lama utuh sebagai
  writer: NOT RUN (predikat SQL-nya yang diuji).
- Penerapan isolasi beban/deadline baru/auto-recovery run-lib:
  NOT RUN, usulan di §2. Default 20 detik di beban terburuk
  Hermes-build: belum terbukti hijau (audit56: 39 detik).
- Rotasi kunci Tripay: NOT RUN, menunggu owner. Regresi kanonis
  tidak dijalankan ulang pekerjaan ini (perubahan pintu-masuk
  saja + callback; smoke+lint+harness fence di atas).
- D17, deny-list E2E, D19, B14/CAPTURE: tetap seperti audit56.
  Status **PARTIAL / RELEASE HOLD**; bukan izin merge/pilot/
  capture/deploy produksi. Log: `audit57-work/logs/`
  (deploy-wg, fence-wg, deploy-fence-dev2, startby-wg-4; log
  startby awal yang gagal allowlist dipertahankan apa adanya).
