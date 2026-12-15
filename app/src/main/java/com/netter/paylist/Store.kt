package com.netter.paylist

import android.content.Context
import android.content.SharedPreferences
import android.os.SystemClock
import org.json.JSONArray
import org.json.JSONObject
import java.util.UUID

/**
 * Satu rute tujuan: notifikasi dari paket sumber tertentu diteruskan ke satu
 * endpoint billing. Urutan rute di daftar = urutan prioritas untuk paket yang
 * dipakai bersama (mis. satu aplikasi merchant untuk dua sistem billing):
 * endpoint pertama yang menjawab "matched" adalah pemilik pembayaran itu.
 */
data class Route(
    val id: String,
    val name: String,
    val packages: List<String>,
    val url: String,
    val secret: String,
    val keywords: List<String>,
    val enabled: Boolean,
    // Audit 04 (MVP-03): sidik secret (SHA-256 hex) — hanya diisi dari
    // snapshot rantai. Rute yang disimpan di preferensi tidak memakainya.
    val secretSha256: String = ""
) {
    fun toJson(): JSONObject = JSONObject().apply {
        put("id", id)
        put("name", name)
        put("packages", JSONArray(packages))
        put("url", url)
        put("secret", secret)
        put("keywords", JSONArray(keywords))
        put("enabled", enabled)
    }

    /** Snapshot tujuan rantai TANPA secret (audit 04, MVP-03): yang
     * dibekukan hanya sidik secret (SHA-256 hex), bukan secret-nya.
     * POST selalu memakai secret rute LIVE yang sidiknya cocok. */
    fun toSnapshotJson(): JSONObject = JSONObject().apply {
        put("id", id)
        put("name", name)
        put("url", url)
        put("secret_sha256", sha256Hex(secret))
        put("enabled", enabled)
    }

    companion object {
        val DEFAULT_KEYWORDS =
            listOf("qris", "pembayaran", "berhasil", "diterima", "masuk", "transfer")

        fun sha256Hex(v: String): String {
            val md = java.security.MessageDigest.getInstance("SHA-256")
            val bytes = md.digest(v.toByteArray(Charsets.UTF_8))
            return bytes.joinToString("") { "%02x".format(it) }
        }

        fun fromJson(o: JSONObject): Route = Route(
            id = o.optString("id").ifEmpty { UUID.randomUUID().toString() },
            name = o.optString("name"),
            packages = jsonStrings(o.optJSONArray("packages")),
            url = o.optString("url"),
            secret = o.optString("secret"),
            keywords = jsonStrings(o.optJSONArray("keywords")).ifEmpty { DEFAULT_KEYWORDS },
            enabled = o.optBoolean("enabled", true)
        )

        /** Route dari snapshot: secret SELALU kosong — snapshot tidak pernah
         * memasok secret untuk POST; yang dipakai adalah rute live.
         * Migrasi: snapshot format audit 03 menyimpan secret mentah (tanpa
         * sidik) — sidik dihitung sekali dari secret itu, lalu secret-nya
         * tidak dipakai lagi. */
        fun fromSnapshotJson(o: JSONObject): Route = Route(
            id = o.optString("id").ifEmpty { UUID.randomUUID().toString() },
            name = o.optString("name"),
            packages = emptyList(),
            url = o.optString("url"),
            secret = "",
            keywords = emptyList(),
            enabled = o.optBoolean("enabled", true),
            secretSha256 = o.optString("secret_sha256").ifEmpty {
                val s = o.optString("secret")
                if (s.isNotEmpty()) sha256Hex(s) else ""
            }
        )

        fun jsonStrings(a: JSONArray?): List<String> {
            if (a == null) return emptyList()
            return (0 until a.length()).map { a.optString(it) }.filter { it.isNotEmpty() }
        }
    }
}

/** Satu entri log lokal terstruktur. pkg kosong = event rute/aplikasi. */
data class LogEntry(val t: Long, val pkg: String, val text: String, val n: Int = 1)

/** Penyimpanan konfigurasi + antrean + log lokal, tanpa library eksternal.
 * Konstruktor utama menerima SharedPreferences langsung (audit 08, MVP-01):
 * tes deterministik menyuntikkan prefs palsu yang commit()-nya bisa dibuat
 * gagal, supaya jalur kegagalan storage bisa diuji tanpa perangkat.
 * Produksi memakai konstruktor Context (prefs "paylist", MODE_PRIVATE). */
class Store(private val sp: SharedPreferences) {
    constructor(ctx: Context) : this(ctx.getSharedPreferences("paylist", Context.MODE_PRIVATE))

