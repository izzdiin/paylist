# Audit66 — Persiapan port kandidat read-only: manifest lengkap, paritas live, preflight BELUM PASS kedua billing

**Tanggal:** 15 Desember 2026, probe live ±18:56–19:02 WIB.
**Status: PERSIAPAN READ-ONLY — port TIDAK dijalankan, produksi dan
staging TIDAK dimutasi, tidak ada fixture/replay/kirim live/charge.**
Acuan: review independen `review-7733908250.txt` bagian *Port prep*,
keputusan owner `review-7728732773.txt` (port bersyarat sesudah B4
kaki APK PASS, Warganet dulu lalu v2New, checkout OFF), `audit65.md`,
`audit65-port-prep.md`, `audit62.md`,
`audit62-containment-b-produksi.md`, `audit62-regresi-final.md`,
`audit60-p0.md`. Probe live SSH cloudflared kunci `muse_bridge`,
`UserKnownHostsFile` eksplisit, skrip lewat stdin (`bash -s`, tanpa
berkas di host): laptopgrt2 `warganet-staging` :3110, stbjkt `deV2`
:4600 + `v2New` :4660, laptopgrt `warganet` :3100. Hanya baca:
`sha256sum`, `grep` nama berkas/baris kode, metadata skema
(`SHOW TABLES/COLUMNS/INDEX`), hitungan agregat, nama env non-rahasia.
Tidak ada secret/nilai kredensial/data pelanggan dicetak. B14 dan
CAPTURE_TO_ROOM_READY tetap false, Tripay DEFERRED, D19 owner,
918/919/920 lestari di keempat lingkungan (lihat §4).

**Kesimpulan kesiapan preflight:**

| Billing | Kesiapan port | Alasan penahan utama |
|---|---|---|
| Warganet | **FAIL / BLOCKED** | B4 kaki APK belum PASS; skema produksi tertinggal ~25 tabel + kolom/indeks (migrasi DB produksi baru, izin terpisah); env `PAYLIST_*` produksi belum ada sama sekali; infrastruktur worker/fence host belum ada di laptopgrt; 3 caller bersama drift belum di-diff |
| v2New | **FAIL / BLOCKED** | B4 kaki APK belum PASS; skema produksi tertinggal ~20 tabel + kolom/indeks (migrasi DB produksi baru, izin terpisah); env `PAYLIST_*` produksi belum ada; `payment/status-handler.php` belum ada di produksi; fence/cron host berbagi nama deV2 di stbjkt yang sama; 7 berkas bersama drift belum di-diff; kanal Midtrans v2New tetap dikecualikan |

Yang sudah tertutup dari celah audit65 §8: manifest kandidat kini
satu probe live utuh termasuk `callback_alloc.php`, status-handler,
checkout legacy, containment, worker, dan caller aktif (§1–§3);
hash produksi terverifikasi live, bukan salinan lokal (§4); paritas
skema terukur persis dan ternyata **tidak paritas** (§5). Yang belum
tertutup: mekanisme containment hasil port belum diputuskan owner
(§6, rekomendasi env=1), migrasi DB produksi butuh izin terpisah
(§5), fixture invarian baru belum dijalankan dan butuh otorisasi
tersendiri (§9).

## 1) Manifest kandidat Warganet — hash live staging 18:56 WIB

Semua hash freeze audit62 cocok persis live hari ini; kandidat tidak
bergerak. Notify versi uji B4 (`0fc64f47…`) tidak ada; yang live
adalah hash freeze. Set inti wajib port (21 berkas), path relatif
webroot:

| Berkas | SHA256 kandidat live |
|---|---|
| bayar+midtrans.php | `a8ca22164be006c7909ea1203842b958d52b9daa8b8d43c60bc08c0e7ed33219` |
| finance/manual_in.php | `0a9990b7fd945abde994c84fc37e3f55cfd4e25eec60e67de4a63c73cdac8b52` |
| paylist/alert_status.php | `0eb54c78cbd1ee533a785524d5ba54261f5418b0c3688a7769b7c1b0904b348a` |
| paylist/alert_worker.php | `08b8ffa93f80528013dc0b4553d82dda0f645501b62b35ea0f83fd4b14ee940e` |
| paylist/c2_fence.php | `bfadac31b6efbab697b1762a91a26bf785b2d38ff3422f71d06f5daf0339ecd7` |
| paylist/callback_alloc.php | `8a682c778d2e4800a5e68f0c2881a59c69c90f6ed69d139374c44829d8e33808` |
| paylist/cb_release.php | `fe6cfe5dc2c22ca910373ea8371d568c15fe698e02050da3b652864e00f2001e` |
| paylist/cb_retry_worker.php | `f11fbe02ea7ef1eb24be7cb38eb40844cc7fe3d5411ac2d875d4d9194ee80671` |
| paylist/effect_outbox.php | `28b3b36fc98e75dff252caf3ae4bccc7d1044b5cfb7187537cb8f71b643d17eb` |
| paylist/effect_worker.php | `17619aeaac7492950e31699acc80e53dce54e197c99dd3dd8199728f6ab2ecd3` |
| paylist/mikrotik_requeue.php | `6f4b696ca9e5c2191a5dac4cf456b2b22965d30bed4601b0a04c7f2097e36f49` |
| paylist/mikrotik_watchdog.php | `bdee908e8ee576f80aaad24573da09306fdafb991c931b1fc956c92999e5634b` |
| paylist/notify.php | `5fa5302d685b61653308c65e8029afcd6d0423459e26e8d2be85e70e4c824dc7` |
| paylist/paylist_apply.php | `ecd31564d8a80babdd2ede0b718141303f8232a7c8cca193b25822a10f6a913e` |
| paylist/paylist_fence.php | `c9c8487c397c73a15fdbd584d558c589cf5b51c7f4d5d84e2f3eb9897f6f0339` |
| paylist/paylist_match.php | `cc9a85d3b0091fb72e82d52d0bd047e17f09da08f5d158e6c8180f6968584365` |
| paylist/paylist_rematch.php | `875d85fb62d6dfd76ddd43a64e5909388ab838cbfe83f395608f033ba82a9a6a` |
| paylist/worker_supervisor.php | `4fba8b56685aef19cf69a5dfdc95906b2467ee0d853b238c7bab8de9e858b6e5` |
| payment/checkout.php | `93a2b5b1aec6199aef93dc019baf3892c2dd5a3ff7cbe6ec0c0c02663b8e074b` |
| payment/kode_unik_alloc.php | `de17092b1be25dd37a1e8d201c280f2b656ef6fecd40996aeb35b91dc5727860` |
| payment/status-handler.php | `5d5927b5f78e124a025b0ac9ecd09de60a95bbc6fd502bc938394035bdd47d41` |

