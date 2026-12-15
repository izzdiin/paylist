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
 *   Audit 03: dua kunci DIPISAH — kunci penyimpanan pendek (tidak pernah
 *   merentang jaringan) vs kunci serial flush; tujuan rantai DIBEKUKAN
 *   sebagai snapshot saat enqueue (edit rute sesudahnya memarkir item);
 *   posisi rantai disimpan SEBELUM jaringan rute berikut; hasil terminal
 *   all-logged dicatat sebagai data durable, bukan sekadar baris log;
 *   dedupe_key+kind hanya untuk chain; 2xx tanpa blok match BUKAN bukti
 *   auth untuk single (tes dinyatakan gagal secara terlihat).
 *   Audit 04: pemulihan durable terperiksa SEBELUM efek jaringan apa pun
 *   (snapshot terakhir yang berhasil sebagai otoritas); satu worker flush
 *   (bukan satu thread per enqueue); catatan terminal juga untuk matched
 *   dan dicek saat enqueue (upsert idempotent, retensi 1000); snapshot
 *   menyimpan sidik secret (SHA-256), bukan secret-nya.
 *   Audit 05: antrean + terminal OTORITATIF (last-good, di-init dari disk)
 *   dipakai flush/enqueue — bukan peta memori; pemulihan TANPA buang
 *   diam-diam (capture belum di-ACK tidak pernah dihapus dari memori);
 *   cek durable SEBELUM tiap item; worker flush menggabungkan permintaan
 *   (coalescing, bounded); flush terminal-aware (crash sesudah commit
 *   terminal sebelum removal tidak kirim ulang); migrasi legacy parkir
 *   bila snapshot tak lengkap (persist sebelum POST); ambiguous dibedakan
 *   dari matched untuk rekonsiliasi.
 *   Audit 06: SATU protokol mutasi terperiksa — capture pending
 *   dipulihkan SEBELUM tiap tulis antrean (audit 05 masih bisa menimpa
 *   capture yang gagal: enqueue B sukses dari last-good menghapus A);
 *   outcome unresolved (ambiguous/all-logged) tidak pernah diusir saat
 *   trim 1000; flag worker dipisah running vs dirty (coalescing audit 05
 *   ternyata membuat tugas baru saat pass jalan).
 *   Audit 07: buffer pending TERPISAH (durable + memori) untuk tiap
 *   admission yang gagal — bila recovery sendiri gagal, enqueue B/C
 *   tidak lagi hilang walau notifikasinya di-dismiss; drain
 *   mengembalikannya ke antrean begitu storage pulih; invarian
 *   buffer ∩ antrean = ∅ dijaga lewat prune sesudah recovery berhasil.
 *   Audit 08: admission durable vs volatile DIBEDAKAN secara terlihat —
 *   bufferAdmissionLocked mengembalikan keadaan (durable/memori-only) dan
 *   enqueue TIDAK LAGI menimpa status gagal spesifik dengan pesan generik;
 *   enqueue yang gagal MENJADWALKAN satu flush (trigger pemulihan
 *   terbatas) supaya drain mencoba lagi; removal buffer di drain
 *   DIPERIKSA — bila commit gagal, drain berhenti dan invarian tidak
 *   diklaim; prune melaporkan kegagalan tulis secara terlihat. Prosedur
 *   rekonsiliasi untuk storage gagal total: lihat
 *   storage-failure-reconciliation.md (tidak ada jaminan zero-loss saat
 *   storage gagal total — residual diungkap, bukan disembunyikan).
 *   Audit 08 (tes): Sender menerima pabrik Store + flag autoFlush supaya
 *   tes deterministik bisa menyuntikkan Store palsu (commit bisa gagal)
 *   dan mengendalikan flush secara sinkron; produksi memakai default
 *   (Store(ctx), autoFlush=true) — perilaku tidak berubah.
 *
 * Audit 64 (backlog prioritas tinggi, BUKAN syarat rilis): item single
 * yang rutenya hilang/dinonaktifkan/belum lengkap DITAHAN (held) sebagai
 * karantina transien — tidak dihapus, attempts/last_error/last_try tidak
 * berubah, tidak ada POST — sampai rute aktif dan lengkap lagi, lalu
 * dikirim tepat sekali per keberhasilan. Heartbeat kedaluwarsa (lebih
 * dari 2 jendela 15 menit) tidak lagi dibuang diam-diam: selama rute
 * nonaktif ia ikut ditahan; sesudah rute aktif ia dilepas hanya sesudah
 * catatan durable-nya (Store.recordExpiredHeartbeat, tercek commit)
 * tersimpan, dan bila pencatatan gagal ia tetap terkarantina. Evidence
 * hold immutable (audit29/D34) tetap diperiksa paling awal dan tidak
 * disentuh jalur hold single ini.
 *
 * Pelajaran insiden 5-6 Nov 2026 (antrean macet total karena satu rute mati):
 * flush TIDAK BOLEH berhenti di item pertama yang gagal. Satu item yang
 * tertahan hanya menahan dirinya sendiri; item lain tetap diproses.
 * Setiap kegagalan dicatat ke log lokal DENGAN ALASANNYA (kode HTTP /
 * jenis exception) dan diringkas di Store.lastFailure supaya terlihat di
 * layar utama.
 *
 * Header secret tetap X-QRIS-Secret: nama header adalah kontrak endpoint
 * yang sudah berjalan (notify.php), bukan nama app.
 */
