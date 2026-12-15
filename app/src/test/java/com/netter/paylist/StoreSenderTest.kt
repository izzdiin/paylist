package com.netter.paylist

import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Before
import org.junit.Test

/**
 * Tes unit deterministik Store/Sender (audit 08, MVP-01/MVP-02).
 *
 * Tanpa Robolectric: Store menerima SharedPreferences langsung, dan Sender
 * menerima pabrik Store — jadi tes memakai FakeSharedPreferences yang
 * commit()-nya bisa dibuat gagal per kunci. Sebagian besar tes memakai
 * autoFlush=false + flushSync() (sinkron); tes audit 10 memakai
 * autoFlush=true dan executor/runFlushLoop produksi dengan batas waktu.
 *
 * Rute tes memakai URL bukan-HTTPS supaya post() gagal cepat tanpa jaringan
 * (item parkir di antrean, tidak hilang). Tidak ada jaringan sungguhan.
 */
class StoreSenderTest {

    private lateinit var prefs: FakeSharedPreferences
    private lateinit var store: Store
    private lateinit var sender: Sender

    private val testRoute = Route(
        id = "test-route-1",
        name = "Test",
        packages = listOf("com.test.merchant"),
        url = "http://invalid.test/notify",
        secret = "test-secret",
        keywords = listOf("qris"),
        enabled = true
    )

    private fun paymentPayload(dedupeKey: String, amount: Long): JSONObject {
        return JSONObject().apply {
            put("type", "payment")
            put("device", "test")
            put("pkg", "com.test.merchant")
            put("amount", amount)
            put("title", "Pembayaran QRIS berhasil")
            put("text", "Rp$amount")
            put("notif_time", "2026-12-08T10:00:00Z")
            put("dedupe_key", dedupeKey)
        }
    }

    private fun terminalEntry(dedupeKey: String, outcome: String, t: Long): JSONObject {
        return JSONObject().apply {
            put("dedupe_key", dedupeKey)
            put("pkg", "com.test.merchant")
            put("amount", 100001L)
            put("notif_time", "2026-12-08T10:00:00Z")
            put("outcome", outcome)
            put("route", "test-route-1")
            put("routes", JSONArray(listOf("test-route-1")))
            put("t", t)
        }
    }

    @Before
    fun setUp() {
        Store.resetForTests()
        Sender.resetForTests()
        prefs = FakeSharedPreferences()
        store = Store(prefs)
        sender = Sender(storeFactory = { Store(prefs) }, autoFlush = false)
        store.upsertRoute(testRoute)
    }

    /** A-TERM: trim 1000 tidak pernah mengusir unresolved (audit 06/08). */
    @Test
    fun trimKeepsUnresolvedBeyond1000() {
        // Unresolved DULU (tertua), lalu 1001 matched (terbaru).
        for (i in 1..5) {
            assertTrue(store.recordTerminalOutcome(terminalEntry("amb-$i", "ambiguous", 100L + i)))
        }
        for (i in 1..3) {
            assertTrue(store.recordTerminalOutcome(terminalEntry("all-$i", "all-logged", 200L + i)))
        }
        for (i in 1..1001) {
            assertTrue(store.recordTerminalOutcome(terminalEntry("matched-$i", "matched", 1000L + i)))
        }
        val all = store.terminalOutcomes()
        val matched = all.filter { it.optString("outcome") == "matched" }
        val unresolved = all.filter { it.optString("outcome") != "matched" }
        assertEquals("matched dibatasi 1000", 1000, matched.size)
        assertEquals("unresolved dipertahankan semua", 8, unresolved.size)
        assertEquals("total boleh melebihi 1000 karena unresolved", 1008, all.size)
        assertNull("matched tertua terbuang", store.terminalOutcomeFor("matched-1"))
        assertNotNull("matched terbaru dipertahankan", store.terminalOutcomeFor("matched-1001"))
        assertNotNull("ambiguous dipertahankan", store.terminalOutcomeFor("amb-1"))
        assertNotNull("all-logged dipertahankan", store.terminalOutcomeFor("all-1"))
    }

    /**
     * A-FAIL: enqueue gagal berurutan (tulis antrean gagal) — admission
     * tersimpan di buffer pending (durable) dan dipulihkan ke antrean
     * begitu storage pulih (audit 07/08). A pulih lewat recovery antrean,
     * B pulih lewat drain buffer.
     */
    @Test
    fun failedEnqueueBufferedThenDrained() {
        prefs.failKeys = setOf("queue")
        val a = paymentPayload("test-dedupe-A", 101601L)
        val b = paymentPayload("test-dedupe-B", 101602L)
        assertFalse("enqueue A gagal (tulis antrean gagal)", sender.enqueueChain(a, listOf(testRoute)))
        assertFalse("enqueue B gagal (recovery gagal)", sender.enqueueChain(b, listOf(testRoute)))
        assertEquals("kedua admission di buffer pending (durable)", 2, store.pendingAdmissions().size)
        assertEquals("antrean otoritatif masih kosong", 0, store.authoritativeQueue().size)
        assertTrue(
            "lastFailure membedakan admission durable",
            store.lastFailure().contains("buffer pending (durable)")
        )

        prefs.failKeys = emptySet()
        sender.flushSync()

        assertEquals("buffer kosong sesudah drain", 0, store.pendingAdmissions().size)
        assertEquals("kedua admission kembali ke antrean", 2, store.authoritativeQueue().size)
        val keys = store.authoritativeQueue().map { it.optJSONObject("payload")?.optString("dedupe_key") }.toSet()
        assertTrue("A di antrean", keys.contains("test-dedupe-A"))
        assertTrue("B di antrean", keys.contains("test-dedupe-B"))
    }

    /**
     * Audit 08 L311/351/355/359: removal buffer DIPERIKSA. Bila commit
     * removal gagal, item TETAP di buffer (tidak diklaim terhapus) dan
     * kegagalan terlihat; sesudah storage pulih, removal berhasil.
     */
    @Test
    fun drainRemovalFailureIsChecked() {
        // Item X di antrean (sukses) + salinan di buffer (seolah prune gagal).
        val payload = paymentPayload("test-dedupe-X", 101603L)
        assertTrue("enqueue X berhasil", sender.enqueueChain(payload, listOf(testRoute)))
        val queued = store.authoritativeQueue().first()
        assertTrue("salinan X masuk buffer", store.addPendingAdmission(queued))
        assertEquals(1, store.pendingAdmissions().size)

        prefs.failKeys = setOf("pending_admissions")
        sender.flushSync()

        // Kegagalan removal terlihat di LOG (append-only). lastFailure tidak
        // dipakai di sini karena bisa ditimpa kegagalan lain pada pass yang
        // sama (mis. prune di recoverPendingLocked sesudah drain).
        assertTrue(
            "kegagalan removal terlihat di log",
            store.logText().contains("gagal menghapus admission dari buffer pending")
        )
        assertEquals("X TETAP di buffer (removal tidak diklaim)", 1, store.pendingAdmissions().size)
        assertEquals("X tetap di antrean", 1, store.authoritativeQueue().size)

        prefs.failKeys = emptySet()
        sender.flushSync()
        assertEquals("buffer kosong sesudah storage pulih", 0, store.pendingAdmissions().size)
        assertEquals("X tetap di antrean", 1, store.authoritativeQueue().size)
    }

    /**
     * A-DEATH (proxy): restart proses. Admission durable selamat (drain
     * mengembalikannya); admission memori-only hilang (residual yang
     * diungkap audit 07/08 — tidak ada jaminan zero-loss saat storage
     * gagal total).
     */
    @Test
    fun restartKeepsDurableLosesMemoryOnly() {
        // (a) Durable: masukkan langsung ke buffer (commit berhasil).
        val durablePayload = paymentPayload("test-dedupe-D", 101604L)
        val durableItem = JSONObject().apply {
            put("kind", "chain")
            put("route_ids", JSONArray(listOf("test-route-1")))
            put("route_snapshot", JSONArray(listOf(testRoute.toSnapshotJson())))
            put("next", 0)
            put("payload", durablePayload)
            put("qkey", "test-dedupe-D|chain")
        }
        assertTrue("admission durable masuk buffer", store.addPendingAdmission(durableItem))
        simulateRestart()
        sender.flushSync()
        assertEquals("buffer kosong sesudah drain", 0, store.pendingAdmissions().size)
        assertEquals("admission durable kembali ke antrean", 1, store.authoritativeQueue().size)

        // (b) Memori-only: gagalkan SEMUA commit, enqueue, lalu restart.
        prefs.failKeys = setOf("queue", "pending_admissions")
        val volatilePayload = paymentPayload("test-dedupe-V", 101605L)
        assertFalse("enqueue gagal", sender.enqueueChain(volatilePayload, listOf(testRoute)))
        assertEquals("tidak ada admission durable", 0, store.pendingAdmissions().size)
        assertTrue(
            "lastFailure membedakan admission volatile",
            store.lastFailure().contains("HANYA di memori proses (volatile)")
        )
        prefs.failKeys = emptySet()
        simulateRestart()
        sender.flushSync()
        // D (durable, dari bagian a) TETAP di antrean — yang hilang hanya V.
        // Jadi antrean berisi tepat 1 item (D), bukan kosong.
        val keys = store.authoritativeQueue()
            .map { it.optJSONObject("payload")?.optString("dedupe_key") }.toSet()
        assertFalse("admission memori-only hilang (V tidak di antrean)", keys.contains("test-dedupe-V"))
        assertTrue("admission durable D tetap di antrean", keys.contains("test-dedupe-D"))
        assertEquals("antrean hanya berisi D", 1, store.authoritativeQueue().size)
        assertEquals("buffer kosong", 0, store.pendingAdmissions().size)
    }