**Hash artefak inti Warganet** (SHA256 atas baris
`<sha256>␣␣<path>\n` terurut path, 21 baris di atas):
`8e7338fbb2aff87f503ce0587794645e5c904c84bf34fd7bb3cccc47bdb25f74`.
Ini hash artefak inti yang persis; artefak **final** belum bisa
dinyatakan sampai berkas drift §3 diputuskan (bila salah satu ikut
diport/di-merge, hash final dihitung ulang dan kandidat di-freeze
ulang).

Dependensi terverifikasi dari `require` kandidat live:
`paylist_match` → `c2_fence`, `payment/kode_unik_alloc`,
`paylist_fence`, `paylist_apply`; `paylist_apply` → `c2_fence`,
`effect_outbox`, `paylist_match`; `notify` → `c2_fence`,
`db_config`, `paylist_match`, `paylist_apply`; `paylist_rematch` →
`c2_fence`, `db_config`, `paylist_match`; `callback_alloc` →
`paylist_match`; `cb_retry_worker`/`cb_release` → `db_config`,
`callback_alloc`; `alert_worker` → `paylist_fence`, `db_config`,
`paylist_match`; `effect_worker`/`mikrotik_requeue`/
`mikrotik_watchdog` → `paylist_fence`, `db_config`,
`effect_outbox`; `effect_outbox` → `payment/routeros_api.class.php`,
`paylist_fence`; `payment/checkout` → `db_config`,
`midtrans-php-master/Midtrans.php`, `kode_unik_alloc`,
`paylist/qris_helper.php`, `phpqrcode/qrlib.php`,
`paylist/callback_alloc`; `bayar+midtrans` → `db_config`,
`payment/midtrans-php-master/Midtrans.php`,
`paylist/callback_alloc`; `payment/status-handler` → `db_config`,
`paylist/callback_alloc`, `midtrans-php-master/Midtrans.php`,
`router/routeros_api.class.php`; `finance/manual_in` → `db_config`,
`paylist/paylist_match`, `paylist/effect_outbox`. Require dinamis
(`$waCfg` di matcher) wajib dipetakan saat preflight eksekusi.
Berkas paritas-cek (sudah identik staging↔produksi, tidak perlu
diport, wajib diverifikasi ulang hari eksekusi):
`paylist/qris_helper.php`
`6e11cd244c5d00ddb72bcd6faa6ba7e5db37f8061e4663782503435846db9155`,
`paylist/catat.php`
`531fedda765c3b72af930e2ee27524d5abd8b58aabbcda734da0107ad300feae`.
`db_config.php` tidak pernah diport (kredensial per lingkungan).

Caller aktif kandidat (grep call-site live): duplikat notify →
`paylist_duplicate_notification()` → `paylist_rematch_log()`;
`paylist_kode_birth_rematch()` → `paylist_rematch_log('kode-birth')`;
operator `paylist_rematch.php` → `paylist_rematch_log()` /
`paylist_force_match()` berbukti; `notify.php` event pertama →
`paylist_match_notification()` + `paylist_apply_payment()`;
callback Midtrans → `payment/status-handler.php` →
`callback_alloc` (binding immutable, status otoritatif, retry
durable). Cron host staging: watchdog, cb-retry, effect-worker
tiap menit lewat `/usr/local/bin/paylist-wg-cron.sh`
(`ab17505595092de4e3f807743da4c09435b6282b1e53edd7465b79a1b54677d9`)
+ `paylist-run-lib.sh`
(`30479a4f4f4ce02689dc0fee2506a22d7cacd4f36d9efaa4fc5b8e8c1abc6e79`),
`paylist-staging-fence.sh`
(`6532918561f88e38105d6c284e91734afbfe4712513802d3d73841422c898bdc`),
`paylist-staging-deploy.sh`
(`12d5ea956a484222981a5cd17e1f8d4337553d26eee9bc2115f1c754e8b0ee02`),
`paylist-staging-requeue.sh`
(`3edfa9b1f4224fe5c468f9c8efbd0bad65b2383b963f6ac90cfdf817899eae5c`)
— nama staging pada skrip host ini **tidak boleh** dibawa apa adanya
ke produksi; perlu varian produksi ternama sendiri + uji fence.

Sengaja tidak diport: `payment/callback.php` (Tripay, DEFERRED;
staging `5e872589…` ≠ produksi `26e36921…`, produksi dipertahankan),
berkas `*.bak*` di webroot staging (pelanggaran pola D5 di staging,
jangan ikut), `paylist_a62_test_route` dan tabel uji lain.