    companion object {
        private val HEARTBEAT_LOCK = Any()
        // Audit 15: versi heartbeat terakhir yang BERHASIL commit.
        // Commit gagal tetap mengubah peta memori SharedPreferences,
        // jadi bacaan langsung dari sp bisa tampak durable padahal tidak.
        @Volatile var lastGoodHeartbeatRequest: Long? = null
            private set
        @Volatile var lastGoodHeartbeatAck: Long? = null
            private set
        @Volatile var heartbeatDurableFailure: Boolean = false
            private set
        // Audit 16: niat request yang commit-nya gagal dipertahankan
        // in-process supaya recovery bisa memutarnya, bukan hilang.
        @Volatile var heartbeatRequestIntent: Boolean = false
            private set
        // Audit 03 (MVP-01): commit() yang gagal tetap menerapkan perubahan
        // di MEMORI (perilaku SharedPreferences) — antrean di memori bisa
        // berbeda dari disk. Flag ini menandai tulis antrean terakhir gagal,
        // supaya pemanggil tidak mempercayai isi memori begitu saja
        // (duplikat harus mencoba tulis ulang, bukan langsung return true).
        @Volatile var lastQueueSaveFailed = false
            private set

        // Audit 04 (MVP-01): snapshot antrean terakhir yang BERHASIL
        // tersimpan (durable). Bila commit gagal, memori dan disk berbeda;
        // snapshot ini adalah otoritas — flush/enqueue memakai antrean
        // ini, bukan peta memori SharedPreferences.
        @Volatile var lastGoodQueueJson: String? = null
            private set

        // Audit 05 (MVP-02): snapshot hasil terminal terakhir yang BERHASIL
        // tersimpan (durable). Commit terminal yang gagal tetap mengubah
        // memori — catatan itu TIDAK BOLEH dipercaya sebagai durable.
        @Volatile var lastGoodTerminalJson: String? = null
            private set

        // Audit 07 (MVP-01): snapshot buffer pending terakhir yang BERHASIL
        // tersimpan (durable). Buffer pending adalah kunci terpisah dari
        // antrean — tulis antrean yang gagal tidak pernah menimpanya.
        @Volatile var lastGoodPendingJson: String? = null
            private set

        // Audit 64: snapshot catatan heartbeat kedaluwarsa terakhir yang
        // BERHASIL tersimpan (durable). Sama seperti terminal: commit
        // yang gagal tetap mengubah memori, jadi catatan itu TIDAK
        // BOLEH dipercaya sebagai durable.
        @Volatile var lastGoodExpiredHeartbeatJson: String? = null
            private set

        /**
         * Reset keadaan last-good antar tes (audit 08, MVP-01). State ini
         * statis per proses — tanpa reset, satu tes memengaruhi tes
         * berikutnya. HANYA untuk tes; produksi tidak pernah memanggilnya.
         */
        @JvmStatic
        fun resetForTests() {
            lastQueueSaveFailed = false
            lastGoodQueueJson = null
            lastGoodTerminalJson = null
            lastGoodPendingJson = null
            lastGoodExpiredHeartbeatJson = null
            lastGoodHeartbeatRequest = null
            lastGoodHeartbeatAck = null
            heartbeatDurableFailure = false
            heartbeatRequestIntent = false
        }
    }

    init {
        // Audit 05 (MVP-01): last-good TIDAK BOLEH mulai null. Saat Store
        // pertama kali dipakai dalam satu proses, SharedPreferences baru
        // dimuat dari disk — bacaan ini adalah keadaan durable terakhir
        // sebelum proses ini menulis apa pun. Penjaga null memastikan
        // inisialisasi sekali per proses.
        if (lastGoodQueueJson == null) {
            lastGoodQueueJson = sp.getString("queue", "[]")
        }
        if (lastGoodTerminalJson == null) {
            lastGoodTerminalJson = sp.getString("terminal_outcomes", "[]")
        }
        if (lastGoodPendingJson == null) {
            lastGoodPendingJson = sp.getString("pending_admissions", "[]")
        }
        if (lastGoodExpiredHeartbeatJson == null) {
            lastGoodExpiredHeartbeatJson = sp.getString("expired_heartbeats", "[]")
        }
        if (lastGoodHeartbeatRequest == null) {
            val v = sp.getLong("retry_heartbeat_request_version", 0L)
            lastGoodHeartbeatRequest =
                if (v == 0L && sp.getBoolean("retry_heartbeat_pending", false)) 1L else v
        }
        if (lastGoodHeartbeatAck == null) {
            lastGoodHeartbeatAck = sp.getLong("retry_heartbeat_ack_version", 0L)
        }
    }

