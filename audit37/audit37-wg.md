# Audit37 — Warganet Staging (PR #8 `7641861227`)

Tanggal pengerjaan: 12 Des 2026 (WIB).
Lingkup: **billing warganet STAGING saja** — container `warganet-staging`
di laptopgrt2, port `:3110`, DB `warganet_staging`.
Tanpa produksi, tanpa merge, tanpa pilot, tanpa capture, tanpa push/posting
GitHub. Status Paylist tetap **PARTIAL / RELEASE HOLD**; dokumen ini bukti
staging, bukan GO.

Bukti mentah (harness, drive, log termasuk run gagal):
`~/workspace/pl28d-work/mvp-p1/a37-wg/` dan `a37-wg/regress/`.

## Ringkasan hasil akhir

| Drive final | PASS | FAIL | Log |
|---|---:|---:|---|
| P0 klaim spent + manual HTTP + P2 scan | 65 | 0 | `drive-p0-final.log` |
| P1 supervisor + stub WA/MT sukses & tidak pasti | 34 | 0 | `drive-p1-final.log` |
| Backlog gateway lambat >300 dtk + deploy wait 120 | 20 | 0 | `drive-backlog-run1.log` |
| Regresi Audit34-MT warganet | 82 | 0 | `regress-a34-run3.log` |
| Regresi Audit35-cross warganet | 97 | 0 | `regress-a35x-run2.log` |
| Regresi x4c pasca-D20 warganet | 132 | 0 | `regress-x4c-run3.log` |
| Regresi D20 warganet | 179 | 0 | `regress-d20-run3.log` |
| Regresi D21 R3 (holder terverifikasi) | 5 | 0 | `regress-d21-r3.log` |
| Regresi D21 D2a terkoreksi (bunuh daun) | 1 probe PASS | 0 | `regress-d21-d2a.log` |

Total baris PASS drive final di atas: **614 PASS, 0 FAIL** (ada tumpang
tindih cakupan antar-drive regresi; angka ini bukan 614 kasus unik).
Run gagal awal tetap disimpan dan didiagnosis di bawah; tidak dihapus.

NOT RUN / batas jujur:

- Produksi, merge, pilot, capture: **NOT RUN** (di luar lingkup).
- Response-loss Android pasca-commit: **NOT RUN**.
- Simulasi klik browser penuh (Playwright) atas `payment/index.php`:
  **NOT RUN**. Yang dilakukan: login HTTP sungguhan, render halaman dengan
  sesi, CSRF + tombol "Lepas manual" ada, POST endpoint dari sesi itu
  (drive P0), plus `node --check` 7 blok `<script>` inline hasil patch
  bersih (`ui-script-check.log`). Klik tombol di browser sungguhan belum.
- Survivor D-state yang tidak bisa dibunuh: **NOT RUN** sebagai uji;
  residual desain dicatat di bagian P1 (exit 125 `FENCING-GAGAL`).
- Klaim deadlock-free global: **tidak dibuat**. Hanya argumen satu lock
  untuk writer terinventarisasi, dengan batas writer di luar inventaris.
- Backlog memakai kadens tick manual 60 dtk di bawah lock yang sama
  (cron asli tidak punya env stub WA); tick cron asli teramati terlewat.
  Ini bukan klaim cron asli memproses stub.

## P0 D20 — klaim spent durable atomik

### Masalah

Lookup sidik ter-apply (`durable_spent_source` + matcher guard) belum
klaim atomik untuk dua log berbeda sebelum commit: dua apply bersamaan
dapat sama-sama lolos lookup, dan klaim bergantung pada baris log yang
dapat dihapus/dibalik/retensi.

### Desain yang diimplementasikan

Nominal adalah satu-satunya invarian bila judul/teks berubah atau
referensi muncul/hilang, jadi klaim berbasis sidik saja dapat dilewati
perubahan teks. Sebaliknya klaim nominal murni tanpa membedakan
referensi provider akan menahan dua pembayaran ShopeePay berbeda yang
terbukti sah. Karena itu dipakai baris kunci nominal + klaim identitas:

Tabel baru di DB staging (migrasi idempotent `a37-wg/a37-migrate.php`):

1. `paylist_spent_amount_locks` — PK `(account, amount)`. Baris kunci
   di-`SELECT ... FOR UPDATE` dalam transaksi apply untuk menyerikan
   apply bernominal sama pada akun sama.
