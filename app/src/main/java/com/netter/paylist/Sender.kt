package com.netter.paylist

import android.content.Context
import org.json.JSONObject
import java.io.OutputStreamWriter
import java.net.HttpURLConnection
import java.net.URL

/**
 * Mesin pengiriman antrean dengan rute.
 *
 * Dua macam item antrean:
 * - "single": payload untuk SATU rute (heartbeat, tes). Selesai begitu rute
 *   itu menjawab apa pun (2xx atau 4xx); gagal jaringan/5xx berarti antre lagi.
 * - "chain": payload pembayaran untuk RANTAI rute berurutan mengikuti
 *   prioritas. Rute yang menjawab match.status = 'matched' (atau 'ambiguous')
 *   adalah pemilik pembayaran: rantai berhenti. Rute yang menjawab 'logged'
 *   (tidak cocok): lanjut ke rute berikutnya. Gagal jaringan/5xx di tengah
 *   rantai: posisi disimpan di item, dicoba lagi nanti DARI rute yang sama.
 *   MVP-02 (acceptance audit 01): HANYA 'logged' eksplisit yang memajukan
 *   rantai. 4xx (401/403/429) dan respons 2xx yang malformed/kosong/tak
 *   dikenal adalah outcome TAK DIKETAHUI — parkir di rute yang sama dengan
 *   alasan yang terlihat, jangan maju, jangan buang. MVP-03: rute wajib
 *   HTTPS dan redirect dimatikan supaya secret tidak ikut ke host lain.
 *   Audit 02: hasil enqueue durable DITERUSKAN (Boolean) sampai listener;
 *   transisi rantai disimpan sesudah SETIAP item; rute hilang/dimatikan
 *   memarkir item, bukan dilewati; identitas pembayaran stabil lepas dari
 *   urutan rute; single (heartbeat/tes) punya kontrak respons sendiri
 *   (2xx/4xx terminal, hanya 5xx/jaringan yang retryable).
 *
 * Pelajaran insiden 5-6 Nov 2026 (antrean macet total karena satu rute mati):
 * flush TIDAK BOLEH berhenti di item pertama yang gagal. Satu item yang
 * tertahan hanya menahan dirinya sendiri; item lain tetap diproses. Item
 * heartbeat yang sudah kedaluwarsa (lebih dari 2 jendela 15 menit) dibuang
 * tanpa dikirim, karena heartbeat lama tidak berguna. Setiap kegagalan
 * dicatat ke log lokal DENGAN ALASANNYA (kode HTTP / jenis exception) dan
 * diringkas di Store.lastFailure supaya terlihat di layar utama.
 *
 * Header secret tetap X-QRIS-Secret: nama header adalah kontrak endpoint
 * yang sudah berjalan (notify.php), bukan nama app.
 */
class Sender(private val ctx: Context) {
    companion object {
        // Antrean dibaca-tulis dari beberapa thread (listener, heartbeat, UI):
        // kunci statis supaya tidak ada event yang hilang karena balapan.
        private val LOCK = Any()
    }

    fun enqueueToRoute(payload: JSONObject, routeId: String): Boolean {
        val item = JSONObject().apply {
            put("kind", "single")
            put("route_id", routeId)
            put("payload", payload)
        }
        return enqueueItem(item, payload.optString("dedupe_key") + "|single|" + routeId)
    }

    fun enqueueChain(payload: JSONObject, routeIds: List<String>): Boolean {
        val item = JSONObject().apply {
            put("kind", "chain")
            put("route_ids", org.json.JSONArray(routeIds))
            put("next", 0)
            put("payload", payload)
        }
        // Audit 02 (MVP-02): identitas antrean pembayaran stabil, lepas
        // dari urutan rute — qkey TIDAK lagi memuat daftar rute, supaya
        // pindai ulang sesudah reorder tidak membuat rantai paralel.
        // Tujuan item ini adalah snapshot route_ids di atas; edit rute
        // sesudah enqueue tidak mengubah tujuan pembayaran yang tertunda.
        return enqueueItem(item, payload.optString("dedupe_key") + "|chain")
    }