## 2) Manifest kandidat v2New — hash live deV2 18:57 WIB

Hash freeze audit62 cocok persis live. Notify uji B4 (`43478f8a…`)
tidak ada. Set inti wajib port (22 berkas):

| Berkas | SHA256 kandidat live |
|---|---|
| bayar.php | `566617e7b9718e17f562e720f207e90e9a7081a759122a30f0b507012ff0acbd` |
| bayarQR/alert_status.php | `b0cad04bd02578274bdeea2bc2d120bb0ee1d356b67c17b3cd5e79203b173286` |
| bayarQR/alert_worker.php | `00131207d23997e9b7538f2bde5d8c621e217a5290de91499ed36bed9fbe7881` |
| bayarQR/c2_fence.php | `bfadac31b6efbab697b1762a91a26bf785b2d38ff3422f71d06f5daf0339ecd7` |
| bayarQR/callback_alloc.php | `606201a5c761438e416fe644514d1007350b3db76a77ff8a0ca5fa56d191687d` |
| bayarQR/cb_release.php | `f5c6d4c25c784cfc9113bb1c947dd45727742e9e6c0305cca90e2fefc1d5adde` |
| bayarQR/cb_retry_worker.php | `5552d8b101c6b3977e15bb49fc3b38a235fd446d131582ccae456000a3b6dba4` |
| bayarQR/effect_outbox.php | `c20dcb0108e95f0f5fdef1de0a014621ca28b7ce1ee871870dd6971268d0d79d` |
| bayarQR/effect_worker.php | `82f8fee7c5ed373ee5af47b84b379c9688b814ac30b468b8575effca4e32e519` |
| bayarQR/mikrotik_requeue.php | `7ac2d3b1270085e0216a99f23b18d2393dfa0f13fa677d2ec8ab944a47130e63` |
| bayarQR/mikrotik_watchdog.php | `91dd3cfc8df1f72421efbb8bc6dab9c9853c20cc83e88d574edba35c0b4aee7a` |
| bayarQR/notify.php | `447d681a47804ce9aa8d4687c3d8bcf67c500d43d66b147d6c8ca74cab3a797a` |
| bayarQR/paylist_fence.php | `c9c8487c397c73a15fdbd584d558c589cf5b51c7f4d5d84e2f3eb9897f6f0339` |
| bayarQR/qris_apply.php | `115790f95e6512ca2ccde4f609f98276969b7575b03568a52766a23ec73809a2` |
| bayarQR/qris_match.php | `3ae764deea9c45b46a4fa45c7fb153c9406fc9ca9a1bda2d4de1de092c8fbe0d` |
| bayarQR/qris_rematch.php | `140aca7c279900479cf250b03836788433aac9eebd8a87992182f747748b20c3` |
| bayarQR/run_bounded.php | `d2d49cbe69a26925641d1645f3a7b3c3bd0caa61698d5081ea572b2bbd67334b` |
| bayar_old.php | `40fb40b99ead7337249f41d3baa446a1c1d8c2f9b70737c83ecf80e8677f46af` |
| checkout.php | `1ba12b2838443d4ab198df515b1c79c8da5c5f093f6d04cc2cefb4fda5f0528d` |
| finance/in.php | `93e3966b1de4a5df377ab1463c315f44046d8f59fe5aa248b67116f86af75f2a` |
| member/payment.php | `1351406b0d63a3103ad5c3d73d24e29d51a2717cd1b651ad7c2849db5572cfc2` |
| payment/status-handler.php | `492b63d4befe821a21d2d561af78563f70616cea967a9cab9f0aaf4026e6ad53` |

**Hash artefak inti v2New** (metode sama, 22 baris):
`217697895c0c4518ba3e4ce4b379e68fa90b06abbe24e0233f8015d1c3186a4e`.
Catatan: `checkout.php` legacy ada di **root webroot**, bukan
`payment/checkout.php` (probe freeze audit62 menunjuk path yang
tidak ada di deV2 — celah manifest lama, kini tertutup).
`bayarQR/qris_match.php` terdeteksi `file` sebagai `data`
(byte non-teks di dalam berkas); salin wajib byte-persis +
`php -l` di container tujuan, jangan lewat editor teks.

Dependensi `require` kandidat live: `qris_apply` → `c2_fence`,
`effect_outbox`, `functions/poin.php`, `functions/kontak.php`,
`qris_match`; `notify` → `c2_fence`, `db_config`, `qris_match`,
`qris_apply`; `qris_rematch` → `c2_fence`, `csrf.php`, `db_config`,
`qris_match`; `callback_alloc` → `qris_match`, `effect_outbox`,
`functions/poin.php`, `functions/kontak.php`; `effect_outbox` →
require dinamis template/WA/routeros + `paylist_fence`;
worker/requeue/watchdog → `paylist_fence`, `db_config`,
`effect_outbox`/`qris_match`; `bayar.php`/`member/payment.php` →
`db_config`, Midtrans SDK, `bayarQR/qris.php`, phpqrcode,
`csrf.php`, `bayarQR/callback_alloc`, `bayarQR/qris_match`;
`bayar_old.php` → `db_config`, Midtrans SDK, `csrf.php`,
`callback_alloc`; `checkout.php` → gate env dulu, lalu `db_config`,
Midtrans SDK; `finance/in.php` → `db_config`,
`functions/router_scope.php`, `router/routeros_api.class.php`,
`send_email.php`, `effect_outbox`, `wa/wa_config.php`,
`email_template.php`, `functions/poin.php`, `functions/kontak.php`,
`qris_match`, `csrf.php`; `payment/status-handler.php` →
`db_config`, `bayarQR/callback_alloc`.

