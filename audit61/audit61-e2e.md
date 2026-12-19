# Audit61 — E2E notify, karantina, isolasi, dan provenance APK

**Tanggal:** 15 Desember 2026.
**Ruang lingkup:** penilaian bukti audit58–60 ditambah verifikasi segar
staging dan cek adb read-only. Tanpa mutasi. Langkah swap secret yang
ditolak kebijakan tidak diulangi dan tidak diakali; akibatnya jalur
notify HTTP terautentikasi tetap belum teruji (lihat §4).

## 1) Regresi dan harness (bukti audit58–60)

- Regresi kanonis: warganet **639/0**, deV2 **503/0**.
- KPI kohort sintetis, kedua billing:
  - eligible **60/60** auto-settle, karantina **0**;
  - loss/double/wrong/unproven masing-masing **0**;
  - tidak-eligible **20/20** masuk karantina, dan manual release
    exact-once **20/20**.
  - Angka ini **bukan estimasi produksi**; review manusia **NOT RUN**.
- D34 unit: **43/0**.
- D36 tenant: **36/0**.

## 2) Verifikasi segar staging

- warganet: root **302**, `GET notify` **405**, `POST notify` tanpa
  secret **401**.
- deV2: sama — root **302**, `GET notify` **405**, `POST notify`
  tanpa secret **401**.
- `paylist_config`: **1 baris** di tiap staging, tanpa mekanisme
  secret uji terisolasi.
- Event **918/919/920** utuh, berstatus `logged`, `applied_at` NULL.

Artinya endpoint hidup dan menolak request tanpa secret, tetapi tidak
ada kredensial uji terisolasi yang sah untuk membuktikan jalur
terautentikasi dari ujung ke ujung.

## 3) APK D34, ZTE, dan provenance event

- APK D34: SHA256
  `bec746a56fd804f117ed075ce0ec6faf9e35b56cf082dc982abaa9449d3ac91d`,
  ukuran **2.685.784 byte**, sama dengan audit53–60.
- Audit60 mencatat ZTE **BLOCKED** (tidak terhubung), instal
  **NOT RUN**, D17 **NOT RUN**. Cek segar audit61 lewat
  `/opt/android-sdk/platform-tools/adb` di laptopgrt2 (read-only):
  ZTE kini terdeteksi berstatus `device` (model `ZTE_9047`), jadi
  hambatan koneksi audit60 tidak teramati pada cek ini. Instal tetap
  **NOT RUN** dan D17 tetap **NOT RUN** — audit61 tidak melakukan
  mutasi apa pun pada perangkat.
- Provenance event **FAIL**: waktu event hanya bersandar pada
  `postTime` OS, label dapat diedit, secret adalah secret rute bukan
  secret device, dan dedupe hanya memakai `hashCode32`/prefix40.

## 4) Penilaian

| Jalur | Nilai | Dasar |
|---|---|---|
| Log + rematch | **PASS** | Bukti audit60 |
| E2E notify HTTP terautentikasi | **NOT RUN** | Gap material; penutup sahnya kredensial uji terisolasi dari owner |
| Dedupe HTTP | **NOT RUN** | Belum teruji lewat HTTP terautentikasi |
| Karantina + manual release | **PASS** | Bukti audit60 (20/20 karantina, 20/20 exact-once) |
| Isolasi staging | **PASS** | Verifikasi segar §2 |
| Provenance APK — hash | **PASS** | SHA256 dan ukuran sama audit53–60 |
| Provenance APK — instal | **NOT RUN** | ZTE terdeteksi, tetapi instal tidak dijalankan |
| Provenance event | **FAIL** | `postTime` OS, label editable, secret rute bukan device, dedupe `hashCode32`/prefix40 |

## 5) Kesimpulan

Jalur log+rematch, karantina/manual, dan isolasi terbukti PASS dari
bukti audit60 dan verifikasi segar. Gap material yang tersisa adalah
E2E notify HTTP terautentikasi beserta dedupe HTTP, keduanya NOT RUN
karena tidak ada kredensial uji terisolasi; penutup sahnya adalah
kredensial uji terisolasi dari owner, bukan swap secret. Di sisi
perangkat, hash APK PASS dan ZTE kini terhubung, tetapi instal dan
D17 tetap NOT RUN, dan provenance event tetap FAIL.
