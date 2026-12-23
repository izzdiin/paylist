# Audit115 — provenance evidence-ref + recorder strict INSERT + kandidat terpin

Status **NO-GO / RELEASE HOLD, release OFF, checkout OFF**. Produksi tidak dimutasi, staging live hanya schema-only read-only. Menjawab re-audit audit114 PR #8 7977886126 / PR #7 7977889725; tanpa omnibus.

## A. Provenance (`a-provenance/`)
Run3 **PASS=92 FAIL=0** (runner 57/0 + harness 35/0; run1 80/12 run2 87/5 kesalahan harness tercatat). `--merchant-account` saja tidak cukup: release manual wajib `--merchant-evidence-ref` terverifikasi persis provider exact/account pin/nominal/order/txn, tercatat journal, retry tuple wajib reference persis. Klasifikasi package exact via `provider_packages`, unknown/conflict/config invalid held fail-closed, foreign-watch dipersempit unbound/unapplied. Handoff enabled teruji runtime. **Tidak diklaim otoritatif API**: residual human-review (operator mengarang reference cocok) butuh penerimaan eksplisit owner.

## B. Recorder strict INSERT (`b-recorder/`)
**PASS=29 FAIL=0** run1. Strict INSERT, hanya 1062 key `uq_catat_dedupe` persis idempoten; kegagalan nonduplikat nyata 500 nol parsial, retry payload persis tepat1 utuh; kontrol INSERT IGNORE audit114 terbukti sukses semu pada 1062 key lain. Settlement ditolak 14/14, rollback fingerprint pra-delta.

## C. Kandidat terpin + permintaan GO (`candidate-pin.md`, `c-go-request/`)
Kedua perbaikan satu kandidat terpin SHA-256 artefak/config/grants, belum apply. Draf permintaan GO staging terbatas: GO2 cutover+TLS lalu GO3 apply terpisah, prasyarat hold/drain aktual, timeout=held. Keputusan owner tersisa 5 di c-go-request.

Residual: #11 callback BLOCKED, GO1 penutupan belum terverifikasi, hold/drain+TLS aktual NOT RUN, GO2/GO3 terpisah.

Minta re-audit. Tanpa merge/pilot/produksi/capture/replay/live charge/dispatch/staging apply.