    /** Simulasi proses mati + restart: prefs kembali ke disk, state statis direset. */
    private fun simulateRestart() {
        prefs.simulateRestart()
        Store.resetForTests()
        Sender.resetForTests()
        store = Store(prefs)
        sender = Sender(storeFactory = { Store(prefs) }, autoFlush = false)
        store.upsertRoute(testRoute)
    }

    /**
     * Replay identitas dedupe yang sama (unit): pembayaran yang sudah
     * terminal tidak dienqueue ulang (audit 08, MVP-02 — E2E-02 repost
     * adalah notifikasi BARU, bukan bukti replay identitas sama).
     */
    @Test
    fun terminalOutcomePreventsReenqueue() {
        val payload = paymentPayload("test-dedupe-R", 101606L)
        assertTrue("enqueue pertama berhasil", sender.enqueueChain(payload, listOf(testRoute)))
        assertEquals(1, store.authoritativeQueue().size)
        assertTrue(
            "catat terminal matched",
            store.recordTerminalOutcome(terminalEntry("test-dedupe-R", "matched", 5000L))
        )
        assertTrue(
            "enqueue ulang identitas sama dikembalikan true (sudah terminal)",
            sender.enqueueChain(paymentPayload("test-dedupe-R", 101606L), listOf(testRoute))
        )
        assertEquals("tidak ada duplikat di antrean", 1, store.authoritativeQueue().size)
    }

    /**
     * Audit 08 (prune): kegagalan tulis prune HARUS terlihat (bukan
     * diabaikan diam-diam). Salinan buffer yang basi tetap ada sampai
     * prune berhasil.
     */
    @Test
    fun pruneFailureIsVisible() {
        // Gagalkan tulis antrean -> X masuk buffer durable (recovery gagal
        // sesudahnya akan memicu prune).
        prefs.failKeys = setOf("queue")
        val payload = paymentPayload("test-dedupe-P", 101607L)
        assertFalse("enqueue X gagal", sender.enqueueChain(payload, listOf(testRoute)))
        assertEquals(1, store.pendingAdmissions().size)
        // Pulihkan tulis antrean, tapi gagalkan tulis buffer -> prune gagal.
        prefs.failKeys = setOf("pending_admissions")
        sender.flushSync()
        assertTrue(
            "kegagalan prune tercatat di log",
            store.logText().contains("gagal prune buffer pending")
        )
        assertEquals("salinan buffer yang basi tetap ada", 1, store.pendingAdmissions().size)
        assertEquals("X di antrean (recovery berhasil)", 1, store.authoritativeQueue().size)

        prefs.failKeys = emptySet()
        sender.flushSync()
        assertEquals("buffer kosong sesudah storage pulih", 0, store.pendingAdmissions().size)
    }

    /**
     * Audit 09 (P1 — regresi audit 08): kegagalan tulis antrean yang
     * PERSISTEN tidak boleh membuat flush berputar tanpa henti. Sebelum
     * perbaikan, drain memanggil enqueueItem (yang triggerFlush saat
     * gagal) dari dalam pass flush → dirty disetel → runFlushLoop jalan
     * lagi → drain lagi → loop tak berujung (busy loop). Sesudah
     * perbaikan, drain memakai jalur internal tanpa self-scheduling:
     * flushSync HARUS kembali (tes ini selesai = tidak ada busy loop),
     * item tetap di buffer (identitas terjaga), dan sesudah storage
     * pulih item didrain ke antrean (pemulihan dengan identitas eksak).
     */
    @Test
    fun persistentQueueFailureTerminatesNoBusyLoop() {
        // Satu admission durable di buffer (langsung, commit berhasil).
        val payload = paymentPayload("test-dedupe-L", 101608L)
        val item = JSONObject().apply {
            put("kind", "chain")
            put("route_ids", JSONArray(listOf("test-route-1")))
            put("route_snapshot", JSONArray(listOf(testRoute.toSnapshotJson())))
            put("next", 0)
            put("payload", payload)
            put("qkey", "test-dedupe-L|chain")
        }
        assertTrue("admission masuk buffer", store.addPendingAdmission(item))
        assertEquals(1, store.pendingAdmissions().size)

        // Gagalkan SEMUA tulis antrean (persisten). flushSync harus kembali,
        // bukan berputar tanpa henti.
        prefs.failKeys = setOf("queue")
        sender.flushSync() // <- sebelum perbaikan: tidak pernah kembali (busy loop)

        assertEquals("item TETAP di buffer (tidak hilang, tidak duplikat)", 1, store.pendingAdmissions().size)
        assertEquals("antrean masih kosong", 0, store.authoritativeQueue().size)
        assertEquals(
            "identitas terjaga",
            "test-dedupe-L",
            store.pendingAdmissions().first().optJSONObject("payload")?.optString("dedupe_key")
        )

        // Storage pulih -> drain berhasil, identitas eksak.
        prefs.failKeys = emptySet()
        sender.flushSync()
        assertEquals("buffer kosong sesudah drain", 0, store.pendingAdmissions().size)
        assertEquals("item kembali ke antrean", 1, store.authoritativeQueue().size)
        assertEquals(
            "identitas eksak sesudah pemulihan",
            "test-dedupe-L",
            store.authoritativeQueue().first().optJSONObject("payload")?.optString("dedupe_key")
        )
    }

    /**
     * Audit 09: replay salinan buffer yang basi (stale) — item sudah di
     * antrean DAN salinannya masih di buffer (mis. prune gagal dulu).
     * Drain harus membuang salinan basi TANPA enqueue ulang (tidak ada
     * duplikat di antrean).
     */
    @Test
    fun staleBufferReplayNoDuplicate() {
        val payload = paymentPayload("test-dedupe-S", 101609L)
        assertTrue("enqueue S berhasil", sender.enqueueChain(payload, listOf(testRoute)))
        assertEquals(1, store.authoritativeQueue().size)
        val queued = store.authoritativeQueue().first()
        assertTrue("salinan basi S masuk buffer", store.addPendingAdmission(queued))
        assertEquals(1, store.pendingAdmissions().size)

        sender.flushSync()

        assertEquals("salinan basi dibuang dari buffer", 0, store.pendingAdmissions().size)
        assertEquals("antrean tetap 1 item (tanpa duplikat)", 1, store.authoritativeQueue().size)
        assertEquals(
            "identitas tetap S",
            "test-dedupe-S",
            store.authoritativeQueue().first().optJSONObject("payload")?.optString("dedupe_key")
        )
    }

    /**
     * Audit 09: indikator volatile MENEMPEL — independen dari lastFailure.
     * Admission volatile dicatat; lastFailure yang ditimpa pesan generik
     * (flush ditunda) TIDAK menghapus indikator; sesudah item pulih
     * (drain berhasil) indikator dibersihkan.
     */
    @Test
    fun volatileIndicatorStickyUntilRecovery() {
        // (a) Volatile: gagalkan tulis antrean + buffer.
        prefs.failKeys = setOf("queue", "pending_admissions")
        val payload = paymentPayload("test-dedupe-V2", 101610L)
        assertFalse("enqueue gagal", sender.enqueueChain(payload, listOf(testRoute)))
        assertTrue("volatile dicatat", store.volatileAdmissions().contains("test-dedupe-V2"))
        assertEquals("volatile count 1", 1, store.volatileCount())
        assertTrue(
            "lastFailure menyebut volatile",
            store.lastFailure().contains("HANYA di memori proses (volatile)")
        )

        // (b) Flush gagal -> lastFailure generik menimpa pesan volatile.
        sender.flushSync()
        assertFalse(
            "lastFailure sudah ditimpa pesan generik",
            store.lastFailure().contains("HANYA di memori proses (volatile)")
        )
        assertTrue(
            "indikator volatile MENEMPEL meski lastFailure tertimpa",
            store.volatileAdmissions().contains("test-dedupe-V2")
        )
        assertEquals("volatile count tetap 1", 1, store.volatileCount())

        // (c) Storage pulih -> drain berhasil, indikator dibersihkan.
        prefs.failKeys = emptySet()
        sender.flushSync()
        assertEquals("indikator volatile dibersihkan sesudah pulih", 0, store.volatileCount())
        assertFalse(
            "V2 tidak lagi volatile",
            store.volatileAdmissions().contains("test-dedupe-V2")
        )
        assertEquals("V2 di antrean sesudah drain", 1, store.authoritativeQueue().size)
    }

