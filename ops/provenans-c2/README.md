# Paket bukti provenans C2 — source PHP staging (audit 7416938417 butir 2b)

Dua berkas ini adalah **salinan persis** lapisan match C2 yang
terpasang di staging per 5 Des 2026, disertakan ke repo agar
auditor dapat meninjau source-nya (sebelumnya perbaikan F1/F2
harness b36 hanya ada pada lingkup laporan):

- `qris_match.php` — dari deV2 staging (`bayarQR/qris_match.php`,
  instalasi v2New, prefiks `qris_`, account `netter-shopeepay`).
- `paylist_match.php` — dari staging warganet laptopgrt2
  (`paylist/paylist_match.php`, prefiks `paylist_`, account
  `warganet`). Port cermin dari berkas yang sama.

Isi keduanya mencakup, dalam satu lapisan:

1. Provenans Opsi A + A+ (§13.13(44)+(49)): provider eksplisit
   operator; klaim kanonis `shopee:<digit>` hanya dari provider
   shopeepay + tepat satu deretan digit >= 12; digit tunggal
   wajib provider; settlement gopay/lainnya menulis baris watch
   permanen per instalasi; jalur otomatis menahan struk berdigit
   watch.
2. Serialisasi transaksi (audit 7416938417 butir 2a): watch
   ditulis dengan INSERT polos yang melaporkan konflik (bukan
   INSERT IGNORE); ikatan menulis watch untuk semua provider dan
   menolak bila digit dimiliki log lain; guard watch mengecualikan
   baris milik log sendiri; matcher menanam jangkar watch `auto`
   sebelum pencocokan kandidat sehingga balapan manual/otomatis
   terserialisasi pada PK (digits, account). Regresi konkuren:
   harness b37, 33/33 (lihat §13.13(51)).
3. K3 digit terpencar (§13.13(51)): deretan digit terpotong
   spasi/titik/strip yang gabungannya >= 12 digit ditolak sebagai
   ambigu di resolve/force-match dan di kunci bukti — tidak
   pernah digabung otomatis, tidak pernah turun kelas ke strip.

Kunci unik penegak (kedua staging, SHOW CREATE TABLE):
`{qris,paylist}_receipt_claims` PK (receipt_ref);
`{qris,paylist}_evidence_watch` PK (digits, account);
`{qris,paylist}_evidence_bindings` PK (evidence_key).

Berkas ini bukti staging; bukan source produksi. Produksi
v2New/warganet tidak berubah. Flag B14 dan CAPTURE_TO_ROOM_READY
tetap false; PR tetap draft; NO-GO tidak berubah.

## Pembaruan audit 7427573597 prioritas 3 (5 Des 2026)

Kedua file diperbarui ke keadaan terpasang saat ini:
- Gerbang provider ditegakkan di `bind_evidence` sendiri.
- resolve/force memvalidasi string bukti PENUH sebelum
  pemotongan 128 char; bind menerima string penuh.
- `evidence_fragmented` komprehensif (kelompok berapa pun,
  pemisah beruntun [spasi/tab/titik/strip/miring/koma],
  total ≥ 12, tanpa kelompok ≥ 12).
- Konflik watch dengan baris milik log itu sendiri
  idempoten di bind (jangkar 'auto' tidak memblokir
  resolusi lognya sendiri).
Bukti: b39 12/12, b39w 9/9, b40 10/10, b37w 27/27 +
regresi b34/b35/b36/b38 (lihat delta audit31 di PR #7).