Caller aktif kandidat: duplikat notify → `qris_rematch_log()`;
kode-birth `regist/index.php`, `regist/proses_registrasi.php`,
`cust/add_cust.php`, `cron/cronetter.php`, `bayar.php`,
`member/payment.php` → `qris_kode_birth_rematch()`; operator
`bayarQR/qris_rematch.php` → `qris_rematch_log()` /
`qris_force_match()` (UI pemanggil `payment/index.php` fetch POST
ke `qris_rematch.php`); event pertama `notify.php` →
`qris_match_notification()` + `qris_apply_payment()`; callback →
`payment/status-handler.php` → `callback_alloc`. Cron host deV2:
watchdog/cb-retry/effect tiap menit via
`/usr/local/bin/paylist-dev2-cron.sh`
(`406c2f4de044a6ad273a0b543943ec5985cdb23815c9e025712c7025b15fdf6c`)
+ run-lib/fence/deploy/requeue hash sama dengan laptopgrt2.
**Risiko tabrakan:** deV2 dan v2New satu host stbjkt; fence host
`/var/lock/paylist-staging-fence.host`, generation, dan job
container bernama staging dipakai deV2 tiap menit (terlihat job
hidup saat probe). Port v2New wajib namespace fence/lock/cron/job
sendiri, terbukti tidak saling mengunci/membersihkan fence deV2.

Paritas-cek identik deV2↔v2New: `bayarQR/catat.php`
`6b66a3cbf9eaa1a3a9272d7935bd3a6462efafc08da8986e95ae035e090969d6`,
`bayarQR/qris.php`
`9d72b78f773af7eae354fa4f4fa24d0aabd39744d23ec44e69089ac86a7b97a0`,
`functions/poin.php`
`5cb9090b0d51e37055246e9d1ce4aa2064933bd292a75a8172f48bd6877f46af`,
`csrf.php`
`0d3c24e692bb9732d70a05347a76847e1abcbcd1867f4c942b47ff6101e2f8d3`,
`regist/proses_registrasi.php`
`55464b412aadfc10e0086e47682dd13d091447f7075f08193fdbaa3dca4c86de`,
`wa/wa_config.php` dan `finance/email_template.php` (hash sama,
nilai tidak dicetak). Sengaja tidak diport: `payment/callback.php`
Tripay (deV2 `7a5b2dfb…` ≠ produksi `26e36921…`, produksi
dipertahankan), `bayarQR/decode.php`, `simulasi.php`, `index.php`
(bukan jalur kandidat), `member/payment_tripay.php`.

**Kanal Midtrans v2New dikecualikan** sesuai owner: port v2New
tidak menghidupkan checkout/status-handler sebagai kanal aktif.
`payment/status-handler.php` + `checkout.php` legacy hanya boleh
landing dalam keadaan fail-closed terbukti (env checkout OFF,
legacy butuh opt-in terpisah yang tidak diberikan), atau ditahan
dari artefak atas keputusan tertulis — pilih satu sebelum eksekusi,
jangan landing diam-diam.

## 3) Berkas bersama drift — diff wajib sebelum timpa

Berkas ini disentuh kandidat/caller tetapi versi staging ≠ produksi
dan arah drift dua arah (perubahan produksi sesudah staging
dibekukan bisa tertimpa). Port dilarang menimpa tanpa diff
tertinjau; hasil merge = hash baru = freeze + regresi terdampak
ulang, artefak final dihitung ulang.

Warganet (staging → produksi): `finance/in.php`
`28cee128…` → `10206f0c…`, `cust/in.php` `4f3a2d2a…` →
`0378f382…`, `payment/index.php` `fd86d3bf…` → `2ab145ad…`.
Produksi juga belum punya `finance/manual_in.php` sama sekali
(landing baru, bukan timpa).

v2New (deV2 → v2New): `functions/kontak.php` `74ac039f…`
(5.021 B, 13 Des) → `dbf706ce…` (2.658 B, 12 Des) — kandidat
membutuhkan kontak versi staging untuk notif, tetapi kontak
produksi memuat jalur notif2 live; `regist/index.php`
`62d22e84…` → `57a2ccee…`, `cust/add_cust.php` `3a0b82ed…` →
`10169a6a…`, `cron/cronetter.php` `d80d819d…` → `ec89ce63…`
(ketiganya caller kode-birth, beda di hari yang sama 12 Des),
`payment/index.php` `b62094ca…` → `797000d3…`,
`finance/send_email.php` `06f643f4…` → `71802b15…`,
`router/routeros_api.class.php` `95b12126…` → `f20bb2fe…`.
Caller kode-birth produksi yang sudah ada (`bayar.php`,
`member/payment.php`, regist, cust, cronetter) hari ini memanggil
matcher lama; sesudah port mereka harus tetap melewati
`qris_kode_birth_rematch()` kandidat — buktikan per caller, bukan
asumsi dari nama fungsi sama.

## 4) Paritas hash produksi live + antrean + 918/919/920