    /**
     * @return true bila item durable tersimpan (atau sudah ada); false bila
     * tulis durable gagal — pemanggil WAJIB memperlakukan enqueue sebagai
     * gagal (jangan akui notifikasi) supaya pindai ulang bisa mencoba lagi.
     * Audit 02 (MVP-01): hasil commit() diteruskan, bukan ditelan.
     * Catatan residual: SharedPreferences sudah menerapkan perubahan di
     * memori walau commit() gagal (perilaku platform); mitigasinya adalah
     * Boolean ini + jalur pindai ulang, bukan Room (di luar scope minimal).
     */
    private fun enqueueItem(item: JSONObject, qkey: String): Boolean {
        val kind = item.optString("kind")
        val dedupe = item.optJSONObject("payload")?.optString("dedupe_key").orEmpty()
        var stored = false
        synchronized(LOCK) {
            val store = Store(ctx)
            val q = store.queue()
            // Duplikat = qkey sama ATAU (dedupe_key + kind) sama — yang
            // kedua menutup item lama berformat qkey lama (memuat daftar
            // rute) supaya tidak ada rantai paralel untuk satu pembayaran.
            val duplicate = q.any {
                it.optString("qkey") == qkey ||
                    (it.optString("kind") == kind && dedupe.isNotEmpty() &&
                        it.optJSONObject("payload")?.optString("dedupe_key") == dedupe)
            }
            if (!duplicate) {
                item.put("qkey", qkey)
                q.add(item)
                stored = store.saveQueue(q)
            } else {
                stored = true
            }
        }
        if (!stored) {
            Store(ctx).setLastFailure("gagal menyimpan antrean (tulis durable gagal)")
            Store(ctx).logLocal("gagal menyimpan antrean: pembayaran tidak diantrekan, tunggu pindai ulang")
            return false
        }
        // Jaringan tidak boleh di thread utama: flush selalu di thread latar.
        Thread { flush() }.start()
        return true
    }

    fun flush() {
        synchronized(LOCK) { flushLocked() }
    }

    private fun flushLocked() {
        val store = Store(ctx)
        // Proses SEMUA item; yang belum selesai tetap di antrean dengan
        // urutan asal. Kegagalan satu item tidak menghentikan item lain.
        // Audit 02 (MVP-01): transisi (posisi rantai / hapus item) disimpan
        // SEBELUM efek jaringan berikutnya — antrean ditulis ulang sesudah
        // SETIAP item, dan hasilnya diperiksa. Bila tulis gagal, flush
        // berhenti dan item tersisa tetap di antrean yang tersimpan; item
        // yang sudah terkirim sebelum kegagalan tulis akan diproses ulang
        // pada flush berikut dan didedupe server (E2E-15) — jendela ini
        // dipersempit ke satu save per item, bukan satu save per flush.
        val queue = store.queue()
        var idx = 0
        while (idx < queue.size) {
            val item = queue[idx]
            if (processItem(store, item)) {
                queue.removeAt(idx)
            } else {
                idx++
            }
            if (!store.saveQueue(queue)) {
                store.setLastFailure("gagal menyimpan antrean saat flush (tulis durable gagal)")
                store.logLocal("flush berhenti: tulis antrean gagal, ${queue.size} item tetap di antrean")
                return
            }
        }
    }

    /** Label singkat payload untuk log: "heartbeat" / "tes" / "pembayaran RpX". */
    private fun describe(payload: JSONObject): String {
        return when (payload.optString("type")) {
            "heartbeat" -> "heartbeat"
            "test" -> "tes"
            "payment" -> "pembayaran Rp${payload.optLong("amount")}"
            else -> payload.optString("type", "event")
        }
    }

    /** Catat kegagalan pada item + log lokal (dibatasi supaya log tidak banjir). */
    private fun markFail(store: Store, item: JSONObject, what: String, routeName: String, error: String) {
        val attempts = item.optInt("attempts", 0) + 1
        val prevError = item.optString("last_error")
        item.put("attempts", attempts)
        item.put("last_error", error)
        item.put("last_try", System.currentTimeMillis())
        store.setLastFailure("$what ke rute $routeName: $error")
        if (attempts <= 2 || prevError != error) {
            store.logLocal("gagal: $what ke rute $routeName: $error (percobaan $attempts, dicoba lagi nanti)")
        }
    }