    fun deviceLabel(): String = sp.getString("device", "g57").orEmpty()
    fun setDeviceLabel(v: String) {
        sp.edit().putString("device", v.trim()).apply()
    }

    fun routes(): MutableList<Route> {
        val arr = JSONArray(sp.getString("routes", "[]").orEmpty())
        val out = mutableListOf<Route>()
        for (i in 0 until arr.length()) out.add(Route.fromJson(arr.getJSONObject(i)))
        return out
    }

    fun saveRoutes(routes: List<Route>) {
        val arr = JSONArray()
        routes.forEach { arr.put(it.toJson()) }
        sp.edit().putString("routes", arr.toString()).apply()
    }

    fun routeById(id: String): Route? = routes().firstOrNull { it.id == id }

    fun upsertRoute(r: Route) {
        val rs = routes()
        val idx = rs.indexOfFirst { it.id == r.id }
        if (idx >= 0) rs[idx] = r else rs.add(r)
        saveRoutes(rs)
    }

    fun deleteRoute(id: String) {
        saveRoutes(routes().filter { it.id != id })
    }

    /** Geser posisi rute (prioritas): dir = -1 naik, +1 turun. */
    fun moveRoute(id: String, dir: Int) {
        val rs = routes()
        val idx = rs.indexOfFirst { it.id == id }
        val j = idx + dir
        if (idx < 0 || j !in rs.indices) return
        val tmp = rs[idx]
        rs[idx] = rs[j]
        rs[j] = tmp
        saveRoutes(rs)
    }

    /**
     * Pertama kali jalan: siapkan draf rute v2New (URL + paket GoPay Merchant
     * sudah dikenal publik di sistem ini; secret sengaja kosong, diisi pemilik).
     * Paket aplikasi ini berbeda dari QRIS Listener lama, jadi konfigurasi app
     * lama tidak bisa dibaca dari sini dan memang tidak dipindahkan otomatis.
     */
    fun seedIfFirstRun() {
        if (sp.getBoolean("seeded", false)) return
        if (routes().isEmpty()) {
            upsertRoute(
                Route(
                    UUID.randomUUID().toString(),
                    "v2New (Netter)",
                    listOf("com.gojek.gopaymerchant"),
                    "https://bill.netterhome.net/bayarQR/notify.php",
                    "",
                    Route.DEFAULT_KEYWORDS,
                    true
                )
            )
        }
        sp.edit().putBoolean("seeded", true).apply()
    }

    /** Ringkasan kegagalan kirim terakhir, ditampilkan di kartu status. */
    fun setLastFailure(text: String) {
        val jam = java.text.SimpleDateFormat("HH:mm", java.util.Locale.US)
            .format(java.util.Date())
        sp.edit().putString("last_failure", "$jam — $text").apply()
    }

    fun lastFailure(): String = sp.getString("last_failure", "").orEmpty()

    /** Ringkasan pindai ulang notifikasi aktif terakhir, ditampilkan di kartu status. */
    fun setLastRescan(text: String) {
        val jam = java.text.SimpleDateFormat("HH:mm", java.util.Locale.US)
            .format(java.util.Date())
        sp.edit().putString("last_rescan", "$jam — $text").apply()
    }

    fun lastRescan(): String = sp.getString("last_rescan", "").orEmpty()

    // --- Kesehatan listener (audit 11, MVP-02) ---
    // Hanya timestamp + status sambungan yang disimpan, tanpa isi
    // notifikasi. Heartbeat memakai keadaan ini untuk meminta rebind
    // tanpa menunggu event pembayaran baru.

    fun markListenerConnected(
        now: Long = System.currentTimeMillis(),
        elapsed: Long = SystemClock.elapsedRealtime()
    ) {
        sp.edit()
            .putBoolean("listener_connected", true)
            .putLong("listener_connected_at", now)
            .putLong("listener_connected_elapsed", elapsed)
            .remove("listener_rebind_requested_at")
            .remove("listener_rebind_requested_elapsed")
            .apply()
    }

    fun markListenerDisconnected(
        now: Long = System.currentTimeMillis(),
        elapsed: Long = SystemClock.elapsedRealtime()
    ) {
        sp.edit()
            .putBoolean("listener_connected", false)
            .putLong("listener_disconnected_at", now)
            .putLong("listener_disconnected_elapsed", elapsed)
            .apply()
    }

    fun markListenerEvent(now: Long = System.currentTimeMillis()) {
        // Event dicatat untuk diagnostik saja. Audit 12: event arbitrer
        // BUKAN bukti binding listener masih hidup.
        sp.edit().putLong("listener_last_event_at", now).apply()
    }