Warganet produksi (laptopgrt, 18:58 WIB): `paylist/notify.php`
`0044c922664336ad9e13b91990fb70e1fedb2e559d4d1ba0a057bac0e3eb70ad`,
`paylist/paylist_apply.php`
`90a9f75d595a413466f195f2482e243e33828f862769ea0013e92d960b0a623f`,
`paylist/containment_b.php`
`41e2f37a63822556fbe31eb0b4e932a2ad8af31fe95fb3cb1a8c7d4227d1f305`,
`paylist/containment_release.php`
`9ec43cdf707edff983cef3a7c1602ddb02af688b6450c9fb8062e2fa78237d9a`
— persis containment B audit62, tidak bergerak. Direktori
`paylist/` produksi hanya berisi 6 berkas; **belum ada**
`paylist_match.php`, `paylist_rematch.php`, `effect_outbox.php`,
`callback_alloc.php`, `c2_fence.php`, `paylist_fence.php`, semua
worker, `alert_status.php`. `payment/checkout.php` produksi
`ed539964…`, `payment/kode_unik_alloc.php` `a4a870bf…`,
`payment/status-handler.php` `bce5d809…`, `bayar+midtrans.php`
`706c14f3…` — semua versi lama, akan diganti artefak §1. Caller
rematch produksi: hanya duplikat notify inline; tidak ada
kode-birth/operator/force-match (grep call-site kosong). Cron host
hanya `proforma.php` 10:05 + `status.php` 10:00 + pull-memory;
tidak ada `/usr/local/bin/paylist-*`, tidak ada lock/fence host.
DB `warganet` MariaDB 10.11.14, ±4,7 MB, 39 tabel;
`paylist_log` 3.910 baris (logged 3.877, matched 33, ambiguous 0,
matched-unapplied 0). Env container: tidak ada `PAYLIST_*` sama
sekali (containment hardcoded, Midtrans env belum ada).

v2New produksi (stbjkt, 18:58 WIB): `bayarQR/qris_match.php`
`be41de514baa589bbda070dc7a399bbf857ab46eb8bc7b8b7c0b380f7c9d72c6`,
`bayarQR/qris_apply.php`
`d3dd60985575c45e9c747cbf101784043b38950f89bfa3ba79ada29d6781dd15`,
`bayarQR/notify.php`
`7569ac53d0f440e20f6711cf1dd5a2a7c07ae3c556ddda762d5873ae23b0813f`,
`bayarQR/containment_b.php`
`2c5abddca7f874a6fd8c5e6487f565ef0d28d2198841c17953fe359e6f287a4a`,
`bayarQR/containment_release.php`
`df559a95fe86fb8c2298d3f80fccbc941bbdac05754bcba27c36337bf624f430`
— persis audit62. Belum ada `qris_rematch.php`, `effect_outbox.php`,
`callback_alloc.php`, `c2_fence.php`, `paylist_fence.php`, worker,
`payment/status-handler.php`. `bayar.php` `8f9a913b…`,
`member/payment.php` `413365c8…`, `bayar_old.php` `7fce039a…`,
`checkout.php` `abc9fa0b…`, `finance/in.php` `99e45145…` versi
lama. Caller kode-birth produksi aktif: bayar, member/payment,
regist/index, regist/proses_registrasi, cust/add_cust,
cron/cronetter (00:01) → matcher lama bergate containment
hardcoded di `qris_rematch_log()`. DB `v2` MariaDB 10.5.28,
±103,1 MB, 41 tabel, disk host sisa 3,1 GB (79% terpakai — backup
DB + artefak harus dihitung terhadap sisa ini); `qris_notif_log`
6.077 baris (logged 6.057, matched 20, ambiguous 0,
matched-unapplied 0). Env container: tidak ada `PAYLIST_*`.

918/919/920 di warganet staging, deV2, warganet produksi, v2New:
semuanya `logged`, `amount=NULL`, `applied_at=NULL` — lestari,
tidak disentuh probe ini. Antrean staging: retry queue 0 baris
kedua billing, effect outbox 0, alert outbox 38 (warganet) / 42
(deV2) baris historis.

## 5) Paritas skema: TIDAK paritas — migrasi DB produksi baru, izin terpisah

Kandidat menyentuh jauh lebih banyak tabel daripada yang ada di
produksi. Ini **migrasi skema produksi baru di luar scope port
bersyarat** menurut review 7733908250: butuh otorisasi owner
spesifik per billing (nama tabel/kolom, jendela, backup) sebelum
eksekusi, bukan ikut terbawa izin port.

Tabel kandidat yang **belum ada di produksi Warganet**:
`paylist_callback_allocations`, `paylist_callback_retry_queue`,
`paylist_effect_outbox`, `paylist_alert_outbox`,
`paylist_allocation_generations`, `paylist_alert_config`,
`paylist_code_tombstone`, `paylist_effect_failed_log`,
`paylist_effect_worker_heartbeat`, `paylist_event_claims`,
`paylist_evidence_bindings`, `paylist_evidence_watch`,
`paylist_legacy_deny_meta`, `paylist_legacy_deny_sync_log`,
`paylist_legacy_deny_total`, `paylist_legacy_quarantine_claims`,
`paylist_legacy_tombstone_total`, `paylist_manual_operations`,
`paylist_manual_releases`, `paylist_merchant_alias`,
`paylist_merchant_registry`, `paylist_merchant_tenant`,
`paylist_mikrotik_provisioning`, `paylist_mikrotik_requeue_audit`,
`paylist_receipt_claims`, `paylist_retention_config`,
`paylist_retention_config_history`, `paylist_spent_amount_locks`,
`paylist_spent_claims`, `paylist_writer_fence`. Yang sudah ada:
`paylist_log`, `paylist_config` (1 baris), `payment`, `proforma`,
`pemasukan`, `midtrans`, `qris_statis`, `pelanggan`, `mitra`,
`router`, `pppoe`, `users`, `poin_status`, `saldo_mitra`,
`saldo_history`, `pemasukan_hotspot`, `addons`, `profile`,
`report`.