class Sender(
    // Audit 08 (tes): Context boleh null bila storeFactory disuntikkan —
    // tes JVM tidak punya Context Android. Produksi selalu mengisi Context
    // (MainActivity/Listener memanggil Sender(this)). Default factory
    // memakai requireNotNull supaya pemakaian tanpa Context gagal jelas.
    private val ctx: Context? = null,
    // Audit 08 (tes): pabrik Store — produksi memakai Store(ctx); tes
    // menyuntikkan Store(prefs palsu) supaya commit() bisa dibuat gagal
    // secara deterministik. Default = perilaku produksi (tidak berubah).
    private val storeFactory: () -> Store = { Store(requireNotNull(ctx)) },
    // Audit 08 (tes): bila false, enqueue TIDAK menjadwalkan flush
    // otomatis — tes mengendalikan flush sendiri via flushSync().
    // Produksi = true (perilaku tidak berubah).
    private val autoFlush: Boolean = true,
    // D34/Audit53 (tes): seam deterministik race hold vs retry/ACK.
    // beforePostForTests dipanggil tepat sebelum POST (sesudah cek
    // ulang hold) supaya tes bisa menandai hold di tengah flush;
    // postForTests menggantikan jaringan supaya outcome ACK/retry
    // deterministik. Produksi = null (perilaku tidak berubah).
    private val beforePostForTests: (() -> Unit)? = null,
    private val postForTests: ((Route, JSONObject) -> Outcome)? = null
) {
    companion object {
        // STORE_LOCK: hanya untuk baca/tulis antrean (pendek, milidetik).
        // Tidak pernah dipegang saat jaringan.
        // FLUSH_EXECUTOR (audit 04, MVP-01): SATU worker latar yang
        // menggabungkan semua permintaan flush (enqueue, rescan, boot).
        // Sebelumnya satu thread per enqueue + satu thread per rescan/boot —
        // flush bisa tumpang tindih dan memperebutkan antrean. Sekarang
        // flush selalu antre berurutan di satu thread; tidak ada lagi
        // Thread { flush() } di pemanggil.
        // flushRunning + flushDirty (audit 06, MVP-01 P2): DUA flag yang
        // dipisah — running = worker sedang jalan, dirty = ada permintaan
        // baru selama worker jalan. Audit 05 memakai satu flag yang
        // di-reset di awal pass, sehingga tiap flush() saat pass jalan
        // malah membuat tugas executor baru (coalescing tidak benar).
        // Sekarang flush() saat worker jalan hanya menandai dirty; worker
        // mengulang pass-nya, dan antrean tugas executor tetap terbatas
        // (maks. 1 tugas menunggu).
        private val STORE_LOCK = Any()
        private val FLUSH_EXECUTOR =
            java.util.concurrent.Executors.newSingleThreadExecutor()
        private val flushRunning = java.util.concurrent.atomic.AtomicBoolean(false)
        private val flushDirty = java.util.concurrent.atomic.AtomicBoolean(false)

        // pendingMemory (audit 07, MVP-01): admission yang gagal masuk
        // antrean DAN gagal masuk buffer durable — disimpan di memori
        // proses saja. Drain mencoba memasukkannya ke buffer durable
        // begitu storage pulih. Bila proses mati sebelum ada capture
        // durable, item ini hilang — residual yang diungkap, bukan
        // dijamin. Dilindungi STORE_LOCK (sama seperti antrean).
        private val pendingMemory = mutableListOf<JSONObject>()

        /**
         * Reset state statis antar tes (audit 08). pendingMemory +
         * flag worker adalah state per proses — tanpa reset, satu tes
         * memengaruhi tes berikutnya. HANYA untuk tes; produksi tidak
         * pernah memanggilnya. Aman dipanggil bila worker idle.
         */
        @JvmStatic
        fun resetForTests() {
            synchronized(STORE_LOCK) {
                pendingMemory.clear()
            }
            flushRunning.set(false)
            flushDirty.set(false)
        }

        /**
         * Keadaan idle worker untuk tes scheduler produksi (audit 10).
         * Tes menunggu keadaan ini dengan batas waktu, bukan tidur tetap,
         * supaya runFlushLoop asli terbukti berhenti. HANYA untuk tes.
         */
        @JvmStatic
        fun isFlushIdle(): Boolean =
            !flushRunning.get() && !flushDirty.get()

        /** Admission hanya-di-memori yang belum durable (audit 14):
         * job retry tidak boleh melaporkan sukses selama ini tak kosong. */
        @JvmStatic
        fun pendingMemoryCount(): Int = synchronized(STORE_LOCK) { pendingMemory.size }

        @JvmStatic
        fun isFlushIdleForTests(): Boolean = isFlushIdle()
    }

    fun enqueueToRoute(payload: JSONObject, routeId: String): Boolean {
        val item = JSONObject().apply {
            put("kind", "single")
            put("route_id", routeId)
            put("payload", payload)
        }
        return enqueueItem(item, payload.optString("dedupe_key") + "|single|" + routeId)
    }

    fun enqueueChain(payload: JSONObject, routes: List<Route>): Boolean {
        val item = JSONObject().apply {
            put("kind", "chain")
            put("route_ids", org.json.JSONArray(routes.map { it.id }))
            // Audit 04 (MVP-03): snapshot menyimpan SIDIK secret
            // (SHA-256), bukan secret-nya — secret tidak pernah digandakan
            // ke item antrean. POST memakai secret rute live yang sidiknya
            // cocok (lihat processItem).
            put("route_snapshot", org.json.JSONArray(routes.map { it.toSnapshotJson() }))
            put("next", 0)
            put("payload", payload)
        }
        // Audit 02 (MVP-02): identitas antrean pembayaran stabil, lepas
        // dari urutan rute — qkey TIDAK lagi memuat daftar rute, supaya
        // pindai ulang sesudah reorder tidak membuat rantai paralel.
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
     * @param scheduleRecovery bila true (default, enqueue EKSTERNAL dari
     * listener): keberhasilan menjadwalkan flush worker dan kegagalan
     * menjadwalkan SATU flush sebagai pemicu pemulihan terbatas.
     * Audit 09/10 (MVP-01): drain (INTERNAL, di dalam pass flush) WAJIB
     * memanggil dengan false pada kedua jalur — menjadwalkan flush dari
     * dalam pass menyetel dirty tanpa perlu dan, pada kegagalan tulis
     * antrean persisten, membuat loop self-trigger tanpa henti.
     */
    private fun enqueueItem(item: JSONObject, qkey: String, scheduleRecovery: Boolean = true): Boolean {
        val kind = item.optString("kind")
        val dedupe = item.optJSONObject("payload")?.optString("dedupe_key").orEmpty()
        var stored = false
        // Audit 08 (MVP-01): keadaan admission bila tulis gagal — true =
        // durable di buffer pending, false = HANYA di memori proses
        // (volatile). Dipakai untuk membedakan keduanya secara terlihat
        // (jangan menimpa status spesifik dengan pesan generik).
        var admissionDurable = true
        synchronized(STORE_LOCK) {
            val store = storeFactory()
            // Audit 06 (MVP-01): protokol mutasi terperiksa — pulihkan
            // capture pending (tulis gagal sebelumnya) SEBELUM menghitung
            // perubahan dari antrean otoritatif. Bila pemulihan gagal,
            // JANGAN menulis apa pun: enqueue dibatalkan (stored=false),
            // listener tidak ack, pindai ulang mencoba lagi. Tanpa gerbang
            // ini, enqueue B yang sukses dari last-good menimpa capture A
            // yang gagal dan A hilang diam-diam.
            if (recoverPendingLocked(store)) {
                // Audit 05 (MVP-01): enqueue memakai antrean OTORITATIF
                // (last-good), bukan peta memori — item yang tulisnya gagal
                // tidak boleh masuk ke pandangan flush.
                val q = store.authoritativeQueue()
                // Duplikat = qkey sama ATAU (khusus chain) dedupe_key+kind sama.
                // Audit 03 (MVP-02): fallback dedupe_key+kind HANYA untuk chain —
                // single (heartbeat/tes) untuk rute berbeda boleh berbagi
                // dedupe_key dan tidak boleh saling menekan.
                val duplicate = q.any {
                    it.optString("qkey") == qkey ||
                        (kind == "chain" && it.optString("kind") == "chain" && dedupe.isNotEmpty() &&
                            it.optJSONObject("payload")?.optString("dedupe_key") == dedupe)
                }
                // Audit 04 (MVP-02): pembayaran yang SUDAH terminal (matched /
                // all-logged) tidak dienqueue ulang — pindai ulang sesudah
                // selesai tidak boleh membuat rantai baru. Kembalikan true
                // (sudah ditangani), bukan false.
                val terminal = if (kind == "chain" && dedupe.isNotEmpty()) {
                    store.terminalOutcomeFor(dedupe)
                } else {
                    null
                }
                if (terminal != null) {
                    stored = true
                } else if (!duplicate) {
                    item.put("qkey", qkey)
                    q.add(item)
                    stored = store.saveQueue(q)
                    if (!stored) {
                        // Audit 07 (MVP-01): tulis insert gagal — item
                        // ada di memori antrean tapi belum durable. Simpan
                        // juga ke buffer pending (durable + memori) supaya
                        // proses mati tidak menghilangkannya. Audit 08:
                        // catat keadaan admission (durable vs volatile).
                        admissionDurable = bufferAdmissionLocked(store, item)
                    }
                } else {
                    // Duplikat: gerbang pemulihan di atas sudah menjamin
                    // entri di antrean otoritatif itu durable — return true
                    // aman (cabang retry audit 03 tidak lagi diperlukan).
                    stored = true
                }
            } else {
                // Audit 07 (MVP-01): recovery gagal — admission TIDAK
                // BOLEH hilang. Simpan ke buffer pending (durable +
                // memori) dengan identitas aman-privasi; enqueue tetap
                // false (tidak ack, pindai ulang tetap bisa mencoba).
                // Audit 08: catat keadaan admission (durable vs volatile).
                item.put("qkey", qkey)
                admissionDurable = bufferAdmissionLocked(store, item)
            }
        }
        if (!stored) {
            // Audit 08 (MVP-01): JANGAN menimpa status gagal spesifik yang
            // sudah disetel bufferAdmissionLocked (durable vs memori-only).
            // Pesan di sini hanya mencatat pemicu pemulihan; keadaan
            // admission tetap terlihat di lastFailure dari buffer.
            val recoveryText = if (scheduleRecovery) {
                "flush dijadwalkan untuk drain"
            } else {
                "drain internal berhenti; flush berikut mencoba lagi"
            }
            storeFactory().logLocal(
                if (admissionDurable) {
                    "gagal menyimpan antrean — admission di buffer pending (durable), $recoveryText"
                } else {
                    "gagal menyimpan antrean — admission HANYA di memori proses (volatile), $recoveryText"
                }
            )
            // Audit 08 (MVP-01) + Audit 09: trigger pemulihan TERBATAS —
            // jadwalkan satu flush supaya drain mencoba lagi. Flush aman
            // saat storage masih gagal (recoverQueue berhenti tanpa
            // jaringan, tanpa buang). Tanpa ini, admission tertahan sampai
            // ada event lain yang memicu flush. Audit 09: HANYA untuk
            // enqueue eksternal — drain internal memanggil dengan
            // scheduleRecovery=false supaya tidak self-trigger.
            if (scheduleRecovery) triggerFlush()
            return false
        }
        // Jaringan tidak boleh di thread utama: flush selalu lewat single
        // worker (audit 04) — pemanggil tidak membuat thread sendiri.
        // Audit 10: drain internal sudah berada di dalam pass flush, jadi
        // keberhasilan enqueue dari drain tidak boleh menyetel dirty lagi.
        if (scheduleRecovery) triggerFlush()
        return true
    }

    /** Jadwalkan flush bila autoFlush aktif (audit 08, tes). Produksi =
     * true. Sebagian tes memakai autoFlush=false + flushSync(); tes
     * scheduler audit 10 memakai jalur produksi ini. */
    private fun triggerFlush() {
        if (!autoFlush) return
        flush()
        // D13 (Audit 26): flush langsung gagal saat offline tidak boleh
        // menunggu heartbeat 15 menit. Jadwalkan job retry persisted
        // ber-constraint jaringan supaya Android memicunya saat jaringan
        // pulih. Job yang sudah pending tergabung (coalesce), bukan duplikat.
        ctx?.let { RetryJobService.schedule(it, heartbeat = false) }
    }

    /** Antrekan flush ke single worker (audit 04, MVP-01), dengan
     * coalescing (audit 05, diperbaiki audit 06, MVP-01 P2): bila worker
     * sudah jalan, permintaan hanya menandai dirty — tidak ada tugas baru.
     * Semua pemanggil (enqueue, rescan, boot) memakai jalur ini. */
    fun flush() {
        flushDirty.set(true)
        if (flushRunning.compareAndSet(false, true)) {
            FLUSH_EXECUTOR.execute { runFlushLoop() }
        }
    }

    /**
     * Jalankan satu pass flush SECARA SINKRON di thread pemanggil
     * (audit 08, tes). Produksi memakai flush() async (single worker);
     * tes memakai ini supaya deterministik (tidak ada race dengan worker
     * latar). Bila worker sedang jalan, tandai dirty dan serahkan ke
     * worker (jangan tumpang tindih). Tes memakai autoFlush=false
     * sehingga worker tidak pernah jalan dan jalur ini selalu sinkron.
     */
    fun flushSync() {
        if (!flushRunning.compareAndSet(false, true)) {
            flushDirty.set(true)
            return
        }
        runFlushLoop()
    }

    /** Loop worker: satu pass, lalu ulangi hanya bila ada permintaan baru
     * yang masuk selama pass. finally memastikan flag running selalu
     * direset (dan permintaan yang masuk sesudah pemeriksaan terakhir
     * tetap menjalankan worker baru) — tidak ada permintaan yang hilang,
     * dan burst tidak menumpuk tugas. */
    private fun runFlushLoop() {
        try {
            while (true) {
                flushDirty.set(false)
                flushSerial()
                if (!flushDirty.get()) return
            }
        } finally {
            flushRunning.set(false)
            if (flushDirty.get()) flush()
        }
    }

    /**
     * Pulihkan capture pending (audit 06, MVP-01) — SATU-SATUNYA jalan
     * mutasi antrean. Dipanggil di bawah STORE_LOCK, SEBELUM perubahan
     * apa pun dihitung dari antrean otoritatif. Bila tulis terakhir
     * gagal, coba tulis ulang antrean memori (yang memuat capture yang
     * belum di-ACK); bila berhasil, memori=disk dan perubahan boleh
     * dihitung. Bila gagal, kembalikan false — pemanggil WAJIB
     * membatalkan tulisnya, bukan menimpa data yang belum di-ACK.
     */
    private fun recoverPendingLocked(store: Store): Boolean {
        if (!Store.lastQueueSaveFailed) return true
        val ok = store.saveQueue(store.queue())
        if (!ok) return false
        // Audit 07 (MVP-01): recovery berhasil — item yang tadinya hanya
        // di memori kini durable di antrean; buang salinannya dari buffer
        // pending (invarian buffer ∩ antrean = ∅).
        // Audit 09 (MVP-01): hasil prune TIDAK BOLEH diabaikan. Bila prune
        // gagal, salinan buffer yang basi tetap ada dan invarian belum
        // terjamin — fail closed: pemanggil membatalkan tulisnya supaya
        // tidak ada yang berjalan di atas invarian yang dilanggar.
        return prunePendingFromQueueLocked(store)
    }

    /**
     * Simpan admission yang gagal ke buffer pending (audit 07, MVP-01).
     * Dipanggil di bawah STORE_LOCK. Identitas yang dicatat hanya
     * dedupe_key/qkey (aman-privasi) — TIDAK PERNAH title/text.
     * Urutan: (1) bila sudah durable di buffer, keluarkan dari memori
     * dan kembali tanpa log (sudah terjaga); (2) masukkan ke
     * pendingMemory (dedupe by qkey); (3) coba tulis durable ke buffer
     * (kunci terpisah dari antrean); bila berhasil, keluarkan dari
     * memori. Bila tulis durable gagal, item tetap di memori dan drain
     * mencoba lagi.
     * @return true bila admission kini DURABLE di buffer pending (termasuk
     * bila sudah ada di sana); false bila HANYA di memori proses
     * (volatile) karena tulis buffer durable gagal. Audit 08 (MVP-01):
     * pemanggil WAJIB membedakan keduanya secara terlihat — jangan
     * menimpa status gagal spesifik ini dengan pesan generik.
     */
    private fun bufferAdmissionLocked(store: Store, item: JSONObject): Boolean {
        val qkey = item.optString("qkey")
        val dedupe = item.optJSONObject("payload")?.optString("dedupe_key").orEmpty()
        val id = if (dedupe.isNotEmpty()) dedupe else qkey
        val alreadyDurable = store.pendingAdmissions().any { it.optString("qkey") == qkey }
        if (alreadyDurable) {
            pendingMemory.removeAll { it.optString("qkey") == qkey }
            // Audit 09: item sudah durable di buffer — bukan volatile lagi.
            store.clearVolatileAdmission(id)
            return true
        }
        if (qkey.isNotEmpty() && pendingMemory.none { it.optString("qkey") == qkey }) {
            pendingMemory.add(item)
        }
        val durable = store.addPendingAdmission(item)
        if (durable) {
            pendingMemory.removeAll { it.optString("qkey") == qkey }
            store.setLastFailure("admission gagal — disimpan di buffer pending (durable), drain mencoba lagi: $id")
            store.logLocal("admission gagal — disimpan di buffer pending (durable): $id")
            // Audit 09: item kini durable di buffer — bukan volatile lagi.
            store.clearVolatileAdmission(id)
        } else {
            store.setLastFailure("admission gagal + buffer durable gagal — item HANYA di memori proses (volatile): $id")
            store.logLocal("admission gagal + buffer durable gagal — item di memori proses saja (drain mencoba lagi): $id")
            // Audit 09: indikator volatile yang MENEMPEL — independen dari
            // lastFailure (yang ditimpa pesan generik berikutnya). Bertahan
            // sampai item pulih (drain) atau direkonsiliasi owner.
            store.noteVolatileAdmission(id)
        }
        return durable
    }

    /**
     * Buang dari buffer pending semua item yang SUDAH ada di antrean
     * durable (audit 07, MVP-01) — invarian: buffer ∩ antrean = ∅.
     * Dipanggil sesudah recovery antrean berhasil (item yang tadinya
     * hanya di memori kini durable di antrean).
     * @return true bila buffer sudah bersih dari item yang ada di antrean
     * (atau tidak ada yang perlu dibuang); false bila tulis prune gagal —
     * salinan buffer yang basi TETAP ADA dan invarian belum terjamin.
     * Drain memeriksa antrean lagi sebelum enqueue, jadi tidak ada
     * duplikat — tapi kegagalan HARUS terlihat (audit 08, MVP-01),
     * bukan diabaikan diam-diam.
     */
    private fun prunePendingFromQueueLocked(store: Store): Boolean {
        val queued = store.authoritativeQueue().map { it.optString("qkey") }.toSet()
        val buffered = store.pendingAdmissions()
        if (buffered.none { it.optString("qkey") in queued }) return true
        val kept = buffered.filter { it.optString("qkey") !in queued }
        val ok = store.savePending(kept)
        if (!ok) {
            store.setLastFailure("gagal prune buffer pending (tulis durable gagal) — salinan buffer yang basi tetap ada, invarian belum terjamin")
            store.logLocal("gagal prune buffer pending (tulis gagal) — salinan basi tetap di buffer, drain memeriksa antrean lagi")
        }
        return ok
    }

    /**
     * Kembalikan admission yang tertahan di buffer pending ke antrean
     * (audit 07, MVP-01). Dipanggil di awal flush, sesudah antrean
     * dinyatakan durable — jadi item yang didrain ikut diproses pada
     * pass yang sama. Langkah: (1) item di memori proses dicoba masuk
     * buffer durable; (2) tiap item buffer: bila sudah di antrean atau
     * chain sudah terminal, buang dari buffer saja; bila belum, enqueue lewat
     * jalur INTERNAL (tanpa self-scheduling, audit 09) — bila enqueue
     * gagal, berhenti (sisanya tetap di buffer, tidak dibuang).
     * @return true bila drain selesai tanpa kegagalan; false bila drain
     * berhenti lebih awal karena storage gagal — pemanggil (flushSerial)
     * WAJIB menghentikan pass, bukan lanjut seolah drain sukses.
     */
    private fun drainPending(): Boolean {
        val store = storeFactory()
        // (1) Memori proses → buffer durable.
        synchronized(STORE_LOCK) {
            val bufferedKeys = store.pendingAdmissions().map { it.optString("qkey") }.toSet()
            val it = pendingMemory.iterator()
            while (it.hasNext()) {
                val item = it.next()
                val key = item.optString("qkey")
                val id = volatileIdFor(item)
                if (key in bufferedKeys) {
                    it.remove()
                    // Sudah durable di buffer — bukan volatile lagi.
                    store.clearVolatileAdmission(id)
                } else if (store.addPendingAdmission(item)) {
                    it.remove()
                    store.clearVolatileAdmission(id)
                } else {
                    // Storage masih gagal — berhenti, coba lagi nanti.
                    // Item tetap volatile; indikator menempel.
                    return false
                }
            }
        }
        // (2) Buffer durable → antrean (lewat jalur INTERNAL, audit 09).
        val buffered = synchronized(STORE_LOCK) { store.pendingAdmissions() }
        for (item in buffered) {
            val key = item.optString("qkey")
            val dedupe = item.optJSONObject("payload")?.optString("dedupe_key").orEmpty()
            val id = if (dedupe.isNotEmpty()) dedupe else key
            val alreadyQueued = synchronized(STORE_LOCK) {
                store.authoritativeQueue().any { it.optString("qkey") == key }
            }
            if (alreadyQueued) {
                // Audit 08 (MVP-01): hasil removal DIPERIKSA — bila gagal,
                // item MASIH di buffer; drain berhenti (dicoba lagi pada
                // flush berikut), jangan klaim invarian terpenuhi.
                if (!removePendingChecked(store, key)) return false
                store.clearVolatileAdmission(id)
                continue
            }
            // Audit 10: kepemilikan terminal hanya untuk chain. Item
            // single untuk rute berbeda boleh berbagi dedupe_key dengan
            // pembayaran terminal dan tidak boleh ditekan olehnya.
            if (item.optString("kind") == "chain" && dedupe.isNotEmpty() &&
                store.terminalOutcomeFor(dedupe) != null
            ) {
                if (!removePendingChecked(store, key)) return false
                store.clearVolatileAdmission(id)
                continue
            }
            // Audit 09: jalur INTERNAL tanpa triggerFlush — drain berjalan
            // di dalam pass flush; menjadwalkan flush dari sini membuat
            // loop self-trigger bila tulis antrean gagal terus-menerus.
            if (!enqueueItem(item, key, scheduleRecovery = false)) return false
            if (!removePendingChecked(store, key)) return false
            store.clearVolatileAdmission(id)
        }
        return true
    }

    /** Identitas aman-privasi untuk indikator volatile: dedupe_key bila ada, qkey bila tidak. */
    private fun volatileIdFor(item: JSONObject): String {
        val dedupe = item.optJSONObject("payload")?.optString("dedupe_key").orEmpty()
        return if (dedupe.isNotEmpty()) dedupe else item.optString("qkey")
    }

    /**
     * Hapus admission dari buffer pending DENGAN memeriksa hasil commit
     * (audit 08, MVP-01). @return true bila item sudah tidak ada di buffer
     * (atau berhasil dihapus); false bila commit gagal — item MASIH di
     * buffer dan invarian buffer ∩ antrean = ∅ TIDAK BOLEH diklaim.
     * Kegagalan dicatat terlihat (lastFailure + log) supaya rekonsiliasi
     * bisa menemukannya; pemanggil WAJIB berhenti (break), bukan lanjut
     * seolah item sudah terhapus.
     */
    private fun removePendingChecked(store: Store, key: String): Boolean {
        val ok = synchronized(STORE_LOCK) { store.removePendingAdmission(key) }
        if (!ok) {
            store.setLastFailure("gagal menghapus admission dari buffer pending (tulis durable gagal) — invarian buffer ∩ antrean belum terjamin, dicoba lagi: $key")
            store.logLocal("gagal menghapus admission dari buffer pending (tulis gagal, tetap di buffer): $key")
        }
        return ok
    }

    /**
     * Pulihkan konsistensi antrean SEBELUM efek jaringan apa pun
     * (audit 04 + 05, MVP-01). Bila tulis terakhir gagal, memori dan disk
     * berbeda: coba tulis ulang antrean memori saat ini — bila berhasil,
     * memori=disk dan jalan lanjut. Bila gagal, BERHENTI tanpa jaringan
     * dan TANPA MEMBUANG apa pun: capture yang belum di-ACK tetap di
     * memori (sumbernya akan mengirim ulang; sesudah notifikasi
     * di-dismiss pun tidak ada yang dihapus diam-diam). Kegagalan
     * dicatat eksplisit beserta keadaan durable terakhir (rekonsiliasi).
     * @return true bila antrean konsisten (durable) dan boleh lanjut.
     */
    private fun recoverQueue(): Boolean {
        synchronized(STORE_LOCK) {
            val store = storeFactory()
            if (recoverPendingLocked(store)) return true
            val lastGoodCount = try {
                org.json.JSONArray(Store.lastGoodQueueJson ?: "[]").length()
            } catch (e: Exception) {
                -1
            }
            store.setLastFailure("tulis antrean gagal; keadaan durable terakhir: $lastGoodCount item (tidak ada yang dibuang)")
            store.logLocal("tulis antrean gagal — antrean durable terakhir: $lastGoodCount item; capture yang belum di-ACK tetap menunggu, tidak dibuang")
            return false
        }
    }

    /**
     * Ambil SATU item, proses (jaringan tanpa kunci apa pun), lalu simpan
     * transisinya. Ulangi sampai antrean kosong. Setiap persist membaca
     * ulang antrean di bawah STORE_LOCK, jadi enqueue yang masuk di tengah
     * flush tidak akan tertimpa snapshot basi.
     */
    private fun flushSerial() {
        // Audit 04 (MVP-01): pulihkan konsistensi durable SEBELUM jaringan.
        // Bila pemulihan gagal, flush ditunda tanpa efek jaringan apa pun.
        if (!recoverQueue()) {
            storeFactory().setLastFailure("flush ditunda: antrean belum durable (tulis gagal)")
            storeFactory().logLocal("flush ditunda: antrean belum durable, dicoba lagi pada flush berikut")
            return
        }
        // Audit 07 (MVP-01): antrean sudah durable — kembalikan admission
        // yang tertahan di buffer pending ke antrean, supaya ikut diproses
        // pada pass ini. Audit 09: kegagalan drain menghentikan pass —
        // jangan lanjut ke loop antrean utama seolah drain sukses. Item
        // tetap di buffer/antrean untuk flush berikut.
        if (!drainPending()) return
        // Satu pass atas antrean OTORITATIF saat flush dimulai; tiap item
        // diproses MAKSIMAL sekali per pass (item yang parkir tetap di
        // antrean dan dicoba lagi pada flush berikut, bukan diulang tanpa
        // henti). Item yang masuk di tengah flush ditangani flush
        // berikutnya (enqueue memicu flush). Setiap persist membaca ulang
        // antrean otoritatif di bawah STORE_LOCK, jadi enqueue yang masuk
        // di tengah flush tidak akan tertimpa snapshot basi.
        val keys = synchronized(STORE_LOCK) {
            storeFactory().authoritativeQueue().map { it.optString("qkey") }
        }
        for (qkey in keys) {
            // Audit 05 (MVP-01): periksa keadaan durable SEBELUM tiap
            // item/efek samping — bukan hanya di awal pass. Enqueue gagal
            // yang masuk di tengah pass (atau tulis gagal lain) tidak boleh
            // dilewati diam-diam: bila pemulihan gagal, pass berhenti
            // sebelum jaringan untuk item ini.
            if (!recoverQueue()) {
                storeFactory().setLastFailure("flush ditunda sebelum item: antrean belum durable (tulis gagal)")
                storeFactory().logLocal("flush ditunda sebelum item: antrean belum durable, dicoba lagi pada flush berikut")
                return
            }
            val item = synchronized(STORE_LOCK) {
                storeFactory().authoritativeQueue().firstOrNull { it.optString("qkey") == qkey }
            } ?: continue
            val done = processItem(item)
            var missing = false
            synchronized(STORE_LOCK) {
                val store = storeFactory()
                // Audit 06 (MVP-01): pulihkan capture pending SEBELUM
                // persist — enqueue gagal yang masuk saat POST tidak boleh
                // tertimpa tulis dari antrean otoritatif. Bila pemulihan
                // gagal, pass berhenti tanpa menulis apa pun.
                if (!recoverPendingLocked(store)) {
                    store.setLastFailure("flush berhenti sebelum persist: antrean belum durable (tulis gagal)")
                    store.logLocal("flush berhenti sebelum persist: antrean belum durable, dicoba lagi pada flush berikut")
                    return
                }
                val q = store.authoritativeQueue()
                val idx = q.indexOfFirst { it.optString("qkey") == qkey }
                if (idx < 0) {
                    missing = true
                } else if (q[idx].optBoolean("evidence_hold", false) &&
                    !item.optBoolean("evidence_hold", false)
                ) {
                    // D34 (Audit53): hold ditandai SAAT flush ini berjalan
                    // (snapshot lokal basi). Hasil flush — retry maupun
                    // ACK matched — tidak boleh menimpa/menghapus item
                    // bukti. POST yang sudah terlanjur jalan tidak bisa
                    // ditarik; yang dicegah adalah penghapusan/replay
                    // sesudahnya. Versi otoritatif dipertahankan utuh.
                    store.logLocal(
                        "evidence hold dipertahankan: hasil flush tidak menimpa/menghapus item bukti"
                    )
                } else {
                    if (done) {
                        q.removeAt(idx)
                    } else {
                        q[idx] = item // simpan next/attempts terbaru
                    }
                    if (!store.saveQueue(q)) {
                        store.setLastFailure("gagal menyimpan antrean saat flush (tulis durable gagal)")
                        store.logLocal("flush berhenti: tulis antrean gagal, item tetap di antrean")
                        return
                    }
                }
            }
            if (missing) continue
        }
    }

    /**
     * D34 (Audit53): apakah item ini SUDAH evidence hold di antrean
     * otoritatif SEKARANG (bukan di snapshot lokal flush)? Snapshot
     * lokal bisa basi bila hold ditandai saat flush berjalan.
     */
    private fun isEvidenceHeldNow(qkey: String): Boolean =
        qkey.isNotEmpty() && storeFactory().authoritativeQueue().any {
            it.optString("qkey") == qkey && it.optBoolean("evidence_hold", false)
        }

    /** Simpan SATU item (by qkey) ke antrean OTORITATIF, sesudah baca ulang
     * antrean di bawah STORE_LOCK. @return hasil commit().
     * D34 (Audit53): update kondisional — bila versi otoritatif sudah
     * evidence hold, snapshot lokal yang basi TIDAK BOLEH menimpanya.
     * Mengembalikan true hanya bila hold memang sudah durable (tujuan
     * promosi hold tercapai, versi otoritatif dipertahankan); snapshot
     * non-hold yang basi mengembalikan false supaya pemanggil berhenti
     * sebelum jaringan/POST berikutnya. Store.saveQueue menegakkan
     * invariant yang sama di titik tulis sebagai garis terakhir. */
    private fun persistItem(item: JSONObject): Boolean {
        synchronized(STORE_LOCK) {
            val store = storeFactory()
            // Audit 06 (MVP-01): pulihkan capture pending SEBELUM persist —
            // jangan timpa data yang belum di-ACK.
            if (!recoverPendingLocked(store)) return false
            val q = store.authoritativeQueue()
            val idx = q.indexOfFirst { it.optString("qkey") == item.optString("qkey") }
            if (idx < 0) return false // item sudah tidak ada — fail-closed, parkir
            if (q[idx].optBoolean("evidence_hold", false)) {
                return item.optBoolean("evidence_hold", false)
            }
            q[idx] = item
            return store.saveQueue(q)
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

    /**
     * Tandai item sebagai BUKTI yang dipertahankan eksplisit
     * (immutable evidence hold, Audit29/D13). Sekali true, tidak ada
     * jalur kode yang mencabutnya: rute yang cocok lagi, restart,
     * flush manual/rematch, dan catatan terminal tidak me-replay
     * maupun menghapus item ini. Berbeda dari karantina transien
     * (`quarantined` + `quarantine_transient`, dicabut otomatis bila
     * snapshot rute cocok lagi). @return hasil tulis durable tercek;
     * false = hold BELUM durable dan pemanggil tidak boleh mengklaimnya.
     * Tidak memicu flush/job (tanpa self-trigger).
     */
    fun markEvidenceHold(qkey: String): Boolean {
        synchronized(STORE_LOCK) {
            val store = storeFactory()
            if (!recoverPendingLocked(store)) return false
            val q = store.authoritativeQueue()
            val idx = q.indexOfFirst { it.optString("qkey") == qkey }
            if (idx < 0) return false
            q[idx].put("evidence_hold", true)
            q[idx].put("quarantined", true)
            q[idx].remove("quarantine_transient")
            return store.saveQueue(q)
        }
    }

    /**
     * Audit 64: tahan item single (held) sebagai karantina TRANSIEN.
     * Berbeda dari markFail: attempts/last_error/last_try TIDAK diubah —
     * menonaktifkan rute sementara bukan percobaan kirim yang gagal, dan
     * pending harus utuh persis selama rute nonaktif. Penanda
     * quarantine_transient membedakannya dari evidence hold/karantina
     * legacy (yang dipromosikan ke hold di processItem), dan membuat
     * item tidak dihitung eligible retry (tidak reschedule tanpa akhir,
     * tidak memblokir item lain). Transisi ditulis durable tercek dan
     * dicatat sekali per alasan; flush berulang dengan alasan sama tidak
     * mengubah apa pun dan tidak membanjiri log.
     */
    private fun holdSingle(store: Store, item: JSONObject, reason: String) {
        if (item.optBoolean("quarantined", false) &&
            item.optBoolean("quarantine_transient", false) &&
            item.optString("hold_reason") == reason
        ) {
            return // sudah ditahan dengan alasan sama: pending utuh, tanpa log ulang
        }
        item.put("quarantined", true)
        item.put("quarantine_transient", true)
        item.put("hold_reason", reason)
        val what = describe(item.getJSONObject("payload"))
        if (!persistItem(item)) {
            store.setLastFailure("gagal menyimpan hold $what (tulis durable gagal): $reason")
            store.logLocal(
                "hold $what gagal disimpan durable ($reason); item dipertahankan, dicoba lagi pada flush berikut"
            )
            return
        }
        store.logLocal(
            "item single ditahan (held): $what — $reason; tidak dihapus, attempts tidak berubah"
        )
    }

    /**
     * Audit 64: cabut hold transien single sesudah rute aktif+lengkap
     * lagi. Pencabutan harus durable tercek SEBELUM POST (pola yang sama
     * dengan auto-unquarantine rantai): gagal tulis = tanda dikembalikan
     * dan tidak ada pengiriman pada pass ini.
     * @return true bila item boleh lanjut ke POST.
     */
    private fun clearSingleHold(store: Store, item: JSONObject): Boolean {
        if (!item.optBoolean("quarantined", false)) return true
        val reason = item.optString("hold_reason")
        item.put("quarantined", false)
        item.remove("quarantine_transient")
        item.remove("hold_reason")
        if (!persistItem(item)) {
            item.put("quarantined", true)
            item.put("quarantine_transient", true)
            if (reason.isNotEmpty()) item.put("hold_reason", reason)
            store.setLastFailure("gagal mencabut hold single (tulis durable gagal); pengiriman ditunda")
            store.logLocal("pencabutan hold single gagal disimpan durable; tidak ada pengiriman pada pass ini")
            return false
        }
        return true
    }

    /** @return true bila item selesai dan boleh dihapus dari antrean.
     * Dipanggil TANPA kunci apa pun — jaringan terjadi di sini, dan
     * persist dilakukan via persistItem() (kunci pendek) per transisi. */
    private fun processItem(item: JSONObject): Boolean {
        val store = storeFactory()
        val payload = item.getJSONObject("payload")
        // Audit29/D13: evidence hold diperiksa PALING AWAL, sebelum
        // terminal/snapshot/jaringan. Item bukti tidak diubah sama
        // sekali (attempts/next/last_error/payload/snapshot utuh),
        // tidak dihapus walau ada catatan terminal, dan tidak
        // memblokir item lain (flushSerial lanjut ke item berikut).
        if (item.optBoolean("evidence_hold", false)) {
            return false
        }
        // Karantina legacy (sebelum penanda transien ada) tidak bisa
        // dibedakan dari bukti yang dipertahankan owner. Fail-closed:
        // promosikan ke evidence hold dengan tulis durable tercek dan
        // JANGAN replay walau rute kini cocok lagi. Karantina baru
        // selalu membawa quarantine_transient=true (lihat mismatch di
        // bawah) sehingga jalur transien tetap bisa pulih otomatis.
        if (item.optBoolean("quarantined", false) &&
            !item.optBoolean("quarantine_transient", false)
        ) {
            item.put("evidence_hold", true)
            if (!persistItem(item)) {
                store.setLastFailure("gagal menyimpan evidence hold karantina legacy (tulis durable gagal); item tidak di-replay")
                store.logLocal("evidence hold karantina legacy gagal disimpan durable; item dipertahankan tanpa replay")
            }
            return false
        }
        if (item.optString("kind") == "chain") {
            // Audit 05 (MVP-02): terminal-aware flush — pembayaran yang
            // sudah punya catatan terminal DURABLE (mis. crash sesudah
            // commit terminal sebelum removal) TIDAK dikirim ulang.
            // Kembalikan true supaya flush menghapusnya dari antrean.
            val dedupe0 = payload.optString("dedupe_key")
            if (dedupe0.isNotEmpty() && store.terminalOutcomeFor(dedupe0) != null) {
                return true
            }
            val snapshot = chainSnapshot(store, item) ?: run {
                markFail(store, item, describe(payload), "rantai", "snapshot legacy tak lengkap (rute hilang)")
                persistItem(item)
                return false
            }
            if (snapshot.isEmpty()) {
                markFail(store, item, describe(payload), "rantai", "tidak ada rute tujuan (semua rute dihapus)")
                persistItem(item)
                return false
            }
            var next = item.optInt("next", 0)
            while (next < snapshot.size) {
                val snap = snapshot[next]
                val live = store.routeById(snap.id)
                // Audit 04 (MVP-02/03): tujuan DIBEKUKAN di snapshot saat
                // enqueue; snapshot menyimpan SIDIK secret (SHA-256), bukan
                // secret-nya. Bila konfigurasi live berubah (dihapus,
                // dimatikan, URL berubah, atau sidik secret beda), PARKIR —
                // jangan kirim ke tujuan yang berubah. POST memakai secret
                // rute LIVE (sidiknya sudah cocok dengan snapshot).
                if (live == null || !live.enabled || live.url.isEmpty() || live.secret.isEmpty() ||
                    live.url != snap.url || Route.sha256Hex(live.secret) != snap.secretSha256
                ) {
                    item.put("next", next)
                    val why = when {
                        live == null -> "rute tujuan dihapus"
                        !live.enabled -> "rute tujuan dimatikan"
                        live.url.isEmpty() || live.secret.isEmpty() -> "rute belum lengkap (URL/secret kosong)"
                        else -> "rute tujuan diubah sesudah enqueue"
                    }
                    // D13: karantina TRANSIEN non-destruktif — item
                    // dipertahankan utuh (payload/snapshot/riwayat),
                    // hanya ditandai supaya tidak memblokir item lain
                    // dan tidak memicu reschedule tanpa akhir. Penanda
                    // quarantine_transient membedakannya dari evidence
                    // hold: tanda ini dicabut bila rute cocok lagi.
                    // Tulis karantina DIPERIKSA; gagal = terlihat di
                    // log/lastFailure, bukan diklaim durable.
                    item.put("quarantined", true)
                    item.put("quarantine_transient", true)
                    markFail(store, item, describe(payload), snap.name, why)
                    if (!persistItem(item)) {
                        store.setLastFailure("gagal menyimpan karantina transien (tulis durable gagal): $why")
                        store.logLocal("karantina transien gagal disimpan durable; dicoba lagi pada flush berikut")
                    }
                    return false
                }
                if (item.optBoolean("quarantined", false)) {
                    // Auto-unquarantine HANYA untuk karantina transien
                    // (evidence hold/legacy sudah berhenti di atas).
                    // Pencabutan harus durable tercek SEBELUM jaringan:
                    // gagal tulis = kembalikan tanda di item dan jangan
                    // POST pada pass ini.
                    item.put("quarantined", false)
                    item.remove("quarantine_transient")
                    if (!persistItem(item)) {
                        item.put("quarantined", true)
                        item.put("quarantine_transient", true)
                        store.setLastFailure("gagal mencabut karantina transien (tulis durable gagal); pengiriman ditunda")
                        store.logLocal("pencabutan karantina transien gagal disimpan durable; tidak ada pengiriman pada pass ini")
                        return false
                    }
                }
                // D34 (Audit53): cek ulang hold pada antrean otoritatif
                // tepat sebelum POST — hold bisa ditandai sesudah
                // snapshot lokal dibaca (mis. saat hop sebelumnya).
                if (isEvidenceHeldNow(item.optString("qkey"))) return false
                beforePostForTests?.invoke()
                val res = postForTests?.invoke(live, payload) ?: post(live, payload)
                if (res.retryable) {
                    item.put("next", next)
                    markFail(store, item, describe(payload), snap.name, res.error ?: "gagal jaringan")
                    persistItem(item)
                    return false
                }
                if (res.matched) {
                    if (item.optInt("attempts", 0) > 0) {
                        store.logLocal("${describe(payload)} akhirnya terkirim ke rute ${snap.name}")
                    }
                    // Audit 04 (MVP-02): kepemilikan terminal dicatat
                    // durable SEBELUM item dihapus — matched tanpa catatan
                    // berarti replay sesudah selesai tidak bisa dikenali.
                    // Audit 05: ambiguous dibedakan dari matched untuk
                    // rekonsiliasi (status mentah dari server).
                    val outcome = if (res.status == "ambiguous") "ambiguous" else "matched"
                    if (!store.recordTerminalOutcome(
                            terminalRecord(payload, outcome, snap.id, snapshot)
                        )
                    ) {
                        markFail(store, item, describe(payload), snap.name, "gagal mencatat hasil $outcome")
                        persistItem(item)
                        return false
                    }
                    return true // diklaim rute ini: rantai selesai
                }
                // MVP-02: hanya 'logged' eksplisit dan tervalidasi yang
                // memajukan rantai. Hasil lain yang sampai ke sini sebagai
                // non-retryable adalah cacat — parkir di rute yang sama
                // (fail-closed), jangan maju ke billing berikut.
                if (!res.logged) {
                    item.put("next", next)
                    markFail(store, item, describe(payload), snap.name, "respons tidak dikenal dari rute ${snap.name}")
                    persistItem(item)
                    return false
                }
                // 'logged' eksplisit: lanjut ke rute berikut — TAPI simpan
                // dulu posisi ini SEBELUM jaringan berikutnya (audit 03,
                // MVP-01): kill antar rute harus lanjut dari posisi
                // tersimpan, bukan mengulang dari rute pertama.
                next++
                item.put("next", next)
                if (!persistItem(item)) {
                    markFail(store, item, describe(payload), snap.name, "gagal menyimpan posisi rantai")
                    return false
                }
            }
            // Semua rute menjawab 'logged' eksplisit: tidak ada yang cocok.
            // Rekam identitas terminal yang DURABLE (audit 03, MVP-02) —
            // bukan sekadar baris log — supaya rekonsiliasi bisa menemukan
            // pembayaran ini. Bila pencatatan gagal, item TETAP di antrean
            // (akan diproses ulang; server mendupe).
            if (!store.recordTerminalOutcome(
                    terminalRecord(payload, "all-logged", null, snapshot)
                )
            ) {
                markFail(store, item, describe(payload), "rantai", "gagal mencatat hasil all-logged")
                return false
            }
            store.logLocal("${describe(payload)}: semua rute menjawab logged (tidak ada yang cocok)")
            return true // semua rute menjawab tidak cocok: selesai
        }
        // Item "single" (heartbeat / tes untuk satu rute).
        // Audit 64: rute hilang/dinonaktifkan/belum lengkap BUKAN alasan
        // menghapus pending. Item ditahan (held, karantina transien,
        // attempts utuh, tanpa POST) sampai rute aktif+lengkap lagi —
        // menonaktifkan rute sementara untuk uji/isolasi tidak boleh
        // menghilangkan heartbeat/tes yang masih pending.
        val route = store.routeById(item.optString("route_id"))
        if (route == null) {
            holdSingle(store, item, "rute tujuan hilang (route_id tidak ditemukan)")
            return false
        }
        if (!route.enabled) {
            holdSingle(store, item, "rute tujuan dinonaktifkan sementara")
            return false
        }
        if (route.url.isEmpty() || route.secret.isEmpty()) {
            holdSingle(store, item, "rute belum lengkap (URL/secret kosong)")
            return false
        }
        // Heartbeat kedaluwarsa: jendela dedupe-nya sudah lewat >= 2
        // jendela (30 menit). Audit 64: tidak dibuang diam-diam dan
        // tidak dikirim basi. Item dilepas dari antrean HANYA sesudah
        // catatan durable-nya tersimpan tercek (upsert idempotent per
        // dedupe_key+rute, jadi crash/retry sesudah pencatatan tidak
        // menggandakan catatan); pencatatan gagal = tetap terkarantina.
        // Pemeriksaan ini sesudah cek rute di atas, jadi heartbeat
        // kedaluwarsa pada rute nonaktif tetap ditahan utuh.
        if (payload.optString("type") == "heartbeat") {
            val bucket = payload.optString("dedupe_key")
                .substringAfterLast('-').toLongOrNull()
            val nowBucket = System.currentTimeMillis() / 900000
            if (bucket != null && nowBucket - bucket >= 2) {
                val entry = JSONObject().apply {
                    put("dedupe_key", payload.optString("dedupe_key"))
                    put("route_id", route.id)
                    put("bucket", bucket)
                    put("attempts", item.optInt("attempts", 0))
                    put("last_error", item.optString("last_error"))
                    put("t", System.currentTimeMillis())
                }
                if (!store.recordExpiredHeartbeat(entry)) {
                    holdSingle(
                        store, item,
                        "heartbeat kedaluwarsa, catatan durable gagal disimpan"
                    )
                    store.setLastFailure(
                        "heartbeat kedaluwarsa rute ${route.name} tetap terkarantina: catatan durable gagal disimpan"
                    )
                    return false
                }
                store.logLocal(
                    "heartbeat kedaluwarsa untuk rute ${route.name} dicatat durable " +
                        "(bucket $bucket, attempts ${item.optInt("attempts", 0)}), " +
                        "tidak dikirim basi, item dilepas dari antrean"
                )
                return true
            }
        }
        // Rute aktif+lengkap dan item tidak kedaluwarsa: cabut hold
        // transien (durable tercek) sebelum POST.
        if (!clearSingleHold(store, item)) return false
        // D34 (Audit53): cek ulang hold otoritatif sebelum POST single.
        if (isEvidenceHeldNow(item.optString("qkey"))) return false
        beforePostForTests?.invoke()
        val res = postForTests?.invoke(route, payload) ?: post(route, payload)
        // Audit 02 (MVP-02) + audit 03: kontrak respons single TERPISAH.
        // 2xx DENGAN blok match = terbukti (endpoint+auth), selesai.
        // 2xx TANPA blok match BUKAN bukti — tes/heartbeat DINYATAKAN
        // GAGAL secara terlihat (bukan dianggap berhasil), dan tidak
        // diantre ulang selamanya. 4xx = auth/endpoint salah, terminal +
        // terlihat. Hanya 5xx/jaringan yang retryable (transien).
        if (res.code in 200..299) {
            if (!res.contractOk) {
                markFail(store, item, describe(payload), route.name, "endpoint tidak mengembalikan blok match (kontrak tidak terverifikasi)")
                return true
            }
            if (payload.optString("type") == "test") {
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

    /** Entri identitas terminal: bukti durable siapa pemilik pembayaran
     * (matched + rute pemilik) atau tidak ada yang cocok (all-logged).
     * Dipakai untuk mengenali replay sesudah selesai. */
    private fun terminalRecord(
        payload: JSONObject, outcome: String, routeId: String?, routes: List<Route>
    ): JSONObject = JSONObject().apply {
        put("dedupe_key", payload.optString("dedupe_key"))
        put("pkg", payload.optString("pkg"))
        put("amount", payload.optLong("amount"))
        put("notif_time", payload.optString("notif_time"))
        put("outcome", outcome)
        if (routeId != null) put("route", routeId)
        put("routes", org.json.JSONArray(routes.map { it.id }))
        put("t", System.currentTimeMillis())
    }

    /** Snapshot rute tujuan rantai: dibekukan saat enqueue. Bila item lama
     * belum punya snapshot (format sebelum audit 03), bangun sekali dari
     * konfigurasi live saat ini, SIMPAN dulu ke antrean (persist) SEBELUM
     * POST apa pun, lalu kembalikan.
     * @return snapshot, atau null bila snapshot tak lengkap — pemanggil
     * memarkir item. Urutan + indeks asli dipertahankan (tidak ada rute
     * yang dibuang diam-diam). */
    private fun chainSnapshot(store: Store, item: JSONObject): List<Route>? {
        var arr = item.optJSONArray("route_snapshot")
        if (arr == null || arr.length() == 0) {
            val ids = Route.jsonStrings(item.optJSONArray("route_ids"))
            val snap = ids.mapNotNull { store.routeById(it) }
            // Audit 05 (MVP-02): migrasi legacy TIDAK BOLEH diam-diam
            // membuang rute yang hilang (menggeser kursor). Bila ada rute
            // yang hilang, snapshot tak lengkap → parkir.
            if (snap.size != ids.size) return null
            arr = org.json.JSONArray(snap.map { it.toSnapshotJson() })
            item.put("route_snapshot", arr)
            // Persist migrasi SEBELUM POST apa pun; bila gagal, parkir
            // (migrasi akan dicoba lagi pada flush berikut).
            if (!persistItem(item)) return null
        }
        return (0 until arr.length()).map { Route.fromSnapshotJson(arr.getJSONObject(it)) }
    }

    /**
     * Hasil POST satu rute (MVP-02): tiga keadaan yang dibedakan secara
     * eksplisit. `matched` = diklaim rute ini (matched/ambiguous).
     * `logged` = rute ini menjawab 'logged' secara eksplisit — SATU-SATUNYA
     * hasil yang memajukan rantai. `retryable` = outcome TAK DIKETAHUI
     * (4xx, 2xx malformed/kosong, 5xx, gagal jaringan, URL bukan HTTPS) —
     * parkir di rute yang sama, jangan maju, jangan buang.
     */
    class Outcome(
        val matched: Boolean,
        val retryable: Boolean,
        val error: String?,
        val logged: Boolean = false,
        // Kode HTTP mentah (0 = tidak ada respons): dipakai kontrak single
        // audit 02 untuk membedakan 2xx/4xx/5xx tanpa menebak dari error.
        val code: Int = 0,
        // True bila 2xx membawa blok match yang valid (matched/logged/
        // ambiguous). Audit 03 (MVP-02): 2xx TANPA blok match bukan bukti
        // auth/endpoint untuk single.
        val contractOk: Boolean = false,
        // Status match mentah ("matched"/"ambiguous"/"logged") — audit 05:
        // ambiguous dibedakan dari matched untuk rekonsiliasi.
        val status: String = ""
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
                        "matched", "ambiguous" -> Outcome(true, false, null, code = code, contractOk = true, status = st)
                        "logged" -> Outcome(false, false, null, true, code = code, contractOk = true, status = st)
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