    fun markListenerRebindRequested(
        now: Long = System.currentTimeMillis(),
        elapsed: Long = SystemClock.elapsedRealtime()
    ) {
        sp.edit()
            .putLong("listener_rebind_requested_at", now)
            .putLong("listener_rebind_requested_elapsed", elapsed)
            .apply()
    }

    fun listenerConnected(): Boolean = sp.getBoolean("listener_connected", false)

    fun listenerConnectedAt(): Long = sp.getLong("listener_connected_at", 0L)

    fun listenerConnectedElapsed(): Long =
        sp.getLong("listener_connected_elapsed", 0L)

    fun listenerDisconnectedAt(): Long = sp.getLong("listener_disconnected_at", 0L)

    fun listenerLastEventAt(): Long = sp.getLong("listener_last_event_at", 0L)

    fun listenerRebindRequestedAt(): Long =
        sp.getLong("listener_rebind_requested_at", 0L)

    /**
     * Heuristik kesehatan, bukan bukti binding yang terverifikasi.
     * Bukti hanya refresh connected dari service yang masih ter-bind;
     * event notifikasi tidak memperbarui bukti. Umur dihitung dari
     * elapsedRealtime bila tersedia supaya rollback jam dinding tidak
     * menyembunyikan keadaan basi. Sesudah reboot elapsed mulai lagi,
     * jadi pasangan elapsed lama yang lebih besar dari elapsed kini
     * diperlakukan basi dan memicu rebind.
     */
    fun listenerNeedsRebind(
        now: Long = System.currentTimeMillis(),
        elapsed: Long = SystemClock.elapsedRealtime()
    ): Boolean {
        if (!listenerConnected()) return true
        val connectedAt = listenerConnectedAt()
        val connectedElapsed = listenerConnectedElapsed()
        if (connectedAt <= 0L) return true
        if (connectedElapsed > 0L && elapsed > 0L) {
            if (elapsed < connectedElapsed) return true
            return elapsed - connectedElapsed > 45L * 60L * 1000L
        }
        if (now < connectedAt) return true
        return now - connectedAt > 45L * 60L * 1000L
    }

    fun clearLastFailure() {
        sp.edit().remove("last_failure").apply()
    }

    // --- Log lokal terstruktur (v2.3) ---
    // Entri dari listener membawa nama paket sumbernya; entri rute/aplikasi
    // pkg-nya kosong. Layar utama membagi tampilan menurut daftar paket rute
    // SAAT INI: paket yang ada di rute mana pun masuk bagian "terdaftar",
    // sisanya "belum terdaftar" — jadi riwayat paket yang belakangan
    // didaftarkan otomatis pindah bagian. Log lama format teks (kunci "log")
    // dimigrasikan sekali; nama paketnya dikenali dari pola baris listener.

    fun logEntries(): List<LogEntry> {
        migrateLegacyLogIfNeeded()
        val arr = JSONArray(sp.getString("log_entries", "[]").orEmpty())
        val out = mutableListOf<LogEntry>()
        for (i in 0 until arr.length()) {
            val o = arr.getJSONObject(i)
            out.add(
                LogEntry(
                    o.optLong("t"), o.optString("pkg"),
                    o.optString("text"), o.optInt("n", 1)
                )
            )
        }
        return out
    }

    private fun saveLogEntries(entries: List<LogEntry>) {
        val arr = JSONArray()
        entries.takeLast(150).forEach { e ->
            arr.put(JSONObject().apply {
                put("t", e.t)
                put("pkg", e.pkg)
                put("text", e.text)
                put("n", e.n)
            })
        }
        sp.edit().putString("log_entries", arr.toString()).apply()
    }

    /** Catat event sebuah paket sumber (dipakai listener). */
    fun logEvent(pkg: String, text: String) {
        val entries = logEntries().toMutableList()
        val last = entries.lastOrNull()
        // "paket-terlihat" dari paket yang sama berturut-turut diringkas
        // jadi satu entri berhitung, supaya log tidak banjir.
        if (pkg.isNotEmpty() && last != null && last.pkg == pkg &&
            last.text.startsWith("paket-terlihat:")
        ) {
            entries[entries.lastIndex] =
                LogEntry(System.currentTimeMillis(), pkg, last.text, last.n + 1)
        } else {
            entries.add(LogEntry(System.currentTimeMillis(), pkg, text))
        }
        saveLogEntries(entries)
    }

    /** Catat event rute/aplikasi (tanpa paket sumber). */
    fun logLocal(line: String) {
        val entries = logEntries().toMutableList()
        entries.add(LogEntry(System.currentTimeMillis(), "", line))
        saveLogEntries(entries)
    }