    /**
     * Audit 09: hasil prune TIDAK BOLEH diabaikan. Bila recovery antrean
     * berhasil tapi prune gagal (salinan buffer basi tetap ada),
     * recoverPendingLocked mengembalikan false dan operasi yang
     * bergantung padanya DIBATALKAN (fail closed) — bukan berjalan
     * seolah invarian terjamin.
     */
    @Test
    fun pruneFailureAbortsWrite() {
        // (a) Gagalkan tulis antrean -> X masuk buffer durable.
        prefs.failKeys = setOf("queue")
        val xPayload = paymentPayload("test-dedupe-X2", 101611L)
        assertFalse("enqueue X gagal", sender.enqueueChain(xPayload, listOf(testRoute)))
        assertEquals(1, store.pendingAdmissions().size)
        // (b) Pulihkan tulis antrean, gagalkan tulis buffer -> prune gagal.
        prefs.failKeys = setOf("pending_admissions")
        val yPayload = paymentPayload("test-dedupe-Y2", 101612L)
        assertFalse(
            "enqueue Y DIBATALKAN (prune gagal, recoverPendingLocked false)",
            sender.enqueueChain(yPayload, listOf(testRoute))
        )
        assertTrue(
            "kegagalan prune terlihat di log",
            store.logText().contains("gagal prune buffer pending")
        )
        assertEquals("X pulih ke antrean (recovery antrean berhasil)", 1, store.authoritativeQueue().size)
        assertEquals("X TETAP di buffer (salinan basi, prune gagal)", 1, store.pendingAdmissions().size)
        assertFalse(
            "Y TIDAK masuk antrean (operasi dibatalkan)",
            store.authoritativeQueue().any {
                it.optJSONObject("payload")?.optString("dedupe_key") == "test-dedupe-Y2"
            }
        )
        assertTrue(
            "Y dicatat volatile (hanya di memori, bukan hilang diam-diam)",
            store.volatileAdmissions().contains("test-dedupe-Y2")
        )
    }

    /** Tunggu worker produksi idle dengan batas waktu (audit 10). */
    private fun awaitFlushIdle(timeoutMs: Long = 5_000L) {
        val deadline = System.currentTimeMillis() + timeoutMs
        while (System.currentTimeMillis() < deadline) {
            if (Sender.isFlushIdleForTests()) return
            Thread.sleep(10L)
        }
        fail("worker flush produksi tidak idle dalam ${timeoutMs}ms")
    }

    /**
     * Audit 10 (MVP-01): scheduler PRODUKSI (autoFlush=true, executor +
     * runFlushLoop asli), bukan flushSync. Kegagalan tulis antrean
     * persisten harus berhenti dalam batas waktu dan mempertahankan
     * admission di buffer. Item kedua ditambahkan sesudah kegagalan itu
     * supaya, saat storage pulih, recovery hanya memulihkan item pertama
     * dan drain internal benar-benar meng-enqueue item kedua. Drain
     * sukses tidak boleh menjadwalkan pass tambahan: kedua item parkir
     * karena URL bukan HTTPS, jadi attempts masing-masing harus tepat 1.
     * Sebelum perbaikan audit 10, triggerFlush jalur sukses tanpa syarat
     * menyetel dirty dari dalam pass dan attempts menjadi 2.
     */
    @Test
    fun productionSchedulerPersistentFailureTerminatesAndDrainDoesNotReschedule() {
        fun bufferedChain(dedupeKey: String, amount: Long): JSONObject {
            return JSONObject().apply {
                put("kind", "chain")
                put("route_ids", JSONArray(listOf("test-route-1")))
                put("route_snapshot", JSONArray(listOf(testRoute.toSnapshotJson())))
                put("next", 0)
                put("payload", paymentPayload(dedupeKey, amount))
                put("qkey", "$dedupeKey|chain")
            }
        }

        assertTrue(
            "admission pertama masuk buffer",
            store.addPendingAdmission(bufferedChain("test-dedupe-PROD-A", 101613L))
        )

        val productionSender = Sender(storeFactory = { Store(prefs) }, autoFlush = true)
        prefs.failKeys = setOf("queue")
        productionSender.flush()
        awaitFlushIdle()
        assertEquals("item tetap di buffer saat tulis antrean gagal", 1, store.pendingAdmissions().size)
        assertEquals("antrean otoritatif tetap kosong", 0, store.authoritativeQueue().size)

        assertTrue(
            "admission kedua masuk buffer",
            store.addPendingAdmission(bufferedChain("test-dedupe-PROD-B", 101616L))
        )
        prefs.failKeys = emptySet()
        productionSender.flush()
        awaitFlushIdle()
        assertEquals("buffer kosong sesudah drain produksi", 0, store.pendingAdmissions().size)
        assertEquals("kedua item kembali ke antrean tepat sekali", 2, store.authoritativeQueue().size)
        assertEquals(
            "drain sukses tidak menjadwalkan pass tambahan",
            listOf(1, 1),
            store.authoritativeQueue().map { it.optInt("attempts", 0) }
        )
    }

    /**
     * Audit 10 (MVP-01/MVP-02): lookup terminal saat drain hanya untuk
     * chain. Dedupe yang sama boleh dipakai item single untuk rute
     * berbeda dan tidak boleh ditekan oleh terminal pembayaran; item
     * chain dengan dedupe terminal yang sama tetap dibuang dari buffer.
     */
    @Test
    fun drainTerminalLookupIsChainOnlyAcrossSingleRoutes() {
        val secondRoute = testRoute.copy(
            id = "test-route-2",
            name = "Test 2",
            url = "http://invalid.test/notify-2"
        )
        store.upsertRoute(secondRoute)
        assertTrue(
            "terminal pembayaran dicatat",
            store.recordTerminalOutcome(terminalEntry("test-dedupe-SHARED", "matched", 6000L))
        )

        fun bufferedItem(kind: String, routeId: String?, qkey: String): JSONObject {
            return JSONObject().apply {
                put("kind", kind)
                if (kind == "chain") {
                    put("route_ids", JSONArray(listOf("test-route-1")))
                    put("route_snapshot", JSONArray(listOf(testRoute.toSnapshotJson())))
                    put("next", 0)
                } else {
                    put("route_id", routeId)
                }
                put("payload", paymentPayload("test-dedupe-SHARED", 101614L))
                put("qkey", qkey)
            }
        }

        assertTrue(
            "chain terminal masuk buffer",
            store.addPendingAdmission(
                bufferedItem("chain", null, "test-dedupe-SHARED|chain")
            )
        )
        assertTrue(
            "single rute 1 masuk buffer",
            store.addPendingAdmission(
                bufferedItem("single", "test-route-1", "test-dedupe-SHARED|single|test-route-1")
            )
        )
        assertTrue(
            "single rute 2 masuk buffer",
            store.addPendingAdmission(
                bufferedItem("single", "test-route-2", "test-dedupe-SHARED|single|test-route-2")
            )
        )

        sender.flushSync()

        assertEquals("buffer kosong sesudah drain", 0, store.pendingAdmissions().size)
        val queuedKeys = store.authoritativeQueue().map { it.optString("qkey") }.toSet()
        assertEquals(
            "hanya dua single yang masuk antrean",
            setOf(
                "test-dedupe-SHARED|single|test-route-1",
                "test-dedupe-SHARED|single|test-route-2"
            ),
            queuedKeys
        )
        assertFalse(
            "chain terminal tidak dienqueue ulang",
            queuedKeys.contains("test-dedupe-SHARED|chain")
        )
    }

