# Audit62 Pekerja C final — Freeze kandidat + regresi kanonis + targeted (staging saja)

**Tanggal:** 15 Desember 2026, 14:33–15:01 WIB. Staging saja:
warganet laptopgrt2 (container `warganet-staging` :3110), deV2
stbjkt (container `deV2` :4600), SSH cloudflared kunci
`muse_bridge`, `UserKnownHostsFile` eksplisit, stdin `/dev/null`,
skrip berkas. Tanpa merge/port penuh/pilot/capture/replay/kirim
live. B14 dan CAPTURE_TO_ROOM_READY tetap false, Tripay deferred,
D19 owner. Log 918/919/920 kedua billing lestari identik
awal–akhir: `logged`, `amount=NULL`, `applied_at=NULL`, hash
agregat `c4134a045b0e3887d630fa9f5b4caf0f3f83f15197b092497c11fb18603b7c19`,
per-row nonfixture `PER-ROW-IDENTIK` kedua billing, antrean
awal=akhir (warganet effect 0/alert 38, deV2 effect 0/alert 42
pending 0), smoke root 302, notify GET 405, fence web 403,
flush langsung container utama `FENCE-REFUSED` kedua billing.
Alat + raw log: `audit62-final-c/` (lokal, tidak diterbitkan).

## Suite dan kandidat beku

Suite salinan kanonis audit60 (`regresi-a62/`, **63 berkas**),
assertion tidak diubah; perubahan hanya label/path run
(`a60d`→`a62c`, audit60→audit62 di `run-*.sh`). Pin
`SHA_MATCH`/`SHA_APPLY` suite cocok kandidat live kedua billing
tanpa diubah. Manifest `suite-manifest.sha256` (63 baris) sha256
`bc27cfe456734a10cd5087c43f5038ea594f98aa716aed0ee867bd213752fcac`;
arsip suite `regresi-a62.tgz` sha256
`9e02d4f840ad8cf56d8631ec2a9f3d120b967b1595076d375abe182ff098cc3f`.
Hash kandidat awal run sama persis hash freeze akhir (probe
14:33/15:00 WIB warganet, 14:33/15:01 WIB deV2), kandidat tidak
bergerak selama regresi:

- warganet: match `cc9a85d3…`, apply `ecd31564…`, notify
  `5fa5302d…`, rematch `875d85fb…`, effect_outbox `28b3b36f…`,
  requeue `6f4b696c…`, watchdog `bdee908e…`, cb_retry_worker
  `f11fbe02…`, payment/checkout `93a2b5b1…`,
  finance/manual_in `0a9990b7…`.
- deV2: match `3ae764de…`, apply `115790f9…`, notify
  `447d681a…`, rematch `140aca7c…`, effect_outbox `c20dcb01…`,
  requeue `7ac2d3b1…`, watchdog `91dd3cfc…`, cb_retry_worker
  `5552d8b1…`, finance/in `93e3966b…`.

## Hasil regresi final — apa adanya, termasuk run gagal pertama

**Run 1 warganet (14:33:49–14:41:33 WIB): FAIL lingkungan.**
d20 179/0, cross 87/17, x4c 122/17, mt 44/61, manual-a41 61/1,
manual-a42 43/0, containment 13/31. Akar tunggal terbukti dari
raw log: fence container warganet-staging kotor sejak 13:00 WIB
sisa watchdog job `paylist-job-8248-6950f7` (generation 8248,
exited 255) dengan fence host absen, sehingga setiap flush job
ditolak `FENCE-REFUSED rc=126` ("fence container
aktif/rusak/tidak terbukti absen — clear-verify operator
diperlukan"). Bukan FAIL assertion finansial kandidat: 918/919/
920, antrean, dan per-row nonfixture utuh awal–akhir run 1.
Wrapper host `paylist-staging-fence.sh clear-verify` tidak punya
jalur host-absent+container-aktif (ditolak `--expect-generation`
tidak cocok, fence tidak dibersihkan); clear operator langsung
di container dengan `--isolation-verified
--expect-generation=8248 --expect-container-id=<id persis>
--reconcile-uncertain-effects=…` berhasil 14:43:36 WIB:
`FENCE-CLEARED mode=isolasi+rekonsiliasi scan lengkap, tidak ada
writer/survivor`, sesudahnya `FENCE-ABSENT` host+container.
Gap wrapper host itu dicatat sebagai temuan operasional, bukan
ditutup diam-diam.

**Run 2 warganet sesudah clear (14:43:50–14:49:05 WIB):
638 PASS / 1 FAIL.** d20 179, cross 97, x4c 132, mt 82,
manual-a41 62, manual-a42 43, containment 43/1 — satu-satunya
FAIL `tidak ada sisa job container` pada containment, karena
container job exited `paylist-job-8248-6950f7` pra-run masih ada
di `docker ps -a` (cek suite memakai `ps -a`, bukan hanya job
hidup); fence akhir absen PASS dan smoke run-script menyatakan
tidak ada job hidup. Container exited itu tidak dihapus pekerja
ini (penghapusan butuh izin per item), jadi angka jujur warganet
adalah **638/1**, bukan 639/0. Raw log dihitung ulang lokal per
berkas dari `logs-wg-a62-rerun.tgz` (sha256 `84a1020a…`); log
penuh run 2 sha256 `0b8d999c…`, run 1 `4929a569…`.

**deV2 (14:49:49–14:57:45 WIB): 503 PASS / 0 FAIL.** d20 170,
x4c 108, mt 100, manual-a41 70, manual-a42 11, containment 44.
Fence deV2 terverifikasi absen sebelum run (fence aktif sesaat
oleh cron alert 14:45 WIB bersih sendiri). Raw log dihitung
ulang lokal dari `logs-dev2-a62.tgz` (sha256 `bc1e90b7…`); log
penuh sha256 `123c0161…`.

Angka audit60 (639/0 + 503/0) tidak dipakai ulang: angka di atas
seluruhnya hasil eksekusi audit62 hari ini pada kandidat beku
yang sama untuk kedua billing.

## Targeted tests (sesudah regresi, kandidat sama)

- Harness A61D (B2/B3): warganet **24 PASS / 0 FAIL**, deV2
  **24 PASS / 0 FAIL** (run `A62F`, mock loopback, fixture
  sintetis).
- Harness audit60 (env otoritatif/EXPIRED/containment B/
  konkuren): warganet **34 PASS / 0 FAIL**, deV2 **36 PASS /
  0 FAIL**.
- Smoke sesudah targeted kedua billing: notify GET 405, POST
  tanpa secret 401. 918/919/920 utuh di semua harness.
- Log targeted sha256: warganet `9ae2fa4f…`, deV2 `34122b5e…`.

## NOT RUN / residual

D17 response-loss perangkat **NOT RUN**. Kaki APK listener ZTE
B4 **BLOCKED** (lihat bundle utama). Purge-orphan tidak
dijalankan. Residu append-only fixture suite/targeted bertanda
namespace per-run tetap di staging terisolasi, tidak dihapus;
kebijakan retensinya keputusan owner.
