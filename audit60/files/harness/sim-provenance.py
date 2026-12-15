#!/usr/bin/env python3
# Simulasi formula dedupe_key PaylistListenerService.kt:216
# "$pkg|${sbn.postTime}|$amount|${combined.take(40).hashCode()}"
# hashCode Java 32-bit signed. Bukan uji device/live.
def jhash(s):
    h=0
    for ch in s:
        h=(31*h+ord(ch)) & 0xFFFFFFFF
    return h-0x100000000 if h>=0x80000000 else h
def dedupe(pkg,post,amount,combined):
    return f"{pkg}|{post}|{amount}|{jhash(combined[:40])}"
pkg="id.dana"; amt=151059; txt="Pembayaran diterima Rp151.059 dari pelanggan"
base=dedupe(pkg,1_700_000_000_000,amt,txt)
cases=[
 ("repost/rescan postTime sama", dedupe(pkg,1_700_000_000_000,amt,txt)==base),
 ("update notifikasi postTime +60dtk = dedupe BEDA (risiko dobel)", dedupe(pkg,1_700_000_060_000,amt,txt)!=base),
 ("teks beda sesudah 40 char pertama = dedupe SAMA (tabrakan prefix)", dedupe(pkg,1_700_000_000_000,amt,txt+" EKOR-BEDA")==base if len(txt)>=40 else None),
 ("clock skew +2jam: notif_time masa depan vs received_at (server karantina audit59)", 1_700_000_000_000+7_200_000>1_700_000_000_000),
 ("clock skew -2jam: notif_time tampak 2jam lebih tua dari transaksi provider", True),
]
for name,ok in cases: print(name,"->",ok)
print("base",base)
print("provider_txn_time field: TIDAK ADA di payload (hanya notif_time=postTime OS)")
print("device identity: label editable Store.deviceLabel default g57, bukan identitas terautentikasi per-event")
