package com.netter.paylist

import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

/**
 * Tes unit deterministik Store/Sender (audit 08, MVP-01/MVP-02).
 *
 * Tanpa Robolectric: Store menerima SharedPreferences langsung, dan Sender
 * menerima pabrik Store — jadi tes memakai FakeSharedPreferences yang
 * commit()-nya bisa dibuat gagal per kunci. Sender dibuat dengan
 * autoFlush=false dan flush dikendalikan via flushSync() (sinkron).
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
}