2. `paylist_spent_claims` — unique `(account, amount, identity_key)`;
   kolom `receipt_ref`, `fingerprint_hash`, `log_id`, `payment_id`,
   `idtrx`, `claimed_at`; indeks `log_id`, `idtrx`.
   `identity_key`: `ref:<receipt_ref>` (bereferensi), `noref` (tanpa
   referensi), `manual:<evidence_key>` (pelepasan operator berbukti).
3. `paylist_manual_releases` — unique `log_id`, unique `evidence_key`;
   aktor/provider/nominal/action/`created_at`/`consumed_at`/`idtrx`.
   Dikonsumsi atomik dalam transaksi apply yang sama dengan pemasukan,
   sehingga event tertahan terikat ke ledger manual `idtrx`.

Indeks baru: `paylist_log.idx_a37_amount_status_applied
(amount, match_status, applied_at)`.

Fungsi baru di `paylist_match.php`: `paylist_spent_fingerprint_hash()`,
`paylist_manual_release_row()`, `paylist_spent_claim_conflict()`,
`paylist_claim_spent()`, `paylist_manual_release_create()`,
`paylist_manual_release()`.

Aturan konflik:

- Klaim lama `noref`/`manual` atas nominal sama menahan apply berikutnya
  walaupun judul/teks berubah atau referensi muncul belakangan.
- Dua struk dengan referensi provider berbeda boleh sama-sama lunas
  (terbukti pembayaran berbeda).
- Struk tanpa referensi sesudah klaim bereferensi ditahan (referensi
  hilang tidak membuktikan pembayaran berbeda).
- Referensi sama ditahan klaim resi dan klaim spent.
- Namespace memakai `paylist_evidence_account()` = `warganet`; klaim
  akun lain tidak menahan akun ini.
- Tabel klaim tidak tersedia = fail-closed/karantina.
- Nominal tidak ada/`<=0` = identitas kurang, apply ditolak/dikarantina.
- Legacy applied log pra-migrasi juga dicek dengan aturan sama, selain
  backfill klaim.
- Pelepasan manual untuk log tertentu melewati konflik hanya untuk
  log+payment+bukti itu; bukti sama tidak bisa dipakai ulang.
- Rematch sesudah lunas ditolak karena `applied_at` dan klaim manual.

Integrasi:

- Matcher menambah guard A37 sebelum pencarian kandidat: status
  `logged`, `suspected=true`, `via=a37-spent-claim`, `suspected_of`,
  catatan operator. Tanpa silent drop.
- `paylist_apply.php`: membaca `amount` log, memastikan
  `paylist_claim_spent` tersedia (auto-load `paylist_match.php` bila
  belum dimuat), cabang reguler dan top-up sama-sama memanggil klaim
  spent di dalam transaksi apply sebelum klaim payment/pelanggan.
  Rollback apply ikut membatalkan klaim/konsumsi rilis. Penolakan klaim
  spent dicatat ke `apply_note`.
- `paylist_resolve_spent()`: sesudah bind evidence, membuat manual
  release dalam transaksi yang sama (jalan pulih baris spent di dalam
  72 jam).
- `paylist_force_match()`: tetap menolak baris x4c/D20/A37 tertahan;
  untuk force-match yang sah membuat manual release dalam transaksi
  yang sama agar apply mengakui keputusan operator.
- `paylist_manual_release()`: untuk baris `logged/ambiguous/matched`
  belum ter-apply (bukan spent). Bukti wajib, provider wajib bila bukti
  memuat nomor panjang, bukti ambigu/terpencar ditolak. Payment tujuan
  harus UNPAID, berkode unik, nominal harapan sama persis. Bind
  evidence + manual release + transisi matched dalam satu transaksi,
  lalu apply; konsumsi rilis + klaim manual + pemasukan commit atomik.
  Aktor, bukti, provider tercatat di ikatan dan `apply_note` akhir.
  Sudah ter-apply: mengembalikan applied true dan menyatakan rematch
  tercegah.
- Endpoint `paylist_rematch.php`: action baru `manual-release`, tetap
  memakai sesi admin, CSRF `hash_equals`, role DB
  `administrator`/`super administrator`.
- UI `payment/index.php`: tombol "Lepas manual" di samping Force-match
  untuk baris non-spent, teks penjelasan menyebut lepas manual, JS
  `paylistAksi` yang sudah ada dipakai ulang.