    fun logText(): String {
        val entries = logEntries()
        if (entries.isEmpty()) return "(belum ada event)"
        return entries.joinToString("\n") { it.text }
    }

    private fun migrateLegacyLogIfNeeded() {
        if (sp.getBoolean("log_migrated_v23", false)) return
        sp.edit().putBoolean("log_migrated_v23", true).apply()
        if (!sp.getString("log_entries", "").isNullOrEmpty()) return
        val legacy = sp.getString("log", "").orEmpty()
        if (legacy.isBlank()) return
        val pkgPatterns = listOf(
            Regex("^paket-terlihat: (\\S+)"),
            Regex("^target-lain: (\\S+)"),
            Regex("^target-tanpa-nominal: (\\S+)"),
            Regex("^payment: .* dari (\\S+) ->")
        )
        val entries = legacy.lines().filter { it.isNotBlank() }.map { line ->
            var pkg = ""
            for (p in pkgPatterns) {
                val m = p.find(line)
                if (m != null) {
                    pkg = m.groupValues[1]
                    break
                }
            }
            LogEntry(0, pkg, line)
        }
        saveLogEntries(entries)
    }

    fun queue(): MutableList<JSONObject> {
        val out = mutableListOf<JSONObject>()
        val arr = JSONArray(sp.getString("queue", "[]").orEmpty())
        for (i in 0 until arr.length()) out.add(arr.getJSONObject(i))
        return out
    }

    /** Antrean OTORITATIF (audit 05, MVP-01): keadaan terakhir yang
     * BERHASIL tersimpan (durable). Bila tulis gagal, peta memori
     * SharedPreferences bisa berbeda dari disk — flush/enqueue memakai
     * antrean ini, bukan peta memori. Fallback ke queue() hanya bila
     * last-good belum terinisialisasi (tidak terjadi sesudah init). */
    fun authoritativeQueue(): MutableList<JSONObject> {
        val json = lastGoodQueueJson ?: return queue()
        val out = mutableListOf<JSONObject>()
        val arr = JSONArray(json)
        for (i in 0 until arr.length()) out.add(arr.getJSONObject(i))
        return out
    }

    /**
     * D34 (Audit53): identitas item antrean untuk penjaga evidence
     * hold — qkey bila ada, selain itu dedupe_key payload.
     */
    private fun queueItemIdentity(item: JSONObject): String {
        val qkey = item.optString("qkey")
        if (qkey.isNotEmpty()) return "qkey:$qkey"
        val dedupe = item.optJSONObject("payload")?.optString("dedupe_key").orEmpty()
        return if (dedupe.isNotEmpty()) "dedupe:$dedupe" else ""
    }

    /**
     * D34 (Audit53): update antrean kondisional atomik terhadap
     * evidence hold. Kebijakan immutable saja tidak cukup: flush yang
     * sudah membaca snapshot item SEBELUM hold ditandai bisa menulis
     * kembali snapshot basi itu (retry) atau menghapus item (ACK
     * matched) sesudah hold durable — hold hilang tanpa ada jalur
     * unhold. Karena itu SETIAP tulis antrean diperiksa di titik
     * tulis ini terhadap antrean otoritatif terakhir: item yang
     * sudah evidence_hold di otoritatif WAJIB ada di hasil tulis
     * persis apa adanya; bila penulis basi menghilangkannya atau
     * mengubahnya, versi otoritatif dipulihkan verbatim. Menandai
     * hold BARU tetap boleh (otoritatif belum hold, hasil hold).
     * Pemanggil memegang Sender.STORE_LOCK untuk seluruh
     * baca-ubah-tulisnya, jadi pemeriksaan + commit di sini adalah
     * satu langkah kondisional yang tidak bisa disela penulis lain.
     * @return daftar yang benar-benar ditulis (sesudah pemulihan).
     */
    fun queuePreservingEvidenceHold(items: List<JSONObject>): List<JSONObject> {
        val held = authoritativeQueue().filter {
            it.optBoolean("evidence_hold", false)
        }
        if (held.isEmpty()) return items
        val out = items.toMutableList()
        for (heldItem in held) {
            val id = queueItemIdentity(heldItem)
            val idx = if (id.isEmpty()) -1 else out.indexOfFirst {
                queueItemIdentity(it) == id
            }
            if (idx < 0) {
                // Penulis basi menghapus item bukti (mis. ACK): pulihkan.
                out.add(JSONObject(heldItem.toString()))
            } else if (out[idx].toString() != heldItem.toString()) {
                // Penulis basi menimpa item bukti: pulihkan verbatim.
                out[idx] = JSONObject(heldItem.toString())
            }
        }
        return out
    }

