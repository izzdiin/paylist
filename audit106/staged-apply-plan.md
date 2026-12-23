# Rencana staged apply staging — untuk GO eksplisit owner

Belum diotorisasi. Nol mutasi staging sebelum GO owner
atas rencana ini + fakta #10–12/16 terkumpul.

1. **Pin ulang staging persis** (read-only dulu):
   fingerprint literal skema aktual WG + v2 (pra-DDL
   baseline: WG bigint/nol rutin-view; v2 target DB
   teridentifikasi persis, bukan fallback produksi),
   identitas TLS, host allowlist klien aktual (ganti
   172.% iso), inventaris akun/pool legacy, signed
   before-state. Drift = BLOCK, tanpa re-pin diam-diam.
2. **Hold eksternal aktual**: route hold + drain
   worker/callback terbukti (bukan assertion), checkout
   tetap OFF, release_enabled=false.
3. **DDL terbatas**: topup varchar WG + qris tuple v2 +
   trigger marker, backup .bak di luar webroot dulu,
   before/after fingerprint terpin, rollback DDL
   tertulis (restore skema dari backup terverifikasi).
4. **Provisi principal** via provision-a106.py (manifest
   pin di entrypoint), definer terkunci sebelum grant,
   checker exact, existing-exact/park/recover-park siap.
5. **Smoke terarah**: notify hold + duplikat, release
   operator WG+v2 tepat sekali (fixture sintetis),
   INSERT fabrikasi ditolak, nol dispatch, invarian.
6. **Rollback**: park terverifikasi + hold eksternal
   dipertahankan bila gagal; recover-park containment.
7. Produksi/pilot/merge/capture/release tetap NO-GO
   sampai gate #5–16 terbukti + GO terpisah.