Konsekuensi operasional yang disadari: pembayaran sah berikutnya dengan
nominal total yang sama (kode unik terlepas sesudah lunas lalu dipakai
lagi) ikut tertahan sampai operator melepas manual berbukti, kecuali
keduanya bereferensi provider berbeda. Ini marginal terhadap D20, yang
sudah menahan nominal sama dengan sidik generik identik; A37 memperluas
tahanan ke variasi teks/referensi hilang. Harga fail-closed atas
pelunasan ganda, dipulihkan lewat jalur manual berbukti di bawah.

### Migrasi dan backfill

Deploy pertama (`deploy.log`): `DDL-OK 3 tabel`,
`INDEX-DIBUAT idx_a37_amount_status_applied`, backfill
`ter-apply=56`, klaim sebelum `0`, sesudah `42`, baru `42`
(56 log ter-apply lama menghasilkan 42 klaim karena unique
nominal+identitas; klaim pertama menang). Rerun migrasi saat deploy v2:
indeks sudah ada, backfill baru `0`, klaim tetap `42` (`deploy-v2.log`).
Keadaan akhir: klaim spent `42` (backfill, fixture bersih), rilis
manual `0`.

### Uji nyata P0 (drive final 65 PASS, 0 FAIL)

1. **Race barrier** (7 PASS): dua log berbeda, dedupe key berbeda, dua
   invoice nominal sama, sidik sama, keduanya matched sebelum commit;
   runner hanya memuat `paylist_apply.php`, barrier berkas. Tepat satu
   applied, satu payment PAID, pemasukan tepat 1, klaim spent `noref`
   tepat 1, loser belum ter-apply dengan catatan klaim spent, masa
   aktif total tepat 30, outbox hanya milik pemenang.
2. **Judul/teks berubah** (bagian variants 14 PASS): matcher menahan
   `via=a37-spent-claim`; apply paksa matched ditolak; invoice tetap
   UNPAID.
3. **Referensi muncul/hilang/berbeda/sama**: referensi Shopee muncul
   sesudah klaim noref ditahan matcher + apply; referensi hilang
   sesudah settle bereferensi ditahan A37 + apply; dua referensi
   berbeda matched + lunas, klaim `ref:` tepat 2; referensi sama
   replay tertahan spent. Pemasukan variants tepat 3 sesuai pembayaran
   sah.
4. **Retensi** (8 PASS): log pemenang dihapus → klaim tetap 1, replay
   tertahan dan apply ditolak. Log pemenang dibalik
   (`applied_at=NULL`, status logged, matched dikosongkan) → replay
   tetap tertahan dan apply ditolak. Pemasukan tepat 2.
5. **Namespace antar-akun** (4 PASS): klaim akun `a37-akun-lain`
   nominal sama tidak menahan akun `warganet`; konflik terdeteksi di
   namespace akun lain; klaim dua akun berdampingan; replay akun sama
   tetap tertahan.
6. **Pembayaran asli identik di dalam dan di luar 72 jam** (11 PASS):
   di dalam jendela, pembayaran asli kedua tertahan, bukti terjaga,
   dipulihkan lewat `paylist_resolve_spent` berbukti, pemasukan 2,
   rematch tidak menggandakan. Di luar jendela (pemenang 200 jam lalu),
   pembayaran asli kedua tertahan dugaan, dipulihkan lewat
   `paylist_manual_release` berbukti, pemasukan 2. Bukti sama dipakai
   ulang untuk log ketiga ditolak. Klaim manual tepat 2.
7. **Pemulihan manual terautentikasi sungguhan** (HTTP + check 8 PASS):
   fixture admin staging `a37-admin` role `administrator` (dibuat
   harness, dibersihkan cleanup; sesi tidak dipalsukan). Login POST
   `login.php` → 302; GET `payment/index.php` dengan cookie sesi memuat
   CSRF dan tombol "Lepas manual"; POST `paylist_rematch.php` action
   `manual-release` dengan bukti + provider `gopay` → `ok=true`,
   `applied=true`; rematch sesudah lunas → `applied=false`; bukti sama
   untuk log lain ditolak karena sudah terikat; tanpa sesi → HTTP 401.
   Check DB: log ter-apply, payment PAID, pemasukan tepat 1, rilis
   terkonsumsi ke ledger manual, aktor `a37-admin` tercatat, bukti
   tercatat, `apply_note` memuat `lepas-manual-a37` + bukti + aktor,
   klaim spent manual ada, evidence binding ada.