    /**
     * Simpan antrean secara SINKRON (commit) dan laporkan hasilnya.
     * MVP-01 (acceptance audit 01): enqueue pembayaran harus durable
     * SEBELUM acknowledgement — apply() async bisa hilang bila proses
     * mati sebelum tulis ke disk. Pemanggil saveQueue hanyalah Sender;
     * commit() di sini hanya menulis JSON kecil (listener + flush latar).
     * Audit 03: hasil commit dicatat di lastQueueSaveFailed — commit yang
     * gagal tetap mengubah memori, jadi kegagalan harus terlihat.
     */
    fun saveQueue(items: List<JSONObject>): Boolean {
        val arr = JSONArray()
        queuePreservingEvidenceHold(items).forEach { arr.put(it) }
        val ok = sp.edit().putString("queue", arr.toString()).commit()
        lastQueueSaveFailed = !ok
        if (ok) lastGoodQueueJson = arr.toString()
        return ok
    }

    /**
     * Buffer pending (audit 07, MVP-01): admission yang gagal masuk
     * antrean (recovery gagal, atau tulis insert gagal) disimpan di sini
     * — kunci SharedPreferences TERPISAH dari "queue", supaya tulis
     * antrean apa pun tidak pernah menimpanya. Drain mengembalikan tiap
     * item ke antrean begitu storage pulih. Isi item sama persis dengan
     * item antrean (payload yang sama, tanpa data tambahan). Tidak ada
     * batas jumlah (sama seperti antrean) — membatasi berarti membuang
     * pembayaran.
     */
    fun pendingAdmissions(): List<JSONObject> {
        val json = lastGoodPendingJson ?: sp.getString("pending_admissions", "[]").orEmpty()
        val arr = JSONArray(json)
        return (0 until arr.length()).map { arr.getJSONObject(it) }
    }

    fun savePending(items: List<JSONObject>): Boolean {
        val arr = JSONArray()
        items.forEach { arr.put(it) }
        val ok = sp.edit().putString("pending_admissions", arr.toString()).commit()
        if (ok) lastGoodPendingJson = arr.toString()
        return ok
    }

    /** Tambah admission ke buffer (dedupe by qkey). @return hasil commit. */
    fun addPendingAdmission(item: JSONObject): Boolean {
        val out = pendingAdmissions().toMutableList()
        val key = item.optString("qkey")
        if (key.isNotEmpty() && out.any { it.optString("qkey") == key }) return true
        out.add(item)
        return savePending(out)
    }

    /** Hapus admission dari buffer by qkey. @return true bila sudah tidak
     * ada (atau berhasil dihapus). */
    fun removePendingAdmission(qkey: String): Boolean {
        val out = pendingAdmissions().toMutableList()
        val idx = out.indexOfFirst { it.optString("qkey") == qkey }
        if (idx < 0) return true
        out.removeAt(idx)
        return savePending(out)
    }

    /**
     * Admission VOLATILE yang menempel (audit 09, MVP-01): admission yang
     * gagal masuk antrean DAN gagal masuk buffer durable — item HANYA di
     * memori proses. Indikator ini INDEPENDEN dari `last_failure` (yang
     * ditimpa pesan generik oleh kegagalan berikutnya, mis. markFail /
     * flush ditunda). Daftar identitas (dedupe_key atau qkey, aman-privasi)
     * bertahan sampai item pulih (drain berhasil → durable) atau
     * direkonsiliasi owner. Kunci SharedPreferences terpisah
     * ("volatile_admissions", array JSON string). Best-effort: bila commit
     * gagal, catatan tidak durable — log lokal tetap mencatatnya.
     */
    /** Heartbeat retry berversi durable (audit 13/14): request dan ack
     * adalah versi monotonik terpisah. Ack versi lama tidak pernah
     * menghapus request yang lebih baru yang tiba selama pass berjalan.
     * Boolean lama audit-13 dimigrasi sebagai request versi 1. */
    fun retryHeartbeatRequestVersion(): Long = lastGoodHeartbeatRequest ?: 0L

    fun retryHeartbeatAckVersion(): Long = lastGoodHeartbeatAck ?: 0L

    fun retryHeartbeatPending(): Boolean =
        retryHeartbeatRequestVersion() > retryHeartbeatAckVersion()

