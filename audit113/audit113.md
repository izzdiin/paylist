# Audit113 — exact receipt-claim Shopee iso + rencana hold/drain staging

Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**. Produksi tidak dimutasi, staging live hanya schema-only read-only (A) / tanpa probe state (B). Menjawab re-audit konfirmasi owner PR #8 7955780911 / PR #7 7955806325 poin 2–4; tanpa omnibus/fitur baru, tanpa capture/replay live.

## A. Exact receipt-claim Shopee iso (`a-receipt/`)
Runner composed adaptasi audit110, iso disposable laptopgrt2, skema aktual 74 trigger tiap billing: **PASS=73 FAIL=0 run3** (harness 21/0; run1/run2 gagal tercatat, cleanup sisa 0).
- Receipt sah v2: ambiguous terikat persis, `receipt_ref` eksak, CLI release tepat satu kredit (PAID, ledger tepat1, claim tepat1 account `netter-shopeepay`), duplikat ACK matched nol efek kedua.
- Duplikat receipt nominal baru + pkg kedua `com.shopeepay.id`: logged spent, release ditolak `BLOCK_CURRENT_DB`, kredit tetap tepat1.
- Cross-billing salah rute ke WG amount collision: held nol kredit/klaim, release ditolak `BLOCK_OTHER_DB`, secret salah 401.
- Shared source GoPay paket identik dua rute: keduanya held, release WG tepat1, release v2 bukti sama ditolak `BLOCK_OTHER_DB`.
- Recorder-only myBCA `catat.php`: nol efek settlement walau collision, duplikat `catat_uang` tepat1, secret salah 401. Total kredit fixture tepat2, outbox attempts 0.
- Discriminator efektif bukan package: target rute+secret, containment hold, account pin per billing, cek lintas DB saat CLI release.
- **Temuan baru grant-gap recorder (blocking GO3):** principal-delta kandidat tanpa grant `catat_config`/`catat_uang` → rute myBCA fail-closed 401 apa adanya (aman, pencatatan mati); nol-settlement terbukti sesudah grant minimal iso eksplisit yang bukan bagian kandidat. Delta grant recorder wajib ditambah+diaudit sebelum GO3.

## B. Rencana hold/drain + verifikasi #11 (`b-holddrain/`)
Rencana saja, nol eksekusi hold/drain, nol mutasi.
- Hostname staging `dev2.netter.my.id` + `warganet.netter.my.id`; NAT/direct-origin/hold belum ada; callback Midtrans terdaftar menunjuk produksi, hold staging tidak menyentuh `warga`/`bill`.
- Mapping callback→merchant/billing tetap **UNKNOWN/BLOCKED**; handler lokal satu server key tanpa diskriminator, risiko ACK 200 callback dibuang. Bukti penutup: ekspor teredaksi notification URL per merchant atau pernyataan satu akun + prefix order. Retry horizon tak konsisten di dokumen resmi → hold wajib balas 503. Checklist pelunasan manual: email hanya alert, verifikasi Status API/nominal/akun/idempotensi.
- Rencana 4 fase reversibel: preflight read-only → hold ingress dua hostname staging 503+Retry-After → tutup direct-origin ter-tag → drain worker/antrean durabel → matriks bukti sebelum GO2; rollback snapshot+rule ter-tag+cron, gagal = hold fail-closed.
- Otorisasi terbatas eksekusi dirumuskan di b-holddrain §5; persetujuan rekomendasi bukan otorisasi itu. GO2/GO3 terpisah.

## Residual
Grant-gap recorder blocking GO3; mapping callback BLOCKED; ingress tunnel aktual UNKNOWN; hold/drain aktual NOT RUN; penutupan insiden rotasi belum terverifikasi; registry receipt lintas DB ditunda keputusan owner; device g57 live tidak diuji.

Minta re-audit. Tanpa merge/pilot/produksi/capture/replay/live charge/dispatch/staging apply.