Tabel kandidat yang **belum ada di produksi v2New**:
`qris_callback_allocations`, `qris_callback_retry_queue`,
`qris_effect_outbox`, `qris_alert_outbox`,
`qris_allocation_generations`, `qris_alert_config`,
`qris_code_tombstone` (nama `paylist_code_tombstone` di deV2),
`qris_effect_failed_log`, `qris_effect_worker_heartbeat`,
`qris_event_claims`, `qris_evidence_bindings`,
`qris_evidence_watch`, `qris_legacy_quarantine_claims`,
`qris_manual_operations`, `qris_mikrotik_provisioning`,
`qris_receipt_claims`, `qris_spent_claims`, plus keluarga bersama
`paylist_config` (sudah ada), `paylist_legacy_deny_*`,
`paylist_merchant_alias/registry/tenant`,
`paylist_retention_config(_history)`, `paylist_writer_fence`.

Kolom/indeks yang kurang di tabel lama (staging → produksi):
- `paylist_log`: kurang `spent_of_log_id`, `rematch_count`,
  `last_rematch_at`, `rematched_by`, `receipt_ref` + indeks
  `idx_receipt_ref`, `idx_a37_amount_status_applied`; `amount`
  produksi belum berindeks.
- `qris_notif_log`: kurang `spent_of_log_id`, `rematch_count`,
  `last_rematch_at`, `rematched_by`, `receipt_ref` + indeks
  `idx_receipt_ref` (produksi sudah punya `idx_received`,
  `idx_amount`, `idx_device`, `uq_dedupe`).
- `payment` Warganet: kurang `expired_at`, `code_retired_at`,
  `merchant_id_snapshot`, `merchant_snapshot_at_utc`,
  `merchant_snapshot_source`, `retention_days_snapshot`,
  `retention_config_version_snapshot`, `retention_deadline_utc`,
  `retention_snapshot_source` + indeks `idx_a40_payment_idtrx`.
  `proforma` v2New: kolom snapshot/retensi yang sama kurang +
  `idx_a40_proforma_idtrx`. `pemasukan` kedua billing: kurang
  indeks `idx_a40_ledger_manual` (+ `idx_a40_pemasukan_idtrx`).
- Callback: `*_callback_allocations` termasuk
  `authoritative_txn_id` + indeks unik `uq_auth_txn(account,
  authoritative_txn_id)`; `*_callback_retry_queue` termasuk
  `lease_owner`, `lease_until` + `uq_retry`, `idx_due` (bentuk
  persis di `audit60-work/migrate-a60.php` +
  `audit61-d-work/migrate-a61d.php`, keduanya idempoten staging).
- Seed yang harus diputuskan, bukan disalin membabi buta:
  `paylist_alert_config` (nomor WA alert + enabled),
  `paylist_merchant_registry` (staging 52 baris),
  `paylist_merchant_alias` (57), `paylist_retention_config` (2),
  `paylist_writer_fence` (staging `min_writer_version=1`,
  epoch 3), `paylist_config` produksi dipertahankan apa adanya
  (secret notify produksi, jangan ditimpa staging).

Tidak ada satu migrasi kanonis: skema staging terbentuk dari
puluhan skrip inkremental audit31–audit61. Rencana migrasi yang
sah: (1) hasilkan DDL konsolidasi idempoten dari
`SHOW CREATE TABLE` staging untuk tabel/kolom/indeks di atas
(tanpa data, tanpa tabel uji `c2arch_*`/`c2_rb_*`/test-route);
(2) rehearsal di klon terisolasi dari backup produksi tersanitasi,
termasuk jalan dua kali (idempoten), ukur durasi/lock di MariaDB
10.11 (warganet) dan 10.5 (v2New) — DDL MariaDB tidak
transaksional, kegagalan tengah jalan harus bisa dilanjutkan;
(3) verifikasi kandidat staging menunjuk skema hasil rehearsal
tanpa perubahan kode; (4) baru minta izin migrasi produksi per
billing. Menjalankan ulang puluhan skrip lama berurutan di
produksi dilarang sebagai rencana.

## 6) Containment dipertahankan: rekomendasi env=1, bukti SAPI wajib

Keadaan sekarang: produksi gate **hardcoded** aktif
(`containment_b.php` + titik gate notify warganet /
`qris_rematch_log()` v2New, bukti SAPI audit62). Kandidat staging
gate dari env `PAYLIST_CONTAINMENT_B=1` di
`paylist_rematch_log()`/`qris_rematch_log()` (baris 1488 warganet,
2448 deV2), default OFF, dan env itu **absen** di kedua staging
saat probe (gate staging OFF) serta absen di kedua produksi.
Berkas `containment_b.php`/`containment_release.php` tidak ada di
staging; sesudah port keduanya jadi inert (tidak ada caller) bila
dipertahankan di disk.

Dua pilihan sah menurut review, putuskan tertulis sebelum
eksekusi:
- **(i) Rekomendasi: env=1.** Artefak persis yang teruji tidak
  berubah (hash §1–§2 tetap). Syarat: mekanisme env produksi
  dibangun + direhearsal dulu — hari ini compose produksi kedua
  billing tidak memuat `PAYLIST_*` sama sekali (grep 0), staging
  warganet env lewat `docker run -e` saat recreate, deV2 lewat
  `compose.egress.yml`. Recreate container produksi adalah
  maintenance tersendiri: backup compose di luar webroot, recreate
  di jendela, bukti `getenv` terbaca **SAPI web `apache2handler`**
  (probe sementara ber-token, dihapus + 404 sesudahnya, pola
  audit62) untuk `PAYLIST_CONTAINMENT_B=1`,
  `PAYLIST_MIDTRANS_ENV=production`,
  `PAYLIST_MIDTRANS_CHECKOUT_ENABLED=0`, plus bukti CLI worker/cron
  membaca env sama, plus fixture karantina rematch nol kredit
  (§9). Env hanya terbaca CLI = gate web tidak aktif = berhenti.