    /**
     * Audit 10 (MVP-01): kegagalan storage total. Semua commit gagal,
     * termasuk marker volatile; tulis disk apply() untuk log/status juga
     * gagal dalam model ini. Identitas hanya terlihat di memori proses
     * sebelum restart untuk rekonsiliasi operator. Sesudah restart,
     * item, marker, dan log lokal hilang — residual ini diungkap,
     * bukan jaminan zero-loss.
     */
    @Test
    fun totalCommitFailureVolatileMarkerNotDurableAfterRestart() {
        prefs.commitShouldFail = true
        val payload = paymentPayload("test-dedupe-TOTAL", 101615L)
        assertFalse("enqueue gagal saat semua commit gagal", sender.enqueueChain(payload, listOf(testRoute)))
        assertEquals("tidak ada admission buffer durable", 0, store.pendingAdmissions().size)
        assertEquals("antrean otoritatif kosong", 0, store.authoritativeQueue().size)
        assertTrue(
            "marker volatile terlihat di memori proses yang sama",
            store.volatileAdmissions().contains("test-dedupe-TOTAL")
        )
        assertTrue(
            "identitas tersedia untuk rekonsiliasi sebelum restart",
            store.logText().contains("test-dedupe-TOTAL")
        )

        prefs.commitShouldFail = false
        simulateRestart()
        sender.flushSync()

        assertEquals("marker volatile tidak durable sesudah restart", 0, store.volatileCount())
        assertEquals("item tidak muncul di antrean sesudah restart", 0, store.authoritativeQueue().size)
        assertEquals("item tidak muncul di buffer sesudah restart", 0, store.pendingAdmissions().size)
        assertFalse(
            "log lokal tidak durable saat storage gagal total",
            store.logText().contains("test-dedupe-TOTAL")
        )
    }

    /**
     * Audit 11 (MVP-02): kesehatan listener harus teramati dan keputusan
     * rebind tidak bergantung pada event pembayaran baru. Disconnect
     * langsung meminta rebind; keadaan connected yang basi juga meminta
     * rebind pada heartbeat berikutnya.
     */
    @Test
    fun listenerHealthTransitionsAndRebindDecision() {
        val t0 = 1_700_000_000_000L
        val e0 = 1_000_000L
        assertTrue("belum pernah connected meminta rebind", store.listenerNeedsRebind(t0, e0))

        store.markListenerConnected(t0, e0)
        assertTrue(store.listenerConnected())
        assertEquals(t0, store.listenerConnectedAt())
        assertFalse(
            "baru connected tidak meminta rebind",
            store.listenerNeedsRebind(t0 + 60_000L, e0 + 60_000L)
        )

        store.markListenerEvent(t0 + 30 * 60_000L)
        assertEquals(t0 + 30 * 60_000L, store.listenerLastEventAt())
        assertTrue(
            "event arbitrer bukan bukti binding; connected lama tetap basi",
            store.listenerNeedsRebind(t0 + 46 * 60_000L, e0 + 46 * 60_000L)
        )

        // Refresh dari service yang masih ter-bind memperbarui bukti.
        store.markListenerConnected(t0 + 46 * 60_000L, e0 + 46 * 60_000L)
        assertFalse(
            "refresh connected membuat listener sepi tetap sehat",
            store.listenerNeedsRebind(t0 + 60 * 60_000L, e0 + 60 * 60_000L)
        )
        assertFalse(
            "rollback jam dinding tidak menyembunyikan umur elapsed",
            store.listenerNeedsRebind(t0, e0 + 60 * 60_000L)
        )
        assertTrue(
            "elapsed sesudah reboot lebih kecil dari bukti lama = basi",
            store.listenerNeedsRebind(t0 + 60 * 60_000L, 10_000L)
        )

        store.markListenerRebindRequested(t0 + 61 * 60_000L, e0 + 61 * 60_000L)
        assertEquals(t0 + 61 * 60_000L, store.listenerRebindRequestedAt())
        store.markListenerConnected(t0 + 62 * 60_000L, e0 + 62 * 60_000L)
        assertEquals("connected sukses membersihkan status requested", 0L, store.listenerRebindRequestedAt())

        store.markListenerDisconnected(t0 + 80 * 60_000L, e0 + 80 * 60_000L)
        assertFalse(store.listenerConnected())
        assertEquals(t0 + 80 * 60_000L, store.listenerDisconnectedAt())
        assertTrue(
            "disconnect langsung meminta rebind tanpa event baru",
            store.listenerNeedsRebind(t0 + 80 * 60_000L, e0 + 80 * 60_000L)
        )
    }

    @Test
    fun matchedTerminalRetentionBoundaryAndClockFuture() {
        val now = 1_700_000_000_000L
        val cutoff = now - 48L * 3600L * 1000L
        for (i in 1..1000) {
            assertTrue(store.recordTerminalOutcome(
                terminalEntry("old-matched-$i", "matched", cutoff - 1000L - i), now
            ))
        }
        assertTrue(store.recordTerminalOutcome(
            terminalEntry("boundary-matched", "matched", cutoff), now
        ))
        assertTrue(store.recordTerminalOutcome(
            terminalEntry("future-matched", "matched", now + 3600_000L), now
        ))
        assertNotNull("tepat 48 jam dipertahankan", store.terminalOutcomeFor("boundary-matched"))
        assertNotNull("timestamp masa depan tidak diprune tidak aman", store.terminalOutcomeFor("future-matched"))
        assertEquals(
            "matched lama tetap dicap 1000 di luar yang recent/future",
            1002,
            store.terminalOutcomes().count { it.optString("outcome") == "matched" }
        )
    }

    /**
     * Audit 11 (MVP-02): matched yang masih berada dalam jendela replay
     * tidak boleh terbuang hanya karena jumlahnya melewati 1000. Replay
     * identitas tertua yang masih recent harus tetap ditekan.
     */
    @Test
    fun matchedTerminalRetentionKeepsRecentBeyond1000AndSuppressesReplay() {
        val now = System.currentTimeMillis()
        for (i in 1..1001) {
            assertTrue(
                store.recordTerminalOutcome(
                    terminalEntry("recent-matched-$i", "matched", now - (1001 - i) * 1000L)
                )
            )
        }
        val matched = store.terminalOutcomes().filter { it.optString("outcome") == "matched" }
        assertEquals("matched recent dipertahankan melewati cap lama", 1001, matched.size)
        assertNotNull(store.terminalOutcomeFor("recent-matched-1"))

        assertTrue(
            "replay recent yang melewati cap lama tetap sudah terminal",
            sender.enqueueChain(
                paymentPayload("recent-matched-1", 101616L),
                listOf(testRoute)
            )
        )
        assertEquals("replay tidak membuat antrean baru", 0, store.authoritativeQueue().size)
    }

    @Test
    fun retryGenerationGateCancelsStaleWorker() {
        val gate = RetryGenerationGate()
        val first = gate.begin()
        assertTrue(gate.isCurrent(first))
        gate.cancel()
        assertFalse("worker lama tidak boleh menyelesaikan job", gate.isCurrent(first))
        val second = gate.begin()
        assertTrue(gate.isCurrent(second))
        assertFalse(gate.isCurrent(first))
    }

    @Test
    fun retryScheduleCoalescesAndIdleAloneIsNotSuccess() {
        assertFalse(RetryJobLogic.shouldScheduleNewJob(hasPendingJob = true))
        assertTrue(RetryJobLogic.shouldScheduleNewJob(hasPendingJob = false))
        // Idle dengan antrean tak kosong / buffer / heartbeat pending bukan sukses.
        assertFalse(RetryJobLogic.isSuccess(queueSize = 1, pendingSize = 0, heartbeatPending = false))
        assertFalse(RetryJobLogic.isSuccess(queueSize = 0, pendingSize = 1, heartbeatPending = false))
        assertFalse(RetryJobLogic.isSuccess(queueSize = 0, pendingSize = 0, heartbeatPending = true))
        assertTrue(RetryJobLogic.isSuccess(queueSize = 0, pendingSize = 0, heartbeatPending = false))
    }

    @Test
    fun historyDedupeStableIdentityAndExplicitPaging() {
        val rows = listOf("a", "b", "a", "", "", "c")
        assertEquals(
            listOf("a", "b", "", "", "c"),
            HistoryLogic.dedupeByIdentity(rows) { it }
        )
        val many = (1..450).toList()
        assertEquals(200, HistoryLogic.page(many, 200).size)
        assertEquals(400, HistoryLogic.page(many, 400).size)
        assertEquals(450, HistoryLogic.page(many, 600).size)
    }

    @Test
    fun retrySuccessExcludesVolatileAndDurableFailure() {
        assertFalse(RetryJobLogic.isSuccess(0, 0, false, volatileCount = 1))
        assertFalse(RetryJobLogic.isSuccess(0, 0, false, memoryPendingCount = 1))
        assertFalse(RetryJobLogic.isSuccess(0, 0, false, durableFailure = true))
        assertTrue(RetryJobLogic.isSuccess(0, 0, false, 0, 0, false))
    }

    @Test
    fun versionedHeartbeatAckDoesNotEraseNewerRequest() {
        val v1 = store.requestRetryHeartbeat()
        assertNotNull(v1)
        assertTrue(store.retryHeartbeatPending())
        val v2 = store.requestRetryHeartbeat()
        assertNotNull(v2)
        assertTrue(v2!! > v1!!)
        // Ack versi lama tidak menghapus request yang lebih baru.
        assertTrue(store.ackRetryHeartbeat(v1))
        assertTrue(store.retryHeartbeatPending())
        assertTrue(store.ackRetryHeartbeat(v2))
        assertFalse(store.retryHeartbeatPending())
    }