    /** Tulis kedua versi otoritatif atomik dalam satu commit (audit 16):
     * mutasi satu field tidak boleh mempersist nilai field lain yang
     * belum ter-ack dari mutasi memori commit sebelumnya yang gagal. */
    private fun commitHeartbeatSnapshot(request: Long, ack: Long): Boolean =
        sp.edit()
            .putLong("retry_heartbeat_request_version", request)
            .putLong("retry_heartbeat_ack_version", ack)
            .putBoolean("retry_heartbeat_pending", request > ack)
            .commit()

    /** @return versi request baru, atau null bila commit durable gagal. */
    fun requestRetryHeartbeat(): Long? = synchronized(HEARTBEAT_LOCK) {
        val next = retryHeartbeatRequestVersion() + 1L
        if (commitHeartbeatSnapshot(next, retryHeartbeatAckVersion())) {
            lastGoodHeartbeatRequest = next
            heartbeatDurableFailure = false
            heartbeatRequestIntent = false
            next
        } else {
            heartbeatDurableFailure = true
            heartbeatRequestIntent = true
            null
        }
    }

    /** Ack hanya versi yang benar-benar diproses. @return hasil commit. */
    fun ackRetryHeartbeat(version: Long): Boolean = synchronized(HEARTBEAT_LOCK) {
        if (version <= retryHeartbeatAckVersion()) return@synchronized true
        val ok = commitHeartbeatSnapshot(retryHeartbeatRequestVersion(), version)
        if (ok) {
            lastGoodHeartbeatAck = version
            // Audit 17: ack sukses tidak menghapus kegagalan selama niat
            // request yang belum terpersist masih ada.
            heartbeatDurableFailure = heartbeatRequestIntent
        } else {
            heartbeatDurableFailure = true
        }
        ok
    }

    /** Recovery tercek (audit 15/16): tulis ulang snapshot last-good;
     * bila ada niat request yang gagal, putar request itu sesudahnya. */
    fun recoverHeartbeatDurable(): Boolean = synchronized(HEARTBEAT_LOCK) {
        if (!heartbeatDurableFailure && !heartbeatRequestIntent) {
            return@synchronized true
        }
        if (!commitHeartbeatSnapshot(
                retryHeartbeatRequestVersion(), retryHeartbeatAckVersion()
            )
        ) {
            heartbeatDurableFailure = true
            return@synchronized false
        }
        heartbeatDurableFailure = false
        if (heartbeatRequestIntent) {
            return@synchronized requestRetryHeartbeat() != null
        }
        true
    }

    fun volatileAdmissions(): List<String> {
        val arr = JSONArray(sp.getString("volatile_admissions", "[]").orEmpty())
        return (0 until arr.length()).map { arr.optString(it) }.filter { it.isNotEmpty() }
    }

    fun volatileCount(): Int = volatileAdmissions().size

    /** Catat admission volatile (dedupe by identitas). @return hasil commit. */
    fun noteVolatileAdmission(id: String): Boolean {
        if (id.isEmpty()) return true
        val out = volatileAdmissions().toMutableList()
        if (id in out) return true
        out.add(id)
        val arr = JSONArray()
        out.forEach { arr.put(it) }
        return sp.edit().putString("volatile_admissions", arr.toString()).commit()
    }

    /** Hapus admission volatile (item sudah durable / direkonsiliasi). @return hasil commit. */
    fun clearVolatileAdmission(id: String): Boolean {
        if (id.isEmpty()) return true
        val out = volatileAdmissions().toMutableList()
        if (!out.remove(id)) return true
        val arr = JSONArray()
        out.forEach { arr.put(it) }
        return sp.edit().putString("volatile_admissions", arr.toString()).commit()
    }

