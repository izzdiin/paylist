# Audit107-C — Fakta owner outstanding #10–12/16 (diminta sekali)

Tanggal: 20 Des 2026. Status **NO-GO / RELEASE HOLD, release OFF,
checkout OFF**. Ini daftar pertanyaan terkecil untuk menutup fakta
yang hanya owner yang tahu, dikumpulkan sekali dari gate-matrix
audit106 (#10 custody g57, #11 Midtrans callback, #12 ingress/
drain, #16 operator/SLA). Jawaban berupa fakta, bukan izin live:
menjawab daftar ini **bukan** GO staging apply, bukan GO produksi,
bukan izin capture/dispatch/charge.

Jangan kirim secret apa pun: tanpa keys, token, password, payload
notifikasi, atau isi pesan pelanggan. Nama account/merchant cukup
label yang owner kenali (mis. nama merchant), bukan kredensial.

## Sudah mapan — tidak di-vote ulang

Hal berikut keputusan owner yang sudah tercatat dan **tidak**
ditanyakan lagi di daftar ini:

- Model release MVP: executor-host-only + CLI-only, operator
  utama owner, backup operator Ridwan, `release_enabled=false`.
- Containment first-delivery: settlement hanya release operator;
  checkout staging OFF; Midtrans production diizinkan sebagai
  policy, sandbox bukan prasyarat, scope Midtrans+QRIS.
- Jendela malam tidak dikejar; gerbang dikerjakan di staging tanpa
  tenggat; apply staging maupun produksi butuh GO eksplisit
  terpisah sesudah fakta ini + rencana apply.
- Backup publish STOP adalah keputusan terpisah (gate #14) dan
  sengaja tidak dibundel ke daftar ini.

## #10 — Custody g57 (listener)

Terakhir terverifikasi: listener v2.3, 4 rute aktif, antrean
bersih per inventaris owner 18 Des 19:10 WIB; heartbeat hidup
kedua billing 19 Des. Heartbeat bukan bukti custody/routing.
Yang diminta, sekali, keadaan saat menjawab:

1. Package persis tiap aplikasi relevan yang terpasang di g57:
   GoPay Merchant, ShopeePay Merchant, myBCA (nama package
   persisnya, mis. apakah Shopee adalah `id.co.shopee.pay` atau
   package lain yang mengandung `shopeepay`).
2. Pemetaan 4 rute aktif, satu baris per rute: provider +
   account/merchant tujuan (label saja) + target billing
   (warganet / v2New / recorder-only).
3. Khusus Shopee: notifikasi receipt-bearing dari package itu
   dirutekan ke billing mana — warganet, v2New, keduanya, atau
   tidak dirutekan sama sekali? Dan apakah rute itu termasuk yang
   owner mau aktifkan di MVP, atau dikecualikan?
   (Jawaban ini menentukan apakah uji v2 receipt claim bersyarat
   di `gate8-worker.md` §2.4 perlu dijalankan atau rute receipt
   v2 ditutup sebagai dikecualikan eksplisit.)
4. Status akses notifikasi listener (aktif/tidak) dan battery
   optimisation untuk aplikasi listener (dikecualikan/tidak).
5. Jumlah + status antrean listener saat ini (angka segar;
   angka 18 Des tidak diasumsikan masih berlaku).

## #11 — Midtrans callback custody (tanpa keys)

Terakhir terverifikasi: checkout OFF segar kedua staging
19 Des malam (`PAYLIST_MIDTRANS_ENV=production`,
`PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0`). Checkout legacy produksi
hidup dan terpisah; tidak ditanyakan di sini. Yang diminta:

1. URL notifikasi/callback yang terdaftar di dashboard merchant
   warganet, dan URL yang terdaftar di dashboard merchant v2New
   (URL saja, tanpa keys).
2. Pengaturan retry callback kedua merchant (aktif/tidak,
   horizon/jumlah retry bila terlihat di dashboard).
3. Siapa memegang custody keys kedua merchant (nama/peran saja;
   nilai keys tidak diminta dan jangan dikirim).

## #12 — Ingress / NAT / drain aktual (tanpa token)

Terakhir terverifikasi: staging WG listen `0.0.0.0:3110`, MariaDB
laptopgrt2 `0.0.0.0:3306`, deV2 `0.0.0.0:4600` — listen bukan
bukti paparan publik, dan bukan bukti drain. Assertion gate-held
bukan bukti hold eksternal. Yang diminta:

1. Ingress tunnel efektif per hostname/path yang mengarah ke
   staging WG dan deV2: hostname → service lokal (ekspor/screenshot
   teredaksi dashboard; tanpa token tunnel).
2. Daftar port-forward/NAT router yang mengarah ke host staging
   (stbjkt + Garut bila relevan), dan pembatasan direct-origin
   yang ada (siapa/apa yang bisa mencapai origin langsung di luar
   tunnel).
3. Cara owner/operator memasang hold eksternal + drain untuk
   staging saat apply: siapa yang mengeksekusi, lewat apa
   (dashboard tunnel / router / host), dan bagaimana callback
   Midtrans serta worker dipastikan ikut ter-drain (bukan hanya
   notify). Bila cara itu belum ada, nyatakan belum ada — itu
   jawaban yang sah dan memblokir apply sampai ada.

## #16 — Operator / SLA manual_review (konfirmasi kesiapan)

Penunjukan sudah mapan (owner utama, Ridwan backup) dan tidak
di-vote ulang. Yang belum ada adalah ratifikasi operasionalnya.
Yang diminta:

1. Konfirmasi kesiapan owner + Ridwan menjalankan rekonsiliasi
   `manual_review` dengan SLA ≤24 jam selama MVP staging/pilot,
   atau koreksi persisnya (mis. SLA berbeda).
2. Prosedur resume/eskalasi bila operator utama berhalangan:
   siapa bertindak, urutan langkahnya, dan kapan Ridwan mengambil
   alih (tanpa nomor telepon/kredensial di dokumen ini).
3. Konfirmasi atas rekomendasi audit107-C (`gate8-worker.md` §3):
   worker/dispatch di-hold OFF untuk MVP dan effect/alert
   pending ditindaklanjuti manual oleh operator dari antrean,
   menerima konsekuensi alert tidak terkirim otomatis. Bila
   owner mewajibkan notifikasi otomatis untuk MVP, nyatakan itu
   — konsekuensinya uji worker no-send minimal menjadi prasyarat
   dan worker tetap tidak dinyalakan sebelum uji itu lulus.

## Cara menjawab

Jawab per nomor (#10.1, #10.2, …) sependek fakta memungkinkan;
"belum tahu / belum ada" adalah jawaban sah dan akan dicatat apa
adanya sebagai UNKNOWN/BLOCKED, bukan diisi asumsi. Sesudah fakta
ini terkumpul + target staging terpin + rencana apply tunggal
(`staging-apply-plan.md`), barulah GO apply staging eksplisit
diminta terpisah. Produksi/pilot/merge/capture/release tetap
NO-GO/OFF apa pun jawaban daftar ini.