    @Test
    fun historyDedupeKeepsPendingBehindTerminal() {
        fun row(status: String) = HistoryActivity.Row(
            identity = "same-id", status = status, label = status,
            amount = 101601L, pkg = "com.android.shell", time = 1L,
            detail = "same-id", canRematch = status == "antre"
        )
        val out = HistoryLogic.dedupe(
            listOf(row("cocok"), row("antre"), row("antre"), row("ambigu"))
        )
        // Terminal + pending sama-sama tampil; salinan antre kedua didedupe;
        // terminal kedua dengan identitas sama didedupe.
        assertEquals(listOf("cocok", "antre"), out.map { it.status })
    }

    @Test
    fun heartbeatCommitFailureDoesNotLookDurable() {
        val v1 = store.requestRetryHeartbeat()
        assertNotNull(v1)
        // Commit ack gagal: memori sp berubah, last-good tidak boleh.
        prefs.failKeys = setOf("retry_heartbeat_ack_version")
        assertFalse(store.ackRetryHeartbeat(v1!!))
        assertTrue(store.retryHeartbeatPending())
        assertTrue(Store.heartbeatDurableFailure)
        // Request baru juga gagal durable dan tidak menaikkan versi.
        prefs.failKeys = setOf("retry_heartbeat_ack_version", "retry_heartbeat_request_version")
        assertNull(store.requestRetryHeartbeat())
        assertEquals(v1, store.retryHeartbeatRequestVersion())
        // Storage pulih: ack versi lama berhasil, tapi niat request yang
        // gagal tetap menahan (audit 17) sampai recovery memutarnya.
        prefs.failKeys = emptySet()
        assertTrue(store.ackRetryHeartbeat(v1))
        assertTrue(Store.heartbeatRequestIntent)
        assertTrue(Store.heartbeatDurableFailure)
        assertTrue(store.recoverHeartbeatDurable())
        assertFalse(Store.heartbeatRequestIntent)
        assertFalse(Store.heartbeatDurableFailure)
        assertTrue(store.retryHeartbeatPending())
    }

    @Test
    fun quarantinedItemDoesNotBlockOrReschedule() {
        val quarantined = JSONObject().put("quarantined", true)
        val eligible = JSONObject().put("quarantined", false)
        assertEquals(0, RetryJobLogic.eligibleQueueSize(listOf(quarantined)))
        assertEquals(1, RetryJobLogic.eligibleQueueSize(listOf(quarantined, eligible)))
        assertFalse(
            RetryJobLogic.shouldReschedule(
                RetryJobLogic.eligibleQueueSize(listOf(quarantined)), 0, false, 0, false
            )
        )
    }

    @Test
    fun volatileOnlyMarkerDoesNotRescheduleForever() {
        assertFalse(RetryJobLogic.shouldReschedule(0, 0, false, 0, false))
        assertTrue(RetryJobLogic.shouldReschedule(1, 0, false, 0, false))
        assertTrue(RetryJobLogic.shouldReschedule(0, 0, true, 0, false))
        assertTrue(RetryJobLogic.shouldReschedule(0, 0, false, 0, true))
    }

    @Test
    fun historyDedupeKeepsEmptyIdentities() {
        fun row(id: String) = HistoryActivity.Row(
            identity = id, status = "antre", label = "Antre",
            amount = 101601L, pkg = "com.android.shell", time = 1L,
            detail = id, canRematch = true
        )
        val out = HistoryLogic.dedupe(listOf(row(""), row(""), row("qkey-1"), row("qkey-1")))
        assertEquals(3, out.size)
    }

    @Test
    fun failedAckThenSuccessfulRequestDoesNotPersistUnackedAck() {
        val v1 = store.requestRetryHeartbeat()!!
        prefs.failKeys = setOf("retry_heartbeat_ack_version")
        assertFalse(store.ackRetryHeartbeat(v1))
        prefs.failKeys = emptySet()
        val v2 = store.requestRetryHeartbeat()!!
        assertTrue(v2 > v1)
        // Snapshot atomik: ack yang belum ter-ack tidak ikut terppersist.
        prefs.simulateRestart()
        Store.resetForTests()
        val restarted = Store(prefs)
        assertEquals(v2, restarted.retryHeartbeatRequestVersion())
        assertEquals(0L, restarted.retryHeartbeatAckVersion())
        assertTrue(restarted.retryHeartbeatPending())
    }

    @Test
    fun failedRequestIntentRecoveredByCheckedRecovery() {
        prefs.failKeys = setOf("retry_heartbeat_request_version")
        assertNull(store.requestRetryHeartbeat())
        assertTrue(Store.heartbeatRequestIntent)
        prefs.failKeys = emptySet()
        assertTrue(store.recoverHeartbeatDurable())
        assertFalse(Store.heartbeatRequestIntent)
        assertFalse(Store.heartbeatDurableFailure)
        assertTrue(store.retryHeartbeatPending())
    }

    @Test
    fun historyDedupeKeepsDistinctPendingRoutes() {
        fun row(route: String) = HistoryActivity.Row(
            identity = "same-id", status = "antre", label = "Antre",
            amount = 101601L, pkg = "com.android.shell", time = 1L,
            detail = "same-id", canRematch = true, route = route
        )
        val out = HistoryLogic.dedupe(listOf(row("rute-a"), row("rute-b"), row("rute-a")))
        assertEquals(listOf("rute-a", "rute-b"), out.map { it.route })
    }

    @Test
    fun failedRequestThenSuccessfulAckKeepsIntentUntilRecovery() {
        val v1 = store.requestRetryHeartbeat()!!
        prefs.failKeys = setOf("retry_heartbeat_request_version")
        assertNull(store.requestRetryHeartbeat())
        assertTrue(Store.heartbeatRequestIntent)
        prefs.failKeys = emptySet()
        assertTrue(store.ackRetryHeartbeat(v1))
        // Audit 17: ack sukses tidak menghapus niat request yang belum
        // terpersist; job tidak boleh selesai sukses sebelum recovery.
        assertTrue(Store.heartbeatRequestIntent)
        assertTrue(Store.heartbeatDurableFailure)
        assertTrue(store.recoverHeartbeatDurable())
        assertFalse(Store.heartbeatRequestIntent)
        assertFalse(Store.heartbeatDurableFailure)
        assertTrue(store.retryHeartbeatPending())
    }

    // --- Audit29/D13: immutable evidence hold vs karantina transien ---

    @Test
    fun evidenceHoldNotReplayedWhenRouteMatchesRestartOrTerminal() {
        assertTrue(sender.enqueueChain(paymentPayload("hold-1", 101618L), listOf(testRoute)))
        val qkey = store.authoritativeQueue().first().optString("qkey")
        assertTrue("mark hold durable tercek", sender.markEvidenceHold(qkey))
        val before = store.authoritativeQueue().first()
        val payloadBefore = before.optJSONObject("payload").toString()
        val snapshotBefore = before.optJSONArray("route_snapshot").toString()
        // Rute live COCOK dengan snapshot; URL http akan menaikkan
        // attempts bila item benar-benar diproses/dikirim.
        sender.flushSync()
        var item = store.authoritativeQueue().first()
        assertEquals(1, store.authoritativeQueue().size)
        assertTrue(item.optBoolean("evidence_hold", false))
        assertEquals("tidak ada percobaan kirim", 0, item.optInt("attempts", 0))
        assertEquals(payloadBefore, item.optJSONObject("payload").toString())
        assertEquals(snapshotBefore, item.optJSONArray("route_snapshot").toString())
        // Restart: hold bertahan, tetap tidak di-replay.
        simulateRestart()
        sender.flushSync()
        item = store.authoritativeQueue().first()
        assertTrue(item.optBoolean("evidence_hold", false))
        assertEquals(0, item.optInt("attempts", 0))
        // Catatan terminal tidak menghapus item bukti.
        assertTrue(store.recordTerminalOutcome(terminalEntry("hold-1", "matched", 6000L)))
        sender.flushSync()
        assertEquals("item bukti tidak dihapus terminal", 1, store.authoritativeQueue().size)
        assertEquals(0, store.authoritativeQueue().first().optInt("attempts", 0))
    }

    @Test
    fun legacyQuarantinePromotedToEvidenceHoldWithoutReplay() {
        assertTrue(sender.enqueueChain(paymentPayload("hold-legacy", 101619L), listOf(testRoute)))
        val q = store.authoritativeQueue()
        q.first().put("quarantined", true)
        q.first().put("attempts", 7)
        q.first().put("last_error", "rute tujuan diubah sesudah enqueue")
        assertTrue(store.saveQueue(q))
        // Rute cocok lagi: karantina legacy TIDAK auto-unquarantine.
        sender.flushSync()
        var item = store.authoritativeQueue().first()
        assertTrue("dipromosikan ke evidence hold", item.optBoolean("evidence_hold", false))
        assertEquals("attempts utuh, tanpa replay", 7, item.optInt("attempts", 0))
        assertEquals("rute tujuan diubah sesudah enqueue", item.optString("last_error"))
        simulateRestart()
        sender.flushSync()
        item = store.authoritativeQueue().first()
        assertTrue(item.optBoolean("evidence_hold", false))
        assertEquals(7, item.optInt("attempts", 0))
    }

