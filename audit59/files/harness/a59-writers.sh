#!/bin/sh
# Inventaris penulis moneter audit59: berkas PHP menulis tabel moneter.
cd /var/www/html || exit 1
PAT='(INSERT INTO|UPDATE|DELETE FROM)[[:space:]]+`?(pemasukan|pemasukan_hotspot|saldo_mitra|deposit|saldo_history|payment|proforma|pelanggan|paylist_|qris_)'
grep -rliE "$PAT" --include='*.php' . 2>/dev/null | sort > /tmp/a59-writers.txt
echo "writers_total=$(wc -l < /tmp/a59-writers.txt)"
grep -rli 'paylist_writer_version' --include='*.php' . 2>/dev/null | sort > /tmp/a59-gen2.txt
echo "gen2_total=$(wc -l < /tmp/a59-gen2.txt)"
echo "-- gen2 files"; cat /tmp/a59-gen2.txt
echo "-- writers not gen2"; comm -23 /tmp/a59-writers.txt /tmp/a59-gen2.txt
echo "-- writers list"; cat /tmp/a59-writers.txt