    /**
     * Catat hasil terminal rantai secara DURABLE (commit).
     * Audit 03 (MVP-02): identitas terminal harus tersimpan sebagai data,
     * bukan sekadar baris log (log dibatasi 150 entri, apply async).
     * Audit 04 (MVP-02): UPSERT idempotent berdasarkan dedupe_key — hasil
     * yang sama tidak menumpuk entri ganda. Dibatasi 1000 entri terakhir
     * supaya retensi menutup jendela replay (pindai ulang 24 jam).
     * Audit 06 (MVP-02): batas 1000 TIDAK BOLEH mengusir outcome yang
     * belum terselesaikan (ambiguous / all-logged) — dibutuhkan
     * rekonsiliasi durable. Bila melebihi 1000, buang yang matched
     * tertua dulu; unresolved selalu dipertahankan (daftar bisa melebihi
     * 1000 bila unresolved-nya sendiri banyak — itu disengaja).
     * Audit 11 (MVP-02): matched yang masih dalam 48 jam juga tidak
     * boleh terbuang hanya karena cap jumlah; jendela itu menutup
     * pindai ulang 24 jam plus margin, sehingga replay recent tetap
     * dikenali walau volume melewati 1000.
     * Pemanggil menahan item bila pencatatan gagal.
     */
    fun recordTerminalOutcome(
        entry: JSONObject,
        now: Long = System.currentTimeMillis()
    ): Boolean {
        // Audit 05 (MVP-02): bangun dari daftar OTORITATIF (last-good),
        // bukan peta memori — commit yang gagal sebelumnya tidak boleh
        // ikut terbawa sebagai seolah durable.
        val out = terminalOutcomes().toMutableList()
        val key = entry.optString("dedupe_key")
        val idx = out.indexOfFirst { it.optString("dedupe_key") == key && key.isNotEmpty() }
        if (idx >= 0) out[idx] = entry else out.add(entry)
        val recentCutoff = now - 48L * 3600L * 1000L
        val kept = mutableListOf<JSONObject>()
        var keptMatched = 0
        for (e in out.asReversed()) {
            val matched = e.optString("outcome") == "matched"
            val recentMatched = matched && e.optLong("t") >= recentCutoff
            if (!matched || recentMatched || keptMatched < 1000) {
                kept.add(e)
                if (matched && !recentMatched) keptMatched++
            }
        }
        val next = JSONArray()
        kept.asReversed().forEach { next.put(it) }
        val ok = sp.edit().putString("terminal_outcomes", next.toString()).commit()
        if (ok) lastGoodTerminalJson = next.toString()
        return ok
    }

    /** Hasil terminal (matched/ambiguous/all-logged) untuk satu dedupe_key,
     * dibaca dari daftar OTORITATIF (durable) — bukan peta memori. */
    fun terminalOutcomeFor(dedupeKey: String): JSONObject? {
        if (dedupeKey.isEmpty()) return null
        return terminalOutcomes().firstOrNull { it.optString("dedupe_key") == dedupeKey }
    }

    /** Daftar hasil terminal OTORITATIF (durable). Fallback ke peta memori
     * hanya bila last-good belum terinisialisasi (tidak terjadi sesudah
     * init) — supaya tidak ada catatan yang hilang diam-diam. */
    fun terminalOutcomes(): List<JSONObject> {
        val json = lastGoodTerminalJson
            ?: sp.getString("terminal_outcomes", "[]").orEmpty()
        val arr = JSONArray(json)
        return (0 until arr.length()).map { arr.getJSONObject(it) }
    }

    /**
     * Catatan heartbeat kedaluwarsa (audit 64): heartbeat yang jendela
     * dedupe-nya lewat tidak dibuang diam-diam — Sender melepasnya dari
     * antrean hanya sesudah catatan ini tersimpan DURABLE (commit
     * tercek). Kunci terpisah dari terminal_outcomes pembayaran supaya
     * tidak mengotori hitungan unresolved/riwayat pembayaran dan tidak
     * menekan enqueue rantai. Isi hanya identitas aman-privasi
     * (dedupe_key, route_id, bucket, attempts, last_error, waktu) —
     * tanpa secret/URL/payload. UPSERT idempotent per
     * dedupe_key+route_id: retry/crash sesudah pencatatan tidak
     * menggandakan catatan. Dibatasi 100 entri terakhir.
     * @return hasil commit; false = catatan BELUM durable dan pemanggil
     * wajib mempertahankan item terkarantina.
     */
    fun recordExpiredHeartbeat(entry: JSONObject): Boolean {
        val out = expiredHeartbeats().toMutableList()
        val key = entry.optString("dedupe_key")
        val routeId = entry.optString("route_id")
        val idx = out.indexOfFirst {
            key.isNotEmpty() && it.optString("dedupe_key") == key &&
                it.optString("route_id") == routeId
        }
        if (idx >= 0) out[idx] = entry else out.add(entry)
        val next = JSONArray()
        out.takeLast(100).forEach { next.put(it) }
        val ok = sp.edit().putString("expired_heartbeats", next.toString()).commit()
        if (ok) lastGoodExpiredHeartbeatJson = next.toString()
        return ok
    }

    /** Catatan heartbeat kedaluwarsa OTORITATIF (durable, last-good) —
     * bukan peta memori yang bisa berubah oleh commit yang gagal. */
    fun expiredHeartbeats(): List<JSONObject> {
        val json = lastGoodExpiredHeartbeatJson
            ?: sp.getString("expired_heartbeats", "[]").orEmpty()
        val arr = JSONArray(json)
        return (0 until arr.length()).map { arr.getJSONObject(it) }
    }
}