    @Test
    fun transientQuarantineAutoClearsWhenRouteRestored() {
        assertTrue(sender.enqueueChain(paymentPayload("transient-1", 101620L), listOf(testRoute)))
        store.upsertRoute(testRoute.copy(url = "http://invalid.test/other"))
        sender.flushSync()
        var item = store.authoritativeQueue().first()
        assertTrue(item.optBoolean("quarantined", false))
        assertTrue(item.optBoolean("quarantine_transient", false))
        assertFalse(item.optBoolean("evidence_hold", false))
        assertEquals(1, item.optInt("attempts", 0))
        // Rute dipulihkan persis snapshot: transien dicabut dan item
        // diproses lagi (attempts naik karena POST http parkir).
        store.upsertRoute(testRoute)
        sender.flushSync()
        item = store.authoritativeQueue().first()
        assertFalse(item.optBoolean("quarantined", false))
        assertFalse(item.has("quarantine_transient"))
        assertEquals(2, item.optInt("attempts", 0))
    }

    @Test
    fun evidenceHeadDoesNotBlockLaterChainItem() {
        assertTrue(sender.enqueueChain(paymentPayload("hold-head", 101621L), listOf(testRoute)))
        val headKey = store.authoritativeQueue().first().optString("qkey")
        assertTrue(sender.markEvidenceHold(headKey))
        assertTrue(sender.enqueueChain(paymentPayload("behind-hold", 101622L), listOf(testRoute)))
        store.upsertRoute(testRoute.copy(url = "http://invalid.test/other"))
        sender.flushSync()
        val q = store.authoritativeQueue()
        assertEquals(2, q.size)
        assertEquals("hold-head", q[0].optJSONObject("payload")?.optString("dedupe_key"))
        assertEquals("kepala hold utuh", 0, q[0].optInt("attempts", 0))
        assertEquals("item belakang tetap diproses", 1, q[1].optInt("attempts", 0))
        assertTrue(q[1].optBoolean("quarantine_transient", false))
        // Keduanya bukan pekerjaan retryable: job tidak reschedule.
        assertEquals(0, RetryJobLogic.eligibleQueueSize(q))
        assertFalse(RetryJobLogic.shouldReschedule(0, 0, false, 0, false))
    }

    @Test
    fun evidenceHoldAloneIsNotEligibleOrRescheduled() {
        val holdOnly = JSONObject().put("evidence_hold", true).put("quarantined", false)
        assertEquals(0, RetryJobLogic.eligibleQueueSize(listOf(holdOnly)))
        assertFalse(
            RetryJobLogic.shouldReschedule(
                RetryJobLogic.eligibleQueueSize(listOf(holdOnly)), 0, false, 0, false
            )
        )
        assertTrue(RetryJobLogic.isSuccess(0, 0, false, 0, 0, false))
    }

    @Test
    fun durableQuarantineAndHoldWritesAreChecked() {
        // Mark hold gagal tulis: false, hold belum durable.
        assertTrue(sender.enqueueChain(paymentPayload("hold-write", 101623L), listOf(testRoute)))
        val qkey = store.authoritativeQueue().first().optString("qkey")
        prefs.failKeys = setOf("queue")
        assertFalse("hold gagal tulis tidak diklaim", sender.markEvidenceHold(qkey))
        assertFalse(store.authoritativeQueue().first().optBoolean("evidence_hold", false))
        prefs.failKeys = emptySet()
        assertTrue(sender.markEvidenceHold(qkey))
        assertTrue(store.authoritativeQueue().first().optBoolean("evidence_hold", false))
    }

    @Test
    fun transientQuarantineWriteFailureIsCheckedAndRetried() {
        assertTrue(sender.enqueueChain(paymentPayload("transient-write", 101624L), listOf(testRoute)))
        store.upsertRoute(testRoute.copy(url = "http://invalid.test/other"))
        prefs.failKeys = setOf("queue")
        sender.flushSync()
        assertFalse(
            "karantina belum durable tidak diklaim",
            store.authoritativeQueue().first().optBoolean("quarantined", false)
        )
        assertTrue(store.logText().contains("karantina transien gagal disimpan durable"))
        prefs.failKeys = emptySet()
        sender.flushSync()
        val item = store.authoritativeQueue().first()
        assertTrue(item.optBoolean("quarantined", false))
        assertTrue(item.optBoolean("quarantine_transient", false))
        assertTrue(item.optInt("attempts", 0) >= 1)
    }

    @Test
    fun unquarantineWriteFailureDoesNotPost() {
        assertTrue(sender.enqueueChain(paymentPayload("transient-unq", 101625L), listOf(testRoute)))
        store.upsertRoute(testRoute.copy(url = "http://invalid.test/other"))
        sender.flushSync()
        assertEquals(1, store.authoritativeQueue().first().optInt("attempts", 0))
        store.upsertRoute(testRoute)
        prefs.failKeys = setOf("queue")
        sender.flushSync()
        var item = store.authoritativeQueue().first()
        assertTrue("masih terkarantina durable", item.optBoolean("quarantined", false))
        assertEquals("tidak ada POST saat pencabutan gagal tulis", 1, item.optInt("attempts", 0))
        assertTrue(store.logText().contains("pencabutan karantina transien gagal disimpan durable"))
        prefs.failKeys = emptySet()
        sender.flushSync()
        item = store.authoritativeQueue().first()
        assertFalse(item.optBoolean("quarantined", false))
        assertEquals(2, item.optInt("attempts", 0))
    }

    // --- D34/Audit53: label, ekspor teredaksi, race hold vs retry/ACK ---

    @Test
    fun evidenceHoldLabelAndRedactedExportAllowlist() {
        val held = JSONObject().apply {
            put("kind", "chain")
            put("qkey", "dedupe-rahasia|chain")
            put("evidence_hold", true)
            put("quarantined", true)
            put("attempts", 100)
            put("next", 1)
            put("last_error", "gagal https://contoh.invalid/x?token=TOKENRAHASIA")
            put("route_snapshot", JSONArray().put(JSONObject().apply {
                put("id", "rute-1")
                put("name", "Rute Rahasia")
                put("url", "https://contoh.invalid/notify")
                put("secret_sha256", "sidiksecretrahasia")
            }))
            put("payload", JSONObject().apply {
                put("type", "payment")
                put("device", "perangkat-rahasia")
                put("pkg", "com.test.merchant")
                put("amount", 101618L)
                put("title", "Transfer dari Nama Pelanggan")
                put("text", "OTP 123456 token TOKENRAHASIA")
                put("secret", "SECRETRAHASIA")
                put("notif_time", "2026-12-10T10:00:00Z")
                put("dedupe_key", "dedupe-rahasia")
            })
        }
        assertEquals(
            "Evidence hold — tertahan permanen, rekonsiliasi manual",
            EvidenceHold.labelOf(held)
        )
        val transient = JSONObject()
            .put("quarantined", true).put("quarantine_transient", true)
        assertTrue(EvidenceHold.labelOf(transient).contains("transien"))
        assertNull("ekspor hanya untuk evidence hold",
            EvidenceHold.redactedExport(transient, 1L))
        assertNull(EvidenceHold.redactedExport(JSONObject(), 1L))

        val export = EvidenceHold.redactedExport(held, 12345L)!!
        val text = export.toString()
        for (forbidden in listOf(
            "SECRETRAHASIA", "TOKENRAHASIA", "123456", "Nama Pelanggan",
            "perangkat-rahasia", "contoh.invalid", "Rute Rahasia",
            "sidiksecretrahasia", "dedupe-rahasia", "last_error",
            "title", "text", "secret", "url"
        )) {
            assertFalse("ekspor tidak memuat $forbidden", text.contains(forbidden))
        }
        val item = export.getJSONObject("item")
        assertEquals(101618L, item.getLong("amount"))
        assertEquals("com.test.merchant", item.getString("pkg"))
        assertEquals(100, item.getInt("attempts"))
        assertEquals(Route.sha256Hex("dedupe-rahasia"),
            item.getString("dedupe_key_sha256"))
        // Integritas: sidik atas item asli; mengubah item mengubah sidik.
        val integrity = export.getJSONObject("integrity")
        assertEquals(Route.sha256Hex(held.toString()),
            integrity.getString("item_sha256"))
        val tampered = JSONObject(held.toString()).put("attempts", 101)
        assertFalse(
            integrity.getString("item_sha256") ==
                EvidenceHold.redactedExport(tampered, 12345L)!!
                    .getJSONObject("integrity").getString("item_sha256")
        )
    }