- **(ii) Hardcode aktif di matcher kandidat.** Mengubah hash
  `paylist_match.php`/`qris_match.php` → artefak baru wajib
  freeze + harness containment C1–C3 + targeted rerun di staging
  atas hash persis itu sebelum port; dilarang hardcode diam-diam
  di hari eksekusi.

Pelepasan manual sesudah port: lewat `paylist_force_match()` /
`qris_force_match()` berbukti independen (UI rematch operator,
auth+CSRF terbukti) dan `cb_release.php` untuk karantina callback;
SLA tinjau/lepas berbukti ≤24 jam tetap berlaku sampai owner
mencabut tertulis. `containment_release.php` lama dipertahankan
utuh sebagai jalur rollback, bukan dihapus. Checkout tetap OFF
kedua billing; menghidupkan checkout = keputusan owner tersendiri.
v2New Midtrans tetap nonaktif/dikecualikan (§2).

## 7) Rencana backup DB + berkas, migrasi, rollback

Per billing berurutan, Warganet selesai + terverifikasi dulu baru
v2New. Semua backup di luar webroot, direktori 700, berkas 600,
backup audit62 `audit62b-20261215` tidak ditimpa/dihapus.

1. **Backup berkas:** salin persis semua berkas yang akan diganti
   + compose + cron host yang disentuh ke
   `laptopgrt:/usr/local/app/app-warganet-backups/audit66-<YYYYMMDD>/`
   atau `stbjkt:/usr/local/app/v2New-backups/audit66-<YYYYMMDD>/`,
   catat `hash-sebelum.txt`; berkas yang belum ada di produksi
   dicatat sebagai "landing baru" agar rollback tahu harus
   menonaktifkan, bukan memulihkan.
2. **Backup DB:** `mariadb-dump` konsisten
   (`--single-transaction --routines --triggers`, kredensial dari
   konfigurasi host, tidak dicetak) ke direktori backup yang sama,
   hash SHA256 dump dicatat, ukuran diverifikasi terhadap DB
   (warganet ±4,7 MB; v2 ±103,1 MB, sisa disk stbjkt 3,1 GB).
   Restore drill ke klon terisolasi wajib terbukti sebelum
   migrasi produksi — dump yang belum pernah direstore bukan
   backup. Dump memuat data pelanggan: 600, tidak keluar host,
   retensi diputuskan owner.
3. **Migrasi** (§5) hanya sesudah izin terpisah + rehearsal:
   jalankan DDL konsolidasi idempoten dalam jendela maintenance,
   verifikasi metadata sesudahnya persis daftar §5, catat durasi.
   Kode kandidat belum aktif selama migrasi (fence §8 naik).
4. **Landing berkas:** rename atomik per berkas dari direktori
   temp di filesystem yang sama **bukan** deploy atomik multi-berkas
   — urutan landing di bawah fence: dependensi daun dulu
   (`c2_fence`, `paylist_fence`, `effect_outbox`, matcher, apply,
   `callback_alloc`, worker), lalu caller/callback/checkout,
   `notify.php` terakhir. `php -l` di container, mode 644, owner
   benar (www-data v2New), OPcache web dibersihkan lewat request
   web. Verifikasi hash sesudah = manifest §1/§2 persis +
   `hash-sesudah.txt`.
5. **Rollback = pause/manual, bukan restore membabi buta:** fence
   tetap naik / containment tetap aktif, antrean first-delivery +
   rematch ditahan karantina, eskalasi owner, forward-fix.
   Dilarang membuka ulang rematch rentan, dilarang restore .bak
   audit55, dilarang restore DB menimpa transaksi sah yang masuk
   sesudah port. Restore berkas hanya ke keadaan containment
   audit62 (hash §4) atas keputusan owner, dengan berkas landing
   baru dinonaktifkan; skema baru yang sudah termigrasi dibiarkan
   (tabel/kolom tambahan inert bagi kode lama — buktikan di
   rehearsal klon, jangan asumsi). Event terkarantina selama port
   tidak hilang dan tidak dilepas massal.

## 8) Maintenance / single-writer: pause-manual melindungi first-delivery + rematch

Rename per berkas tidak atomik; jendela campuran kode lama/baru
adalah risiko utama. Rencana jendela per billing:

1. Umumkan jendela sepi; hindari cron warganet 10:00–10:05 dan
   cronetter v2New 00:01; jangan jalankan cronetter penuh siang
   hari (D4, DB bersama). Pastikan tidak ada run/pekerjaan lain
   memakai berkas yang sama; lock single-writer bebas terbukti.
2. Naikkan fence kandidat (`C2_FENCE` di direktori
   paylist/bayarQR — menutup pintu tulis notify/rematch/worker
   dengan 503, transaksi berjalan tidak dibunuh, cek ulang di
   titik commit) **dan** tahan jalur lama: notify produksi lama
   tidak mengenal fence, jadi sebelum berkas pertama diganti,
   jalur masuk harus ditahan di lapisan depan (maintenance
   response untuk notify/callback/checkout/rematch, halaman
   pelanggan tetap hidup sebisa mungkin) atau container dihentikan
   singkat atas izin jendela. Tanpa penahan ini, first-delivery
   yang tiba di tengah landing bisa diproses matcher setengah
   baru — itu celah yang wajib ditutup, bukan diterima.