Run P0 pertama (`drive-p0-run1.log`, 56 PASS 9 FAIL) gagal karena cacat
harness/desain skenario, bukan produk: invoice kandidat lain nominal
sama membuat matcher ambiguous pada skenario referensi berbeda;
namespace replay tertahan sebagai `spent` tetapi harness hanya menerima
`suspected`; legit di dalam 72 jam salah memakai manual-release
padahal jalan benarnya resolve tertaut. Harness diperbaiki, run2 dan
run final 65/0.

## P1 D21 — supervisor container + fencing terverifikasi

### Masalah

Cron memakai host `timeout 55 docker exec`, tidak membuktikan PHP
container berhenti; flock host dapat lepas sementara PHP/child di
container masih hidup dan menulis router.

### Implementasi

Berkas baru live `paylist/worker_supervisor.php`:

- Hanya CLI. Argumen `--timeout=<detik> --label=<label> -- <script>`.
- Allowlist script: `effect_worker.php`, `mikrotik_watchdog.php`,
  `alert_worker.php`. Berkas uji `/tmp/a37-*.php` hanya bila env
  operator `PAYLIST_SUPERVISOR_ALLOW_TEST=1`; cron tidak menyetel env ini.
- Anak dijalankan dengan `/usr/bin/setsid`, process group sendiri,
  `pgid == pid` anak. Deadline cron 50 detik.
- Timeout: SIGTERM ke seluruh process group, tenggang 5 detik, SIGKILL
  grup bila masih hidup, reap, verifikasi tidak ada anggota grup
  tersisa via `posix_kill(-pgid,0)` + pindai `/proc`.
- Supervisor baru keluar sesudah verifikasi, sehingga `docker exec`
  kembali dan flock host lepas hanya sesudah PHP/child mati.
- Exit: `124` timeout terverifikasi bersih; `125` fencing
  gagal/survivor; selain itu exit code anak.
- Baris log terstruktur: label, script, pid, pgid, timeout, durasi,
  timed_out, term, kill, child_exit, `verified_no_survivors`.
- Residual jujur: survivor D-state yang tidak bisa dibunuh menghasilkan
  exit 125 + `FENCING-GAGAL`; supervisor tidak bisa menahan flock host
  dari dalam container sesudah `docker exec` kembali, jadi
  operator/deploy harus memperhatikan log/exit itu.

Cron sesudah migrasi A37 (`migrate-cron.log`, backup cron `.bak` di luar
webroot):

```cron
*/1 * * * * root flock -n /var/lock/paylist-staging-singlewriter.lock timeout 55 docker exec warganet-staging php /var/www/html/paylist/worker_supervisor.php --timeout=50 --label=effect -- effect_worker.php >> /var/log/wg-staging-effect-worker.log 2>&1
*/1 * * * * root sleep 30; flock -n /var/lock/paylist-staging-singlewriter.lock timeout 55 docker exec warganet-staging php /var/www/html/paylist/worker_supervisor.php --timeout=50 --label=watchdog -- mikrotik_watchdog.php >> /var/log/wg-staging-a34-watchdog.log 2>&1
*/5 * * * * root sleep 45; flock -n /var/lock/paylist-staging-singlewriter.lock timeout 55 docker exec warganet-staging php /var/www/html/paylist/worker_supervisor.php --timeout=50 --label=alert -- alert_worker.php >> /var/log/wg-staging-alert-worker.log 2>&1
```

Alert sebelumnya bypass lock (tanpa flock); sekarang ikut lock bersama
dan supervisor, stagger 45 detik.

Stub WA: `effect_outbox.php` menerima env operator
`PAYLIST_WA_GATEWAY_URL`; default tetap
`https://wawarga.netter.my.id/send/message`; skema selain
`http://`/`https://` jatuh ke default. Cron biasa tidak menyetel env
ini, perilaku tidak berubah.

### Uji P1 (drive final 34 PASS, 0 FAIL)

- **Long worker + child**: worker uji spawn child `sleep 30`, keduanya
  akan menulis marker. Supervisor `--timeout=3`: exit 124, durasi
  ~3,5 dtk, `timed_out=1`, `term=1`, `verified_no_survivors=1`. Tidak
  ada PHP/child tersisa, marker tidak tertulis, flock bebas sesudahnya.
- **WA stub SUKSES**: outbox WA menjadi `sent`, message_id stub
  tercatat, store stub satu kiriman untuk dedupe itu selain ping.