    @Test
    fun staleSnapshotWriteCannotOverwriteOrDeleteEvidenceHold() {
        assertTrue(sender.enqueueChain(paymentPayload("hold-stale", 101630L), listOf(testRoute)))
        val stale = JSONObject(store.authoritativeQueue().first().toString())
        val qkey = stale.optString("qkey")
        assertTrue(sender.markEvidenceHold(qkey))
        // Penulis basi (snapshot sebelum hold) menimpa attempts/flag.
        stale.put("attempts", 99)
        stale.remove("evidence_hold")
        assertTrue(store.saveQueue(listOf(stale)))
        var item = store.authoritativeQueue().first()
        assertTrue("hold tidak tertimpa snapshot basi",
            item.optBoolean("evidence_hold", false))
        assertEquals("attempts otoritatif utuh", 0, item.optInt("attempts", 0))
        // Penulis basi menghapus item (jalur ACK): item bukti dipulihkan.
        assertTrue(store.saveQueue(emptyList()))
        assertEquals(1, store.authoritativeQueue().size)
        item = store.authoritativeQueue().first()
        assertTrue(item.optBoolean("evidence_hold", false))
        assertEquals(qkey, item.optString("qkey"))
    }

    @Test
    fun holdMarkedDuringRetryFlushSurvivesRestartWithoutReplay() {
        assertTrue(sender.enqueueChain(paymentPayload("hold-race-retry", 101631L), listOf(testRoute)))
        val qkey = store.authoritativeQueue().first().optString("qkey")
        var posts = 0
        val racing = Sender(
            storeFactory = { Store(prefs) }, autoFlush = false,
            beforePostForTests = { sender.markEvidenceHold(qkey) },
            postForTests = { _, _ ->
                posts++
                Sender.Outcome(false, true, "gagal jaringan (tes)", code = 0)
            }
        )
        racing.flushSync()
        assertEquals("POST yang sudah jalan tidak ditarik", 1, posts)
        var item = store.authoritativeQueue().first()
        assertTrue("hold menang atas persist retry basi",
            item.optBoolean("evidence_hold", false))
        assertEquals("attempts tidak ditimpa hasil retry", 0,
            item.optInt("attempts", 0))
        // Restart + flush lagi: tidak ada replay.
        simulateRestart()
        sender.flushSync()
        item = store.authoritativeQueue().first()
        assertTrue(item.optBoolean("evidence_hold", false))
        assertEquals(0, item.optInt("attempts", 0))
        assertEquals(1, store.authoritativeQueue().size)
    }

    @Test
    fun holdMarkedDuringAckFlushIsNotDeletedOrReplayed() {
        assertTrue(sender.enqueueChain(paymentPayload("hold-race-ack", 101632L), listOf(testRoute)))
        val qkey = store.authoritativeQueue().first().optString("qkey")
        var posts = 0
        val racing = Sender(
            storeFactory = { Store(prefs) }, autoFlush = false,
            beforePostForTests = { sender.markEvidenceHold(qkey) },
            postForTests = { _, _ ->
                posts++
                Sender.Outcome(true, false, null, code = 200,
                    contractOk = true, status = "matched")
            }
        )
        racing.flushSync()
        assertEquals(1, posts)
        assertEquals("ACK tidak menghapus item bukti", 1,
            store.authoritativeQueue().size)
        val item = store.authoritativeQueue().first()
        assertTrue(item.optBoolean("evidence_hold", false))
        assertEquals(0, item.optInt("attempts", 0))
        // Flush berikutnya (sender biasa): terminal tidak menghapus,
        // tidak ada POST ulang (rute http akan menaikkan attempts).
        sender.flushSync()
        assertEquals(1, store.authoritativeQueue().size)
        assertEquals(0, store.authoritativeQueue().first().optInt("attempts", 0))
    }

    @Test
    fun nonHeldItemBehindHoldStillProgressesToDone() {
        assertTrue(sender.enqueueChain(paymentPayload("hold-front", 101633L), listOf(testRoute)))
        val headKey = store.authoritativeQueue().first().optString("qkey")
        assertTrue(sender.markEvidenceHold(headKey))
        assertTrue(sender.enqueueChain(paymentPayload("behind-done", 101634L), listOf(testRoute)))
        var posts = 0
        val fake = Sender(
            storeFactory = { Store(prefs) }, autoFlush = false,
            postForTests = { _, _ ->
                posts++
                Sender.Outcome(true, false, null, code = 200,
                    contractOk = true, status = "matched")
            }
        )
        fake.flushSync()
        assertEquals("hanya item non-held yang di-POST", 1, posts)
        val q = store.authoritativeQueue()
        assertEquals("item belakang selesai, hold tetap", 1, q.size)
        assertEquals("hold-front",
            q.first().optJSONObject("payload")?.optString("dedupe_key"))
        assertTrue(q.first().optBoolean("evidence_hold", false))
        assertEquals(0, q.first().optInt("attempts", 0))
    }

    // --- Audit 64: lifecycle single/heartbeat (held, bukan dihapus) ---

    private fun heartbeatPayload(routeId: String, bucket: Long): JSONObject =
        JSONObject().apply {
            put("type", "heartbeat")
            put("device", "test")
            put("pkg", "")
            put("dedupe_key", "hb-$routeId-$bucket")
            put("title", "")
            put("text", "")
        }

    private fun currentBucket(): Long = System.currentTimeMillis() / 900000

    @Test
    fun disabledRouteHoldsSingleUntilReenabledThenSendsExactlyOnce() {
        val payload = heartbeatPayload(testRoute.id, currentBucket())
        assertTrue(sender.enqueueToRoute(payload, testRoute.id))
        // Keadaan pending seperti ZTE audit63: attempts/last_error terisi.
        val q = store.authoritativeQueue()
        q.first().put("attempts", 2)
        q.first().put("last_error", "SocketTimeoutException: timeout")
        q.first().put("last_try", 123456789L)
        assertTrue(store.saveQueue(q))

        var posts = 0
        val fake = Sender(
            storeFactory = { Store(prefs) }, autoFlush = false,
            postForTests = { _, _ ->
                posts++
                Sender.Outcome(false, false, null, logged = true,
                    code = 200, contractOk = true, status = "logged")
            }
        )
        // Rute dinonaktifkan sementara: flush berulang menahan, bukan menghapus.
        store.upsertRoute(testRoute.copy(enabled = false))
        fake.flushSync()
        fake.flushSync()
        var item = store.authoritativeQueue().first()
        assertEquals("pending utuh selama rute nonaktif", 1,
            store.authoritativeQueue().size)
        assertEquals("attempts tidak berubah", 2, item.optInt("attempts", 0))
        assertEquals("SocketTimeoutException: timeout", item.optString("last_error"))
        assertEquals(123456789L, item.optLong("last_try", 0L))
        assertTrue(item.optBoolean("quarantined", false))
        assertTrue(item.optBoolean("quarantine_transient", false))
        assertFalse(item.optBoolean("evidence_hold", false))
        assertTrue(item.optString("hold_reason").contains("dinonaktifkan"))
        assertEquals("tidak ada POST selama ditahan", 0, posts)
        assertEquals("held bukan pekerjaan retryable", 0,
            RetryJobLogic.eligibleQueueSize(store.authoritativeQueue()))
        // Duplikat enqueue selama ditahan: tetap satu item.
        assertTrue(sender.enqueueToRoute(
            heartbeatPayload(testRoute.id, currentBucket()), testRoute.id))
        assertEquals(1, store.authoritativeQueue().size)
        assertEquals(2, store.authoritativeQueue().first().optInt("attempts", 0))

        // Rute aktif lagi: terkirim tepat sekali, lalu antrean kosong.
        store.upsertRoute(testRoute)
        fake.flushSync()
        assertEquals("terkirim tepat sekali", 1, posts)
        assertEquals(0, store.authoritativeQueue().size)
        fake.flushSync()
        assertEquals("flush ulang tidak mengirim ulang", 1, posts)
        item = JSONObject() // antrean kosong; item lama tidak hidup lagi
        assertEquals(0, item.length())
    }