3. Drain: tunggu request/worker berjalan selesai, snapshot antrean
   (total log per status, matched-unapplied, ambiguous, kandidat
   berkode, effect/alert/retry pending, 918/919/920) sebelum dan
   sesudah; selisih hanya yang terjelaskan per baris.
4. Selama fence naik: event first-delivery yang tertahan di
   pengirim/antrean HP tidak hilang — sesudah fence turun mereka
   masuk matcher kandidat dan tunduk invarian §9; rematch apa pun
   tetap karantina containment. Tidak ada replay paksa, tidak ada
   pelepasan massal untuk "mengejar" antrean.
5. Turunkan fence hanya sesudah smoke + invarian §9 hijau di
   billing itu; billing berikutnya tidak disentuh sebelum itu.
   Worker cron produksi (watchdog/cb-retry/effect/alert) diaktifkan
   terakhir, satu per satu, dengan namespace fence/job sendiri
   (§1–§2), dan diawasi 24 jam pertama bersama antrean karantina.

## 9) Invarian fixture terisolasi staging sebelum port — NOT RUN baru, otorisasi tersendiri

Probe ini tidak menjalankan fixture apa pun (read-only; fixture
baru di luar scope butuh otorisasi spesifik menurut review).
Bukti yang sudah ada di atas kandidat beku yang sama: regresi
639/0 agregat provenance campuran warganet + 503/0 deV2, targeted
A61D 24/0 + audit60 34/0 / 36/0, harness containment C1–C3,
B4 HTTP fixture PASS (dedupe, response-loss, auth negatif, revoke).
Itu belum menggantikan fixture invarian port berikut, yang wajib
hijau di staging terisolasi (namespace fixture, sink WA/email,
MikroTik dummy, egress produksi ditolak independen, 918/919/920
tidak disentuh) atas hash artefak final persis sebelum port:

1. **Delayed first-delivery:** event pertama tiba sesudah tagihan
   berkode sama lahir ulang untuk pelanggan lain → tidak retarget,
   karantina/ambigu tercatat, nol kredit ke tagihan salah;
   event sah tertunda yang buktinya lengkap → tepat satu kredit
   ke tagihan benar atau karantina berbukti, tidak dua-duanya.
2. **Binding immutable:** callback/checkout binding
   invoice/account/amount/currency tidak bisa dipindah;
   `authoritative_txn_id` berubah pada referensi sama →
   karantina; referensi berubah tanpa binding → karantina.
3. **Ledger tepat sekali:** duplikat notify, duplikat callback,
   retry worker sesudah crash sebelum/sesudah commit, response-loss
   → satu baris pemasukan, satu perpanjangan masa, poin sekali;
   panggilan pelepasan manual kedua tanpa kredit kedua.
4. **Containment ON (env=1):** rematch duplikat/kode-birth/operator
   → `logged` + `apply_note` sebab + nol kredit; force-match
   berbukti → tepat sekali; first-delivery tidak ikut terkarantina
   diam-diam (perilaku dinyatakan eksplisit).
5. **Checkout OFF:** POST checkout tertahan tanpa payment/binding/
   token baru kedua billing; legacy checkout v2New 503 tanpa
   opt-in; status-handler tanpa env otoritatif → retry/karantina,
   nol transisi.
6. **Fence:** `C2_FENCE` naik → notify/rematch/worker 503/lewati
   putaran, transaksi berjalan drain, turun fence → event tertahan
   diproses tepat sekali.

Sesudah port per billing (tanpa fixture produksi kecuali
diotorisasi eksplisit): smoke root 302, login 200, notify GET 405,
POST tanpa secret 401, worker/release web 403, bayar 200 (v2New),
log container tanpa fatal/warning baru, bukti SAPI env §6,
918/919/920 persis, antrean awal=akhir atau selisih terjelaskan
per baris, checkout OFF terbukti, karantina containment terbaca
dari antrean nyata. Hash live saja bukan bukti P0 tertutup;
first-delivery dinyatakan tertutup hanya dari matcher kandidat
terpasang + invarian di atas hijau.

## 10) Celah tersisa + keputusan yang dibutuhkan

1. **B4 kaki APK PASS** — syarat port bersyarat belum terpenuhi
   (emulator bersih jalur review 7733908250). Tanpa itu port
   tidak jalan berapa pun siap manifest ini.
2. **Izin migrasi DB produksi terpisah** per billing (§5),
   termasuk DDL konsolidasi + rehearsal klon + seed config.
3. **Keputusan containment** env=1 (rekomendasi) vs hardcode (§6);
   env=1 butuh rencana recreate container + bukti SAPI direhearsal.
4. **Diff 3 berkas drift warganet + 7 v2New** (§3); hasil merge
   mengubah hash artefak final → freeze + regresi terdampak.
5. **Infrastruktur host produksi:** worker cron/fence/lock/job
   namespace produksi di laptopgrt (belum ada) dan stbjkt
   (bertabrakan nama deV2) + penahan jalur masuk saat landing (§8).
6. **Otorisasi fixture invarian §9** di staging terisolasi, dan
   keputusan landing status-handler/checkout v2New dalam keadaan
   dikecualikan (§2).
7. D17 tetap NOT RUN, provenance B5 backlog — dinyatakan apa
   adanya, tidak ditutup persiapan ini.

**Kesimpulan:** manifest, hash artefak inti, paritas live, dan
rencana backup/migrasi/rollback/maintenance kini lengkap dan
terukur; preflight port **FAIL/BLOCKED kedua billing** sampai
celah 1–6 tertutup. Containment B hardcoded + SLA ≤24 jam tetap
jembatan yang berlaku; residual first-delivery P0 tetap terbuka
sampai port benar-benar terpasang dan terverifikasi.