- **WA respons tidak pasti**: stub menerima dan mencatat dedupe, tidur
  12 dtk; klien curl timeout 10 dtk. Tick pertama outbox kembali
  `pending`, attempts 1, last_error curl timeout. Backoff dipangkas
  harness; retry dedupe sama mengembalikan message_id sama tanpa
  kiriman kedua; outbox `sent`, attempts 2. Report sent fixture tepat
  2 (WA sukses + WA uncertain), tanpa duplikat.
- **MikroTik fake SUKSES**: outbox MT `sent`, profil secret berubah
  `ISOLIR` → `A37-Profile`, comment terisi.
- **MikroTik lambat**: fake delay print 8 dtk, supervisor timeout 3 dtk
  di tengah `/ppp/secret/print`. Exit 124, `verified_no_survivors=1`,
  tidak ada PHP worker tersisa. Tunggu 10 dtk sesudah flock lepas:
  profil tetap `ISOLIR`, fake log hanya login/profile print/secret
  print, tidak ada set/tulis router sesudah flock lepas.
- **Sesudah timeout**: watchdog rc 0; deploy idempotent rc 0 (0 berkas
  diubah); klaim MT sending dituakan 200 dtk, watchdog reap 1 ke
  pending; tick MT retry sukses, profil menjadi `A37-Profile`;
  provisioning/outbox dibuat failed, requeue CLI di bawah lock sukses
  `ok=true`, outbox kembali pending attempts 0.

Run P1 pertama/kedua (`drive-p1-run1.log` 23/11, `drive-p1-run2.log`
25/9) gagal karena harness/drive: drive memegang flock fd 8 lalu
memanggil `flock` tick di script yang sama (tick menunggu 60 dtk);
`pkill -f` stub membunuh shell pembungkus; outbox yatim fixture retensi
belum dibersihkan cleanup awal; quoting `php -r` clear-backoff salah;
pidfile `setsid` bukan PID PHP sebenarnya. Diperbaiki (mode harness
`clear-backoff`, `a37-kill-stubs.php` memindai `/proc`, cleanup outbox
yatim), run3 dan run final 34/0.

Observasi insiden yang dicatat jujur: sesudah P0 run2, fixture outbox
WA/MT sempat pending saat lock dilepas sebelum cleanup manual; tick
cron 12 Des 11:12 WIB memproses sebagian baris WA fixture yatim ke
gateway WA biasa karena env stub tidak ada di cron, nomor fixture
`6280000000000`, hasil `sent=0`, `requeued=2`, tidak ada kiriman sukses
tercatat. Cleanup harness kemudian diperbaiki menghapus outbox yatim
payload A37/nomor fixture dan provisioning router A37. Hal serupa
terjadi pada tick worker sesudah restart di regresi D20 (WA fixture
dicoba, requeued). Tidak ada kiriman sukses ke nomor sungguhan.

### Backlog berkelanjutan / gateway lambat >300 detik (20 PASS, 0 FAIL)

`drive-a37-backlog-wg.sh`: 14 baris WA pending, stub `slow9` (9 dtk per
kirim), budget WA 2/tick, kadens tick manual 60 dtk di bawah lock
bersama yang dipegang seluruh drive (tick manual = `docker exec`
supervisor langsung di bawah lock yang sama; flock kedua akan
deadlock). Watchdog dijalankan di sela tiap tick. Total durasi
**379 dtk** (>300), progres terbatas tepat 2 sent per tick
(pending 14→12→10→8→6→4→2→sent 14), heartbeat segar tiap tick
(umur 0 dtk), watchdog rc 0 tiap sela. Log cron asli tidak tumbuh
selama lock dipegang (worker 2465→2465, watchdog 1065→1065, alert
2321→2321): tick cron worker/watchdog/alert terlewat teramati. Sesudah
lock lepas +75 dtk, log cron tumbuh lagi (worker 2467, watchdog 1067)
dengan baris supervisor `verified_no_survivors=1`. Batas: kadens manual
meniru cron; cron asli tidak memproses stub karena tidak punya env
`PAYLIST_WA_GATEWAY_URL`.

### Deploy wait 120 detik non-FIFO flock