    /** @return true bila item selesai dan boleh dihapus dari antrean. */
    private fun processItem(store: Store, item: JSONObject): Boolean {
        val payload = item.getJSONObject("payload")
        if (item.optString("kind") == "chain") {
            val ids = Route.jsonStrings(item.optJSONArray("route_ids"))
            var next = item.optInt("next", 0)
            while (next < ids.size) {
                val route = store.routeById(ids[next])
                // Audit 02 (MVP-02): rute hilang/dimatikan/konfigurasi tidak
                // lengkap = PARKIR di rute ini, jangan dilewati diam-diam.
                // Melewati lalu return true saat semua logged berarti
                // pembayaran selesai tanpa bukti ke mana ia pergi.
                if (route == null || !route.enabled ||
                    route.url.isEmpty() || route.secret.isEmpty()
                ) {
                    item.put("next", next)
                    val why = when {
                        route == null -> "rute tidak ditemukan"
                        !route.enabled -> "rute dimatikan"
                        else -> "rute belum lengkap (URL/secret kosong)"
                    }
                    markFail(store, item, describe(payload), "rute ${ids[next]}", why)
                    return false
                }
                val res = post(route, payload)
                if (res.retryable) {
                    // Simpan posisi; item tertahan, item LAIN tetap diproses.
                    item.put("next", next)
                    markFail(store, item, describe(payload), route.name, res.error ?: "gagal jaringan")
                    return false
                }
                if (res.matched) {
                    if (item.optInt("attempts", 0) > 0) {
                        store.logLocal("${describe(payload)} akhirnya terkirim ke rute ${route.name}")
                    }
                    return true // diklaim rute ini: rantai selesai
                }
                // MVP-02: hanya 'logged' eksplisit dan tervalidasi yang
                // memajukan rantai. Hasil lain yang sampai ke sini sebagai
                // non-retryable adalah cacat — parkir di rute yang sama
                // (fail-closed), jangan maju ke billing berikut.
                if (!res.logged) {
                    item.put("next", next)
                    markFail(store, item, describe(payload), route.name, "respons tidak dikenal dari rute ${route.name}")
                    return false
                }
                next++ // 'logged' eksplisit: bukan milik rute ini, lanjut prioritas berikutnya
            }
            // Semua rute menjawab 'logged' eksplisit: tidak ada yang cocok.
            // Simpan bukti penyelesaian supaya jejak "unresolved all-logged"
            // terlihat di log, bukan sekadar item hilang dari antrean.
            store.logLocal("${describe(payload)}: semua rute menjawab logged (tidak ada yang cocok)")
            return true // semua rute menjawab tidak cocok: selesai
        }
        // Item "single" (heartbeat / tes untuk satu rute).
        val route = store.routeById(item.optString("route_id")) ?: return true
        if (!route.enabled) return true // rute dimatikan: item tidak relevan lagi
        if (route.url.isEmpty() || route.secret.isEmpty()) return true
        // Heartbeat kedaluwarsa: jendela dedupe-nya sudah lewat > 2 jendela
        // (30 menit) -> buang, heartbeat lama tidak berguna.
        if (payload.optString("type") == "heartbeat") {
            val bucket = payload.optString("dedupe_key")
                .substringAfterLast('-').toLongOrNull()
            val nowBucket = System.currentTimeMillis() / 900000
            if (bucket != null && nowBucket - bucket >= 2) {
                store.logLocal("heartbeat kedaluwarsa untuk rute ${route.name} dibuang")
                return true
            }
        }
        val res = post(route, payload)
        // Audit 02 (MVP-02): kontrak respons single TERPISAH dari pembayaran.
        // 2xx apa pun = bukti endpoint+auth tercapai, selesai (tidak retry
        // selamanya). 4xx = auth/endpoint salah — selesai juga, tapi
        // kegagalannya dicatat terlihat (bukan diam-diam). Hanya 5xx /
        // gagal jaringan yang retryable (transien).
        if (res.code in 200..299) {
            if (res.error != null) {
                store.logLocal("tes ke rute ${route.name}: server 2xx tanpa blok match — dianggap terkirim, periksa konfigurasi endpoint")
            } else if (payload.optString("type") == "test") {
                store.logLocal("tes ke rute ${route.name} terkirim OK")
                store.clearLastFailure()
            }
            return true
        }
        if (res.code in 400..499) {
            markFail(store, item, describe(payload), route.name, res.error ?: "ditolak server")
            return true // terminal: auth/endpoint salah, jangan antre selamanya
        }
        markFail(store, item, describe(payload), route.name, res.error ?: "gagal jaringan")
        return false
    }