    @Test
    fun missingOrIncompleteRouteHoldsSingleWithoutDeleting() {
        val payload = JSONObject().apply {
            put("type", "test")
            put("device", "test")
            put("pkg", "test")
            put("dedupe_key", "test-hold-1")
        }
        assertTrue(sender.enqueueToRoute(payload, testRoute.id))
        var posts = 0
        val fake = Sender(
            storeFactory = { Store(prefs) }, autoFlush = false,
            postForTests = { _, _ ->
                posts++
                Sender.Outcome(false, false, null, logged = true,
                    code = 200, contractOk = true, status = "logged")
            }
        )
        store.deleteRoute(testRoute.id)
        fake.flushSync()
        var item = store.authoritativeQueue().first()
        assertEquals(1, store.authoritativeQueue().size)
        assertEquals(0, item.optInt("attempts", 0))
        assertTrue(item.optString("hold_reason").contains("hilang"))
        assertEquals(0, posts)
        // Rute kembali tapi belum lengkap: tetap ditahan, alasan berubah.
        store.upsertRoute(testRoute.copy(secret = ""))
        fake.flushSync()
        item = store.authoritativeQueue().first()
        assertEquals(1, store.authoritativeQueue().size)
        assertEquals(0, item.optInt("attempts", 0))
        assertTrue(item.optString("hold_reason").contains("belum lengkap"))
        assertEquals(0, posts)
        // Lengkap lagi: terkirim tepat sekali.
        store.upsertRoute(testRoute)
        fake.flushSync()
        assertEquals(1, posts)
        assertEquals(0, store.authoritativeQueue().size)
    }

    @Test
    fun expiredHeartbeatHeldWhileDisabledThenRecordedNotSent() {
        val bucket = currentBucket() - 5
        assertTrue(sender.enqueueToRoute(
            heartbeatPayload(testRoute.id, bucket), testRoute.id))
        val q = store.authoritativeQueue()
        q.first().put("attempts", 2)
        q.first().put("last_error", "server menjawab HTTP 502")
        assertTrue(store.saveQueue(q))
        var posts = 0
        val fake = Sender(
            storeFactory = { Store(prefs) }, autoFlush = false,
            postForTests = { _, _ ->
                posts++
                Sender.Outcome(false, false, null, logged = true,
                    code = 200, contractOk = true, status = "logged")
            }
        )
        // Kedaluwarsa + rute nonaktif: ditahan utuh, belum dicatat/dilepas.
        store.upsertRoute(testRoute.copy(enabled = false))
        fake.flushSync()
        var item = store.authoritativeQueue().first()
        assertEquals(1, store.authoritativeQueue().size)
        assertEquals(2, item.optInt("attempts", 0))
        assertEquals("server menjawab HTTP 502", item.optString("last_error"))
        assertEquals(0, posts)
        assertEquals(0, store.expiredHeartbeats().size)
        // Rute aktif: tidak dikirim basi; dilepas hanya dengan catatan durable.
        store.upsertRoute(testRoute)
        fake.flushSync()
        assertEquals("heartbeat basi tidak dikirim", 0, posts)
        assertEquals(0, store.authoritativeQueue().size)
        assertEquals(1, store.expiredHeartbeats().size)
        val rec = store.expiredHeartbeats().first()
        assertEquals("hb-${testRoute.id}-$bucket", rec.optString("dedupe_key"))
        assertEquals(2, rec.optInt("attempts", 0))
        // Idempotent: enqueue ulang heartbeat basi yang sama tidak
        // menggandakan catatan dan tidak mengirim.
        assertTrue(sender.enqueueToRoute(
            heartbeatPayload(testRoute.id, bucket), testRoute.id))
        fake.flushSync()
        assertEquals(0, posts)
        assertEquals(0, store.authoritativeQueue().size)
        assertEquals("catatan tidak dobel", 1, store.expiredHeartbeats().size)
        item = JSONObject()
        assertEquals(0, item.length())
    }

    @Test
    fun expiredHeartbeatRecordFailureQuarantinesInsteadOfDeleting() {
        val bucket = currentBucket() - 3
        assertTrue(sender.enqueueToRoute(
            heartbeatPayload(testRoute.id, bucket), testRoute.id))
        var posts = 0
        val fake = Sender(
            storeFactory = { Store(prefs) }, autoFlush = false,
            postForTests = { _, _ ->
                posts++
                Sender.Outcome(false, false, null, logged = true,
                    code = 200, contractOk = true, status = "logged")
            }
        )
        prefs.failKeys = setOf("expired_heartbeats")
        fake.flushSync()
        val item = store.authoritativeQueue().first()
        assertEquals("pencatatan gagal: item tetap ada", 1,
            store.authoritativeQueue().size)
        assertTrue(item.optBoolean("quarantined", false))
        assertTrue(item.optBoolean("quarantine_transient", false))
        assertTrue(item.optString("hold_reason").contains("catatan durable gagal"))
        assertEquals(0, posts)
        assertEquals("catatan gagal tidak dipercaya durable", 0,
            store.expiredHeartbeats().size)
        prefs.failKeys = emptySet()
        fake.flushSync()
        assertEquals(0, store.authoritativeQueue().size)
        assertEquals(1, store.expiredHeartbeats().size)
        assertEquals(0, posts)
    }

    @Test
    fun heldSingleDoesNotBlockLaterEligibleSingle() {
        val routeB = testRoute.copy(id = "test-route-2", name = "TestB")
        store.upsertRoute(routeB)
        assertTrue(sender.enqueueToRoute(
            heartbeatPayload(testRoute.id, currentBucket()), testRoute.id))
        assertTrue(sender.enqueueToRoute(
            heartbeatPayload(routeB.id, currentBucket()), routeB.id))
        store.upsertRoute(testRoute.copy(enabled = false))
        var posts = 0
        val fake = Sender(
            storeFactory = { Store(prefs) }, autoFlush = false,
            postForTests = { route, _ ->
                posts++
                assertEquals(routeB.id, route.id)
                Sender.Outcome(false, false, null, logged = true,
                    code = 200, contractOk = true, status = "logged")
            }
        )
        fake.flushSync()
        assertEquals("hanya item eligible yang di-POST", 1, posts)
        val q = store.authoritativeQueue()
        assertEquals(1, q.size)
        assertEquals(testRoute.id, q.first().optString("route_id"))
        assertEquals(0, q.first().optInt("attempts", 0))
    }

    @Test
    fun singleRetryAfterHoldKeepsSameDedupeAndDeliversOnce() {
        val bucket = currentBucket()
        assertTrue(sender.enqueueToRoute(
            heartbeatPayload(testRoute.id, bucket), testRoute.id))
        store.upsertRoute(testRoute.copy(enabled = false))
        val seenDedupe = mutableListOf<String>()
        var posts = 0
        val fake = Sender(
            storeFactory = { Store(prefs) }, autoFlush = false,
            postForTests = { _, payload ->
                posts++
                seenDedupe.add(payload.optString("dedupe_key"))
                if (posts == 1) {
                    Sender.Outcome(false, true, "gagal jaringan (tes)", code = 0)
                } else {
                    Sender.Outcome(false, false, null, logged = true,
                        code = 200, contractOk = true, status = "logged")
                }
            }
        )
        fake.flushSync()
        assertEquals(0, posts)
        store.upsertRoute(testRoute)
        fake.flushSync() // POST pertama gagal jaringan: antre lagi
        assertEquals(1, posts)
        assertEquals(1, store.authoritativeQueue().size)
        assertEquals(1, store.authoritativeQueue().first().optInt("attempts", 0))
        // Duplikat enqueue di antara retry tidak membuat item kedua.
        assertTrue(sender.enqueueToRoute(
            heartbeatPayload(testRoute.id, bucket), testRoute.id))
        assertEquals(1, store.authoritativeQueue().size)
        fake.flushSync() // retry berhasil: selesai, tidak ada kirim ketiga
        assertEquals(2, posts)
        assertEquals(0, store.authoritativeQueue().size)
        fake.flushSync()
        assertEquals(2, posts)
        // Kedua percobaan membawa dedupe_key yang sama (idempoten di server).
        assertEquals(listOf("hb-${testRoute.id}-$bucket",
            "hb-${testRoute.id}-$bucket"), seenDedupe)
    }

    @Test
    fun evidenceHoldSingleNotTouchedByDisabledOrExpiredRoute() {
        val bucket = currentBucket() - 5
        assertTrue(sender.enqueueToRoute(
            heartbeatPayload(testRoute.id, bucket), testRoute.id))
        val qkey = store.authoritativeQueue().first().optString("qkey")
        assertTrue(sender.markEvidenceHold(qkey))
        store.upsertRoute(testRoute.copy(enabled = false))
        var posts = 0
        val fake = Sender(
            storeFactory = { Store(prefs) }, autoFlush = false,
            postForTests = { _, _ ->
                posts++
                Sender.Outcome(false, false, null, logged = true,
                    code = 200, contractOk = true, status = "logged")
            }
        )
        fake.flushSync()
        store.upsertRoute(testRoute)
        fake.flushSync()
        val item = store.authoritativeQueue().first()
        assertEquals("evidence hold tidak dihapus", 1,
            store.authoritativeQueue().size)
        assertTrue(item.optBoolean("evidence_hold", false))
        assertEquals(0, item.optInt("attempts", 0))
        assertFalse(item.has("hold_reason"))
        assertEquals(0, posts)
        assertEquals("hold tidak dicatat sebagai kedaluwarsa", 0,
            store.expiredHeartbeats().size)
    }
}
