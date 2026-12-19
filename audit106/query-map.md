# Audit106-A — peta query terjangkau (composed restricted roles)

Basis: kandidat A102 manifest `68f0ea0a…` 28 berkas
(`candidate/hashes-final.txt`), tree `final/paylist` +
`final/bayarQR` di atas basis audit89. Pemetaan statis
fungsi terjangkau + bukti empiris harness composed
(denial privilege = park fail-closed, bukan kredit).

## Jalur notify (web uid1002, principal notify saja)

`notify.php` memanggil: capture log (`INSERT paylist_log` /
`qris_notif_log` ODKU `id=id`), `paylist_match_notification`
/ `qris_match_notification` (matcher), first-delivery guard
(karantina terikat `UPDATE log match_status/matched_*/`
`apply_note`, alert `INSERT alert_outbox`), duplicate
decision (view proyeksi hash DEFINER + `EXECUTE` anchor
proc), disburse guard (baca). Matcher membaca
payment/proforma, pelanggan, mitra (WG), poin_status,
pppoe/router, saldo_mitra, tombstone/generasi (kolom
sempit delta A102), dan menulis bookkeeping klaim
(event/spent/spent_amount_locks/legacy_quarantine_claims)
+ alert. Containment first-delivery: kandidat tunggal pun
`ambiguous` terikat, nol auto-apply; settlement hanya
release operator CLI.

Grant notify audit106 = baca matcher + tulis log-hold/
alert/claims di atas. Dicabut dari principal audit94:
`UPDATE payment/proforma/pelanggan/mitra`,
`INSERT pemasukan/pemasukan_hotspot/saldo_history`,
`INSERT effect_outbox`, `INSERT report`,
`UPDATE log applied_at`, SELECT mentah
releases/bindings, INSERT watch/receipt langsung
(R2, hanya prosedur anchor DEFINER).

Residual jujur: cabang matcher yang tidak terlatih harness
(spent/disbursement/legacy-pause/merchant v2/rematch)
bila membutuhkan grant di luar daftar akan park
fail-closed (500, log durabel), bukan kredit; grant
tambahan hanya sesudah query persisnya dibuktikan.

## Jalur writer (CLI authority executor-host-only)

`containment_release.php` operator uid1000/backup uid1001,
config otoritas 0640 uid1000:1005 (web uid1002 tidak bisa
membaca, harness X9), `release_authority.php` +
`paylist_apply`/`qris_apply`: settlement payment/proforma,
pelanggan masa/poin, mitra saldo + saldo_history, ledger
pemasukan(_hotspot), enqueue effect/alert, tuple
operations, bindings/releases/watch/receipt claims,
claims, log applied. Grant writer = SELECT/INSERT/UPDATE
tabel-tabel itu terenumerasi, SELECT tabel baca otoritas,
tanpa DELETE/DDL/global/db-wide/EXECUTE rutin delta.
RO = SELECT himpunan tabel writer yang sama.

## Worker / web / definer

Worker: claim/finalisasi effect+alert outbox (kolom
status/attempts/claimed_at/claim_token/message_id/
sent_at/last_error/+next_attempt_at effect) + SELECT
alert_config; tanpa enqueue/settlement. Kode worker
aktual (`effect_worker.php`/`alert_worker.php` basis
audit89) tidak dijalankan E2E di run ini — claim dibuktikan
SQL langsung principal worker; dispatch tetap nol
(attempts kandidat 0).
Web umum: SELECT settle/pelanggan/ledger +
UPDATE `pelanggan.nama_pelanggan` saja. Ini BUKAN
inventaris pool web billing legacy utuh — cutover pool
nyata tetap gerbang terpisah.
Definer: grant delta A102 saja, `ACCOUNT LOCK` sejak
CREATE sebelum grant apa pun, login ditolak terverifikasi,
view/proc DEFINER tetap jalan via notify.