    /**
     * Hasil POST satu rute (MVP-02): tiga keadaan yang dibedakan secara
     * eksplisit. `matched` = diklaim rute ini (matched/ambiguous).
     * `logged` = rute ini menjawab 'logged' secara eksplisit — SATU-SATUNYA
     * hasil yang memajukan rantai. `retryable` = outcome TAK DIKETAHUI
     * (4xx, 2xx malformed/kosong, 5xx, gagal jaringan, URL bukan HTTPS) —
     * parkir di rute yang sama, jangan maju, jangan buang.
     */
    private class Outcome(
        val matched: Boolean,
        val retryable: Boolean,
        val error: String?,
        val logged: Boolean = false,
        // Kode HTTP mentah (0 = tidak ada respons): dipakai kontrak single
        // audit 02 untuk membedakan 2xx/4xx/5xx tanpa menebak dari error.
        val code: Int = 0
    )

    /**
     * POST satu payload ke satu rute.
     * - 2xx + match.status 'matched'/'ambiguous': diklaim (matched=true).
     * - 2xx + match.status 'logged': bukan milik rute ini (logged=true).
     * - 2xx tanpa blok match / status tak dikenal / body malformed:
     *   outcome TAK DIKETAHUI (retryable=true) — jangan maju (MVP-02).
     * - 4xx: outcome TAK DIKETAHUI (retryable=true) — 401/403/429 tidak
     *   lagi memajukan rantai atau membuang pembayaran (MVP-02).
     * - 5xx / gagal jaringan: retryable=true dengan alasan.
     * - URL bukan HTTPS atau redirect: tidak dikirim (MVP-03).
     */
    private fun post(route: Route, payload: JSONObject): Outcome {
        // MVP-03: rute wajib HTTPS; redirect dimatikan supaya secret tidak
        // ikut terkirim ke host lain. URL bukan HTTPS = parkir (retryable),
        // bukan kirim. Rute staging lewat tunnel juga HTTPS.
        val url = try {
            URL(route.url)
        } catch (e: Exception) {
            null
        }
        if (url == null || url.protocol != "https") {
            return Outcome(false, true, "URL rute bukan HTTPS: ${route.url.take(60)}", code = 0)
        }
        return try {
            val conn = url.openConnection() as HttpURLConnection
            conn.instanceFollowRedirects = false
            conn.requestMethod = "POST"
            conn.setRequestProperty("Content-Type", "application/json")
            conn.setRequestProperty("X-QRIS-Secret", route.secret)
            conn.connectTimeout = 15000
            conn.readTimeout = 15000
            conn.doOutput = true
            OutputStreamWriter(conn.outputStream, Charsets.UTF_8).use { w ->
                w.write(payload.toString())
            }
            val code = conn.responseCode
            val body = try {
                val stream =
                    if (code in 200..299) conn.inputStream else conn.errorStream
                stream?.bufferedReader()?.readText().orEmpty()
            } catch (e: Exception) {
                ""
            }
            conn.disconnect()
            when {
                code in 200..299 -> {
                    // Kontrak endpoint notify.php: match.status salah satu dari
                    // 'matched' | 'ambiguous' | 'logged'. 'matched' berarti
                    // pembayaran diklaim rute ini; 'ambiguous' juga menghentikan
                    // rantai (pembayaran parkir di log rute ini untuk ditinjau
                    // manual — meneruskannya bisa melunasi dua sistem sekaligus).
                    // 'logged' = bukan milik rute ini (satu-satunya hasil yang
                    // memajukan rantai). Tanpa blok match / status tak dikenal /
                    // body malformed = outcome TAK DIKETAHUI: parkir, jangan maju.
                    val m = try {
                        JSONObject(body).optJSONObject("match")
                    } catch (e: Exception) {
                        null
                    }
                    val st = m?.optString("status").orEmpty()
                    when (st) {
                        "matched", "ambiguous" -> Outcome(true, false, null, code = code)
                        "logged" -> Outcome(false, false, null, true, code = code)
                        else -> Outcome(false, true, "respons tidak dikenal dari server (HTTP $code)", code = code)
                    }
                }
                code in 400..499 -> Outcome(false, true, "ditolak server (HTTP $code)", code = code)
                else -> Outcome(false, true, "server menjawab HTTP $code", code = code)
            }
        } catch (e: Exception) {
            val msg = e.message?.take(90)?.replace('\n', ' ').orEmpty()
            Outcome(false, true, "${e.javaClass.simpleName}${if (msg.isNotEmpty()) ": $msg" else ""}")
        }
    }
}