Selama backlog, deploy singlewriter `--wait 120` dijalankan di latar:
selesai **rc 3 `LOCK-BUSY`** sesudah menunggu 120 dtk ("ditolak bersih,
tidak ada yang ditulis"), SHA live match tidak berubah. Pendatang baru
`flock -n` selama deploy menunggu juga ditolak selama lock dipegang.
Dokumentasi batas: flock tidak memberi jaminan FIFO/urutan waiter;
waiter lama dapat didahului tick/pendatang baru yang datang saat lock
bebas. Uji ini membuktikan batas tunggu 120 dtk dan penolakan bersih,
bukan keadilan antrean. Berkas lock tidak dihapus.

### Inventaris writer/konsumen lock (`inventory-lock.log`, `inventory-writers.log`)

Lock bersama: `/var/lock/paylist-staging-singlewriter.lock`, **inode 6**
(terverifikasi di inventaris dan keadaan akhir; semua cron di bawah
memakai jalur yang sama, tanpa bypass):

| Writer/konsumen | Jalur | Lock |
|---|---|---|
| Cron effect worker (tiap menit) | supervisor → `effect_worker.php` | bersama, `flock -n` |
| Cron watchdog (tiap menit, sleep 30) | supervisor → `mikrotik_watchdog.php` | bersama, `flock -n` |
| Cron alert (tiap 5 menit, sleep 45) | supervisor → `alert_worker.php` | bersama, `flock -n` (sebelumnya bypass) |
| Deploy singlewriter | `audit35-singlewriter.sh --wait 120` | bersama |
| Migrasi DB/cron A37 | `deploy-a37-wg.sh`, `a37-migrate-cron.sh` | bersama |
| Drive/harness A37 + salinan regresi A34/A35/x4c/D20/D21 | `a37-wg/*.sh`, `a37-wg/regress/*.sh` | bersama saja |
| Requeue manual | `mikrotik_requeue.php` CLI | di bawah lock bersama (diuji P1) |

Berkas lock lama masih ada di disk dan **tidak dihapus**:
`/var/lock/audit33-deploy-wg.lock` (inode 4),
`/var/lock/wg-staging-a34-watchdog.lock` (inode 5),
`/var/lock/wg-staging-effect-worker.lock` (inode 3). Drive lama di luar
salinan A37 (mis. `a34-mt/drive-wg.sh` asli, drive Audit36-D21 asli)
masih merujuk lock lama; salinan regresi A37 diubah hanya lock bersama
untuk membuktikan tidak perlu bypass/nesting lock lama.
`audit35-singlewriter.sh` masih memuat nama lock lama untuk flavor lain
(dev2/audit33) di kode generiknya; jalur warganet yang dipakai di sini
hanya lock bersama.

Writer DB di luar flock (endpoint web, bukan konsumen lock host):
`notify.php` (matcher/apply), `paylist_rematch.php`
(rematch/force-match/manual-release/resolve), `payment/index.php`,
`catat.php`, finance manual. Mereka tidak mengambil flock host;
keselamatan konkurensinya bertumpu pada transaksi DB, klaim resi,
klaim spent A37, dan GET_LOCK per pelanggan di outbox — bukan pada
singlewriter. Karena itu **tidak ada klaim deadlock-free global**:
argumen satu lock hanya berlaku untuk writer host terinventarisasi di
atas; writer di luar inventaris atau pemakai lock lama dapat tetap
berjalan bersamaan dengan tick cron.

## P2 — pertumbuhan scan sidik + privasi/retensi

Query lookup nominal+matched+applied pada tabel sintetis
`a37_scan_synth` (di-drop sesudah uji), dari `p2-scan` drive P0:

| Volume | Indeks | EXPLAIN type | key | rows | rata-rata |
|---:|---|---|---|---:|---:|
| ~10.000 | tanpa | `ALL` | NULL | 10001 | 10,87 ms |
| ~100.000 | tanpa | `ALL` | NULL | 100001 | 50,77 ms |
| ~300.000 | tanpa | `ALL` | NULL | 300001 | 144,81 ms |
| ~300.000 | berindeks | `range` | `idx_scan` | 1 | 1,058 ms |
| `paylist_log` live 3.110 | A37 | `range` | `idx_a37_amount_status_applied` | 1 | — |
| klaim spent | PK | `ref` | `PRIMARY` | 1 | — |

Interpretasi: scan tanpa indeks tumbuh kira-kira linear terhadap jumlah
baris; indeks A37 dan PK klaim membuat lookup nominal/klaim tidak
bergantung scan penuh.

Privasi/retensi klaim spent: hanya menyimpan nominal, hash SHA-256
judul+teks, ID log/payment, idtrx. Tidak menyimpan nama, nomor HP, atau
isi notifikasi mentah. Retensi permanen/tanpa TTL karena menghapus
klaim membuka replay; klaim tidak ikut retensi/penghapusan baris log.
Rilis manual menyimpan aktor, bukti yang diberikan operator, provider,
nominal, dan ikatan ke ledger; bukti adalah referensi yang dimasukkan
operator, bukan isi notifikasi pelanggan.

## Berkas berubah + SHA sebelum/sesudah

Deploy via singlewriter lock bersama `--wait 120`, backup `.bak` di luar
webroot `/usr/local/app/app-warganet-staging/backup-audit37-20261212/`
(5 berkas deploy pertama + backup match v1 akhiran PID + 3 backup cron;
nama tanggal `20261211` pada `.bak` berkas berasal dari skrip
singlewriter lama, bukan tanggal pengerjaan), stage rename atomik,
`php -l` + include www-data untuk berkas include-safe, smoke `/` 200,
auth probe notify POST `{}` 401 (`deploy.log`, `deploy-v2.log`).

| Berkas live | SHA sebelum | SHA sesudah |
|---|---|---|
| `paylist/paylist_match.php` | `59e9e3d0a92b9e793a9deaab474164368d8c3a515e95659e656a6698e5434940` | `433fd38b616926a029097c3c1e440ce7a6bc2f75f3de5b4bf09acfde2471b783` |
| `paylist/paylist_apply.php` | `cbc37a7845a68f3875b3b2338e2193182d2f19afacb03b04c3b405baffb4f6c9` | `26a9282692a04a8b22947dc23d0eb2c026ded4c30f2605d3c80c3d0e4a8892eb` |
| `paylist/paylist_rematch.php` | `4d6504bf32566f8173abfac39b1f1cdc2f438e90a9ecea0208fefeea4582a1b3` | `436b9bb3b01a40f73bef401d7ac502724ffbeb6b9729baf6513d7a53465012f1` |
| `payment/index.php` | `03dcf492285b3dadfd22a99743867f9c2bf845a761f160af8788957ea4023e13` | `0e75fe9950937aa9f22eb9afd2f4392203e983ecf1c4315d95a8095d0e0231f5` |
| `paylist/effect_outbox.php` | `e9bd744e355a7630784adf30bd08816719beccd1d86130fb67f5e278d1d39df9` | `061ad979e6e544a39958a724d5eef1db5c84e91eec3868581266674539af9fad` |
| `paylist/worker_supervisor.php` | belum ada | `4853542c42710e8081772c42a612df1624bc2c3ef30c0ef9e51880835d6f211f` |

Match deploy pertama SHA
`dbccf7c868d60db75c606110c7484b5e38b5b3a38b703e8c77c53969c9f3b189`;
deploy v2 hanya mengubah teks catatan penolakan D20 agar memuat frasa
lama "lunasi manual di finance atau lepas-manual berbukti", menjadi SHA
final `433fd38b...`. Drive final P0/P1 dan semua regresi di atas
dijalankan pada SHA live final ini. Semua berkas patch dan supervisor
lulus `php -l` di container sebelum deploy dan pada verifikasi akhir
(`final-state.log`).

Cron sebelum: worker/watchdog `timeout 55 docker exec ... <worker>.php`
langsung (tanpa supervisor), alert tiap 5 menit tanpa flock. Cron
sesudah: lihat bagian P1. Backup cron `.bak` di direktori backup yang
sama.

## Regresi warganet

Salinan regresi di `a37-wg/regress/` disesuaikan: SHA
match/apply/effect_outbox ke SHA A37 final, hanya lock bersama (baris
lock lama worker/watchdog dihapus dari drive salinan), purge klaim
spent fixture berdasarkan prefix idtrx sebelum hapus pemasukan.
Penyesuaian fixture karena klaim nominal durable: nominal skenario yang
sebelumnya dipakai ulang antar-mode dalam satu drive dibuat unik per
skenario. Ini isolasi fixture, bukan pelemahan produk; tanpa itu
pemenang skenario berikutnya memang tertahan klaim skenario sebelumnya
(fail-closed bekerja, terbukti pada run gagal pertama).

- **D20**: run1 145 PASS 34 FAIL (`regress-d20.log`, nominal dipakai
  ulang antar-mode, mis. `111081` diklaim mode replay menahan mode
  release/legit/concurrent/restart), run2 170/9 (sisa hardcode nominal
  log-only), run3 final **179 PASS 0 FAIL** termasuk replay, ref,
  ambig, release, legit, concurrent, apply, race, restart container.
- **x4c pasca-D20**: run1 120/12 (x5 nominal `112089` sudah diklaim
  x4c), run2 126/6 (fake MikroTik belum tersalin ke `regress/`,
  `FAKE-DOWN`), run3 final **132 PASS 0 FAIL** (`FAKE-UP`, x4c 28/28
  TEMUAN=0, x5 17/17).
- **Audit35-cross**: run1 96/1 (ekspektasi lama `loser_noted` pada x4b;
  perilaku sekarang `suspected via=x4c-notiftime`), run2 final
  **97 PASS 0 FAIL**.
- **Audit34-MT**: run1 56/17 (t2 nominal `101080` sudah diklaim
  backfill log legacy), run2 81/1 (t10 GET_LOCK holder belum lepas saat
  flush langsung), run3 final **82 PASS 0 FAIL** sesudah basis fixture
  unik dan retry terbatas t10.
- **D21**: D2a terkoreksi PASS (lock bisa sesudah daun dibunuh dalam
  7 mdtk, berkas lock tetap ada); R3 holder terverifikasi **5 PASS
  0 FAIL** (tick worker/watchdog terlewat selama hold 70 dtk, jalan
  lagi sesudah lepas). Recheck penuh R2 240 dtk steady-state tidak
  dijalankan terpisah; cakupan tick tiap menit + terlewat + jalan lagi
  terbukti dari backlog 379 dtk dan R3.

## Keadaan akhir dan kebersihan fixture

Verifikasi akhir di bawah lock bersama (`final-state.log`,
`cleanup-final.log`):

- Pelanggan kontrol `999999997`: `ISOLIR/0/0`.
- Log lama `918/919/920`: tetap `logged` 3/3, tidak disentuh.
- Outbox `0`, provisioning `0`.
- Klaim spent `42` (backfill), rilis manual `0` (2 baris rilis fixture
  A36D20 force-match yang tertinggal dihapus pada cleanup akhir),
  evidence bindings `4` (awal), evidence watch `0`, receipt claims `0`.
- Fixture payment/pemasukan/klaim/log prefix A37, A36D20, A35X, A34MT:
  semua `0`. Admin fixture `a37-admin`: `0`.
- Indeks `idx_a37_amount_status_applied` ada (3 baris indeks).
- SHA live 6 berkas cocok tabel di atas; `php -l` bersih semuanya.
- Smoke `/` 302 (redirect login; deploy smoke mencatat 200 pada jalur
  smoke singlewriter), notify POST `{}` 401.
- Cron worker/watchdog/alert: lock bersama inode 6 + supervisor.
- Lock lama tetap ada, tidak dihapus. Backup `.bak` di luar webroot utuh.
- Tidak ada proses stub tersisa di container; berkas uji `/tmp` container
  dibersihkan. Salinan kerja host tetap di `/root/a37-deploy/` staging.
- Tidak ada perubahan produksi, merge, pilot, capture, push GitHub,
  atau posting PR.

## Kesimpulan staging

P0: klaim spent sekarang durable dan atomik di dalam transaksi apply,
independen dari siklus hidup log; race dua log, perubahan judul/teks,
referensi muncul/hilang, penghapusan/pembalikan log, namespace
antar-akun, pembayaran asli di dalam/luar 72 jam, dan pemulihan manual
terautentikasi sungguhan semuanya terbukti tanpa settlement ganda dan
tanpa silent drop. P1: eksekusi cron sekarang terbatas dan terawasi di
dalam container; timeout membunuh process group dan memverifikasi tidak
ada survivor sebelum flock host lepas, termasuk tidak ada tulis router
sesudahnya; backlog gateway lambat >300 dtk berprogres terbatas dengan
tick cron terlewat teramati; deploy wait 120 menolak bersih tanpa
jaminan FIFO. P2: scan tanpa indeks tumbuh linear, indeks A37/PK klaim
menghilangkan scan penuh, dengan catatan privasi/retensi di atas.

Status tetap **PARTIAL / RELEASE HOLD**: bukti ini staging saja dan
tidak mengotorisasi merge, pilot, capture, atau produksi.
