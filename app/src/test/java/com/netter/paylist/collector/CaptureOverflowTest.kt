package com.netter.paylist.collector

import com.netter.paylist.FakeCaptureLogDao
import com.netter.paylist.FakeCaptureStagingDao
import com.netter.paylist.FakeClassificationDao
import com.netter.paylist.FakeDeliveryDao
import com.netter.paylist.FakeEventDao
import com.netter.paylist.FakeStore
import com.netter.paylist.FakeTransactionRunner
import com.netter.paylist.Route
import com.netter.paylist.data.EventRepository
import com.netter.paylist.data.dao.CaptureLogDao
import com.netter.paylist.data.entity.CaptureLogEntity
import com.netter.paylist.data.entity.CaptureOutcome
import com.netter.paylist.migration.CutoverMode
import com.netter.paylist.migration.LegacyEnqueue
import com.netter.paylist.migration.LegacyQkey
import kotlinx.coroutines.runBlocking
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.atomic.AtomicInteger
import java.util.concurrent.atomic.AtomicLong
import java.util.concurrent.atomic.AtomicReference
import kotlin.concurrent.withLock

/**
 * Stage D audit P1 (PR #5 review 6049617822): capture loss before
 * persistence — the bounded executor's overflow behaviour.
 *
 * The acceptance boundary under test (see [CaptureCoordinator]):
 * RECEIVED = `capture()` returned QUEUED (in the queue, not
 * durable); ACCEPTED = the staging write completed (the capture
 * survives process death); ENQUEUED = it reached exactly one
 * target store.
 *
 * These tests drive the REAL entrypoint — [CaptureCoordinator.capture]
 * — against a coordinator with a small executor queue (capacity 3;
 * production stays 500) and a wired fake capture-log DAO, so every
 * overflow drop must leave a durable OVERFLOW_DROPPED row.
 *
 * What is NOT claimed here: a true SIGKILL mid-flight cannot be
 * asserted inside this JVM suite — the test process itself would
 * die. The deterministic equivalent here is coordinator
 * replacement over the same durable store (`restartBoundary_...`
 * below) plus the `close()` drain evidence. The ACTUAL
 * process-kill evidence lives in the instrumented two-phase
 * harness (`ProcessDeathHarnessTest` in androidTest +
 * `scripts/process-death-harness.sh`): a file-backed Room
 * database, a real `kill -9` of the app process between the
 * setup and recovery phases, and exactly-once assertions after
 * the restart.
 */
class CaptureOverflowTest {

    companion object {
        const val PKG = "com.gojek.gopaymerchant"
        const val ROUTE_ID = "route-v2new"
        const val POST_TIME = 1_760_000_000_000L
        /** Small queue so saturation is deterministic (production: 500). */
        const val CAPACITY = 3

        /**
         * The fixed observation key for this suite (audit
         * 7237720579, A05/A06): coordinators built by
         * newCoordinator derive KEYED observation identities
         * with it, so the identity assertions compute their
         * expectations through the keyed companion derivation.
         */
        val TEST_OBSERVATION_KEY: ByteArray =
            ByteArray(32) { (it * 7 + 3).toByte() }
    }

    private lateinit var store: FakeStore
    private lateinit var eventDao: FakeEventDao
    private lateinit var deliveryDao: FakeDeliveryDao
    private lateinit var stagingDao: FakeCaptureStagingDao
    private lateinit var captureLogDao: FlakyCaptureLogDao

    /**
     * Capture-log DAO wrapper for the lifecycle tests: can fail
     * the next N inserts, commit-then-fail the next N inserts
     * (an uncertain commit — the row landed but the call threw),
     * and delay inserts (a slow durable write).
     */
    private class FlakyCaptureLogDao(
        private val delegate: CaptureLogDao,
    ) : CaptureLogDao by delegate {
        val failNextInserts = AtomicInteger(0)
        val commitThenFailNext = AtomicInteger(0)
        val insertDelayMs = AtomicLong(0)

        /** When set, inserts throw an [Error] (not an [Exception]) N times. */
        val errorNextInserts = AtomicInteger(0)

        /** When non-null, inserts block until the latch opens (a stuck writer). */
        @Volatile
        var insertBlockLatch: CountDownLatch? = null
        val insertEntered = AtomicInteger(0)

        override suspend fun insert(row: CaptureLogEntity): Long {
            val latch = insertBlockLatch
            if (latch != null) {
                insertEntered.incrementAndGet()
                // A stuck durable write: waits for the latch,
                // swallowing interrupts (close() must exhaust
                // its bounded joins against this writer).
                val deadline = System.currentTimeMillis() + 30_000L
                while (latch.count > 0 &&
                    System.currentTimeMillis() < deadline
                ) {
                    try {
                        latch.await(50, TimeUnit.MILLISECONDS)
                    } catch (_: InterruptedException) {
                        // Swallowed on purpose (stuck writer).
                    }
                }
            }
            if (errorNextInserts.getAndDecrement() > 0) {
                throw AssertionError("store error (test)")
            }
            if (failNextInserts.getAndDecrement() > 0) {
                throw IllegalStateException("db down (test)")
            }
            val delay = insertDelayMs.get()
            if (delay > 0) Thread.sleep(delay)
            val result = delegate.insert(row)
            if (commitThenFailNext.getAndDecrement() > 0) {
                throw IllegalStateException("commit uncertain (test)")
            }
            return result
        }
    }

    /**
     * In-memory [CaptureHealthStore] (item 5; extended for the
     * PR #5 audit of 28 Nov): one JSON document in a var, a
     * controllable process identity + live-process set (fence
     * staleness is decided against it), failure switches for
     * reads/writes, a write delay (a slow durable store), and a
     * one-shot gate that parks a fence PUBLISH write mid-flight
     * (the deterministic exit-between-sample-and-publish race).
     * The lock is per-STORE, so two coordinators over this fake
     * serialise against each other — the process-scoped
     * serialisation the production file lock provides.
     */
    private class FakeCaptureHealthStore : CaptureHealthStore {
        @Volatile
        var doc: String? = null

        /** The lifecycle record (audit A03: separate from the health document). */
        @Volatile
        var lifecycle: String? = null

        /** The offer journal (audit A06). */
        @Volatile
        var journal: String? = null

        /** When set, lifecycle writes block until the latch opens (a stuck health writer for A06). */
        @Volatile
        var healthWriteBlockLatch: CountDownLatch? = null
        val healthWriteEntered = AtomicInteger(0)

        /** The identity this fake reports for "this process". */
        @Volatile
        var selfIdentity = CaptureProcessIdentity(4242, 111L)

        /** Identities [processLiveness] reports as alive (starts with [selfIdentity]). */
        val liveIdentities: MutableSet<CaptureProcessIdentity> =
            java.util.Collections.synchronizedSet(mutableSetOf(selfIdentity))

        /**
         * Tri-state liveness overrides (audit 7237720579, A03
         * residual): an identity mapped here reports exactly
         * this liveness — UNKNOWN stands in for an injected
         * permission / I/O / visibility failure on /proc.
         */
        val livenessOverrides: MutableMap<CaptureProcessIdentity, ProcessLiveness> =
            java.util.Collections.synchronizedMap(mutableMapOf())

        @Volatile
        var failReads: Boolean = false

        @Volatile
        var failWrites: Boolean = false

        /** Only the health DOCUMENT's writes fail (journal + lifecycle keep working). */
        @Volatile
        var failDocWrites: Boolean = false

        /** Only LIFECYCLE writes fail (the fence publish channel). */
        @Volatile
        var failLifecycleWrites: Boolean = false

        /** Only JOURNAL writes fail. */
        @Volatile
        var failJournalWrites: Boolean = false

        /** Artificial latency on journal writes only (a slow journal store). */
        @Volatile
        var journalWriteDelayMs: Long = 0

        /** Artificial durable-write latency (a slow store). */
        @Volatile
        var writeDelayMs: Long = 0

        /**
         * One-shot gate on the next LIFECYCLE write carrying an
         * ACTIVE fence: [fenceWriteEntered] counts down when the
         * write is parked, the write completes only after
         * [fenceWriteRelease] opens. Lets a test exit a
         * predecessor thread BETWEEN the old code's isAlive
         * sample and its fence publish.
         */
        @Volatile
        var fenceWriteGateArmed: Boolean = false
        val fenceWriteEntered = CountDownLatch(1)
        val fenceWriteRelease = CountDownLatch(1)

        private val storeLock = java.util.concurrent.locks.ReentrantLock()

        override fun readCaptureHealth(): String? {
            if (failReads) throw IllegalStateException("health read down (test)")
            return doc
        }

        override fun writeCaptureHealth(json: String) {
            if (failWrites || failDocWrites) {
                throw IllegalStateException("health write down (test)")
            }
            val latch = healthWriteBlockLatch
            if (latch != null) {
                healthWriteEntered.incrementAndGet()
                val deadline = System.currentTimeMillis() + 30_000L
                while (latch.count > 0 &&
                    System.currentTimeMillis() < deadline
                ) {
                    try {
                        latch.await(50, TimeUnit.MILLISECONDS)
                    } catch (_: InterruptedException) {
                        // Swallowed on purpose (stuck store).
                    }
                }
            }
            val delay = writeDelayMs
            if (delay > 0) Thread.sleep(delay)
            doc = json
        }

        override fun readCaptureLifecycle(): String? {
            if (failReads) throw IllegalStateException("lifecycle read down (test)")
            return lifecycle
        }

        override fun writeCaptureLifecycle(json: String) {
            if (failWrites || failLifecycleWrites) {
                throw IllegalStateException("lifecycle write down (test)")
            }
            if (fenceWriteGateArmed &&
                runCatching {
                    JSONObject(json).optBoolean("active")
                }.getOrDefault(false)
            ) {
                fenceWriteGateArmed = false
                fenceWriteEntered.countDown()
                fenceWriteRelease.await(15, TimeUnit.SECONDS)
            }
            lifecycle = json
        }

        override fun readCaptureHealthJournal(): String? {
            if (failReads) throw IllegalStateException("journal read down (test)")
            return journal
        }

        override fun writeCaptureHealthJournal(json: String) {
            if (failWrites || failJournalWrites) {
                throw IllegalStateException("journal write down (test)")
            }
            val delay = journalWriteDelayMs
            if (delay > 0) Thread.sleep(delay)
            journal = json
        }

        override fun processIdentity(): CaptureProcessIdentity = selfIdentity

        override fun processLiveness(identity: CaptureProcessIdentity): ProcessLiveness =
            livenessOverrides[identity]
                ?: if (liveIdentities.contains(identity)) {
                    ProcessLiveness.ALIVE
                } else {
                    ProcessLiveness.DEAD
                }

        override fun <T> withCaptureHealthLock(block: () -> T): T =
            storeLock.withLock(block)

        fun incidents(): List<org.json.JSONObject> {
            val raw = doc ?: return emptyList()
            val arr = JSONObject(raw).optJSONArray("incidents") ?: return emptyList()
            return (0 until arr.length()).map { arr.getJSONObject(it) }
        }

        fun incident(category: String): org.json.JSONObject? =
            incidents().firstOrNull { it.optString("category") == category }

        fun incident(category: String, identity: String): org.json.JSONObject? =
            incidents().firstOrNull {
                it.optString("category") == category &&
                    it.optString("identity") == identity
            }

        /**
         * The AUTHORITATIVE fence state, mirroring the
         * production evaluation: active when the lifecycle
         * record carries an active fence, OR the health
         * document carries an active fence from an owner the
         * lifecycle record has NOT adopted-and-retired (the
         * legacy / fallback location, audit 7237720579). A
         * document fence from the SAME owner as an inactive
         * lifecycle record is a retired leftover.
         */
        fun fenceActive(): Boolean {
            val lc = lifecycle
            var lcOwner: String? = null
            if (lc != null) {
                val parsed = runCatching { JSONObject(lc) }.getOrNull()
                if (parsed != null) {
                    if (parsed.optBoolean("active")) return true
                    lcOwner = parsed.optString("owner")
                }
            }
            val raw = doc ?: return false
            val docFence = JSONObject(raw).optJSONObject("fence")
                ?: return false
            if (!docFence.optBoolean("active")) return false
            return lcOwner == null || docFence.optString("owner") != lcOwner
        }

        /** Writes a document directly (a predecessor's hand-written state). */
        fun seedDoc(json: String) {
            doc = json
        }

        /** Writes a lifecycle record directly (a predecessor's hand-written state). */
        fun seedLifecycle(json: String) {
            lifecycle = json
        }

        /** A lifecycle fence document as a predecessor would have published it. */
        fun lifecycleFence(
            ownerInstance: String,
            ownerIdentity: CaptureProcessIdentity,
            workerAlive: Boolean = true,
            writerAlive: Boolean = true,
        ): String = JSONObject().apply {
            put("version", 1)
            put("active", true)
            put("owner", ownerInstance)
            put("owner_pid", ownerIdentity.pid)
            put("owner_start", ownerIdentity.startTicks)
            put("owner_known", ownerIdentity.pid > 0)
            put("since_ms", POST_TIME)
            put("worker_alive", workerAlive)
            put("writer_alive", writerAlive)
            put("reason", "close pendahulu melewati batas tunggu")
        }.toString()
    }

    /** A logger whose logLocal throws while [throwing] (a failing Store sink). */
    private class ThrowingLogger(
        private val lines: MutableList<String>,
    ) : CaptureLogSink {
        @Volatile
        var throwing: Boolean = false

        override fun logEvent(pkg: String, text: String) {
            lines.add("$pkg: $text")
        }

        override fun logLocal(text: String) {
            if (throwing) throw IllegalStateException("log store down (test)")
            lines.add(text)
        }
    }

    /** While true, the mode read ignores interrupts and keeps waiting for its latch. */
    private val stubbornModeRead = AtomicBoolean(false)

    /** While true, the legacy enqueue reports failure (captures park). */
    private val enqueueShouldFail = AtomicBoolean(false)
    private lateinit var repository: EventRepository
    private lateinit var legacyQueue: MutableList<JSONObject>
    private lateinit var logLines: MutableList<String>
    private var mode: CutoverMode = CutoverMode.LEGACY_ONLY
    private lateinit var coordinator: CaptureCoordinator

    /** When non-null, the executor thread blocks here (mode read) until released. */
    private var modeReaderLatch: CountDownLatch? = null

    /**
     * When true, the mode read waits on [modeReaderLatch] with
     * NO timeout — an explicit barrier only the test releases
     * (countDown) or an interrupt breaks (close / simulated
     * death). The latency measurements set this: their blocked
     * worker must never free a queue slot on a harness timeout
     * (audit 6101863656; see the latency section below).
     */
    private val modeReadBarrier = AtomicBoolean(false)

    private val routes = listOf(
        Route(
            id = ROUTE_ID,
            name = "v2New (Netter)",
            packages = listOf(PKG),
            url = "https://bill.netterhome.net/bayarQR/notify.php",
            keywords = Route.DEFAULT_KEYWORDS,
            enabled = true,
        )
    )

    @Before
    fun setUp() {
        store = FakeStore()
        eventDao = FakeEventDao(store)
        deliveryDao = FakeDeliveryDao(store)
        stagingDao = FakeCaptureStagingDao(store)
        captureLogDao = FlakyCaptureLogDao(FakeCaptureLogDao(store))
        repository = EventRepository(
            eventDao, deliveryDao, stagingDao,
            FakeClassificationDao(store), FakeTransactionRunner(store),
        )
        legacyQueue = mutableListOf()
        logLines = mutableListOf()
        coordinator = newCoordinator()
    }

    @After
    fun tearDown() {
        modeReadBarrier.set(false)
        runCatching { coordinator.close() }
    }

    private fun newCoordinator(
        closeTimeoutMs: Long = CaptureCoordinator.CLOSE_ACTIVE_TIMEOUT_MS,
        healthStore: CaptureHealthStore? = null,
        loggerOverride: CaptureLogSink? = null,
        routesLatch: CountDownLatch? = null,
        observationKey: ByteArray? = TEST_OBSERVATION_KEY,
    ): CaptureCoordinator = CaptureCoordinator(
        repository = repository,
        modeReader = {
            val latch = modeReaderLatch
            if (latch != null) {
                if (stubbornModeRead.get()) {
                    // A capture task that does NOT honour the
                    // close() interrupt: it keeps waiting for its
                    // latch (bounded) so close() must exhaust its
                    // bounded join and account the task unresolved.
                    val deadline = System.currentTimeMillis() + 30_000L
                    while (latch.count > 0 &&
                        System.currentTimeMillis() < deadline
                    ) {
                        try {
                            latch.await(50, TimeUnit.MILLISECONDS)
                        } catch (_: InterruptedException) {
                            // Swallowed on purpose (stubborn task).
                        }
                    }
                } else if (modeReadBarrier.get()) {
                    // Explicit barrier (audit 6101863656): NO
                    // timeout — the worker stays held until the
                    // test counts the latch down, or an interrupt
                    // (close / simulated death) breaks the wait,
                    // with the same completion semantics as the
                    // timed path below.
                    try {
                        latch.await()
                    } catch (_: InterruptedException) {
                        Thread.currentThread().interrupt()
                    }
                } else {
                    try {
                        latch.await(10, TimeUnit.SECONDS)
                    } catch (_: InterruptedException) {
                        // Simulated death interrupts the executor thread;
                        // the in-flight capture completes normally
                        // instead of failing noisily (its staging row
                        // is already durable either way).
                        Thread.currentThread().interrupt()
                    }
                }
            }
            mode
        },
        legacyEnqueue = LegacyEnqueue { payload, kind, routeIds ->
            if (enqueueShouldFail.get()) {
                false
            } else {
                val qkey = LegacyQkey.build(
                    payload.optString("dedupe_key"), kind, routeIds,
                )
                if (legacyQueue.none { it.optString("qkey") == qkey }) {
                    legacyQueue.add(JSONObject().apply {
                        put("kind", kind)
                        put("route_ids", org.json.JSONArray(routeIds))
                        put("next", 0)
                        put("payload", payload)
                        put("qkey", qkey)
                    })
                }
                true
            }
        },
        routesProvider = {
            if (routesLatch != null) {
                // Pre-stage block (item 3 test): the worker is
                // held BEFORE any staging, interruptibly — the
                // close() interrupt surfaces here as an
                // InterruptedException out of processSnapshot.
                routesLatch.await(15, TimeUnit.SECONDS)
            }
            routes
        },
        deviceIdProvider = { "g57" },
        logger = loggerOverride ?: object : CaptureLogSink {
            override fun logEvent(pkg: String, text: String) {
                logLines.add("$pkg: $text")
            }
            override fun logLocal(text: String) {
                logLines.add(text)
            }
        },
        clock = { POST_TIME + 5_000L },
        captureLogDao = captureLogDao,
        executorCapacity = CAPACITY,
        closeActiveTimeoutMs = closeTimeoutMs,
        healthStore = healthStore,
        observationKeyProvider = { observationKey },
    )

    private fun snapshot(
        title: String = "Pembayaran berhasil",
        text: String = "Pembayaran Rp100.800 berhasil",
        bigText: String = "",
        pkg: String = PKG,
        postTime: Long = POST_TIME,
        flags: Int = 0,
    ) = NotificationSnapshot(
        key = "key-$postTime",
        packageName = pkg,
        postTimeMs = postTime,
        flags = flags,
        title = title,
        text = text,
        bigText = bigText,
        capturedAtMs = postTime + 1_000L,
    )

    private fun overflowRows(): List<CaptureLogEntity> =
        store.captureLog.values.filter { it.outcome == CaptureOutcome.OVERFLOW_DROPPED }

    /**
     * Polls until [check] holds, or fails after the timeout.
     * Every condition in this class is a deterministic STATE
     * (a counter, a row, an incident status): the bound exists
     * to fail a genuinely stuck pipeline, not to race the
     * scheduler, so it is sized for loaded CI runners (30 s),
     * not for an idle machine (review 6111224930, A03).
     */
    private suspend fun awaitCondition(
        message: String,
        timeoutMs: Long = 30_000L,
        check: suspend () -> Boolean,
    ) {
        val deadline = System.currentTimeMillis() + timeoutMs
        while (System.currentTimeMillis() < deadline) {
            if (runCatching { check() }.getOrDefault(false)) return
            Thread.sleep(50)
        }
        throw AssertionError("timeout menunggu: $message")
    }

    /**
     * Blocks the executor thread deterministically: submit a capture
     * that stages (ACCEPTED) and then waits on the latch in the mode
     * read. Returns the latch; the caller releases it when the queue
     * is arranged. The blocker is released by the caller in a
     * `finally` (via [CountDownLatch.countDown]) so a failed
     * assertion never hangs the test run.
     */
    private suspend fun blockExecutorWith(
        postTime: Long,
    ): CountDownLatch {
        val latch = CountDownLatch(1)
        modeReaderLatch = latch
        assertEquals(
            CaptureCoordinator.CaptureReceipt.QUEUED,
            coordinator.capture(snapshot(postTime = postTime)),
        )
        awaitCondition("blocker staged (executor thread held)") {
            eventDao.count() == 1
        }
        return latch
    }

    // --- Saturation: notifications only ---

    @Test
    fun saturation_oldestQueuedEvicted_durableOverflowRow_noSilentLoss() = runBlocking {
        val latch = blockExecutorWith(POST_TIME)
        try {
            // Queue (capacity 3) fills with V1..V3; the executor
            // thread is held by the blocker.
            for (i in 1..3) {
                assertEquals(
                    CaptureCoordinator.CaptureReceipt.QUEUED,
                    coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L)),
                )
            }
            // One more: the queue is full, so the oldest queued
            // snapshot (V1) is evicted to admit V4.
            assertEquals(
                CaptureCoordinator.CaptureReceipt.QUEUED,
                coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L)),
            )

            // The eviction DECISION is synchronous in capture()
            // (the counter already moved), but the durable row is
            // written by the overflow-writer thread — never by a
            // blocking insert on this (listener) thread. The
            // writer is independent of the blocked capture worker,
            // so the row lands while the latch is still closed.
            assertEquals(1, coordinator.counters().droppedOverflow)
            awaitCondition("durable overflow row written by the writer thread") {
                overflowRows().size == 1
            }
            val rows = overflowRows()
            assertEquals("one durable overflow row for the evicted snapshot", 1, rows.size)
            val row = rows.single()
            assertEquals(PKG, row.sourcePackage)
            assertEquals(POST_TIME + 1_000L, row.postTimeMs)
            assertNull(
                "consent policy: overflow rows store NO title text " +
                    "(the drop precedes route/consent evaluation)",
                row.titleSnippet,
            )
            assertNull("no amount parsed before the drop", row.amountMinor)
            assertNull("overflow rows are never linked to an event", row.eventId)
            assertNull("no hash of un-gated raw text", row.contentSha256)
        } finally {
            latch.countDown()
        }
        // The queue is still full ([V2, V3, V4]) right after the
        // release: a sweepNow() here would have to evict a
        // notification to get in (correct per policy, wrong for
        // this test). Wait for the executor to drain first, then
        // sweepNow() as a final sync.
        awaitCondition("admitted captures enqueued") { legacyQueue.size == 4 }
        coordinator.sweepNow()

        // Every submitted snapshot is accounted for: 5 submitted =
        // 4 events (blocker + V2..V4) + 1 durable overflow row (V1).
        assertEquals(4, eventDao.count())
        assertEquals(4, legacyQueue.size)
        assertEquals(0, stagingDao.count())
        val dedupeV1 = CaptureCoordinator.legacyDedupeKey(
            PKG, POST_TIME + 1_000L, 100800L,
            snapshot(postTime = POST_TIME + 1_000L).combined,
        )
        assertNull("evicted snapshot never became an event", eventDao.getByDedupeKey(dedupeV1))
        assertEquals("accepted (staged) count", 4, coordinator.counters().staged)
        assertEquals("received count", 5, coordinator.counters().received)
    }

    // --- Saturation: sweep/control tasks are never silently dropped ---

    @Test
    fun queueFull_sweepTaskAdmittedByEviction_neverSilentlyDropped() = runBlocking {
        val latch = blockExecutorWith(POST_TIME)
        try {
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            // A sweep submitted against the full queue must NOT be
            // silently dropped: it evicts the oldest notification
            // (V1) and runs once the executor drains. sweepNow()
            // blocks, so submit it from a helper thread.
            var sweepError: Throwable? = null
            val sweepThread = Thread {
                try {
                    coordinator.sweepNow()
                } catch (t: Throwable) {
                    sweepError = t
                }
            }
            sweepThread.start()
            // The eviction decision happens synchronously inside
            // the helper thread's sweepNow(); the overflow-writer
            // thread persists the durable record.
            awaitCondition("sweep evicted V1 with an overflow row") {
                overflowRows().size == 1
            }
            assertEquals(POST_TIME + 1_000L, overflowRows().single().postTimeMs)
            assertEquals(0, coordinator.counters().controlInline)
            latch.countDown()
            sweepThread.join(10_000)
            assertFalse("sweepNow() must return (no hang)", sweepThread.isAlive)
            assertNull("sweepNow() must not throw", sweepError)
        } finally {
            latch.countDown()
        }
        coordinator.sweepNow()

        // Blocker + V2 + V3 became events; V1 has only its overflow row.
        assertEquals(3, eventDao.count())
        assertEquals(3, legacyQueue.size)
        assertEquals(0, stagingDao.count())
        assertEquals(1, overflowRows().size)
    }

    // --- Restart boundary: ACCEPTED survives, RECEIVED-only does not ---

    @Test
    fun restartBoundary_acceptedSurvives_receivedOnlyLeavesOverflowEvidence() = runBlocking {
        val latch = blockExecutorWith(POST_TIME)
        // V1, V2 are RECEIVED-only: queued, never staged (the
        // executor thread is held by the blocker).
        coordinator.capture(snapshot(postTime = POST_TIME + 1_000L))
        coordinator.capture(snapshot(postTime = POST_TIME + 2_000L))
        // Simulated death: close() interrupts the executor thread
        // and drains the queued snapshots into durable overflow
        // records (graceful-shutdown evidence — a SIGKILL would give
        // no chance to run this; see the class KDoc).
        coordinator.close()
        latch.countDown()

        // The drained snapshots have durable evidence but no event;
        // their live recovery is rescan-only while still posted.
        val rows = overflowRows()
        assertEquals(2, rows.size)
        assertEquals(
            setOf(POST_TIME + 1_000L, POST_TIME + 2_000L),
            rows.map { it.postTimeMs }.toSet(),
        )
        assertEquals("only the blocker staged", 1, eventDao.count())

        // "Process restart": a new coordinator over the same durable
        // store, then the startup sweep.
        coordinator = newCoordinator()
        coordinator.sweepNow()

        // The ACCEPTED blocker is promoted exactly once; the
        // RECEIVED-only victims stay absent (no event, no delivery,
        // no duplicate) — each accounted for by its overflow row.
        assertEquals(1, eventDao.count())
        assertEquals(1, legacyQueue.size)
        assertEquals(0, stagingDao.count())
        coordinator.sweepNow()
        assertEquals("second sweep is a no-op", 1, legacyQueue.size)
        assertEquals(2, overflowRows().size)
    }

    // --- Capture after shutdown ---

    @Test
    fun captureAfterClose_droppedOverflowReceipt_countedRecordLost_noThrow() = runBlocking {
        coordinator.close()
        // The overflow writer is terminated by close() now (PR #5
        // re-review 27 Nov — it no longer outlives the coordinator
        // retaining the DAO), so a post-close capture cannot get a
        // durable row any more: the drop is counted as a lost
        // overflow record, explicitly, and capture() still never
        // throws to the caller.
        assertFalse(coordinator.isOverflowWriterAlive())
        assertEquals(
            CaptureCoordinator.CaptureReceipt.DROPPED_OVERFLOW,
            coordinator.capture(snapshot()),
        )
        assertEquals(1, coordinator.counters().droppedOverflow)
        assertEquals(1, coordinator.counters().overflowRecordDropped)
        assertEquals(0, overflowRows().size)
        assertEquals(0, eventDao.count())
        assertTrue(coordinator.degradedState().degraded)
    }

    // --- Shutdown / lifecycle (PR #5 re-review 27 Nov) ---

    @Test
    fun closeWithActivePreStage_resolvesActiveTaskExactlyOnce() = runBlocking {
        val latch = blockExecutorWith(POST_TIME)
        // The blocker is ACTIVE (staged, held in its mode read).
        // close() must settle it — grace, interrupt, bounded join —
        // not return while it is still in flight.
        val closeThread = Thread { coordinator.close() }
        closeThread.start()
        closeThread.join(15_000)
        assertFalse("close() must return (bounded)", closeThread.isAlive)
        latch.countDown()
        // The interrupt honoured by the mode read let the active
        // capture complete exactly once: staged + enqueued, no
        // unresolved accounting, no duplicate after a sweep.
        assertEquals(1, eventDao.count())
        assertEquals(1, legacyQueue.size)
        assertEquals(0, coordinator.counters().unresolvedAtClose)
        assertFalse(coordinator.isCaptureWorkerAlive())
        assertFalse(coordinator.isOverflowWriterAlive())
        coordinator = newCoordinator()
        coordinator.sweepNow()
        assertEquals("no duplicate promotion after close", 1, legacyQueue.size)
    }

    @Test
    fun closeWithStuckActiveTask_unresolvedCountedExplicitly() = runBlocking {
        stubbornModeRead.set(true)
        coordinator = newCoordinator(closeTimeoutMs = 400L)
        val latch = blockExecutorWith(POST_TIME)
        // close() exhausts its bounded wait (the active task
        // swallows the interrupt): it must still return, with the
        // active capture accounted as UNRESOLVED — not silently
        // abandoned, not assumed lost or saved.
        val started = System.currentTimeMillis()
        coordinator.close()
        val elapsed = System.currentTimeMillis() - started
        assertTrue("close() bounded (was ${elapsed}ms)", elapsed < 15_000)
        assertEquals(1, coordinator.counters().unresolvedAtClose)
        assertTrue(coordinator.degradedState().degraded)
        assertEquals(
            1,
            coordinator.degradedState().unresolvedAtClose,
        )
        // Cleanup: release the task; it completes (its staging was
        // already durable) and the worker then exits on its own.
        latch.countDown()
        awaitCondition("stuck worker exits after release") {
            !coordinator.isCaptureWorkerAlive()
        }
        assertEquals(1, eventDao.count())
        assertEquals(1, legacyQueue.size)
    }

    @Test
    fun closeRacingAdmission_noHangNoThrowAccountingConsistent() = runBlocking {
        val receipts = java.util.Collections.synchronizedList(
            mutableListOf<CaptureCoordinator.CaptureReceipt>(),
        )
        val errors = java.util.Collections.synchronizedList(
            mutableListOf<Throwable>(),
        )
        val producers = (0 until 4).map { t ->
            Thread {
                try {
                    for (i in 1..50) {
                        receipts.add(
                            coordinator.capture(
                                snapshot(postTime = POST_TIME + (t * 50 + i) * 1_000L),
                            ),
                        )
                    }
                } catch (e: Throwable) {
                    errors.add(e)
                }
            }
        }
        producers.forEach { it.start() }
        Thread.sleep(50)
        coordinator.close()
        producers.forEach { it.join(15_000) }
        producers.forEach { assertFalse("producer must not hang", it.isAlive) }
        assertTrue("capture() never throws, even racing close: $errors",
            errors.isEmpty())
        assertEquals(200, receipts.size)
        val c = coordinator.counters()
        assertEquals(200, c.received)
        // Every received snapshot is accounted: staged (an event),
        // overflow-dropped (queued-at-close, post-close, or
        // saturation), or explicitly unresolved. Nothing vanishes.
        assertTrue(
            "staged+dropped+unresolved must cover all receipts " +
                "(staged=${c.staged}, dropped=${c.droppedOverflow}, " +
                "unresolved=${c.unresolvedAtClose})",
            c.staged + c.droppedOverflow + c.unresolvedAtClose >= 200,
        )
        assertEquals(0, c.overflowPending)
        assertFalse(coordinator.isOverflowWriterAlive())
    }

    @Test
    fun stableOverflowId_retryAfterUncertainCommit_noDuplicateRow() = runBlocking {
        val latch = blockExecutorWith(POST_TIME)
        try {
            awaitCondition("blocker capture-log row written") {
                store.captureLog.values.any {
                    it.outcome == CaptureOutcome.CAPTURED
                }
            }
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            // The overflow record's first insert COMMITS but the
            // call throws (uncertain commit). The retry must reuse
            // the same capture_id, so the IGNORE-on-conflict insert
            // cannot create a second row (PR #5 re-review 27 Nov).
            captureLogDao.commitThenFailNext.set(1)
            coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
            awaitCondition("overflow row persisted") { overflowRows().size == 1 }
            Thread.sleep(300)
            assertEquals(
                "exactly one row after the uncertain-commit retry",
                1, overflowRows().size,
            )
            assertEquals(POST_TIME + 1_000L, overflowRows().single().postTimeMs)
            assertTrue(coordinator.counters().captureLogFailures >= 1)
            assertEquals(0, coordinator.counters().overflowRecordDropped)
            awaitCondition("outstanding settled after retry success") {
                coordinator.counters().overflowPending == 0L
            }
        } finally {
            latch.countDown()
        }
        awaitCondition("admitted captures enqueued") { legacyQueue.size == 4 }
    }

    @Test
    fun permanentDbFailure_writerGivesUpBounded_closeTerminatesWriter() = runBlocking {
        val latch = blockExecutorWith(POST_TIME)
        try {
            awaitCondition("blocker capture-log row written") {
                store.captureLog.values.any {
                    it.outcome == CaptureOutcome.CAPTURED
                }
            }
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            captureLogDao.failNextInserts.set(Int.MAX_VALUE)
            coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
            // The writer retries (bounded) and gives up: the record
            // is counted lost, pending returns to zero — the writer
            // does not spin forever on a dead database.
            awaitCondition("overflow record given up after retries") {
                coordinator.counters().overflowRecordDropped == 1L
            }
            // The outstanding decrement lands just after the
            // give-up count in the writer thread — poll for it
            // instead of racing it.
            awaitCondition("outstanding settled after give-up") {
                coordinator.counters().overflowPending == 0L
            }
            assertTrue(coordinator.counters().captureLogFailures >= 3)
        } finally {
            latch.countDown()
        }
        awaitCondition("admitted captures enqueued") { legacyQueue.size == 4 }
        captureLogDao.failNextInserts.set(0)
        val started = System.currentTimeMillis()
        coordinator.close()
        assertTrue(
            "close() bounded with a dead-then-healed DB",
            System.currentTimeMillis() - started < 15_000,
        )
        assertFalse(coordinator.isOverflowWriterAlive())
    }

    @Test
    fun close_flushWaitsForDelayedOverflowWrites_noPrematureEmpty() = runBlocking {
        val latch = blockExecutorWith(POST_TIME)
        try {
            awaitCondition("blocker capture-log row written") {
                store.captureLog.values.any {
                    it.outcome == CaptureOutcome.CAPTURED
                }
            }
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            // Every overflow insert now takes 600 ms. Evict V1,
            // then close immediately: close strands V2..V4 into
            // overflow records too, and its flush must wait for
            // ALL FOUR slow writes — the old take-to-active check
            // could observe "empty" while the first record was in
            // flight and return before any row existed.
            captureLogDao.insertDelayMs.set(600)
            coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
            coordinator.close()
            assertEquals(
                "all four overflow rows persisted before close returned",
                4, overflowRows().size,
            )
            assertEquals(0, coordinator.counters().overflowPending)
            assertEquals(0, coordinator.counters().overflowRecordDropped)
        } finally {
            captureLogDao.insertDelayMs.set(0)
            latch.countDown()
        }
    }

    // --- Writer failure (PR #5 re-review 28 Nov, item 2) ---

    @Test
    fun writerFailure_throwingLoggerBeforeTry_recordStillPersists() = runBlocking {
        // The production log sink (Store) persists on the calling
        // thread and can throw. writeOverflowRecord's loud line
        // used to be a bare call BEFORE the insert's try: a
        // throwing logger there killed the writer loop. Now the
        // logging is best-effort and separated from the DB
        // attempt — the record must persist regardless.
        val throwing = ThrowingLogger(logLines)
        throwing.throwing = true
        coordinator = newCoordinator(loggerOverride = throwing)
        val latch = blockExecutorWith(POST_TIME)
        try {
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
            awaitCondition("overflow row persisted despite the throwing logger") {
                overflowRows().size == 1
            }
            awaitCondition("outstanding settled") {
                coordinator.counters().overflowPending == 0L
            }
            assertEquals(0, coordinator.counters().overflowRecordDropped)
            assertTrue("writer loop survived", coordinator.isOverflowWriterAlive())
        } finally {
            latch.countDown()
        }
        awaitCondition("admitted captures enqueued") { legacyQueue.size == 4 }
    }

    @Test
    fun writerFailure_throwingLoggerInCatchPath_retriesStillSettle() = runBlocking {
        // The catch path also logged bare: DAO failing AND the
        // logger throwing on the failure line must not strand
        // the record — retries continue and the record lands on
        // the third attempt.
        val throwing = ThrowingLogger(logLines)
        throwing.throwing = true
        coordinator = newCoordinator(loggerOverride = throwing)
        val latch = blockExecutorWith(POST_TIME)
        try {
            awaitCondition("blocker capture-log row written") {
                store.captureLog.values.any {
                    it.outcome == CaptureOutcome.CAPTURED
                }
            }
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            captureLogDao.failNextInserts.set(2)
            coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
            awaitCondition("overflow row persisted after two DB failures") {
                overflowRows().size == 1
            }
            awaitCondition("outstanding settled") {
                coordinator.counters().overflowPending == 0L
            }
            assertTrue(coordinator.counters().captureLogFailures >= 2)
            assertEquals(0, coordinator.counters().overflowRecordDropped)
            assertTrue("writer loop survived", coordinator.isOverflowWriterAlive())
        } finally {
            latch.countDown()
        }
        awaitCondition("admitted captures enqueued") { legacyQueue.size == 4 }
    }

    @Test
    fun writerFailure_errorEscapesWrite_terminalCleanupLoopSurvives() = runBlocking {
        // An Error (not Exception) from the store escapes
        // writeOverflowRecord's insert guard entirely: the
        // loop's OUTER terminal cleanup must settle the record
        // (counted lost + writer-failure counter), keep the
        // outstanding accounting exact, and keep the loop alive
        // for the next record.
        val latch = blockExecutorWith(POST_TIME)
        try {
            awaitCondition("blocker capture-log row written") {
                store.captureLog.values.any {
                    it.outcome == CaptureOutcome.CAPTURED
                }
            }
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            captureLogDao.errorNextInserts.set(1)
            coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
            awaitCondition("escaped record settled as lost") {
                coordinator.counters().overflowWriterFailures == 1L &&
                    coordinator.counters().overflowRecordDropped == 1L
            }
            awaitCondition("outstanding settled after terminal failure") {
                coordinator.counters().overflowPending == 0L
            }
            assertTrue("writer loop survived an Error", coordinator.isOverflowWriterAlive())
            // The next eviction is written normally.
            coordinator.capture(snapshot(postTime = POST_TIME + 5 * 1_000L))
            awaitCondition("next overflow row persisted") {
                overflowRows().size == 1
            }
            assertEquals(POST_TIME + 2_000L, overflowRows().single().postTimeMs)
        } finally {
            latch.countDown()
        }
        // Blocker + V3 + V4 + V5 (V1 lost via the Error, V2 via
        // the second eviction's durable row).
        awaitCondition("admitted captures enqueued") { legacyQueue.size == 4 }
    }

    // --- Close outcomes (PR #5 re-review 28 Nov, item 3) ---

    @Test
    fun closeInterruptedPreStage_cancelledUnknownNotResolved() = runBlocking {
        // The active task is held BEFORE staging (in the routes
        // read) and honours the close interrupt by throwing:
        // its outcome is PRE-STAGE CANCELLED / UNKNOWN — counted
        // in its own counter, recorded as an UNRECOVERABLE
        // persistent incident, and NOT folded into "resolved"
        // or into unresolvedAtClose.
        val health = FakeCaptureHealthStore()
        val routesLatch = CountDownLatch(1)
        coordinator = newCoordinator(
            healthStore = health,
            routesLatch = routesLatch,
            closeTimeoutMs = 2_000L,
        )
        assertEquals(
            CaptureCoordinator.CaptureReceipt.QUEUED,
            coordinator.capture(snapshot()),
        )
        // Wait until the worker is inside the pre-stage block:
        // the routes latch is being awaited (worker alive, no
        // event staged, task active). Poll on the latch having a
        // waiter is not observable — use a short settle sleep
        // after the receipt, then close.
        Thread.sleep(500)
        assertEquals(0, eventDao.count())
        val started = System.currentTimeMillis()
        coordinator.close()
        assertTrue(
            "close() bounded",
            System.currentTimeMillis() - started < 15_000,
        )
        assertEquals(1, coordinator.counters().preStageInterruptedAtClose)
        assertEquals(0, coordinator.counters().unresolvedAtClose)
        assertEquals(0, eventDao.count())
        val incident = health.incident(
            CaptureIncidentCategory.PRE_STAGE_INTERRUPTED,
        )
        assertNotNull("persistent pre-stage incident recorded", incident)
        assertEquals(
            CaptureIncidentStatus.UNRECOVERABLE,
            incident!!.optString("status"),
        )
        assertTrue(coordinator.degradedState().degraded)
        routesLatch.countDown()
    }

    @Test
    fun closeWithStuckWriter_fenceRecorded_successorWaitsForPredecessor() = runBlocking {
        // The overflow writer is stuck inside a durable insert
        // that swallows interrupts: close() exhausts its bounded
        // flush + join and must record the successor fence. A
        // replacement coordinator over the same health store
        // must NOT process captures until the stuck writer
        // actually exits (its exit clears its fence half).
        val health = FakeCaptureHealthStore()
        coordinator = newCoordinator(healthStore = health)
        val latch = blockExecutorWith(POST_TIME)
        val writerLatch = CountDownLatch(1)
        try {
            awaitCondition("blocker capture-log row written") {
                store.captureLog.values.any {
                    it.outcome == CaptureOutcome.CAPTURED
                }
            }
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            captureLogDao.insertBlockLatch = writerLatch
            coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
            awaitCondition("writer stuck inside the overflow insert") {
                captureLogDao.insertEntered.get() >= 1
            }
            val started = System.currentTimeMillis()
            coordinator.close()
            val elapsed = System.currentTimeMillis() - started
            assertTrue("close() bounded against a stuck writer (was ${elapsed}ms)",
                elapsed < 20_000)
            assertTrue(
                "stuck writer outlived close()",
                coordinator.isOverflowWriterAlive(),
            )
            assertTrue("fence recorded", health.fenceActive())
            assertTrue(coordinator.degradedState().successorFenced)

            // The successor: admitted, but its worker is fenced
            // — nothing is staged while the predecessor's writer
            // is still alive.
            val eventsBefore = eventDao.count()
            val successor = newCoordinator(healthStore = health)
            try {
                assertEquals(
                    CaptureCoordinator.CaptureReceipt.QUEUED,
                    successor.capture(
                        snapshot(postTime = POST_TIME + 9_000L),
                    ),
                )
                Thread.sleep(800)
                assertEquals(
                    "successor must not stage while fenced",
                    eventsBefore, eventDao.count(),
                )
                // Release the stuck writer: it drains, exits,
                // and clears the fence; the successor then
                // processes its queued capture.
                writerLatch.countDown()
                awaitCondition("fence cleared after predecessor writer exit") {
                    !health.fenceActive()
                }
                awaitCondition("successor processed after fence cleared") {
                    eventDao.count() == eventsBefore + 1
                }
            } finally {
                runCatching { successor.close() }
            }
        } finally {
            captureLogDao.insertBlockLatch = null
            writerLatch.countDown()
            latch.countDown()
        }
    }

    // --- Persistent degraded state (PR #5 re-review 28 Nov, item 5) ---

    @Test
    fun persistentDegradedState_survivesReplacement_recoversOnDbHealth() = runBlocking {
        val health = FakeCaptureHealthStore()
        coordinator = newCoordinator(healthStore = health)
        val latch = blockExecutorWith(POST_TIME)
        try {
            awaitCondition("blocker capture-log row written") {
                store.captureLog.values.any {
                    it.outcome == CaptureOutcome.CAPTURED
                }
            }
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            // Permanent DB failure: the overflow record is given
            // up after the retry budget.
            captureLogDao.failNextInserts.set(Int.MAX_VALUE)
            coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
            awaitCondition("overflow record given up") {
                coordinator.counters().overflowRecordDropped == 1L
            }
            awaitCondition("persistent incidents recorded") {
                health.incident(CaptureIncidentCategory.DB_PERMANENT_FAILURE) != null &&
                    health.incident(CaptureIncidentCategory.OVERFLOW_RECORD_LOST) != null
            }
            val dbIncident = health.incident(
                CaptureIncidentCategory.DB_PERMANENT_FAILURE,
            )
            assertNotNull(dbIncident)
            assertEquals(
                CaptureIncidentStatus.OPEN,
                dbIncident!!.optString("status"),
            )
        } finally {
            captureLogDao.failNextInserts.set(0)
            latch.countDown()
        }
        awaitCondition("admitted captures enqueued") { legacyQueue.size == 4 }
        coordinator.close()

        // "Restart": a NEW coordinator with zeroed volatile
        // counters over the same health store still reports the
        // pipeline degraded — the incident survived.
        coordinator = newCoordinator(healthStore = health)
        assertEquals(0, coordinator.counters().overflowRecordDropped)
        val afterRestart = coordinator.degradedState()
        assertTrue(
            "persistent incident keeps the state degraded across restart",
            afterRestart.degraded,
        )
        assertTrue(
            afterRestart.persistentIncidents.any {
                it.category == CaptureIncidentCategory.DB_PERMANENT_FAILURE &&
                    it.status == CaptureIncidentStatus.OPEN
            },
        )
        // Recovery: the DB is healthy again and an overflow
        // record lands — the permanent-failure incident closes
        // itself as RECOVERED. (Manual block: blockExecutorWith
        // asserts an event count of 1, but four events already
        // exist from the first coordinator.)
        val latch2 = CountDownLatch(1)
        modeReaderLatch = latch2
        try {
            assertEquals(
                CaptureCoordinator.CaptureReceipt.QUEUED,
                coordinator.capture(
                    snapshot(postTime = POST_TIME + 100_000L),
                ),
            )
            awaitCondition("recovery blocker staged") { eventDao.count() == 5 }
            for (i in 1..3) {
                coordinator.capture(
                    snapshot(postTime = POST_TIME + 100_000L + i * 1_000L),
                )
            }
            coordinator.capture(
                snapshot(postTime = POST_TIME + 104_000L),
            )
            awaitCondition("overflow row persisted after recovery") {
                overflowRows().any { it.postTimeMs == POST_TIME + 101_000L }
            }
            awaitCondition("incident recovered") {
                health.incident(CaptureIncidentCategory.DB_PERMANENT_FAILURE)
                    ?.optString("status") == CaptureIncidentStatus.RECOVERED
            }
        } finally {
            modeReaderLatch = null
            latch2.countDown()
        }
    }

    // --- Privacy: pre-consent paths are metadata-only (item 4) ---

    @Test
    fun noKeywordAndNoAmount_metadataOnlyRowsAndLogs() = runBlocking {
        // NO_KEYWORD: no route keyword in the combined text.
        coordinator.capture(
            snapshot(
                title = "Promo Spesial",
                text = "Diskon besar-besaran hari ini saja",
                postTime = POST_TIME,
            ),
        )
        // NO_AMOUNT: keyword matched, no parseable amount.
        coordinator.capture(
            snapshot(
                title = "Pembayaran",
                text = "Pembayaran kamu sedang diproses",
                postTime = POST_TIME + 60_000L,
            ),
        )
        awaitCondition("both reject rows written") {
            store.captureLog.values.any {
                it.outcome == CaptureOutcome.NO_KEYWORD
            } && store.captureLog.values.any {
                it.outcome == CaptureOutcome.NO_AMOUNT
            }
        }
        val noKeyword = store.captureLog.values.first {
            it.outcome == CaptureOutcome.NO_KEYWORD
        }
        val noAmount = store.captureLog.values.first {
            it.outcome == CaptureOutcome.NO_AMOUNT
        }
        assertNull(
            "NO_KEYWORD is pre-consent: no title text at all",
            noKeyword.titleSnippet,
        )
        assertNull(
            "NO_AMOUNT: no title text at all (not even redacted)",
            noAmount.titleSnippet,
        )
        assertNull(noKeyword.contentSha256)
        assertNull(noAmount.contentSha256)
        // And no log line carries either title.
        assertFalse(
            "no persistent log line may carry the NO_KEYWORD title",
            logLines.any { it.contains("Promo Spesial") },
        )
        assertFalse(
            "no persistent log line may carry the NO_AMOUNT title text",
            logLines.any { it.contains("sedang diproses") },
        )
        assertEquals(0, eventDao.count())
    }

    @Test
    fun sweepFailure_propagatesToCaller_notSwallowed() = runBlocking {
        // The staging read itself fails: sweepOrphanedStaging
        // throws before any per-row handling. sweepNow must
        // propagate that failure (PR #5 re-review 27 Nov) instead
        // of returning as if the sweep had succeeded.
        stagingDao.getAllFailure = IllegalStateException("staging read boom (test)")
        try {
            coordinator.sweepNow()
            throw AssertionError("sweepNow must propagate the sweep failure")
        } catch (e: IllegalStateException) {
            assertEquals("staging read boom (test)", e.message)
        } finally {
            stagingDao.getAllFailure = null
        }
        // And the coordinator is still usable afterwards.
        coordinator.sweepNow()
    }

    // --- Audit 28 Nov P1-1: successor fence (process-scoped) ---

    /** A v2 fence document as a predecessor would have published it. */
    private fun fenceDoc(
        ownerInstance: String,
        ownerIdentity: CaptureProcessIdentity,
        workerAlive: Boolean = true,
        writerAlive: Boolean = true,
    ): String = JSONObject().apply {
        put("version", 2)
        put(
            "fence",
            JSONObject().apply {
                put("active", true)
                put("owner", ownerInstance)
                put("owner_pid", ownerIdentity.pid)
                put("owner_start", ownerIdentity.startTicks)
                put("since_ms", POST_TIME)
                put("worker_alive", workerAlive)
                put("writer_alive", writerAlive)
                put("reason", "close pendahulu melewati batas tunggu")
            },
        )
        put("incidents", org.json.JSONArray())
    }.toString()

    @Test
    fun staleFence_deadPredecessorProcess_clearedBySuccessor() = runBlocking {
        // The fence's owner PROCESS is provably dead (its
        // identity is not in the live set — the predecessor was
        // SIGKILLed with the fence active, so no thread of its
        // will ever clear a half): the successor must clear the
        // fence and process captures, never stall indefinitely.
        val health = FakeCaptureHealthStore()
        health.seedDoc(
            fenceDoc("predecessor-instance", CaptureProcessIdentity(9999, 5L)),
        )
        coordinator = newCoordinator(healthStore = health)
        assertEquals(
            CaptureCoordinator.CaptureReceipt.QUEUED,
            coordinator.capture(snapshot()),
        )
        awaitCondition("successor processed after clearing the stale fence") {
            eventDao.count() == 1
        }
        assertFalse("stale fence cleared", health.fenceActive())
        awaitCondition("orphan clearing recorded as an incident") {
            health.incident(CaptureIncidentCategory.FENCE_ORPHAN_CLEARED) != null
        }
    }

    @Test
    fun livePredecessorFence_neverBypassed_thenDeathAllowsProgress() = runBlocking {
        // The fence's owner process is ALIVE: no successor work
        // may happen while it lives (no fail-open). Once the
        // process provably dies, the same fence becomes stale
        // and the successor proceeds.
        val health = FakeCaptureHealthStore()
        val live = CaptureProcessIdentity(777, 7L)
        health.liveIdentities.add(live)
        health.seedDoc(fenceDoc("live-predecessor", live, writerAlive = false))
        coordinator = newCoordinator(healthStore = health)
        coordinator.capture(snapshot())
        Thread.sleep(800)
        assertEquals(
            "no successor work while the predecessor process lives",
            0, eventDao.count(),
        )
        assertTrue("live fence untouched", health.fenceActive())
        health.liveIdentities.remove(live)
        awaitCondition("successor proceeds once the predecessor is provably dead") {
            eventDao.count() == 1
        }
        assertFalse(health.fenceActive())
    }

    @Test
    fun fencePublishRace_threadExitsDuringPublish_noStaleFence() = runBlocking {
        // The audit's exit-between-sample-and-publish race, made
        // deterministic: the predecessor's overflow writer is
        // stuck (so close() WILL publish a fence), the publish
        // write is parked mid-flight by the store gate, and the
        // writer is released while the publish is parked — it
        // drains, exits, and attempts its exit-clear DURING the
        // publish. Because the liveness sample and the publish
        // now happen inside the same store-lock section, the
        // exit-clear serialises after the publish and clears the
        // writer half: no stale fence may remain.
        val health = FakeCaptureHealthStore()
        coordinator = newCoordinator(healthStore = health)
        val latch = blockExecutorWith(POST_TIME)
        val writerLatch = CountDownLatch(1)
        try {
            awaitCondition("blocker capture-log row written") {
                store.captureLog.values.any {
                    it.outcome == CaptureOutcome.CAPTURED
                }
            }
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            captureLogDao.insertBlockLatch = writerLatch
            coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
            awaitCondition("writer stuck inside the overflow insert") {
                captureLogDao.insertEntered.get() >= 1
            }
            health.fenceWriteGateArmed = true
            val closeThread = Thread { coordinator.close() }
            closeThread.start()
            assertTrue(
                "fence publish reached the store",
                health.fenceWriteEntered.await(20, TimeUnit.SECONDS),
            )
            // The writer exits DURING the parked publish: it
            // drains its queue and its exit-clear queues up on
            // the store lock the publish is holding.
            writerLatch.countDown()
            Thread.sleep(800)
            health.fenceWriteRelease.countDown()
            closeThread.join(20_000)
            assertFalse("close() returned", closeThread.isAlive)
            assertFalse(
                "no stale fence: the exit-clear landed after the publish",
                health.fenceActive(),
            )
            // And a successor is not fenced by the corpse.
            val successor = newCoordinator(healthStore = health)
            try {
                successor.capture(snapshot(postTime = POST_TIME + 9_000L))
                awaitCondition("successor processed immediately") {
                    eventDao.count() == 2
                }
            } finally {
                runCatching { successor.close() }
            }
        } finally {
            captureLogDao.insertBlockLatch = null
            writerLatch.countDown()
            health.fenceWriteRelease.countDown()
            latch.countDown()
        }
    }

    @Test
    fun healthStoreUnreadable_fenceCheckFailsSafe() = runBlocking {
        // The store cannot be READ at all: the fence check must
        // fail SAFE (the successor waits) — the old code
        // defaulted unreadable state to "no fence" (fail-open).
        // Once the store is readable and the fence's owner
        // proves dead, the successor proceeds.
        val health = FakeCaptureHealthStore()
        health.seedDoc(
            fenceDoc("dead-predecessor", CaptureProcessIdentity(9999, 5L)),
        )
        health.failReads = true
        coordinator = newCoordinator(healthStore = health)
        coordinator.capture(snapshot())
        Thread.sleep(800)
        assertEquals(
            "unreadable state must fail safe (wait), never read as 'no fence'",
            0, eventDao.count(),
        )
        health.failReads = false
        awaitCondition("successor proceeds once readable and the fence proves stale") {
            eventDao.count() == 1
        }
    }

    @Test
    fun concurrentHealthMutations_noLostIncidentCounts() = runBlocking {
        // Two coordinators over ONE store record incidents
        // concurrently. The store-scoped lock serialises their
        // read-modify-writes across instances, so the aggregated
        // count is exact — a per-instance lock (the old design)
        // cannot guarantee this.
        val health = FakeCaptureHealthStore()
        val a = newCoordinator(healthStore = health)
        val b = newCoordinator(healthStore = health)
        val latch = CountDownLatch(1)
        modeReaderLatch = latch
        try {
            a.capture(snapshot(postTime = POST_TIME))
            b.capture(snapshot(postTime = POST_TIME + 100_000L))
            awaitCondition("both blockers staged") { eventDao.count() == 2 }
            // Each coordinator: 3 queued + 7 evictions = 7 drops.
            for (i in 1..10) {
                a.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            for (i in 1..10) {
                b.capture(snapshot(postTime = POST_TIME + 100_000L + i * 1_000L))
            }
            assertEquals(7, a.counters().droppedOverflow)
            assertEquals(7, b.counters().droppedOverflow)
            a.flushHealthIncidents(10_000)
            b.flushHealthIncidents(10_000)
            awaitCondition("all incidents applied") {
                health.incident(CaptureIncidentCategory.OVERFLOW_SNAPSHOT_DROPPED)
                    ?.optLong("count") == 14L
            }
        } finally {
            modeReaderLatch = null
            latch.countDown()
            runCatching { a.close() }
            runCatching { b.close() }
        }
    }

    // --- Audit 28 Nov P1-2: health durability / callback ---

    @Test
    fun corruptHealthDoc_quarantinedNotSilentlyReset() = runBlocking {
        // The stored document does not parse: it must NOT be
        // silently reset. The next mutation carries the raw
        // value into the fresh document as a quarantine block,
        // and the corruption itself becomes a visible incident.
        //
        // Audit 7235948077 (A03) changed which mutation can be
        // "next" for the CAPTURE path: with no lifecycle record
        // yet, a corrupt document cannot rule out a live
        // predecessor's fence, so fence evaluation adopts a
        // conservative unknown-owner fence and the worker waits
        // fail-safe — corruption closes the gate, never opens it
        // (asserted at the end of this test). The mutation that
        // quarantines here is therefore an operator-path
        // mutation (dismissIncident), which writes the health
        // document directly, fenced or not.
        val health = FakeCaptureHealthStore()
        health.seedDoc("{ini bukan json yang valid")
        coordinator = newCoordinator(healthStore = health)
        coordinator.dismissIncident(
            CaptureIncidentCategory.OVERFLOW_RECORD_LOST, "obs:tidak-ada",
        )
        awaitCondition("corrupt raw value quarantined into a fresh document") {
            val raw = health.doc ?: return@awaitCondition false
            JSONObject(raw).optJSONObject("quarantine")
                ?.optString("raw") == "{ini bukan json yang valid"
        }
        val quarantine = JSONObject(health.doc!!).optJSONObject("quarantine")
        assertNotNull("the corrupt raw value is quarantined as evidence", quarantine)
        assertEquals("{ini bukan json yang valid", quarantine!!.optString("raw"))
        awaitCondition("corruption itself recorded as an incident") {
            health.incident(CaptureIncidentCategory.HEALTH_DOC_CORRUPT) != null
        }
        assertTrue(coordinator.degradedState().degraded)
        // A03: the capture path stays fenced — the corrupt
        // document could have carried a live predecessor's
        // fence, so nothing processes while ownership is
        // unknown.
        coordinator.capture(snapshot())
        Thread.sleep(600)
        assertEquals(
            "corruption never opens the fence",
            0, eventDao.count(),
        )
        assertTrue(
            "the adopted unknown-owner fence reports as fenced",
            coordinator.degradedState().successorFenced,
        )
    }

    @Test
    fun healthWriteFailure_visibleFailureState_captureContinues() = runBlocking {
        // The health store's durable writes fail: capture and
        // the Room overflow path continue unaffected, and the
        // failure is counted + visible in the degraded state —
        // never swallowed (the old code swallowed read/write
        // failures and defaulted the fence check to false).
        val health = FakeCaptureHealthStore()
        health.failWrites = true
        coordinator = newCoordinator(healthStore = health)
        val latch = blockExecutorWith(POST_TIME)
        try {
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
            awaitCondition("overflow row still written (Room path unaffected)") {
                overflowRows().size == 1
            }
            awaitCondition("health write failure counted") {
                coordinator.counters().healthStoreFailures > 0
            }
            assertNull("no health document could be written", health.doc)
            val degraded = coordinator.degradedState()
            assertTrue(degraded.degraded)
            assertTrue(
                "failure state is visible in the degraded reasons",
                degraded.reasons.any { it.contains("kesehatan") },
            )
        } finally {
            latch.countDown()
        }
    }

    @Test
    fun recordOverflow_callerNotBlockedBySlowHealthStore() = runBlocking {
        // The audit's callback regression: recordOverflow used
        // to run the health JSON read-modify-write synchronously
        // on the caller (the Binder thread). With a 1 s durable
        // health write, the dropping capture() must still return
        // immediately — the health writer absorbs the latency.
        val health = FakeCaptureHealthStore()
        health.writeDelayMs = 1_000
        coordinator = newCoordinator(healthStore = health)
        val latch = blockExecutorWith(POST_TIME)
        try {
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            val started = System.currentTimeMillis()
            coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
            val elapsed = System.currentTimeMillis() - started
            assertTrue(
                "the dropping capture() must not pay the health store's " +
                    "durable-write latency (was ${elapsed}ms)",
                elapsed < 500,
            )
            awaitCondition("incident eventually durable", 15_000) {
                health.incident(CaptureIncidentCategory.OVERFLOW_SNAPSHOT_DROPPED) != null
            }
        } finally {
            latch.countDown()
        }
    }

    @Test
    fun incidentDurableAcceptance_flushedIncidentVisibleToReplacement() = runBlocking {
        // The unit-level half of the durable acceptance boundary
        // (the real process-kill half is the c07 instrumented
        // scenario): once flushHealthIncidents returns, the
        // incident's durable write has RETURNED from the store,
        // so a replacement coordinator with zeroed counters sees
        // it — this is what "accepted" means for incidents.
        val health = FakeCaptureHealthStore()
        coordinator = newCoordinator(healthStore = health)
        val latch = blockExecutorWith(POST_TIME)
        try {
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
        } finally {
            latch.countDown()
        }
        coordinator.flushHealthIncidents(10_000)
        coordinator.close()
        val replacement = newCoordinator(healthStore = health)
        try {
            assertTrue(
                "flushed incident is durable for a replacement coordinator",
                replacement.degradedState().persistentIncidents.any {
                    it.category == CaptureIncidentCategory.OVERFLOW_SNAPSHOT_DROPPED &&
                        it.status == CaptureIncidentStatus.OPEN
                },
            )
        } finally {
            runCatching { replacement.close() }
        }
    }

    // --- Audit 28 Nov P1-3: recovery proof at identity level ---

    @Test
    fun sweepRecovery_failedPassKeepsUnresolved_resolvingPassRecoversIdentity() =
        runBlocking {
            // An unresolved-at-close incident for the blocker's
            // identity. Its staging row IS durable.
            val health = FakeCaptureHealthStore()
            stubbornModeRead.set(true)
            coordinator = newCoordinator(healthStore = health, closeTimeoutMs = 400L)
            val latch = blockExecutorWith(POST_TIME)
            coordinator.close()
            assertEquals(1, coordinator.counters().unresolvedAtClose)
            val identity = keyedIdentity(snapshot(postTime = POST_TIME))
            awaitCondition("unresolved incident recorded") {
                health.incident(
                    CaptureIncidentCategory.UNRESOLVED_AT_CLOSE, identity,
                ) != null
            }
            // Release the stuck task with the legacy enqueue
            // DOWN: its own promotion attempt fails and parks, so
            // the staging row survives for the sweep phase (with
            // the enqueue up, the released task would promote and
            // delete the row itself).
            enqueueShouldFail.set(true)
            latch.countDown()
            awaitCondition("stuck worker exited") {
                !coordinator.isCaptureWorkerAlive()
            }
            assertEquals(1, stagingDao.count())

            val successor = newCoordinator(healthStore = health)
            try {
                // A sweep whose promotion FAILS (the legacy
                // enqueue is down) resolves nothing: the incident
                // must stay OPEN — the old code recovered it after
                // ANY completed pass.
                val failedResult = successor.sweepOrphanedStaging()
                assertEquals(1, failedResult.rowsSeen)
                assertEquals(0, failedResult.rowsResolved)
                successor.flushHealthIncidents(5_000)
                assertEquals(
                    CaptureIncidentStatus.OPEN,
                    health.incident(
                        CaptureIncidentCategory.UNRESOLVED_AT_CLOSE, identity,
                    )?.optString("status"),
                )
                // A resolving sweep promotes the row: THAT
                // identity — and only that identity — recovers.
                enqueueShouldFail.set(false)
                val okResult = successor.sweepOrphanedStaging()
                assertEquals(1, okResult.rowsResolved)
                successor.flushHealthIncidents(5_000)
                assertEquals(
                    CaptureIncidentStatus.RECOVERED,
                    health.incident(
                        CaptureIncidentCategory.UNRESOLVED_AT_CLOSE, identity,
                    )?.optString("status"),
                )
            } finally {
                enqueueShouldFail.set(false)
                stubbornModeRead.set(false)
                runCatching { successor.close() }
            }
        }

    @Test
    fun sweepRecovery_emptyPassRecoversNothing_dispositionIsTheOnlyExit() = runBlocking {
        // No staging rows at all: a sweep cannot establish
        // recovery of an unknown pre-stage outcome (the staging
        // may have rolled back). The incident stays OPEN,
        // exposed as an unresolved loss, until the explicit
        // operator disposition — which acknowledges it as
        // UNRECOVERABLE without ever claiming recovery.
        val health = FakeCaptureHealthStore()
        val identity = keyedIdentity(snapshot())
        health.seedDoc(
            JSONObject().apply {
                put("version", 2)
                put(
                    "fence",
                    JSONObject().apply {
                        put("active", false)
                        put("owner", "")
                        put("owner_pid", 0)
                        put("owner_start", -1L)
                        put("since_ms", 0L)
                        put("worker_alive", false)
                        put("writer_alive", false)
                        put("reason", "")
                    },
                )
                put(
                    "incidents",
                    org.json.JSONArray().put(
                        JSONObject().apply {
                            put("category", CaptureIncidentCategory.UNRESOLVED_AT_CLOSE)
                            put("status", CaptureIncidentStatus.OPEN)
                            put("first_ms", POST_TIME)
                            put("last_ms", POST_TIME)
                            put("count", 1L)
                            put("detail", "$PKG @$POST_TIME")
                            put("identity", identity)
                        },
                    ),
                )
            }.toString(),
        )
        coordinator = newCoordinator(healthStore = health)
        val result = coordinator.sweepOrphanedStaging()
        assertEquals(0, result.rowsSeen)
        coordinator.flushHealthIncidents(5_000)
        assertEquals(
            CaptureIncidentStatus.OPEN,
            health.incident(
                CaptureIncidentCategory.UNRESOLVED_AT_CLOSE, identity,
            )?.optString("status"),
        )
        assertTrue(
            "exposed as an unresolved loss, independently of component health",
            coordinator.degradedState().unresolvedLosses.any {
                it.category == CaptureIncidentCategory.UNRESOLVED_AT_CLOSE &&
                    it.identity == identity
            },
        )
        coordinator.dismissIncident(
            CaptureIncidentCategory.UNRESOLVED_AT_CLOSE, identity,
        )
        assertEquals(
            CaptureIncidentStatus.UNRECOVERABLE,
            health.incident(
                CaptureIncidentCategory.UNRESOLVED_AT_CLOSE, identity,
            )?.optString("status"),
        )
        assertTrue(
            coordinator.degradedState().unresolvedLosses.none {
                it.category == CaptureIncidentCategory.UNRESOLVED_AT_CLOSE
            },
        )
    }

    @Test
    fun lostRecordRecovery_unrelatedInsertDoesNotRecover_sameIdentityRedropDoes() =
        runBlocking {
            val health = FakeCaptureHealthStore()
            coordinator = newCoordinator(healthStore = health)
            val lostIdentity = keyedIdentity(snapshot(postTime = POST_TIME + 1_000L))
            // Phase 1: V1's overflow record is LOST (the DB fails
            // across the whole retry budget).
            var latch = blockExecutorWith(POST_TIME)
            try {
                for (i in 1..3) {
                    coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
                }
                captureLogDao.failNextInserts.set(Int.MAX_VALUE)
                coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
                awaitCondition("V1's overflow record given up") {
                    coordinator.counters().overflowRecordDropped == 1L
                }
                captureLogDao.failNextInserts.set(0)
                awaitCondition("lost incident recorded for V1's identity") {
                    health.incident(
                        CaptureIncidentCategory.OVERFLOW_RECORD_LOST, lostIdentity,
                    ) != null
                }
            } finally {
                captureLogDao.failNextInserts.set(0)
                latch.countDown()
            }
            awaitCondition("first queue drained") { legacyQueue.size == 4 }

            // Phase 2: an UNRELATED overflow record (W1, evicted
            // by W4) lands successfully. The DB component recovers
            // — but V1's lost record must NOT: its row still does
            // not exist, and an unrelated success proves nothing
            // about it (the old code recovered it wholesale).
            // (Manual block: blockExecutorWith asserts an event
            // count of 1, but four events already exist.)
            val latch2 = CountDownLatch(1)
            modeReaderLatch = latch2
            try {
                coordinator.capture(snapshot(postTime = POST_TIME + 100_000L))
                awaitCondition("second blocker staged") { eventDao.count() == 5 }
                for (i in 1..3) {
                    coordinator.capture(
                        snapshot(postTime = POST_TIME + 100_000L + i * 1_000L),
                    )
                }
                coordinator.capture(snapshot(postTime = POST_TIME + 104_000L))
                awaitCondition("unrelated overflow row persisted") {
                    overflowRows().any { it.postTimeMs == POST_TIME + 101_000L }
                }
                coordinator.flushHealthIncidents(30_000)
                // A03 (audit 7324097013 item 7): the recovery op
                // is enqueued by the overflow writer as part of
                // settling the record, AFTER the row is already
                // visible to other readers; flush drains only
                // the ops queued SO FAR, so a direct assert here
                // races the enqueue (stress 1 Dec failed the
                // phase-3 twin of this assert; the isolated
                // repro 2 Dec failed THIS one). The deterministic
                // wait is on the state itself, per this class's
                // awaitCondition doctrine — the assertion's
                // content is unchanged: RECOVERED must arrive.
                awaitCondition(
                    "the DB component incident recovers on a landed insert",
                ) {
                    health.incident(CaptureIncidentCategory.DB_PERMANENT_FAILURE)
                        ?.optString("status") == CaptureIncidentStatus.RECOVERED
                }
                assertEquals(
                    "V1's lost record is still lost",
                    CaptureIncidentStatus.OPEN,
                    health.incident(
                        CaptureIncidentCategory.OVERFLOW_RECORD_LOST, lostIdentity,
                    )?.optString("status"),
                )
                assertTrue(
                    coordinator.degradedState().unresolvedLosses.any {
                        it.category == CaptureIncidentCategory.OVERFLOW_RECORD_LOST &&
                            it.identity == lostIdentity
                    },
                )
            } finally {
                modeReaderLatch = null
                latch2.countDown()
            }
            awaitCondition("second queue drained") { legacyQueue.size == 8 }

            // Phase 3: identity-level reconciliation — V1's exact
            // snapshot is dropped by a later saturation and its
            // overflow row lands this time. THAT snapshot's
            // evidence now exists, so its incident recovers.
            val latch3 = CountDownLatch(1)
            modeReaderLatch = latch3
            try {
                coordinator.capture(snapshot(postTime = POST_TIME + 200_000L))
                awaitCondition("third blocker staged") { eventDao.count() == 9 }
                for (i in 1..3) {
                    coordinator.capture(
                        snapshot(postTime = POST_TIME + 200_000L + i * 1_000L),
                    )
                }
                // Admit V1's snapshot, then evict it with three
                // more captures.
                coordinator.capture(snapshot(postTime = POST_TIME + 1_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 204_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 205_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 206_000L))
                awaitCondition("V1's re-dropped overflow row persisted") {
                    overflowRows().any { it.postTimeMs == POST_TIME + 1_000L }
                }
                coordinator.flushHealthIncidents(30_000)
                // A03 (audit 7324097013 item 7): same enqueue
                // boundary as phase 2 above — await the state.
                awaitCondition(
                    "identity-level reconciliation recovers V1's incident",
                ) {
                    health.incident(
                        CaptureIncidentCategory.OVERFLOW_RECORD_LOST, lostIdentity,
                    )?.optString("status") == CaptureIncidentStatus.RECOVERED
                }
            } finally {
                modeReaderLatch = null
                latch3.countDown()
            }
        }

    @Test
    fun restartWithUnrecoverableIncident_staysExposedAsUnresolvedLoss() = runBlocking {
        // A pre-stage interruption is UNRECOVERABLE by
        // definition; across a restart it must stay exposed in
        // unresolvedLosses — a healthy component status must
        // never hide it.
        val health = FakeCaptureHealthStore()
        val routesLatch = CountDownLatch(1)
        coordinator = newCoordinator(
            healthStore = health,
            routesLatch = routesLatch,
            closeTimeoutMs = 2_000L,
        )
        assertEquals(
            CaptureCoordinator.CaptureReceipt.QUEUED,
            coordinator.capture(snapshot()),
        )
        Thread.sleep(500)
        coordinator.close()
        assertEquals(1, coordinator.counters().preStageInterruptedAtClose)
        routesLatch.countDown()
        val fresh = newCoordinator(healthStore = health)
        try {
            assertTrue(
                "unrecoverable incident stays exposed across restart",
                fresh.degradedState().unresolvedLosses.any {
                    it.category == CaptureIncidentCategory.PRE_STAGE_INTERRUPTED &&
                        it.status == CaptureIncidentStatus.UNRECOVERABLE &&
                        it.identity == keyedIdentity(snapshot())
                },
            )
        } finally {
            runCatching { fresh.close() }
        }
    }
    // ------------------------------------------------------------------
    // Audit 7235948077 (28 Nov 2026): A03 fence proof, A05 identity,
    // A06 pre-durable loss exposure.
    // ------------------------------------------------------------------

    @Test
    fun legacyFenceWithoutIdentity_neverClearedByAge_successorWaits() = runBlocking {
        // Audit A03: a legacy v1 fence carries NO process identity
        // (owner_pid = 0). The old code cleared it once its age
        // passed 600 s — but a stuck predecessor thread can outlive
        // any age bound, so age is not proof of death. The fence's
        // since_ms is ancient relative to the fixed test clock (its
        // age is far beyond 600 s): the successor must STILL wait
        // and the fence must survive untouched.
        val health = FakeCaptureHealthStore()
        health.seedDoc(
            JSONObject().apply {
                put("version", 1)
                put(
                    "fence",
                    JSONObject().apply {
                        put("active", true)
                        put("owner", "legacy-predecessor")
                        put("owner_pid", 0)
                        put("owner_start", -1L)
                        put("since_ms", 0L)
                        put("worker_alive", true)
                        put("writer_alive", true)
                        put("reason", "close pendahulu melewati batas tunggu")
                    },
                )
                put("incidents", org.json.JSONArray())
            }.toString(),
        )
        coordinator = newCoordinator(healthStore = health)
        coordinator.capture(snapshot())
        Thread.sleep(900)
        assertEquals(
            "unknown ownership is never cleared by age",
            0, eventDao.count(),
        )
        assertTrue("legacy fence still active", health.fenceActive())
        assertTrue(
            "successor reports itself fenced",
            coordinator.degradedState().successorFenced,
        )
    }

    @Test
    fun corruptHealthDoc_liveLifecycleFence_successorWaits_quarantinePreserved() =
        runBlocking {
            // Audit A03, the corruption path: the fence lives in
            // the lifecycle record, so a corrupt HEALTH document
            // cannot open it (the old code replaced a corrupt
            // document with a fresh one whose empty fence let a
            // successor in under a live predecessor). The corrupt
            // document is quarantined as evidence by the next
            // health mutation; the successor proceeds only when
            // the owner process provably dies.
            val health = FakeCaptureHealthStore()
            val live = CaptureProcessIdentity(777, 7L)
            health.liveIdentities.add(live)
            health.seedLifecycle(health.lifecycleFence("live-predecessor", live))
            health.seedDoc("{ini bukan json")
            coordinator = newCoordinator(healthStore = health)
            coordinator.capture(snapshot())
            Thread.sleep(900)
            assertEquals(
                "no successor work while the fence owner lives",
                0, eventDao.count(),
            )
            assertTrue("lifecycle fence untouched", health.fenceActive())
            health.liveIdentities.remove(live)
            awaitCondition("successor proceeds once the owner provably dies") {
                eventDao.count() == 1
            }
            assertFalse("fence cleared by proof of death", health.fenceActive())
            awaitCondition("corrupt document quarantined by the clearing mutation") {
                val raw = health.doc ?: return@awaitCondition false
                JSONObject(raw).optJSONObject("quarantine")
                    ?.optString("raw") == "{ini bukan json"
            }
        }

    @Test
    fun corruptLifecycleRecord_successorWaits_recordPreservedUntouched() = runBlocking {
        // Audit A03: an unparseable LIFECYCLE record is evidence,
        // not an obstacle to sweep away: it is never overwritten
        // or cleared, ownership reads as unknown, and the
        // successor waits fail-safe.
        val health = FakeCaptureHealthStore()
        health.seedLifecycle("{rusak total")
        coordinator = newCoordinator(healthStore = health)
        coordinator.capture(snapshot())
        Thread.sleep(900)
        assertEquals(
            "a corrupt lifecycle record never reads as 'no fence'",
            0, eventDao.count(),
        )
        assertEquals(
            "corrupt record preserved byte-identical",
            "{rusak total", health.lifecycle,
        )
        assertTrue(
            "successor reports itself fenced",
            coordinator.degradedState().successorFenced,
        )
    }

    /** The KEYED observation identity the suite's coordinators derive for [snap]. */
    private fun keyedIdentity(snap: NotificationSnapshot): String =
        CaptureCoordinator.observationIdentity(
            snap.packageName,
            snap.postTimeMs,
            CaptureCoordinator.sha256Hex(snap.combined),
            TEST_OBSERVATION_KEY,
        )

    @Test
    fun observationIdentity_distinguishesSameMillisecond_stableAcrossRescan() {
        // Audit A05: two DISTINCT notifications sharing package
        // AND post millisecond (the old identity collided) get
        // distinct observation identities; the SAME notification
        // seen again (a rescan) keeps its identity, so rescan
        // stays idempotent. Since audit 7237720579 the identity
        // is KEYED (HMAC under the suite's test key): it carries
        // no raw text and no unkeyed derivation of the text.
        val a = snapshot(
            postTime = POST_TIME,
            text = "Pembayaran Rp100.800 berhasil",
        )
        val b = snapshot(
            postTime = POST_TIME,
            text = "Pembayaran Rp200.000 berhasil",
        )
        val idA = keyedIdentity(a)
        val idB = keyedIdentity(b)
        assertTrue(
            "distinct same-millisecond events must not collide",
            idA != idB,
        )
        assertEquals(
            "the same snapshot re-observed keeps its identity",
            idA, keyedIdentity(a),
        )
        assertTrue(idA.startsWith("obs:"))
        assertFalse("identity persists no raw text", idA.contains("Rp100"))
        assertFalse("identity persists no raw text", idA.contains("Pembayaran"))
        assertTrue(
            "the keyed identity differs from the unkeyed derivation",
            idA != CaptureCoordinator.observationIdentity(a),
        )
        assertTrue(
            "a different key derives a different identity",
            idA != CaptureCoordinator.observationIdentity(
                a.packageName,
                a.postTimeMs,
                CaptureCoordinator.sha256Hex(a.combined),
                ByteArray(32) { 0x5A },
            ),
        )
    }

    @Test
    fun sameMillisecondCollision_unrelatedLandingDoesNotRecoverLostRecord() =
        runBlocking {
            // Audit A05 regression: the lost record and the
            // unrelated record share package AND post millisecond
            // — under the old `<pkg>@<postTimeMs>` identity they
            // were the same identity, so the unrelated landing
            // would have falsely recovered the loss. Under the
            // observation identity it must not; only the lost
            // snapshot's own re-drop reconciles it. A landed
            // metadata row is also NOT a payment recovery: the
            // aggregate dropped-snapshot incident stays OPEN.
            val health = FakeCaptureHealthStore()
            coordinator = newCoordinator(healthStore = health)
            val lostSnap = snapshot(
                postTime = POST_TIME + 1_000L,
                text = "Pembayaran Rp111.000 berhasil",
            )
            val unrelatedSnap = snapshot(
                postTime = POST_TIME + 1_000L,
                text = "Pembayaran Rp222.000 berhasil",
            )
            val lostIdentity = keyedIdentity(lostSnap)
            val unrelatedIdentity = keyedIdentity(unrelatedSnap)
            assertTrue(lostIdentity != unrelatedIdentity)

            // Phase 1: the lost snapshot's overflow record is
            // LOST (the DB fails across the whole retry budget).
            var latch = blockExecutorWith(POST_TIME)
            try {
                coordinator.capture(lostSnap)
                coordinator.capture(snapshot(postTime = POST_TIME + 2_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 3_000L))
                captureLogDao.failNextInserts.set(Int.MAX_VALUE)
                coordinator.capture(snapshot(postTime = POST_TIME + 4_000L))
                awaitCondition("lost snapshot's overflow record given up") {
                    coordinator.counters().overflowRecordDropped == 1L
                }
                captureLogDao.failNextInserts.set(0)
                awaitCondition("lost incident recorded under the observation identity") {
                    health.incident(
                        CaptureIncidentCategory.OVERFLOW_RECORD_LOST, lostIdentity,
                    ) != null
                }
            } finally {
                captureLogDao.failNextInserts.set(0)
                latch.countDown()
            }
            awaitCondition("first queue drained") { legacyQueue.size == 4 }

            // Phase 2: the UNRELATED same-millisecond snapshot is
            // evicted and its overflow row LANDS.
            val latch2 = CountDownLatch(1)
            modeReaderLatch = latch2
            try {
                coordinator.capture(snapshot(postTime = POST_TIME + 100_000L))
                awaitCondition("second blocker staged") { eventDao.count() == 5 }
                coordinator.capture(unrelatedSnap)
                coordinator.capture(snapshot(postTime = POST_TIME + 102_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 103_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 104_000L))
                awaitCondition("unrelated overflow row persisted") {
                    overflowRows().any { it.postTimeMs == POST_TIME + 1_000L }
                }
                // The row is visible the moment the DAO insert
                // returns; the writer offers the recovery just
                // after. Await the status itself (the assertion is
                // unchanged) instead of racing a flush against
                // that offer.
                awaitCondition("DB component incident recovered by the landed insert") {
                    health.incident(CaptureIncidentCategory.DB_PERMANENT_FAILURE)
                        ?.optString("status") == CaptureIncidentStatus.RECOVERED
                }
                coordinator.flushHealthIncidents(5_000)
                assertEquals(
                    "the same-millisecond loss is NOT recovered by an unrelated landing",
                    CaptureIncidentStatus.OPEN,
                    health.incident(
                        CaptureIncidentCategory.OVERFLOW_RECORD_LOST, lostIdentity,
                    )?.optString("status"),
                )
                assertEquals(
                    "a landed metadata row is not a payment recovery",
                    CaptureIncidentStatus.OPEN,
                    health.incident(CaptureIncidentCategory.OVERFLOW_SNAPSHOT_DROPPED)
                        ?.optString("status"),
                )
                assertTrue(
                    coordinator.degradedState().unresolvedLosses.any {
                        it.category == CaptureIncidentCategory.OVERFLOW_RECORD_LOST &&
                            it.identity == lostIdentity
                    },
                )
            } finally {
                modeReaderLatch = null
                latch2.countDown()
            }
            awaitCondition("second queue drained") { legacyQueue.size == 8 }

            // Phase 3: the lost snapshot ITSELF is re-dropped and
            // its row lands — THAT reconciles its incident.
            val latch3 = CountDownLatch(1)
            modeReaderLatch = latch3
            try {
                coordinator.capture(snapshot(postTime = POST_TIME + 200_000L))
                awaitCondition("third blocker staged") { eventDao.count() == 9 }
                coordinator.capture(snapshot(postTime = POST_TIME + 201_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 202_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 203_000L))
                coordinator.capture(lostSnap)
                coordinator.capture(snapshot(postTime = POST_TIME + 204_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 205_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 206_000L))
                awaitCondition("re-dropped overflow row persisted") {
                    overflowRows().count { it.postTimeMs == POST_TIME + 1_000L } >= 2
                }
                awaitCondition("the lost snapshot's own landing reconciles its incident") {
                    health.incident(
                        CaptureIncidentCategory.OVERFLOW_RECORD_LOST, lostIdentity,
                    )?.optString("status") == CaptureIncidentStatus.RECOVERED
                }
                coordinator.flushHealthIncidents(5_000)
                assertEquals(
                    "the lost snapshot's own landing reconciles its incident",
                    CaptureIncidentStatus.RECOVERED,
                    health.incident(
                        CaptureIncidentCategory.OVERFLOW_RECORD_LOST, lostIdentity,
                    )?.optString("status"),
                )
            } finally {
                modeReaderLatch = null
                latch3.countDown()
            }
        }

    // --- A05 verification: key loss/rotation + legacy form ---
    //
    // The design states (docs/stage-d-capture-health.md, A05):
    // if the SecretVault key is lost or rotated, identities
    // persisted under the old key can no longer be re-derived,
    // so identity-keyed incidents from before the rotation
    // cannot be reconciled by a later rescan (they stay OPEN
    // until an operator disposition); identities persisted in
    // the pre-keying unkeyed form likewise never match a keyed
    // re-derivation. The two tests below prove exactly that at
    // system level, each with a same-derivation control leg
    // showing the incident DOES reconcile when the re-drop is
    // derived the way the incident was recorded.

    @Test
    fun keyRotation_redropUnderNewKeyDoesNotRecover_sameKeyControlDoes() =
        runBlocking {
            val health = FakeCaptureHealthStore()
            val keyB = ByteArray(32) { 0x5A }
            val lostSnap = snapshot(
                postTime = POST_TIME + 1_000L,
                text = "Pembayaran Rp133.000 berhasil",
            )
            fun identityUnder(key: ByteArray?): String =
                if (key != null) {
                    CaptureCoordinator.observationIdentity(
                        lostSnap.packageName,
                        lostSnap.postTimeMs,
                        CaptureCoordinator.sha256Hex(lostSnap.combined),
                        key,
                    )
                } else {
                    CaptureCoordinator.observationIdentity(lostSnap)
                }
            val identityA = identityUnder(TEST_OBSERVATION_KEY)
            assertTrue(identityA != identityUnder(keyB))

            // Phase 1 (key A): the snapshot's overflow record is
            // LOST; the incident is recorded under A's identity.
            coordinator = newCoordinator(healthStore = health)
            var latch = blockExecutorWith(POST_TIME)
            try {
                coordinator.capture(lostSnap)
                coordinator.capture(snapshot(postTime = POST_TIME + 2_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 3_000L))
                captureLogDao.failNextInserts.set(Int.MAX_VALUE)
                coordinator.capture(snapshot(postTime = POST_TIME + 4_000L))
                awaitCondition("overflow record given up under key A") {
                    coordinator.counters().overflowRecordDropped == 1L
                }
                captureLogDao.failNextInserts.set(0)
                awaitCondition("lost incident recorded under key A's identity") {
                    health.incident(
                        CaptureIncidentCategory.OVERFLOW_RECORD_LOST, identityA,
                    ) != null
                }
            } finally {
                captureLogDao.failNextInserts.set(0)
                latch.countDown()
            }
            awaitCondition("first queue drained") { legacyQueue.size == 4 }
            coordinator.flushHealthIncidents(5_000)
            coordinator.close()

            // Phase 2 (key B — the vault key was lost/rotated
            // across the restart): the SAME snapshot is re-dropped
            // and its overflow row LANDS. The landing proves the
            // database component works (its aggregate incident
            // recovers), but the identity it reconciles is B's
            // derivation, not A's — A's incident must stay OPEN.
            coordinator = newCoordinator(healthStore = health, observationKey = keyB)
            val latch2 = CountDownLatch(1)
            modeReaderLatch = latch2
            try {
                coordinator.capture(snapshot(postTime = POST_TIME + 100_000L))
                awaitCondition("second blocker staged") { eventDao.count() == 5 }
                coordinator.capture(lostSnap)
                coordinator.capture(snapshot(postTime = POST_TIME + 102_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 103_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 104_000L))
                awaitCondition("re-dropped overflow row persisted under key B") {
                    overflowRows().any { it.postTimeMs == POST_TIME + 1_000L }
                }
                awaitCondition("DB component incident recovered by the landed insert") {
                    health.incident(CaptureIncidentCategory.DB_PERMANENT_FAILURE)
                        ?.optString("status") == CaptureIncidentStatus.RECOVERED
                }
                coordinator.flushHealthIncidents(5_000)
                assertEquals(
                    "a pre-rotation incident is NOT reconciled by a landing under the new key",
                    CaptureIncidentStatus.OPEN,
                    health.incident(
                        CaptureIncidentCategory.OVERFLOW_RECORD_LOST, identityA,
                    )?.optString("status"),
                )
                assertTrue(
                    "the pre-rotation loss stays exposed as unresolved",
                    coordinator.degradedState().unresolvedLosses.any {
                        it.category == CaptureIncidentCategory.OVERFLOW_RECORD_LOST &&
                            it.identity == identityA
                    },
                )
            } finally {
                modeReaderLatch = null
                latch2.countDown()
            }
            awaitCondition("second queue drained") { legacyQueue.size == 8 }
            coordinator.flushHealthIncidents(5_000)
            coordinator.close()

            // Phase 3 (control — key A again, e.g. the vault key
            // is restored from backup): the same re-drop now
            // derives A's identity, and THAT reconciles it. The
            // only variable across phases 2 and 3 is the key.
            coordinator = newCoordinator(healthStore = health)
            val latch3 = CountDownLatch(1)
            modeReaderLatch = latch3
            try {
                coordinator.capture(snapshot(postTime = POST_TIME + 200_000L))
                awaitCondition("third blocker staged") { eventDao.count() == 9 }
                coordinator.capture(snapshot(postTime = POST_TIME + 201_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 202_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 203_000L))
                coordinator.capture(lostSnap)
                coordinator.capture(snapshot(postTime = POST_TIME + 204_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 205_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 206_000L))
                awaitCondition("control re-drop persisted") {
                    overflowRows().count { it.postTimeMs == POST_TIME + 1_000L } >= 2
                }
                awaitCondition("the same-key landing reconciles the incident") {
                    health.incident(
                        CaptureIncidentCategory.OVERFLOW_RECORD_LOST, identityA,
                    )?.optString("status") == CaptureIncidentStatus.RECOVERED
                }
                coordinator.flushHealthIncidents(5_000)
                assertEquals(
                    "the same-key landing reconciles the incident",
                    CaptureIncidentStatus.RECOVERED,
                    health.incident(
                        CaptureIncidentCategory.OVERFLOW_RECORD_LOST, identityA,
                    )?.optString("status"),
                )
            } finally {
                modeReaderLatch = null
                latch3.countDown()
            }
        }

    @Test
    fun legacyUnkeyedIncident_keyedRedropDoesNotRecover_unkeyedControlDoes() =
        runBlocking {
            val health = FakeCaptureHealthStore()
            val lostSnap = snapshot(
                postTime = POST_TIME + 1_000L,
                text = "Pembayaran Rp144.000 berhasil",
            )
            // The pre-keying form: plain SHA-256, no key.
            val legacyIdentity = CaptureCoordinator.observationIdentity(lostSnap)
            assertTrue(
                legacyIdentity != CaptureCoordinator.observationIdentity(
                    lostSnap.packageName,
                    lostSnap.postTimeMs,
                    CaptureCoordinator.sha256Hex(lostSnap.combined),
                    TEST_OBSERVATION_KEY,
                ),
            )

            // Phase 1 (no key wired — the pre-keying build, or a
            // vault that could not persist a key): the record is
            // LOST and the incident is recorded under the UNKEYED
            // identity.
            coordinator = newCoordinator(healthStore = health, observationKey = null)
            var latch = blockExecutorWith(POST_TIME)
            try {
                coordinator.capture(lostSnap)
                coordinator.capture(snapshot(postTime = POST_TIME + 2_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 3_000L))
                captureLogDao.failNextInserts.set(Int.MAX_VALUE)
                coordinator.capture(snapshot(postTime = POST_TIME + 4_000L))
                awaitCondition("overflow record given up under the unkeyed form") {
                    coordinator.counters().overflowRecordDropped == 1L
                }
                captureLogDao.failNextInserts.set(0)
                awaitCondition("lost incident recorded under the unkeyed identity") {
                    health.incident(
                        CaptureIncidentCategory.OVERFLOW_RECORD_LOST, legacyIdentity,
                    ) != null
                }
            } finally {
                captureLogDao.failNextInserts.set(0)
                latch.countDown()
            }
            awaitCondition("first queue drained") { legacyQueue.size == 4 }
            coordinator.flushHealthIncidents(5_000)
            coordinator.close()

            // Phase 2 (keyed successor — production today): the
            // same snapshot is re-dropped and its row LANDS, but
            // the landing reconciles only the KEYED derivation;
            // the legacy incident must stay OPEN. There is no
            // silent migration of unkeyed identities.
            coordinator = newCoordinator(healthStore = health)
            val latch2 = CountDownLatch(1)
            modeReaderLatch = latch2
            try {
                coordinator.capture(snapshot(postTime = POST_TIME + 100_000L))
                awaitCondition("second blocker staged") { eventDao.count() == 5 }
                coordinator.capture(lostSnap)
                coordinator.capture(snapshot(postTime = POST_TIME + 102_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 103_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 104_000L))
                awaitCondition("re-dropped overflow row persisted under the key") {
                    overflowRows().any { it.postTimeMs == POST_TIME + 1_000L }
                }
                awaitCondition("DB component incident recovered by the landed insert") {
                    health.incident(CaptureIncidentCategory.DB_PERMANENT_FAILURE)
                        ?.optString("status") == CaptureIncidentStatus.RECOVERED
                }
                coordinator.flushHealthIncidents(5_000)
                assertEquals(
                    "a legacy unkeyed incident is NOT reconciled by a keyed landing",
                    CaptureIncidentStatus.OPEN,
                    health.incident(
                        CaptureIncidentCategory.OVERFLOW_RECORD_LOST, legacyIdentity,
                    )?.optString("status"),
                )
                assertTrue(
                    "the legacy loss stays exposed as unresolved",
                    coordinator.degradedState().unresolvedLosses.any {
                        it.category == CaptureIncidentCategory.OVERFLOW_RECORD_LOST &&
                            it.identity == legacyIdentity
                    },
                )
            } finally {
                modeReaderLatch = null
                latch2.countDown()
            }
            awaitCondition("second queue drained") { legacyQueue.size == 8 }
            coordinator.flushHealthIncidents(5_000)
            coordinator.close()

            // Phase 3 (control — unkeyed derivation again): the
            // re-drop derives the legacy identity and reconciles
            // it, proving the incident was recoverable all along
            // under its own derivation and only the derivation
            // changed.
            coordinator = newCoordinator(healthStore = health, observationKey = null)
            val latch3 = CountDownLatch(1)
            modeReaderLatch = latch3
            try {
                coordinator.capture(snapshot(postTime = POST_TIME + 200_000L))
                awaitCondition("third blocker staged") { eventDao.count() == 9 }
                coordinator.capture(snapshot(postTime = POST_TIME + 201_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 202_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 203_000L))
                coordinator.capture(lostSnap)
                coordinator.capture(snapshot(postTime = POST_TIME + 204_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 205_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 206_000L))
                awaitCondition("control re-drop persisted") {
                    overflowRows().count { it.postTimeMs == POST_TIME + 1_000L } >= 2
                }
                awaitCondition("the unkeyed landing reconciles the legacy incident") {
                    health.incident(
                        CaptureIncidentCategory.OVERFLOW_RECORD_LOST, legacyIdentity,
                    )?.optString("status") == CaptureIncidentStatus.RECOVERED
                }
                coordinator.flushHealthIncidents(5_000)
                assertEquals(
                    "the unkeyed landing reconciles the legacy incident",
                    CaptureIncidentStatus.RECOVERED,
                    health.incident(
                        CaptureIncidentCategory.OVERFLOW_RECORD_LOST, legacyIdentity,
                    )?.optString("status"),
                )
            } finally {
                modeReaderLatch = null
                latch3.countDown()
            }
        }

    @Test
    fun preDurableLoss_exposedAsUnknownLossAfterRestart_exactCount() = runBlocking {
        // Audit A06: incidents offered while the health document
        // can never be written (the unit stand-in for a process
        // dying before the durable boundary) must not vanish:
        // the offer journal survives, and the next coordinator
        // exposes the exact gap as one UNKNOWN_LOSS incident.
        val health = FakeCaptureHealthStore()
        health.failDocWrites = true
        coordinator = newCoordinator(healthStore = health)
        val latch = blockExecutorWith(POST_TIME)
        try {
            coordinator.capture(snapshot(postTime = POST_TIME + 1_000L))
            coordinator.capture(snapshot(postTime = POST_TIME + 2_000L))
            coordinator.capture(snapshot(postTime = POST_TIME + 3_000L))
            captureLogDao.failNextInserts.set(Int.MAX_VALUE)
            coordinator.capture(snapshot(postTime = POST_TIME + 4_000L))
            awaitCondition("overflow record given up behind the failing store") {
                coordinator.counters().overflowRecordDropped == 1L
            }
            // Give the health writer time to attempt (and fail)
            // its durable writes for every offered incident.
            Thread.sleep(1_500)
        } finally {
            captureLogDao.failNextInserts.set(0)
            latch.countDown()
        }
        coordinator.close()
        val journal = JSONObject(health.journal ?: "{}")
        val offered = journal.optLong("offered", 0L)
        val dropped = journal.optLong("dropped", 0L)
        assertTrue("incidents were offered and journaled", offered >= 3L)
        assertEquals("the document never became durable", null, health.doc)

        health.failDocWrites = false
        val successor = newCoordinator(healthStore = health)
        try {
            awaitCondition("unknown loss exposed after restart") {
                health.incident(CaptureIncidentCategory.UNKNOWN_LOSS) != null
            }
            assertEquals(
                "the exposed count is exact: offered - dropped - applied(0)",
                offered - dropped,
                health.incident(CaptureIncidentCategory.UNKNOWN_LOSS)
                    ?.optLong("count"),
            )
            assertTrue(
                "operator-visible through the successor's degraded state",
                successor.degradedState().persistentIncidents.any {
                    it.category == CaptureIncidentCategory.UNKNOWN_LOSS &&
                        it.status == CaptureIncidentStatus.OPEN
                },
            )
        } finally {
            runCatching { successor.close() }
        }
    }

    @Test
    fun queueSaturation_dropsAreJournaled_noUnknownLossAfterRestart() = runBlocking {
        // Audit A06, saturation: with the health writer stuck
        // inside a durable write, offers overflow the bounded
        // queue. Those drops are journaled as known-dropped at
        // the moment they happen — so after a clean drain and
        // close, the next start sees NO unknown loss: every
        // offer is either applied or accounted as dropped.
        val health = FakeCaptureHealthStore()
        val gate = CountDownLatch(1)
        health.healthWriteBlockLatch = gate
        coordinator = newCoordinator(healthStore = health)
        val latch = blockExecutorWith(POST_TIME)
        try {
            // One eviction first: its incident offer is what the
            // health writer picks up and parks inside the gated
            // durable write.
            coordinator.capture(snapshot(postTime = POST_TIME + 1_000L))
            coordinator.capture(snapshot(postTime = POST_TIME + 2_000L))
            coordinator.capture(snapshot(postTime = POST_TIME + 3_000L))
            coordinator.capture(snapshot(postTime = POST_TIME + 4_000L))
            awaitCondition("health writer stuck inside its first durable write") {
                health.healthWriteEntered.get() >= 1
            }
            // Each further eviction offers at least one incident;
            // drive far past the bounded queue (100) while the
            // writer is stuck.
            for (i in 5..140) {
                coordinator.capture(
                    snapshot(postTime = POST_TIME + i * 1_000L),
                )
            }
            awaitCondition("queue saturation dropped offers in process") {
                coordinator.counters().healthIncidentsDropped > 0L
            }
            val journal = JSONObject(health.journal ?: "{}")
            assertTrue(
                "saturation drops are journaled as known-dropped",
                journal.optLong("dropped", 0L) > 0L,
            )
        } finally {
            gate.countDown()
            health.healthWriteBlockLatch = null
            latch.countDown()
        }
        coordinator.close()
        awaitCondition("every offer applied or accounted as dropped", 15_000L) {
            val j = JSONObject(health.journal ?: "{}")
            val d = JSONObject(health.doc ?: "{}")
            j.optLong("offered", 0L) - j.optLong("dropped", 0L) ==
                d.optLong("applied_count", 0L)
        }
        val journal = JSONObject(health.journal ?: "{}")
        val doc = JSONObject(health.doc ?: "{}")
        assertEquals(
            "every offer is applied or accounted as dropped",
            journal.optLong("offered", 0L) - journal.optLong("dropped", 0L),
            doc.optLong("applied_count", 0L),
        )
        val successor = newCoordinator(healthStore = health)
        try {
            // The successor's reconciliation runs before its
            // first flush returns; after it, a gap would be
            // recorded — there must be none.
            successor.flushHealthIncidents(5_000)
            assertEquals(
                "no unknown loss after a fully accounted life",
                null, health.incident(CaptureIncidentCategory.UNKNOWN_LOSS),
            )
        } finally {
            runCatching { successor.close() }
        }
    }

    // --- Audit 7237720579: A03 tri-state liveness, lifecycle
    // schema + publish fallback; A05 keyed identities; A06
    // journal latency / meaning / cross-instance exactness ---

    @Test
    fun processLiveness_triState_realProc() {
        // Directly against the production /proc source (the
        // unit tests run on a Linux JVM, so /proc is real):
        // this process with its exact identity is ALIVE; a pid
        // that cannot exist is DEAD (positive absence); this
        // pid with a different start time is DEAD (PID reuse);
        // an invalid identity is UNKNOWN — never a death proof.
        val self = CaptureProcessIdentitySource.current()
        assertTrue(self.pid > 0)
        assertEquals(
            ProcessLiveness.ALIVE,
            CaptureProcessIdentitySource.liveness(self),
        )
        assertEquals(
            ProcessLiveness.DEAD,
            CaptureProcessIdentitySource.liveness(
                CaptureProcessIdentity(999_999_999, 1L),
            ),
        )
        assertEquals(
            ProcessLiveness.DEAD,
            CaptureProcessIdentitySource.liveness(
                CaptureProcessIdentity(self.pid, self.startTicks + 1),
            ),
        )
        assertEquals(
            ProcessLiveness.UNKNOWN,
            CaptureProcessIdentitySource.liveness(
                CaptureProcessIdentity(0, 0),
            ),
        )
        assertEquals(
            ProcessLiveness.UNKNOWN,
            CaptureProcessIdentitySource.liveness(
                CaptureProcessIdentity(-3, 10L),
            ),
        )
    }

    @Test
    fun livenessUnknown_predecessorFenceRetained_successorWaitsUntilProvenDead() =
        runBlocking {
            // Audit 7237720579 (A03 residual): an injected /proc
            // read failure (permission / I/O / visibility)
            // reports UNKNOWN — the fence is RETAINED, the
            // record is untouched, and the successor waits.
            // Only a positively proven DEAD clears it.
            val health = FakeCaptureHealthStore()
            val predecessor = CaptureProcessIdentity(7777, 222L)
            val seeded = health.lifecycleFence("predecessor-instance", predecessor)
            health.seedLifecycle(seeded)
            health.livenessOverrides[predecessor] = ProcessLiveness.UNKNOWN
            coordinator = newCoordinator(healthStore = health)
            val eventsBefore = eventDao.count()
            assertEquals(
                CaptureCoordinator.CaptureReceipt.QUEUED,
                coordinator.capture(snapshot(postTime = POST_TIME + 9_000L)),
            )
            Thread.sleep(800)
            assertEquals(
                "successor must not stage while liveness is UNKNOWN",
                eventsBefore, eventDao.count(),
            )
            assertTrue(coordinator.degradedState().successorFenced)
            assertEquals(
                "fence record retained byte-for-byte under UNKNOWN",
                seeded, health.lifecycle,
            )
            // Proof of death arrives: the fence clears and the
            // successor proceeds.
            health.livenessOverrides[predecessor] = ProcessLiveness.DEAD
            awaitCondition("fence cleared on proven death") {
                !health.fenceActive()
            }
            awaitCondition("successor processed after proven death") {
                eventDao.count() == eventsBefore + 1
            }
        }

    @Test
    fun lifecycleSchemaInvalid_successorWaits_recordPreserved() = runBlocking {
        // Audit 7237720579 (A03 residual): a lifecycle record
        // that PARSES as JSON but violates the schema (wrong
        // types, missing fields) is corrupt evidence — the
        // successor waits fail-safe and the record is preserved
        // byte-for-byte, never overwritten, never cleared.
        val health = FakeCaptureHealthStore()
        val broken = JSONObject().apply {
            put("version", "satu")
            put("active", true)
            put("owner", 42)
        }.toString()
        health.seedLifecycle(broken)
        coordinator = newCoordinator(healthStore = health)
        val eventsBefore = eventDao.count()
        assertEquals(
            CaptureCoordinator.CaptureReceipt.QUEUED,
            coordinator.capture(snapshot(postTime = POST_TIME + 9_000L)),
        )
        Thread.sleep(800)
        assertEquals(
            "successor must not stage on a schema-invalid fence",
            eventsBefore, eventDao.count(),
        )
        assertTrue(coordinator.degradedState().successorFenced)
        assertEquals(
            "schema-invalid record preserved byte-for-byte",
            broken, health.lifecycle,
        )
    }

    @Test
    fun lifecycleWriteFailure_fenceFallsBackToHealthDocument_successorWaits() =
        runBlocking {
            // Audit 7237720579 (A03 residual): when the
            // lifecycle WRITE channel itself fails at publish
            // time, the fence must not vanish — a vanished fence
            // would let a successor run alongside live
            // predecessor threads. The publish falls back to the
            // health document's fence (the channel successors
            // adopt from when no lifecycle record binds them),
            // and the successor waits until the predecessor's
            // writer actually exits.
            val health = FakeCaptureHealthStore()
            coordinator = newCoordinator(healthStore = health)
            val latch = blockExecutorWith(POST_TIME)
            val writerLatch = CountDownLatch(1)
            try {
                awaitCondition("blocker capture-log row written") {
                    store.captureLog.values.any {
                        it.outcome == CaptureOutcome.CAPTURED
                    }
                }
                for (i in 1..3) {
                    coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
                }
                captureLogDao.insertBlockLatch = writerLatch
                coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
                awaitCondition("writer stuck inside the overflow insert") {
                    captureLogDao.insertEntered.get() >= 1
                }
                health.failLifecycleWrites = true
                coordinator.close()
                assertTrue(
                    "stuck writer outlived close()",
                    coordinator.isOverflowWriterAlive(),
                )
                assertFalse(
                    "the lifecycle channel carries no fence (its writes failed)",
                    JSONObject(health.lifecycle ?: "{}").optBoolean("active"),
                )
                assertTrue(
                    "fence fell back to the health document",
                    health.fenceActive(),
                )
                val eventsBefore = eventDao.count()
                val successor = newCoordinator(healthStore = health)
                try {
                    assertEquals(
                        CaptureCoordinator.CaptureReceipt.QUEUED,
                        successor.capture(
                            snapshot(postTime = POST_TIME + 9_000L),
                        ),
                    )
                    Thread.sleep(800)
                    assertEquals(
                        "successor must not stage while the fallback fence stands",
                        eventsBefore, eventDao.count(),
                    )
                    health.failLifecycleWrites = false
                    writerLatch.countDown()
                    awaitCondition("fallback fence cleared after writer exit") {
                        !health.fenceActive()
                    }
                    awaitCondition("successor processed after fallback fence cleared") {
                        eventDao.count() == eventsBefore + 1
                    }
                } finally {
                    runCatching { successor.close() }
                }
            } finally {
                captureLogDao.insertBlockLatch = null
                writerLatch.countDown()
                latch.countDown()
            }
        }

    @Test
    fun lifecycleAndDocumentWriteFailure_publishFailureSurfacedNotSilent() =
        runBlocking {
            // Audit 7237720579 (A03 residual), the hard corner:
            // BOTH fence channels fail at publish time (lifecycle
            // writes down AND health-document writes down) while
            // a predecessor thread outlives close. No fence can
            // be recorded anywhere — that residual is
            // unavoidable — but it must be VISIBLE: the degraded
            // state names the failed publish, and the failure is
            // counted, never silent.
            val health = FakeCaptureHealthStore()
            coordinator = newCoordinator(healthStore = health)
            val latch = blockExecutorWith(POST_TIME)
            val writerLatch = CountDownLatch(1)
            try {
                awaitCondition("blocker capture-log row written") {
                    store.captureLog.values.any {
                        it.outcome == CaptureOutcome.CAPTURED
                    }
                }
                for (i in 1..3) {
                    coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
                }
                captureLogDao.insertBlockLatch = writerLatch
                coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
                awaitCondition("writer stuck inside the overflow insert") {
                    captureLogDao.insertEntered.get() >= 1
                }
                health.failLifecycleWrites = true
                health.failDocWrites = true
                coordinator.close()
                assertTrue(
                    "stuck writer outlived close()",
                    coordinator.isOverflowWriterAlive(),
                )
                assertFalse(
                    "no fence could be recorded on either channel",
                    health.fenceActive(),
                )
                assertTrue(
                    "the failed publish is surfaced in the degraded state",
                    coordinator.degradedState().reasons.any {
                        it.contains("fence_publish_failed")
                    },
                )
            } finally {
                captureLogDao.insertBlockLatch = null
                writerLatch.countDown()
                latch.countDown()
            }
        }

    @Test
    fun preConsentLoss_persistsOnlyKeyedIdentity_noUnkeyedFingerprint() =
        runBlocking {
            // Audit 7237720579 (A05/A06 regression): a lost
            // record for a low-entropy, OTP-only, pre-consent
            // snapshot persists ONLY the keyed (HMAC) observation
            // identity. The unkeyed derivation of the TRUE text
            // must NOT match the stored identity (a correct
            // offline guess cannot be verified without the key),
            // and neither the unkeyed text hash nor the raw OTP
            // may appear anywhere in the persisted document.
            val health = FakeCaptureHealthStore()
            coordinator = newCoordinator(healthStore = health)
            val otpSnap = snapshot(
                postTime = POST_TIME + 1_000L,
                title = "Kode verifikasi",
                text = "Kode OTP Anda 482916. Jangan bagikan ke siapa pun.",
            )
            var latch = blockExecutorWith(POST_TIME)
            try {
                coordinator.capture(otpSnap)
                coordinator.capture(snapshot(postTime = POST_TIME + 2_000L))
                coordinator.capture(snapshot(postTime = POST_TIME + 3_000L))
                captureLogDao.failNextInserts.set(Int.MAX_VALUE)
                coordinator.capture(snapshot(postTime = POST_TIME + 4_000L))
                awaitCondition("OTP snapshot's overflow record given up") {
                    coordinator.counters().overflowRecordDropped == 1L
                }
                captureLogDao.failNextInserts.set(0)
                awaitCondition("lost incident recorded under the keyed identity") {
                    health.incident(
                        CaptureIncidentCategory.OVERFLOW_RECORD_LOST,
                        keyedIdentity(otpSnap),
                    ) != null
                }
            } finally {
                captureLogDao.failNextInserts.set(0)
                latch.countDown()
            }
            val docRaw = health.doc ?: error("health document missing")
            assertFalse(
                "no unkeyed hash of the raw text is persisted",
                docRaw.contains(CaptureCoordinator.sha256Hex(otpSnap.combined)),
            )
            assertFalse(
                "the unkeyed observation identity is not persisted",
                docRaw.contains(CaptureCoordinator.observationIdentity(otpSnap)),
            )
            assertFalse("no raw OTP is persisted", docRaw.contains("482916"))
            assertTrue(
                "the stored identity is the keyed derivation",
                docRaw.contains(keyedIdentity(otpSnap)),
            )
        }

    @Test
    fun journalLatency_captureBoundedUnderSlowJournal_saturation() = runBlocking {
        // Audit 7237720579 (A06(a)): with the journal store
        // artificially slow (3 s per write) and the capture
        // queue saturated, the capture() call that drops a
        // snapshot — and thereby offers a health incident —
        // returns within the declared bound (at most two
        // JOURNAL_WRITE_BOUND_MS waits), NOT after the 3 s
        // write. The lag is counted, and once the store heals
        // the journal catches up exactly: a successor finds no
        // UNKNOWN_LOSS.
        val health = FakeCaptureHealthStore()
        health.journalWriteDelayMs = 3_000
        coordinator = newCoordinator(healthStore = health)
        val latch = blockExecutorWith(POST_TIME)
        try {
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            val started = System.currentTimeMillis()
            coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
            val elapsed = System.currentTimeMillis() - started
            assertTrue(
                "capture() bounded under a 3s journal write (was ${elapsed}ms)",
                elapsed < 2_000,
            )
            assertEquals(1, coordinator.counters().droppedOverflow)
            awaitCondition("journal lag counted") {
                coordinator.counters().healthJournalTimeouts >= 1
            }
        } finally {
            latch.countDown()
        }
        health.journalWriteDelayMs = 0
        coordinator.close()
        awaitCondition("journal caught up after the store healed") {
            val j = JSONObject(health.journal ?: "{}")
            val d = JSONObject(health.doc ?: "{}")
            j.optLong("offered", 0L) - j.optLong("dropped", 0L) ==
                d.optLong("applied_count", 0L)
        }
        val successor = newCoordinator(healthStore = health)
        try {
            successor.flushHealthIncidents(5_000)
            assertEquals(
                "no unknown loss once the journal caught up",
                null, health.incident(CaptureIncidentCategory.UNKNOWN_LOSS),
            )
        } finally {
            runCatching { successor.close() }
        }
    }

    @Test
    fun overlappingInstances_journalTotalsExact_noUnknownLoss() = runBlocking {
        // Audit 7237720579 (A06(c)): two coordinators alive at
        // the SAME time over one store (predecessor still
        // draining while its successor runs) offer incidents
        // concurrently. Journal writes are delta
        // read-modify-writes under the store lock, so the
        // totals reconcile EXACTLY across instances — the old
        // absolute per-instance writes could overwrite each
        // other. A third coordinator must find no gap.
        val health = FakeCaptureHealthStore()
        val a = newCoordinator(healthStore = health)
        val b = newCoordinator(healthStore = health)
        val latch = CountDownLatch(1)
        modeReaderLatch = latch
        try {
            a.capture(snapshot(postTime = POST_TIME))
            b.capture(snapshot(postTime = POST_TIME + 100_000L))
            awaitCondition("both blockers staged") { eventDao.count() == 2 }
            for (i in 1..10) {
                a.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            for (i in 1..10) {
                b.capture(snapshot(postTime = POST_TIME + 100_000L + i * 1_000L))
            }
            assertEquals(7, a.counters().droppedOverflow)
            assertEquals(7, b.counters().droppedOverflow)
            a.flushHealthIncidents(10_000)
            b.flushHealthIncidents(10_000)
        } finally {
            modeReaderLatch = null
            latch.countDown()
            runCatching { a.close() }
            runCatching { b.close() }
        }
        awaitCondition("journal reconciles exactly across overlapping instances") {
            val j = JSONObject(health.journal ?: "{}")
            val d = JSONObject(health.doc ?: "{}")
            d.optLong("applied_count", 0L) >= 14L &&
                j.optLong("offered", 0L) - j.optLong("dropped", 0L) ==
                d.optLong("applied_count", 0L)
        }
        val third = newCoordinator(healthStore = health)
        try {
            third.flushHealthIncidents(5_000)
            assertEquals(
                "no unknown loss across overlapping instances",
                null, health.incident(CaptureIncidentCategory.UNKNOWN_LOSS),
            )
        } finally {
            runCatching { third.close() }
        }
    }

    @Test
    fun recoverOps_doNotInflateJournalGap() = runBlocking {
        // Audit 7237720579 (A06(b)): recover operations are
        // maintenance — they must move NEITHER the journal's
        // offered counter NOR the document's applied_count.
        // Phase 1 loses a record (RECORD offers land); phase 2
        // lands an unrelated record, which recovers the DB
        // component incident: exactly ONE new RECORD offer (the
        // phase-2 eviction itself) may appear — the recovery
        // adds none.
        val health = FakeCaptureHealthStore()
        coordinator = newCoordinator(healthStore = health)
        var latch = blockExecutorWith(POST_TIME)
        try {
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            captureLogDao.failNextInserts.set(Int.MAX_VALUE)
            coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
            awaitCondition("overflow record given up") {
                coordinator.counters().overflowRecordDropped == 1L
            }
            captureLogDao.failNextInserts.set(0)
            awaitCondition("lost incident recorded") {
                health.incident(CaptureIncidentCategory.OVERFLOW_RECORD_LOST) != null
            }
        } finally {
            captureLogDao.failNextInserts.set(0)
            latch.countDown()
        }
        awaitCondition("first queue drained") { legacyQueue.size == 4 }
        coordinator.flushHealthIncidents(5_000)
        val offeredBefore = JSONObject(health.journal ?: "{}")
            .optLong("offered", 0L)
        val appliedBefore = JSONObject(health.doc ?: "{}")
            .optLong("applied_count", 0L)
        assertTrue("phase 1 journaled its records", offeredBefore > 0)

        val latch2 = CountDownLatch(1)
        modeReaderLatch = latch2
        try {
            coordinator.capture(snapshot(postTime = POST_TIME + 100_000L))
            awaitCondition("second blocker staged") { eventDao.count() == 5 }
            for (i in 1..3) {
                coordinator.capture(
                    snapshot(postTime = POST_TIME + 100_000L + i * 1_000L),
                )
            }
            coordinator.capture(snapshot(postTime = POST_TIME + 104_000L))
            awaitCondition("unrelated overflow row persisted") {
                overflowRows().any { it.postTimeMs == POST_TIME + 101_000L }
            }
            coordinator.flushHealthIncidents(5_000)
            assertEquals(
                "the DB component incident recovered",
                CaptureIncidentStatus.RECOVERED,
                health.incident(CaptureIncidentCategory.DB_PERMANENT_FAILURE)
                    ?.optString("status"),
            )
        } finally {
            modeReaderLatch = null
            latch2.countDown()
        }
        val offeredAfter = JSONObject(health.journal ?: "{}")
            .optLong("offered", 0L)
        val appliedAfter = JSONObject(health.doc ?: "{}")
            .optLong("applied_count", 0L)
        assertEquals(
            "only the phase-2 eviction's RECORD offer was journaled; " +
                "the recovery journaled nothing",
            offeredBefore + 1, offeredAfter,
        )
        assertEquals(
            "applied_count likewise counts records only",
            appliedBefore + 1, appliedAfter,
        )
    }

    // --- Audit 7239229553: A03 authoritative ownership +
    // corroborated /proc death proof; A06 per-callback journal
    // budget + per-instance reconciliation ---

    /** A minimal parseable `/proc/<pid>/stat` body for a fake proc root. */
    private fun fakeProcStat(pid: Int, startTicks: Long): String =
        "$pid (fake) S " + (1..18).joinToString(" ") { "0" } +
            " $startTicks 0"

    @Test
    fun processLiveness_fakeProcRoot_absenceMustBeCorroborated() {
        // Audit 7239229553 (A03): a single negative probe
        // (File.exists()-style) is not death proof. Against a
        // FAKE proc root — a real directory tree on disk, not
        // an injected enum:
        // - a pid whose directory is entirely absent, with the
        //   root listable, is DEAD (absence corroborated by a
        //   root listing plus a second ENOENT read);
        // - a pid whose DIRECTORY exists but whose stat is
        //   missing is UNKNOWN (the subject is there; its stat
        //   is not — visibility/race, not death);
        // - a stat path that is a DIRECTORY is UNKNOWN (an I/O
        //   error, not absence);
        // - an unlistable proc root is UNKNOWN (our own view
        //   cannot even be established);
        // - a present stat decides by start time: match ALIVE,
        //   mismatch DEAD (PID reuse).
        val root = java.nio.file.Files.createTempDirectory("fakeproc")
        try {
            val selfDir = root.resolve("self")
            java.nio.file.Files.createDirectories(selfDir)
            java.nio.file.Files.write(
                selfDir.resolve("stat"),
                fakeProcStat(4242, 111L).toByteArray(),
            )
            val target = CaptureProcessIdentity(777, 55L)
            assertEquals(
                "corroborated absence is DEAD",
                ProcessLiveness.DEAD,
                CaptureProcessIdentitySource.liveness(target, root.toString()),
            )
            val dirOnly = root.resolve("777")
            java.nio.file.Files.createDirectories(dirOnly)
            assertEquals(
                "directory present, stat missing: UNKNOWN, not death",
                ProcessLiveness.UNKNOWN,
                CaptureProcessIdentitySource.liveness(target, root.toString()),
            )
            java.nio.file.Files.createDirectories(dirOnly.resolve("stat"))
            assertEquals(
                "stat unreadable (it is a directory): UNKNOWN",
                ProcessLiveness.UNKNOWN,
                CaptureProcessIdentitySource.liveness(target, root.toString()),
            )
            java.nio.file.Files.delete(dirOnly.resolve("stat"))
            java.nio.file.Files.write(
                dirOnly.resolve("stat"),
                fakeProcStat(777, 55L).toByteArray(),
            )
            assertEquals(
                "matching start: ALIVE",
                ProcessLiveness.ALIVE,
                CaptureProcessIdentitySource.liveness(target, root.toString()),
            )
            assertEquals(
                "different start: DEAD (PID reuse)",
                ProcessLiveness.DEAD,
                CaptureProcessIdentitySource.liveness(
                    CaptureProcessIdentity(777, 56L), root.toString(),
                ),
            )
            assertEquals(
                "missing proc root: UNKNOWN (no trustworthy view)",
                ProcessLiveness.UNKNOWN,
                CaptureProcessIdentitySource.liveness(
                    target, root.resolve("nope").toString(),
                ),
            )
        } finally {
            root.toFile().deleteRecursively()
        }
    }

    @Test
    fun processLiveness_fakeProcRoot_permissionDeniedIsUnknown() {
        // A stat file that exists but denies the read (EACCES)
        // is UNKNOWN — never death. Skipped where the test runs
        // as root, because root reads through permission bits
        // and the denial cannot be staged.
        val root = java.nio.file.Files.createTempDirectory("fakeproc")
        try {
            val selfDir = root.resolve("self")
            java.nio.file.Files.createDirectories(selfDir)
            java.nio.file.Files.write(
                selfDir.resolve("stat"),
                fakeProcStat(4242, 111L).toByteArray(),
            )
            val dir = root.resolve("888")
            java.nio.file.Files.createDirectories(dir)
            val statPath = dir.resolve("stat")
            java.nio.file.Files.write(
                statPath, fakeProcStat(888, 9L).toByteArray(),
            )
            val statFile = java.io.File(statPath.toUri())
            statFile.setReadable(false, false)
            org.junit.Assume.assumeTrue(
                "chmod denial must actually deny this user",
                !statFile.canRead(),
            )
            assertEquals(
                "permission-denied stat: UNKNOWN, fence-safe",
                ProcessLiveness.UNKNOWN,
                CaptureProcessIdentitySource.liveness(
                    CaptureProcessIdentity(888, 9L), root.toString(),
                ),
            )
        } finally {
            root.toFile().deleteRecursively()
        }
    }

    @Test
    fun dualWriteFailure_livePredecessorClaim_successorCannotWorkUntilThreadsExit() =
        runBlocking {
            // Audit 7239229553 (A03), the acceptance the
            // previous round missed: BOTH durable fence
            // channels fail at publish time while a predecessor
            // thread outlives close. Logging/degraded state is
            // not exclusion — exclusion now comes from the
            // process-wide authoritative ownership claim, which
            // lives in process memory and does not depend on
            // the failing store. The successor ATTEMPTS work
            // and provably cannot stage; once the predecessor's
            // threads actually exit, the claim is released and
            // the successor proceeds.
            val health = FakeCaptureHealthStore()
            coordinator = newCoordinator(healthStore = health)
            val latch = blockExecutorWith(POST_TIME)
            val writerLatch = CountDownLatch(1)
            try {
                awaitCondition("blocker capture-log row written") {
                    store.captureLog.values.any {
                        it.outcome == CaptureOutcome.CAPTURED
                    }
                }
                for (i in 1..3) {
                    coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
                }
                captureLogDao.insertBlockLatch = writerLatch
                coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
                awaitCondition("writer stuck inside the overflow insert") {
                    captureLogDao.insertEntered.get() >= 1
                }
                health.failLifecycleWrites = true
                health.failDocWrites = true
                coordinator.close()
                assertTrue(
                    "stuck writer outlived close()",
                    coordinator.isOverflowWriterAlive(),
                )
                assertFalse(
                    "no durable fence exists on either channel",
                    health.fenceActive(),
                )
                assertTrue(
                    "the failed durable publish is still surfaced",
                    coordinator.degradedState().reasons.any {
                        it.contains("fence_publish_failed")
                    },
                )
                val eventsBefore = eventDao.count()
                val successor = newCoordinator(healthStore = health)
                try {
                    assertEquals(
                        CaptureCoordinator.CaptureReceipt.QUEUED,
                        successor.capture(
                            snapshot(postTime = POST_TIME + 9_000L),
                        ),
                    )
                    Thread.sleep(800)
                    assertEquals(
                        "successor must not stage while the ownership " +
                            "claim stands (dual write failure is not a gap)",
                        eventsBefore, eventDao.count(),
                    )
                    assertTrue(
                        "successor reports itself fenced by the claim",
                        successor.degradedState().successorFenced,
                    )
                    writerLatch.countDown()
                    awaitCondition(
                        "successor proceeds once the predecessor's " +
                            "threads exited and released the claim",
                    ) {
                        eventDao.count() == eventsBefore + 1
                    }
                } finally {
                    runCatching { successor.close() }
                }
            } finally {
                captureLogDao.insertBlockLatch = null
                writerLatch.countDown()
                latch.countDown()
            }
        }

    @Test
    fun journalBudget_burstOfDrops_totalWaitBoundedPerEpisode() = runBlocking {
        // Audit 7239229553 (A06): one callback can offer MANY
        // incident records (a burst of saturation drops). With
        // the journal store artificially slow (3 s per write),
        // ten consecutive dropping captures share ONE budget
        // window: their TOTAL journal waiting stays near
        // JOURNAL_CALLBACK_BUDGET_MS — not ten per-record
        // waits. Every skipped wait is counted as journal lag,
        // and once the store heals the journal still catches
        // up exactly (a successor finds no UNKNOWN_LOSS).
        val health = FakeCaptureHealthStore()
        health.journalWriteDelayMs = 3_000
        coordinator = newCoordinator(healthStore = health)
        val latch = blockExecutorWith(POST_TIME)
        try {
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            val started = System.currentTimeMillis()
            for (i in 4..13) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            val elapsed = System.currentTimeMillis() - started
            assertTrue(
                "a 10-record burst waits one budget window, not ten " +
                    "(was ${elapsed}ms)",
                elapsed < 1_500,
            )
            assertEquals(10, coordinator.counters().droppedOverflow)
            awaitCondition("skipped waits counted as journal lag") {
                coordinator.counters().healthJournalTimeouts >= 3
            }
        } finally {
            latch.countDown()
        }
        health.journalWriteDelayMs = 0
        coordinator.close()
        awaitCondition("journal caught up after the store healed", 15_000L) {
            val j = JSONObject(health.journal ?: "{}")
            val d = JSONObject(health.doc ?: "{}")
            j.optLong("offered", 0L) - j.optLong("dropped", 0L) ==
                d.optLong("applied_count", 0L)
        }
        val successor = newCoordinator(healthStore = health)
        try {
            successor.flushHealthIncidents(5_000)
            assertEquals(
                "no unknown loss once the journal caught up",
                null, health.incident(CaptureIncidentCategory.UNKNOWN_LOSS),
            )
        } finally {
            runCatching { successor.close() }
        }
    }

    @Test
    fun reconcile_livePredecessorPending_noFalseUnknownLoss_claimedOnceAfterStop() =
        runBlocking {
            // Audit 7239229553 (A06): startup reconciliation
            // must not call a LIVE predecessor's pending records
            // a dead process's loss. Phase 1: the predecessor's
            // health writer is parked inside a durable write
            // with records still unapplied while a successor
            // starts — no UNKNOWN_LOSS may appear, neither while
            // parked nor after the predecessor applies them.
            // Phase 2: a second predecessor stops with records
            // never applied — the next start claims the gap
            // exactly once, and the start after that claims
            // nothing more (no double counting).
            val health = FakeCaptureHealthStore()
            val gate = CountDownLatch(1)
            health.healthWriteBlockLatch = gate
            coordinator = newCoordinator(healthStore = health)
            val latch = blockExecutorWith(POST_TIME)
            try {
                for (i in 1..3) {
                    coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
                }
                captureLogDao.failNextInserts.set(Int.MAX_VALUE)
                coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
                awaitCondition("overflow record given up") {
                    coordinator.counters().overflowRecordDropped == 1L
                }
                awaitCondition(
                    "predecessor health writer parked in its durable write",
                ) {
                    health.healthWriteEntered.get() >= 1
                }
            } finally {
                captureLogDao.failNextInserts.set(0)
                latch.countDown()
            }
            val successor = newCoordinator(healthStore = health)
            try {
                Thread.sleep(800)
                assertEquals(
                    "a live predecessor's pending records are not a loss",
                    null, health.incident(CaptureIncidentCategory.UNKNOWN_LOSS),
                )
                gate.countDown()
                health.healthWriteBlockLatch = null
                awaitCondition("predecessor's pending records applied") {
                    health.incident(
                        CaptureIncidentCategory.OVERFLOW_RECORD_LOST,
                    ) != null
                }
                successor.flushHealthIncidents(5_000)
                assertEquals(
                    "still no unknown loss after the predecessor applied them",
                    null, health.incident(CaptureIncidentCategory.UNKNOWN_LOSS),
                )
            } finally {
                gate.countDown()
                health.healthWriteBlockLatch = null
                runCatching { successor.close() }
            }
            coordinator.close()

            // Phase 2: records offered, never applied, owner stopped.
            health.failDocWrites = true
            val predecessor2 = newCoordinator(healthStore = health)
            coordinator = predecessor2
            val latch2 = CountDownLatch(1)
            modeReaderLatch = latch2
            try {
                val eventsBefore = eventDao.count()
                predecessor2.capture(snapshot(postTime = POST_TIME + 200_000L))
                awaitCondition("second predecessor blocker staged") {
                    eventDao.count() == eventsBefore + 1
                }
                for (i in 1..3) {
                    predecessor2.capture(
                        snapshot(postTime = POST_TIME + 200_000L + i * 1_000L),
                    )
                }
                captureLogDao.failNextInserts.set(Int.MAX_VALUE)
                predecessor2.capture(snapshot(postTime = POST_TIME + 204_000L))
                awaitCondition("second predecessor record given up") {
                    predecessor2.counters().overflowRecordDropped == 1L
                }
                // Give its health writer time to attempt (and
                // fail) the durable applications.
                Thread.sleep(1_000)
            } finally {
                captureLogDao.failNextInserts.set(0)
                latch2.countDown()
                modeReaderLatch = null
            }
            predecessor2.close()
            health.failDocWrites = false
            val journal = JSONObject(health.journal ?: "{}")
            val docNow = JSONObject(health.doc ?: "{}")
            val expectedGap = journal.optLong("offered", 0L) -
                journal.optLong("dropped", 0L) -
                docNow.optLong("applied_count", 0L)
            assertTrue("phase 2 left a real gap", expectedGap > 0L)
            val claimer = newCoordinator(healthStore = health)
            try {
                awaitCondition("gap claimed once the owner has stopped") {
                    health.incident(CaptureIncidentCategory.UNKNOWN_LOSS) != null
                }
                assertEquals(
                    "the claimed count is exact",
                    expectedGap,
                    health.incident(CaptureIncidentCategory.UNKNOWN_LOSS)
                        ?.optLong("count"),
                )
            } finally {
                runCatching { claimer.close() }
            }
            val second = newCoordinator(healthStore = health)
            try {
                // Reconciliation is the second instance's health
                // writer's first action; give it time to run,
                // then the claim must be unchanged.
                Thread.sleep(1_500)
                second.flushHealthIncidents(5_000)
                assertEquals(
                    "the claim is not repeated by the next start",
                    expectedGap,
                    health.incident(CaptureIncidentCategory.UNKNOWN_LOSS)
                        ?.optLong("count"),
                )
            } finally {
                runCatching { second.close() }
            }
        }

    @Test
    fun ownershipRegistry_handshakeVariants_noOrphanClaim() {
        // Audit 7242084700 (A03), the registry handshake in
        // isolation, all three interleavings:
        // (1) both exits recorded BEFORE the claim is
        //     attempted — the claim must NOT be inserted, even
        //     if the sampled threads (stale objects) still
        //     report alive;
        // (2) claim inserted while both halves live — it
        //     stands;
        // (3) exits AFTER the claim — the first exit leaves
        //     the claim standing (one half still lives), the
        //     second releases it in the same critical section.
        val identity = CaptureProcessIdentity(4242, 111L)
        val exitedFirst = "handshake-variant-exited-first"
        CaptureOwnershipRegistry.noteThreadExit(exitedFirst, workerHalf = true)
        CaptureOwnershipRegistry.noteThreadExit(exitedFirst, workerHalf = false)
        assertFalse(
            "exits recorded before the claim: no claim may be inserted",
            CaptureOwnershipRegistry.claimIfAlive(
                exitedFirst, identity, { true }, { true },
            ),
        )
        assertFalse(
            CaptureOwnershipRegistry.hasForeignClaim("handshake-observer"),
        )
        val claimedFirst = "handshake-variant-claimed-first"
        assertTrue(
            CaptureOwnershipRegistry.claimIfAlive(
                claimedFirst, identity, { true }, { true },
            ),
        )
        assertTrue(
            "claim stands while both halves live",
            CaptureOwnershipRegistry.hasForeignClaim("handshake-observer"),
        )
        CaptureOwnershipRegistry.noteThreadExit(claimedFirst, workerHalf = true)
        assertTrue(
            "one half still lives: claim still stands",
            CaptureOwnershipRegistry.hasForeignClaim("handshake-observer"),
        )
        CaptureOwnershipRegistry.noteThreadExit(claimedFirst, workerHalf = false)
        assertFalse(
            "second exit releases the claim",
            CaptureOwnershipRegistry.hasForeignClaim("handshake-observer"),
        )
    }

    @Test
    fun ownershipHandshake_exitBetweenSampleAndClaim_noOrphanClaim_successorProceeds() =
        runBlocking {
            // Audit 7242084700 (A03), the deterministic barrier
            // test: the publish is parked INSIDE the registry
            // handshake — after the liveness sample, before the
            // claim insertion — and the stuck writer is then
            // released so its exit handler runs INTO the parked
            // handshake (it queues on the registry lock). The
            // old code inserted the claim after both exits had
            // already released, stranding a permanent foreign
            // claim; the atomic handshake records the exit the
            // moment the publish completes and releases the
            // claim in the same section. The successor then
            // proceeds WITHOUT a restart.
            val health = FakeCaptureHealthStore()
            coordinator = newCoordinator(healthStore = health)
            val latch = blockExecutorWith(POST_TIME)
            val writerLatch = CountDownLatch(1)
            val claimParked = CountDownLatch(1)
            val claimResume = CountDownLatch(1)
            CaptureOwnershipRegistry.claimBarrierHook = {
                claimParked.countDown()
                claimResume.await(15, TimeUnit.SECONDS)
            }
            try {
                awaitCondition("blocker capture-log row written") {
                    store.captureLog.values.any {
                        it.outcome == CaptureOutcome.CAPTURED
                    }
                }
                for (i in 1..3) {
                    coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
                }
                captureLogDao.insertBlockLatch = writerLatch
                coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
                awaitCondition("writer stuck inside the overflow insert") {
                    captureLogDao.insertEntered.get() >= 1
                }
                health.failLifecycleWrites = true
                health.failDocWrites = true
                val closeThread = Thread { coordinator.close() }
                closeThread.start()
                assertTrue(
                    "publish parked between liveness sample and claim",
                    claimParked.await(15, TimeUnit.SECONDS),
                )
                // The writer exits into the parked handshake.
                writerLatch.countDown()
                Thread.sleep(500)
                claimResume.countDown()
                closeThread.join(20_000)
                assertFalse("close() returned", closeThread.isAlive)
                awaitCondition("writer thread exited") {
                    !coordinator.isOverflowWriterAlive()
                }
                Thread.sleep(500)
                val successor = newCoordinator(healthStore = health)
                try {
                    assertFalse(
                        "no permanent foreign claim from the raced publish",
                        successor.degradedState().successorFenced,
                    )
                    val eventsBefore = eventDao.count()
                    successor.capture(snapshot(postTime = POST_TIME + 9_000L))
                    awaitCondition("successor proceeds without a restart") {
                        eventDao.count() == eventsBefore + 1
                    }
                } finally {
                    runCatching { successor.close() }
                }
            } finally {
                CaptureOwnershipRegistry.claimBarrierHook = null
                claimResume.countDown()
                captureLogDao.insertBlockLatch = null
                writerLatch.countDown()
                latch.countDown()
            }
        }

    @Test
    fun constructionDuringClose_successorWaits_concurrentCloseIsOneShot() =
        runBlocking {
            // Audit 7242084700 (A03): construction/close
            // serialisation. The predecessor's close is parked
            // mid-publish (both durable channels failing, writer
            // stuck); a successor constructed DURING that close
            // must already be excluded — the ownership claim is
            // taken at the START of close, not only at publish —
            // and a second, concurrent close() call must be a
            // no-op (the one-shot sequence). Once the writer
            // exits, the successor proceeds.
            val health = FakeCaptureHealthStore()
            coordinator = newCoordinator(healthStore = health)
            val latch = blockExecutorWith(POST_TIME)
            val writerLatch = CountDownLatch(1)
            val claimParked = CountDownLatch(1)
            val claimResume = CountDownLatch(1)
            CaptureOwnershipRegistry.claimBarrierHook = {
                claimParked.countDown()
                claimResume.await(15, TimeUnit.SECONDS)
            }
            // Successor fence barrier (review 6111224930): the
            // successor's threads provably ENTER the fence wait
            // (fenceWaitHook) before the must-not-stage
            // assertions — the deterministic replacement for a
            // fixed sleep. (The successor fences by READING the
            // registry, not by claiming, so the claim hook never
            // fires for it.)
            val successorFenceEntered = CountDownLatch(1)
            CaptureOwnershipRegistry.fenceWaitHook = {
                successorFenceEntered.countDown()
            }
            try {
                awaitCondition("blocker capture-log row written") {
                    store.captureLog.values.any {
                        it.outcome == CaptureOutcome.CAPTURED
                    }
                }
                for (i in 1..3) {
                    coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
                }
                captureLogDao.insertBlockLatch = writerLatch
                coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
                awaitCondition("writer stuck inside the overflow insert") {
                    captureLogDao.insertEntered.get() >= 1
                }
                health.failLifecycleWrites = true
                health.failDocWrites = true
                val closeThread = Thread { coordinator.close() }
                closeThread.start()
                assertTrue(
                    "close parked mid-publish",
                    claimParked.await(15, TimeUnit.SECONDS),
                )
                // Concurrent second close: returns at once,
                // changes nothing.
                val secondCloseReturned = CountDownLatch(1)
                val secondClose = Thread {
                    coordinator.close()
                    secondCloseReturned.countDown()
                }
                secondClose.start()
                assertTrue(
                    "concurrent close() is a no-op and returns while " +
                        "the first close is still parked at the barrier",
                    secondCloseReturned.await(15, TimeUnit.SECONDS),
                )
                // Successor constructed during the parked close.
                val eventsBefore = eventDao.count()
                val successor = newCoordinator(healthStore = health)
                try {
                    assertTrue(
                        "successor's threads entered the fence wait",
                        successorFenceEntered.await(15, TimeUnit.SECONDS),
                    )
                    successor.capture(snapshot(postTime = POST_TIME + 9_000L))
                    assertEquals(
                        "successor constructed during close must not stage",
                        eventsBefore, eventDao.count(),
                    )
                    assertTrue(
                        "successor reports itself fenced during the close",
                        successor.degradedState().successorFenced,
                    )
                    claimResume.countDown()
                    writerLatch.countDown()
                    closeThread.join(20_000)
                    assertFalse("close() returned", closeThread.isAlive)
                    // By dedupe key, not by exact count: the
                    // predecessor's own settling work can land
                    // further events in the same window, so the
                    // shared counter can move past
                    // eventsBefore + 1 before this await starts
                    // (observed under load, audit 7324097013 A03
                    // follow-up). What must hold is that the
                    // SUCCESSOR's capture staged.
                    awaitCondition(
                        "successor proceeds once the predecessor's threads exited",
                    ) {
                        eventDao.getByDedupeKey(
                            CaptureCoordinator.legacyDedupeKey(
                                PKG, POST_TIME + 9_000L, 100800L,
                                snapshot(postTime = POST_TIME + 9_000L).combined,
                            ),
                        ) != null
                    }
                } finally {
                    runCatching { successor.close() }
                }
            } finally {
                CaptureOwnershipRegistry.claimBarrierHook = null
                CaptureOwnershipRegistry.fenceWaitHook = null
                claimResume.countDown()
                captureLogDao.insertBlockLatch = null
                writerLatch.countDown()
                latch.countDown()
            }
        }

    @Test
    fun journalBudget_multiEpisodeBurstAndSlowLogger_totalWaitBounded() = runBlocking {
        // Audit 7242084700 (A06): three corrections over the
        // previous round. (1) The budget window is per BURST,
        // not per sync episode: with a journal store that
        // answers in ~150 ms, every offer's sync SETTLES before
        // the next offer, so the old per-episode window handed
        // each offer a fresh budget — twelve offers would have
        // waited ~1.8 s. (2) The deadline is MONOTONIC: the
        // window cannot be stretched by wall-clock movement
        // (the budget path no longer reads the wall clock at
        // all — the injected coordinator clock below is the
        // wall clock the rest of the pipeline uses, and
        // swinging it mid-burst changes nothing). (3) The lag
        // log lines are OFF the caller: the logger below sleeps
        // 300 ms per line, and the previous round emitted the
        // lag lines synchronously, outside the wait budget.
        val slowLines = java.util.Collections.synchronizedList(mutableListOf<String>())
        val slowLogger = object : CaptureLogSink {
            override fun logEvent(pkg: String, text: String) {
                slowLines.add("$pkg: $text")
            }

            override fun logLocal(text: String) {
                Thread.sleep(300)
                slowLines.add(text)
            }
        }
        val health = FakeCaptureHealthStore()
        health.journalWriteDelayMs = 150
        coordinator = newCoordinator(healthStore = health, loggerOverride = slowLogger)
        val latch = blockExecutorWith(POST_TIME)
        try {
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            val started = System.nanoTime()
            for (i in 4..15) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            val elapsedMs = (System.nanoTime() - started) / 1_000_000
            assertEquals(12, coordinator.counters().droppedOverflow)
            assertTrue(
                "a 12-record multi-episode burst with a 300 ms logger " +
                    "stays inside one monotonic budget window " +
                    "(was ${elapsedMs}ms; per-episode waits alone " +
                    "would exceed 1.8 s)",
                elapsedMs < 1_200,
            )
            awaitCondition("skipped waits counted as journal lag") {
                coordinator.counters().healthJournalTimeouts >= 3
            }
        } finally {
            latch.countDown()
        }
        health.journalWriteDelayMs = 0
        coordinator.close()
        awaitCondition("journal caught up after the store healed", 15_000L) {
            val j = JSONObject(health.journal ?: "{}")
            val d = JSONObject(health.doc ?: "{}")
            j.optLong("offered", 0L) - j.optLong("dropped", 0L) ==
                d.optLong("applied_count", 0L)
        }
        val successor = newCoordinator(healthStore = health)
        try {
            successor.flushHealthIncidents(5_000)
            assertEquals(
                "no unknown loss once the journal caught up",
                null, health.incident(CaptureIncidentCategory.UNKNOWN_LOSS),
            )
        } finally {
            runCatching { successor.close() }
        }
    }

    @Test
    fun journalBudget_monotonicDeadline_fakeClockJump_endsBurstWaits() = runBlocking {
        // Audit 7242084700 (A06): the deadline arithmetic is
        // driven by the monotonic source, deterministically:
        // with the journal store slow (3 s), the first offers
        // wait inside the window; when the monotonic clock is
        // jumped past the deadline mid-burst (the deterministic
        // stand-in for any real clock disturbance — the wall
        // clock is not consulted on this path at all), every
        // further offer in the burst returns WITHOUT waiting
        // and is counted as lag, and the journal still catches
        // up exactly once the store heals.
        val health = FakeCaptureHealthStore()
        health.journalWriteDelayMs = 3_000
        coordinator = newCoordinator(healthStore = health)
        val realNanos = { System.nanoTime() }
        val jumpNanos = java.util.concurrent.atomic.AtomicLong(0L)
        coordinator.monotonicNowNanos = { realNanos() + jumpNanos.get() }
        val latch = blockExecutorWith(POST_TIME)
        try {
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
            // Jump the monotonic source PAST the burst
            // deadline: the first offer's wait consumed ~250 ms
            // of the 500 ms window, so +300 ms from here lands
            // beyond the deadline while staying inside the
            // burst's quiet gap measured from the last offer
            // ACTIVITY (the waiting offer was never quiet) —
            // the burst is the same burst, its window is simply
            // over, whatever the wall clock does. (A jump of a
            // minute would be indistinguishable from a minute
            // of real quiet and would legitimately open a NEW
            // burst; monotonic time cannot tell the two apart,
            // by design.)
            jumpNanos.set(300_000_000L)
            val started = System.nanoTime()
            for (i in 5..9) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            val elapsedMs = (System.nanoTime() - started) / 1_000_000
            assertTrue(
                "offers after the monotonic deadline do not wait " +
                    "(was ${elapsedMs}ms)",
                elapsedMs < 400,
            )
            awaitCondition("post-deadline offers counted as journal lag") {
                coordinator.counters().healthJournalTimeouts >= 5
            }
        } finally {
            latch.countDown()
        }
        health.journalWriteDelayMs = 0
        coordinator.close()
        awaitCondition("journal caught up after the store healed", 15_000L) {
            val j = JSONObject(health.journal ?: "{}")
            val d = JSONObject(health.doc ?: "{}")
            j.optLong("offered", 0L) - j.optLong("dropped", 0L) ==
                d.optLong("applied_count", 0L)
        }
    }

    // --- Listener latency measurement (review 6101454156) ---
    //
    // The review recorded the owner's A06 tradeoff acceptance
    // (comment 7250867229) as covering the diagnostic-record
    // residual only, and demanded MEASUREMENT, not inference:
    // "measure actual listener latency under slow/failing
    // storage and repeated burst episodes". The four tests
    // below time capture() calls that drop — the caller path
    // that offers an incident record and waits (bounded) on
    // the journal sync, i.e. exactly what a
    // NotificationListenerService callback thread feels.
    // Every test prints one LATENCY-MEASURE line per scenario
    // (n / max / mean / total / per-call) into the test output;
    // those printed numbers are the evidence and are quoted in
    // the PR comment and the docs. Assertions are deliberately
    // loose rails around the construction bounds (250 ms per
    // sync, 500 ms per burst) with the slack stated per
    // assertion — this is measurement evidence on a 2 GB
    // shared-CPU box, not a tight timing gate.
    //
    // Audit 6101863656 sharpened three things, all applied
    // below: (1) the rails are MEASUREMENT rails — they catch
    // gross violations of the budget arithmetic with stated
    // slack; they are NOT enforcement of the 500 ms burst
    // budget. (Enforcement is the construction itself: the
    // 250 ms per-sync bound and the shared per-burst budget
    // in the offer path, exercised exactly by the
    // journalBudget_* tests.) (2) End-of-test cleanup is
    // fail-visible — a cleanup or settle failure fails the
    // test (suppressed under the body's own failure when both
    // fail), never swallowed. (3) The blocked worker is held
    // by an explicit barrier (modeReadBarrier), never by the
    // mode read's 10 s timeout, so every measured call's
    // drop/admit outcome is deterministic and the dropped
    // identities are asserted exactly.
    //
    // Review 6102587353 follow-up (minor, test-only): the
    // settle's terminal journal equality used to read absent
    // documents as zero, so 0 = 0 could pass with nothing
    // persisted. The settle now (1) asserts both durable
    // documents are PRESENT before reading any number,
    // (2) asserts the journal's offered total EXACTLY (the
    // scenario's measured dropping calls — made exact by
    // draining the queue before close, so close() strands
    // nothing and adds no records of its own), and
    // (3) proves the successor's flush from durable evidence
    // (the reconciliation stamp it lands in the document),
    // since flushHealthIncidents returns Unit and is silent
    // on timeout. The measurement rails are unchanged.

    /**
     * Times [count] sequential dropping captures on THIS
     * (calling) thread and returns each call's duration in
     * whole milliseconds (monotonic). The caller must already
     * have blocked the executor and filled the queue, so every
     * measured capture evicts one queued snapshot and offers
     * exactly one incident record. [firstIndex] keeps the
     * postTimes unique and increasing within the test.
     */
    private fun measureDroppingCaptures(
        count: Int,
        firstIndex: Int,
    ): LongArray {
        val samples = LongArray(count)
        for (i in 0 until count) {
            val t0 = System.nanoTime()
            coordinator.capture(
                snapshot(postTime = POST_TIME + (firstIndex + i) * 1_000L),
            )
            samples[i] = (System.nanoTime() - t0) / 1_000_000
        }
        return samples
    }

    /** Prints one LATENCY-MEASURE line (lands in the test XML's system-out). */
    private fun reportLatency(label: String, samples: LongArray) {
        val total = samples.sum()
        val mean = if (samples.isEmpty()) {
            0.0
        } else {
            total.toDouble() / samples.size
        }
        println(
            "LATENCY-MEASURE $label n=${samples.size} " +
                "maxMs=${samples.maxOrNull() ?: 0L} " +
                "meanMs=${String.format(java.util.Locale.US, "%.1f", mean)} " +
                "totalMs=$total perCallMs=${samples.joinToString(",")}",
        )
    }

    /**
     * Runs one latency scenario body, then ALWAYS settles —
     * with failures VISIBLE (audit 6101863656): the body's own
     * failure stays primary, a cleanup/settle failure is
     * attached to it as suppressed, and a settle failure after
     * a passing body fails the test outright. (The previous
     * shape wrapped close, the journal catch-up and the idle
     * assertion in runCatching inside the settle, so a failed
     * cleanup passed silently and could contaminate the next
     * test.)
     *
     * The settle is DETERMINISTIC about the terminal journal
     * totals (follow-up to review 6102587353): once the latch
     * releases the worker, the test first waits for the worker
     * to process everything still queued (the blocker plus the
     * snapshots no measured call evicted — four legacy
     * enqueues in every latency scenario). Only then does it
     * close. close() therefore strands no queued capture, so
     * the ONLY incident records ever offered are the measured
     * calls' evictions — exactly [expectedOffered] of them —
     * and the terminal totals can be asserted EXACTLY instead
     * of being read off a race between the draining worker
     * and close()'s stranded-task accounting (which used to
     * add 2–3 close-time records, varying run to run).
     */
    private suspend fun runLatencyScenario(
        health: FakeCaptureHealthStore,
        latch: CountDownLatch,
        expectedOffered: Long,
        body: suspend () -> Unit,
    ) {
        var failure: Throwable? = null
        try {
            body()
        } catch (t: Throwable) {
            failure = t
        }
        latch.countDown()
        try {
            awaitCondition(
                "released worker drained the queue before close",
                15_000L,
            ) { legacyQueue.size == 4 }
        } catch (t: Throwable) {
            val primary = failure
            if (primary == null) failure = t else primary.addSuppressed(t)
        }
        // The settle runs even when the drain wait failed
        // (follow-up to review 6102950769): the settle owns
        // coordinator.close(), and skipping it on a drain
        // failure leaked the coordinator into the next test.
        // On that path its exact-total assertions fail too;
        // they attach as suppressed and the drain failure
        // stays primary.
        try {
            healAndSettleLatency(health, expectedOffered)
        } catch (t: Throwable) {
            val primary = failure
            if (primary == null) failure = t else primary.addSuppressed(t)
        }
        failure?.let { throw it }
    }

    /**
     * End-of-test settle for the latency measurements (the
     * same discipline as the burst tests): heal the store,
     * close, let the journal catch up exactly, and wait for
     * the shared async-log backlog to reach TRUE idle — so no
     * slow drain or pending line leaks into a neighbour test.
     * NOTHING here is wrapped in runCatching (audit
     * 6101863656): every step's failure propagates to
     * [runLatencyScenario].
     *
     * The terminal state is ASSERTED as persistence evidence,
     * never merely awaited (follow-up to review 6102587353,
     * which flagged that the previous equality read ABSENT
     * documents as zero — `JSONObject(health.journal ?: "{}")`
     * — so 0 = 0 could pass with nothing persisted at all):
     *
     * 1. PRESENCE: both durable documents must EXIST. Every
     *    latency scenario offers records, so an absent journal
     *    or health document is a failure in its own right,
     *    asserted before any number is read. No latency
     *    scenario has a legitimate absent-document outcome,
     *    so absence is never defaulted to zero here.
     * 2. EXACT TOTALS: the journal's offered must equal
     *    [expectedOffered] — the scenario's measured dropping
     *    calls, each offering exactly one record, with the
     *    queue drained before close so nothing else can have
     *    offered — its dropped must be exactly 0, and the
     *    document's applied_count must equal offered exactly.
     * 3. SUCCESSOR FLUSH, PROVEN: flushHealthIncidents returns
     *    Unit and is silent on timeout, so its return is not
     *    evidence. The successor's startup reconciliation is
     *    its writer's first action and creates the
     *    `reconciled_by` object in the document when it lands.
     *    Presence ALONE is not proof of THIS start (review
     *    6102950769): a stamp left by an earlier start would
     *    satisfy it just as well. The settle therefore asserts
     *    the stamp ABSENT before the successor is created
     *    (absent-before / present-after) — in these scenarios
     *    only a per-instance startup reconciliation creates
     *    it, and the first coordinator started on an empty
     *    journal, so absence holds by construction and a
     *    future change that breaks that fails loudly here
     *    instead of silently degrading the proof — then polls
     *    for it after the flush, and asserts the stamp claims
     *    NOTHING (a clean settle leaves no gap to claim),
     *    that `applied_by` is present, that the flush claimed
     *    no UNKNOWN_LOSS, and that applied_count did not move.
     */
    private suspend fun healAndSettleLatency(
        health: FakeCaptureHealthStore,
        expectedOffered: Long,
    ) {
        health.journalWriteDelayMs = 0
        health.failJournalWrites = false
        health.failWrites = false
        coordinator.close()
        awaitCondition(
            "journal and health documents present at the " +
                "terminal settle",
            15_000L,
        ) { health.journal != null && health.doc != null }
        assertTrue(
            "journal document present at the terminal settle " +
                "(absence must never default to zero)",
            health.journal != null,
        )
        assertTrue(
            "health document present at the terminal settle " +
                "(absence must never default to zero)",
            health.doc != null,
        )
        awaitCondition("journal caught up before the test ends", 15_000L) {
            val j = JSONObject(health.journal ?: "{}")
            val d = JSONObject(health.doc ?: "{}")
            j.optLong("offered", 0L) == expectedOffered &&
                j.optLong("offered", 0L) - j.optLong("dropped", 0L) ==
                d.optLong("applied_count", 0L)
        }
        val j = JSONObject(health.journal!!)
        val d = JSONObject(health.doc!!)
        assertEquals(
            "journal offered is exactly the scenario's " +
                "measured dropping calls",
            expectedOffered,
            j.optLong("offered", 0L),
        )
        assertEquals(
            "no offered record was dropped in process",
            0L,
            j.optLong("dropped", 0L),
        )
        assertEquals(
            "terminal journal state closes exactly " +
                "(offered=${j.optLong("offered", 0L)}, " +
                "journalDropped=${j.optLong("dropped", 0L)}, " +
                "applied=${d.optLong("applied_count", 0L)})",
            j.optLong("offered", 0L) - j.optLong("dropped", 0L),
            d.optLong("applied_count", 0L),
        )
        assertEquals(
            "every offered record was durably applied",
            expectedOffered,
            d.optLong("applied_count", 0L),
        )
        assertEquals(
            "no overflow record was lost on its way to a row",
            0L,
            coordinator.counters().overflowRecordDropped,
        )
        assertTrue(
            "async-log backlog fully delivered before the test ends",
            CaptureAsyncLog.awaitIdleForTest(15_000),
        )
        assertFalse(
            "successor flush proof precondition: no " +
                "reconciliation stamp before the successor " +
                "starts (presence afterwards must be THIS " +
                "start's work, not a leftover)",
            JSONObject(health.doc!!).has("reconciled_by"),
        )
        val successor = newCoordinator(healthStore = health)
        try {
            successor.flushHealthIncidents(5_000)
            awaitCondition(
                "successor reconciliation flush landed " +
                    "(reconciled_by stamped into the document)",
                15_000L,
            ) {
                JSONObject(health.doc ?: "{}").has("reconciled_by")
            }
            val settled = JSONObject(health.doc!!)
            assertTrue(
                "successor flush proof: reconciliation stamp " +
                    "present in the document",
                settled.has("reconciled_by"),
            )
            assertTrue(
                "successor flush proof: per-instance applied " +
                    "attribution present in the document",
                settled.has("applied_by"),
            )
            assertEquals(
                "successor flush proof: the reconciliation " +
                    "stamp claims nothing (a clean settle " +
                    "leaves no gap to claim)",
                0,
                settled.getJSONObject("reconciled_by").length(),
            )
            assertEquals(
                "the successor flush applied nothing new and " +
                    "lost nothing",
                expectedOffered,
                settled.optLong("applied_count", 0L),
            )
            assertEquals(
                "a successor start after a clean settle claims " +
                    "no unknown loss",
                null,
                health.incident(CaptureIncidentCategory.UNKNOWN_LOSS),
            )
        } finally {
            successor.close()
        }
    }

    /**
     * Waits for the overflow writer to land exactly the rows
     * for [indices] (postTime = POST_TIME + index × 1 s), then
     * asserts the dropped identity set EXACTLY — every
     * eviction in the latency scenarios is one of these
     * indices, and nothing else may have dropped. Called while
     * the executor is still barrier-held, so the set cannot
     * grow underneath the assertion.
     */
    private suspend fun assertExactOverflowRows(indices: IntRange) {
        awaitCondition("overflow rows for the exact dropped set landed", 15_000L) {
            overflowRows().size == indices.count()
        }
        assertEquals(
            "dropped identities are exactly the expected evictions",
            indices.map { POST_TIME + it * 1_000L }.toSet(),
            overflowRows().map { it.postTimeMs }.toSet(),
        )
    }

    @Test
    fun listenerLatency_healthyStore_measuredPerCall() = runBlocking {
        // Scenario (a): healthy store. Every journal sync
        // settles inside its wait, so the caller's per-call
        // latency is the pipeline's own cost — expected far
        // under the 250 ms per-sync bound. Rail: per-call
        // max < 500 ms (bound + 250 ms slack), total < 1.5 s.
        val health = FakeCaptureHealthStore()
        modeReadBarrier.set(true)
        coordinator = newCoordinator(healthStore = health)
        val latch = blockExecutorWith(POST_TIME)
        runLatencyScenario(health, latch, 10L) {
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            val samples = measureDroppingCaptures(10, 4)
            reportLatency("healthy", samples)
            assertEquals(10, coordinator.counters().droppedOverflow)
            assertExactOverflowRows(1..10)
            assertTrue(
                "healthy-store per-call latency stays under the " +
                    "250 ms per-sync bound + 250 ms slack " +
                    "(max was ${samples.maxOrNull()}ms)",
                (samples.maxOrNull() ?: 0L) < 500L,
            )
            assertTrue(
                "healthy-store burst total (was ${samples.sum()}ms)",
                samples.sum() < 1_500L,
            )
        }
    }

    @Test
    fun listenerLatency_slowStore_singleBurst_measuredPerCall() = runBlocking {
        // Scenario (b): journal store takes 3 s per write.
        // One burst of ten dropping captures on one thread.
        // Construction bounds: ≤250 ms per sync wait, ≤500 ms
        // of waiting per burst. Rails (slack stated): per-call
        // max < 250 + 750 = 1 000 ms; burst total < 500 +
        // 1 000 = 1 500 ms — the same total the earlier budget
        // test (journalBudget_burstOfDrops) used.
        val health = FakeCaptureHealthStore()
        health.journalWriteDelayMs = 3_000
        modeReadBarrier.set(true)
        coordinator = newCoordinator(healthStore = health)
        val latch = blockExecutorWith(POST_TIME)
        runLatencyScenario(health, latch, 10L) {
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            val samples = measureDroppingCaptures(10, 4)
            reportLatency("slow-3s-single-burst", samples)
            assertEquals(10, coordinator.counters().droppedOverflow)
            assertExactOverflowRows(1..10)
            assertTrue(
                "slow-store per-call max within one sync bound + " +
                    "750 ms slack (was ${samples.maxOrNull()}ms)",
                (samples.maxOrNull() ?: 0L) < 1_000L,
            )
            assertTrue(
                "slow-store burst total within one budget window " +
                    "+ 1 000 ms slack (was ${samples.sum()}ms)",
                samples.sum() < 1_500L,
            )
        }
    }

    @Test
    fun listenerLatency_failingJournalStore_measuredPerCall() = runBlocking {
        // Scenario (c): journal writes FAIL (throw) instead of
        // lagging. The sync fails fast on the journal thread,
        // so the caller's bounded wait ends with that failure
        // rather than with the 250 ms timeout — the caller is
        // not held by failing storage. (Nothing is journaled
        // while the failure lasts; the offers are re-synced
        // once the store heals, at close below.)
        val health = FakeCaptureHealthStore()
        health.failJournalWrites = true
        modeReadBarrier.set(true)
        coordinator = newCoordinator(healthStore = health)
        val latch = blockExecutorWith(POST_TIME)
        runLatencyScenario(health, latch, 10L) {
            for (i in 1..3) {
                coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
            }
            val samples = measureDroppingCaptures(10, 4)
            reportLatency("failing-journal", samples)
            assertEquals(10, coordinator.counters().droppedOverflow)
            assertExactOverflowRows(1..10)
            assertTrue(
                "journal failures were counted, not silent",
                coordinator.counters().healthStoreFailures > 0,
            )
            assertTrue(
                "failing-store per-call max within one sync bound " +
                    "+ 750 ms slack (was ${samples.maxOrNull()}ms)",
                (samples.maxOrNull() ?: 0L) < 1_000L,
            )
            assertTrue(
                "failing-store burst total (was ${samples.sum()}ms)",
                samples.sum() < 1_500L,
            )
        }
    }

    @Test
    fun listenerLatency_slowStore_repeatedBursts_noAccumulation_measured() =
        runBlocking {
            // Scenarios (d) + (e): TWELVE burst episodes under
            // the 3 s journal store. Each burst is ten dropping
            // captures back-to-back (one listener-callback
            // shape); bursts are separated by 700 ms of caller
            // quiet — past the 500 ms quiet gap, so each burst
            // opens a FRESH budget window. Under measurement:
            // every burst pays at most one budget window, later
            // bursts are not slower than earlier ones (no
            // latency debt accumulates across episodes), and
            // (e) one isolated dropping capture after the last
            // quiet gap pays at most one per-sync bound — not a
            // remainder carried over from the bursts.
            //
            // Drop-count determinism (audit 6101863656): the
            // executor is held by the explicit mode-read
            // BARRIER (modeReadBarrier — no timeout), so the
            // worker cannot free a queue slot mid-test the way
            // the mode read's own 10 s latch timeout once did
            // (that timeout admitted 1 of the 121 measured
            // calls in the first measured run). Every measured
            // call therefore evicts exactly one queued
            // snapshot: the 120 burst calls and the one
            // isolated call drop indices 1..121 exactly,
            // asserted below by count AND by identity — no
            // floor, no harness-timeout dependence.
            val health = FakeCaptureHealthStore()
            health.journalWriteDelayMs = 3_000
            modeReadBarrier.set(true)
            coordinator = newCoordinator(healthStore = health)
            val latch = blockExecutorWith(POST_TIME)
            runLatencyScenario(health, latch, 121L) {
                for (i in 1..3) {
                    coordinator.capture(
                        snapshot(postTime = POST_TIME + i * 1_000L),
                    )
                }
                val bursts = 12
                val perBurstTotals = LongArray(bursts)
                var nextIndex = 4
                for (b in 0 until bursts) {
                    val samples = measureDroppingCaptures(10, nextIndex)
                    nextIndex += 10
                    perBurstTotals[b] = samples.sum()
                    reportLatency("slow-3s-burst-${b + 1}", samples)
                    if (b < bursts - 1) Thread.sleep(700)
                }
                Thread.sleep(700)
                val isolated = measureDroppingCaptures(1, nextIndex)
                reportLatency("slow-3s-isolated-after-bursts", isolated)
                println(
                    "LATENCY-MEASURE slow-3s-burst-totals " +
                        "perBurstTotalMs=${perBurstTotals.joinToString(",")} " +
                        "droppedOverflow=${coordinator.counters().droppedOverflow} " +
                        "of ${bursts * 10 + 1} measured calls",
                )
                assertEquals(
                    "every measured call dropped exactly one " +
                        "queued snapshot (barrier-held worker; " +
                        "was ${coordinator.counters().droppedOverflow})",
                    121,
                    coordinator.counters().droppedOverflow,
                )
                assertExactOverflowRows(1..121)
                for (b in 0 until bursts) {
                    assertTrue(
                        "burst ${b + 1} total within one budget " +
                            "window + 1 000 ms slack " +
                            "(was ${perBurstTotals[b]}ms)",
                        perBurstTotals[b] < 1_500L,
                    )
                }
                val firstHalfMean =
                    perBurstTotals.slice(0 until bursts / 2).average()
                val secondHalfMean =
                    perBurstTotals.slice(bursts / 2 until bursts).average()
                assertTrue(
                    "no accumulation across episodes: second-half " +
                        "mean burst total (${secondHalfMean}ms) does " +
                        "not exceed first-half mean " +
                        "(${firstHalfMean}ms) by more than the " +
                        "stated 250 ms slack",
                    secondHalfMean <= firstHalfMean + 250.0,
                )
                assertTrue(
                    "isolated call after the bursts pays one " +
                        "per-sync bound + 750 ms slack " +
                        "(was ${isolated[0]}ms)",
                    isolated[0] < 1_000L,
                )
            }
        }

    @Test
    fun reconcile_mixedJournal_legacyRemainderAndAttributed_claimedExactlyOnce() =
        runBlocking {
            // Audit 7242084700 (A06): the mixed-journal
            // migration. The durable journal carries BOTH
            // pre-attribution totals (offered 9, dropped 1) AND
            // one attributed entry (dead-owner: offered 4,
            // dropped 0) — the state left when the first
            // attributed instance synced its entry, then died
            // before a start reconciled the legacy totals. The
            // document applied 2 in total, 1 of them attributed
            // to dead-owner. Exact decomposition:
            //   attributed gap = (4 - 0) - 1 = 3
            //   legacy remainder = (9 - 4) - (1 - 0) = 4
            //     accounted, applied share = 2 - 1 = 1 -> gap 3
            // Total claim must be exactly 6, applied_count must
            // land on offered - dropped = 8, and the next start
            // must claim nothing more.
            val health = FakeCaptureHealthStore()
            health.journal = JSONObject().apply {
                put("offered", 9L)
                put("dropped", 1L)
                put(
                    "instances",
                    JSONObject().apply {
                        put(
                            "dead-owner",
                            JSONObject().apply {
                                put("offered", 4L)
                                put("dropped", 0L)
                                put("pid", 9999)
                                put("start", 5L)
                            },
                        )
                    },
                )
            }.toString()
            health.seedDoc(
                JSONObject().apply {
                    put("version", 2)
                    put("applied_count", 2L)
                    put(
                        "applied_by",
                        JSONObject().apply { put("dead-owner", 1L) },
                    )
                    put("incidents", org.json.JSONArray())
                }.toString(),
            )
            val claimer = newCoordinator(healthStore = health)
            coordinator = claimer
            try {
                awaitCondition("mixed journal claimed") {
                    health.incident(CaptureIncidentCategory.UNKNOWN_LOSS) != null
                }
                assertEquals(
                    "legacy remainder + attributed gap claimed exactly",
                    6L,
                    health.incident(CaptureIncidentCategory.UNKNOWN_LOSS)
                        ?.optLong("count"),
                )
                awaitCondition("applied_count lands on offered - dropped") {
                    JSONObject(health.doc ?: "{}")
                        .optLong("applied_count", 0L) == 8L
                }
            } finally {
                runCatching { claimer.close() }
            }
            val second = newCoordinator(healthStore = health)
            coordinator = second
            try {
                Thread.sleep(1_500)
                second.flushHealthIncidents(5_000)
                assertEquals(
                    "the mixed claim is not repeated by the next start",
                    6L,
                    health.incident(CaptureIncidentCategory.UNKNOWN_LOSS)
                        ?.optLong("count"),
                )
            } finally {
                runCatching { second.close() }
            }
        }

    @Test
    fun reconcile_lateJournalUpdate_claimedExactlyOnceOnNextStart() = runBlocking {
        // Audit 7242084700 (A06): a LATE journal update — the
        // dead owner's lagging sync lands AFTER a successor
        // already reconciled the owner's then-current gap.
        // Phase 1: journal says dead-owner offered 3, applied
        // 1 -> the first successor claims exactly 2 and marks
        // reconciled_by = 2. Phase 2: the journal entry grows
        // to offered 5 (the late delta) -> the next start
        // claims exactly the growth (2 more, total 4), never
        // the whole gap again. Phase 3: a further start claims
        // nothing.
        val health = FakeCaptureHealthStore()
        fun journalWith(offered: Long): String = JSONObject().apply {
            put("offered", offered)
            put("dropped", 0L)
            put(
                "instances",
                JSONObject().apply {
                    put(
                        "dead-owner",
                        JSONObject().apply {
                            put("offered", offered)
                            put("dropped", 0L)
                            put("pid", 9999)
                            put("start", 5L)
                        },
                    )
                },
            )
        }.toString()
        health.journal = journalWith(3L)
        health.seedDoc(
            JSONObject().apply {
                put("version", 2)
                put("applied_count", 1L)
                put(
                    "applied_by",
                    JSONObject().apply { put("dead-owner", 1L) },
                )
                put("incidents", org.json.JSONArray())
            }.toString(),
        )
        val first = newCoordinator(healthStore = health)
        coordinator = first
        try {
            awaitCondition("first claim lands") {
                health.incident(CaptureIncidentCategory.UNKNOWN_LOSS)
                    ?.optLong("count") == 2L
            }
        } finally {
            runCatching { first.close() }
        }
        // The late delta lands after the first reconciliation.
        health.journal = journalWith(5L)
        val second = newCoordinator(healthStore = health)
        coordinator = second
        try {
            awaitCondition("late growth claimed exactly once") {
                health.incident(CaptureIncidentCategory.UNKNOWN_LOSS)
                    ?.optLong("count") == 4L
            }
        } finally {
            runCatching { second.close() }
        }
        val third = newCoordinator(healthStore = health)
        coordinator = third
        try {
            Thread.sleep(1_500)
            third.flushHealthIncidents(5_000)
            assertEquals(
                "no third claim: the late update was counted exactly once",
                4L,
                health.incident(CaptureIncidentCategory.UNKNOWN_LOSS)
                    ?.optLong("count"),
            )
        } finally {
            runCatching { third.close() }
        }
    }

    @Test
    fun asyncLog_boundedCoalesced_backlogFullDropsAreCallersCount() {
        // Audit 7243232078 (A06 regression), object level: the
        // process-wide async logger's backlog is BOUNDED and
        // COALESCED. With the writer parked at the test gate,
        // repeated offers of
        // one line coalesce into a single pending entry whose
        // total is capped; distinct lines are capped too;
        // offers past the caps return false immediately (the
        // caller counts those drops — the logger itself keeps
        // no unbounded state and never blocks the offerer).
        val received = java.util.Collections.synchronizedList(
            mutableListOf<String>(),
        )
        val sink: (String) -> Unit = { line -> received.add(line) }
        // Phase 1: total bound + coalescing. The writer is
        // parked at the test writer gate BEFORE it can swap
        // any batch (review 6111224930), so it cannot drain
        // mid-assertion. The previous shape parked the worker
        // inside a sink whose latch had a 15 s timeout — under
        // load the "stuck" worker timed out and swapped
        // mid-assertion (observed: pending 253 of the 256 cap).
        // Start from a QUIET backlog; foreign lines can still
        // arrive during the phases (the backlog is process-wide
        // and other coordinators wind down on their own
        // threads), so the assertions are per-entry and as
        // global bounds, never as exact global splits.
        assertTrue(
            "backlog quiet before the gated phases",
            CaptureAsyncLog.awaitIdleForTest(15_000),
        )
        val gate1 = CountDownLatch(1)
        CaptureAsyncLog.testWriterGate = gate1
        var phase1EntryCount = 0
        try {
            assertTrue(CaptureAsyncLog.offer("async-log-line-a", sink))
            val started = System.nanoTime()
            var accepted = 0
            var rejected = 0
            repeat(2_000) {
                if (CaptureAsyncLog.offer("async-log-line-a", sink)) {
                    accepted++
                } else {
                    rejected++
                }
            }
            val elapsedMs = (System.nanoTime() - started) / 1_000_000
            assertTrue(
                "2,000 offers against a stuck sink never block the offerer " +
                    "(was ${elapsedMs}ms)",
                elapsedMs < 5_000,
            )
            assertEquals(
                "every offer is accounted: accepted, or a drop the caller counted",
                2_000, accepted + rejected,
            )
            assertTrue(
                "the total cap binds: a 2,000-offer flood against a " +
                    "${CaptureAsyncLog.MAX_TOTAL_PENDING} cap drops some",
                rejected > 0,
            )
            assertEquals(
                "pending total sits AT the declared bound under the flood",
                CaptureAsyncLog.MAX_TOTAL_PENDING,
                CaptureAsyncLog.pendingTotalForTest(),
            )
            assertEquals(
                "every accepted repeat coalesced into the line's single entry",
                accepted + 1,
                CaptureAsyncLog.pendingCountForTest(sink, "async-log-line-a"),
            )
            phase1EntryCount = accepted + 1
            assertTrue(
                "distinct count stays within its bound",
                CaptureAsyncLog.pendingDistinctForTest() <=
                    CaptureAsyncLog.MAX_DISTINCT_PENDING,
            )
        } finally {
            CaptureAsyncLog.testWriterGate = null
            gate1.countDown()
        }
        // The backlog drains as ONE coalesced line. The wait
        // is for TRUE idle (audit 7250232206): pending == 0
        // alone proves only dequeue, not completed delivery.
        assertTrue(
            "backlog fully delivered (true idle), not just dequeued",
            CaptureAsyncLog.awaitIdleForTest(15_000),
        )
        val aLines = received.filter { it.startsWith("async-log-line-a") }
        assertEquals(
            "one coalesced drain line, nothing more",
            1, aLines.size,
        )
        assertTrue(
            "the coalesced line renders its count",
            aLines.any { it.contains("×$phase1EntryCount") },
        )
        // Phase 2: distinct bound, same gate discipline: the
        // first line occupies one distinct slot, so the 100
        // distinct offers fill the remaining MAX-1.
        val gate2 = CountDownLatch(1)
        CaptureAsyncLog.testWriterGate = gate2
        try {
            assertTrue(CaptureAsyncLog.offer("async-log-line-b", sink))
            var acceptedDistinct = 0
            var rejectedDistinct = 0
            repeat(100) { i ->
                if (CaptureAsyncLog.offer("async-log-distinct-$i", sink)) {
                    acceptedDistinct++
                } else {
                    rejectedDistinct++
                }
            }
            assertEquals(
                "every distinct offer is accounted: accepted, or caller-counted",
                100, acceptedDistinct + rejectedDistinct,
            )
            assertTrue(
                "the distinct cap binds under a 100-distinct flood",
                rejectedDistinct > 0,
            )
            assertEquals(
                "distinct pending sits AT the declared bound under the flood",
                CaptureAsyncLog.MAX_DISTINCT_PENDING,
                CaptureAsyncLog.pendingDistinctForTest(),
            )
            assertEquals(
                "the first line is a single entry of count 1",
                1,
                CaptureAsyncLog.pendingCountForTest(sink, "async-log-line-b"),
            )
        } finally {
            CaptureAsyncLog.testWriterGate = null
            gate2.countDown()
        }
        // Hygiene (audit 7250232206): end truly idle — the
        // phase-2 batch must be fully DELIVERED, not merely
        // dequeued, before the next test counts the shared
        // backlog exactly.
        assertTrue(
            "backlog fully delivered before the test ends",
            CaptureAsyncLog.awaitIdleForTest(15_000),
        )
    }

    @Test
    fun asyncLog_stuckLogger_coordinatorDropsCounted_offerPathStaysBounded() =
        runBlocking {
            // Audit 7243232078 (A06 regression), coordinator
            // level: the production logger is STUCK (its sink
            // never returns until released) while a slow journal
            // store makes every offer emit a lag line. The old
            // per-instance executor queued one task per line
            // without bound; now the lines coalesce into the
            // bounded process-wide backlog, the excess is
            // counted in droppedLogLines (a narrative-loss
            // metric, independent of incident accounting), and
            // the capture path itself never waits on the logger.
            val release = CountDownLatch(1)
            val stuckLogger = object : CaptureLogSink {
                override fun logEvent(pkg: String, text: String) = Unit

                override fun logLocal(text: String) {
                    val deadline = System.currentTimeMillis() + 30_000L
                    while (release.count > 0 &&
                        System.currentTimeMillis() < deadline
                    ) {
                        try {
                            release.await(50, TimeUnit.MILLISECONDS)
                        } catch (_: InterruptedException) {
                            // Swallowed on purpose (stuck sink).
                        }
                    }
                }
            }
            val health = FakeCaptureHealthStore()
            health.journalWriteDelayMs = 3_000
            coordinator = newCoordinator(
                healthStore = health,
                loggerOverride = stuckLogger,
            )
            val latch = blockExecutorWith(POST_TIME)
            try {
                val started = System.currentTimeMillis()
                for (i in 1..600) {
                    coordinator.capture(
                        snapshot(postTime = POST_TIME + i * 1_000L),
                    )
                }
                val elapsed = System.currentTimeMillis() - started
                assertTrue(
                    "600 dropping captures never wait on the stuck logger " +
                        "(was ${elapsed}ms)",
                    elapsed < 15_000,
                )
                awaitCondition("excess log lines counted as dropped") {
                    coordinator.counters().droppedLogLines > 0
                }
                assertTrue(
                    "the shared backlog never exceeds its declared bound",
                    CaptureAsyncLog.pendingTotalForTest() <=
                        CaptureAsyncLog.MAX_TOTAL_PENDING,
                )
                assertTrue(
                    "the lag itself is still accounted as journal lag",
                    coordinator.counters().healthJournalTimeouts > 0,
                )
            } finally {
                release.countDown()
                latch.countDown()
                // Leave no slow drain behind: this test's
                // journal thread holds the PROCESS-WIDE journal
                // lock inside each 3 s write, and a drain that
                // outlives the test would delay neighbouring
                // tests' journal syncs. Heal the store and let
                // the journal catch up before the test ends
                // (the same hygiene the burst test uses).
                health.journalWriteDelayMs = 0
                runCatching { coordinator.close() }
                runCatching {
                    awaitCondition("journal caught up before the test ends") {
                        val j = JSONObject(health.journal ?: "{}")
                        val d = JSONObject(health.doc ?: "{}")
                        j.optLong("offered", 0L) - j.optLong("dropped", 0L) ==
                            d.optLong("applied_count", 0L)
                    }
                }
                // Hygiene (audit 7250232206): the released
                // sink drains the shared backlog — wait for
                // TRUE idle (delivery complete), not just
                // dequeue, before the next test counts it.
                runCatching {
                    assertTrue(
                        "backlog fully delivered before the test ends",
                        CaptureAsyncLog.awaitIdleForTest(15_000),
                    )
                }
            }
            Unit
        }

    @Test
    fun asyncLog_repeatedCoordinatorReplacement_noThreadGrowth() = runBlocking {
        // Audit 7243232078 (A06 regression): replacing the
        // coordinator repeatedly must not accumulate logging
        // threads or queues. The old per-instance executor
        // started one thread per instance and never shut it
        // down (five instances = five pinned threads); the
        // bounded logger is process-wide, so after any number
        // of replacements exactly one lag-log thread exists.
        fun lagLogThreads(): Int =
            Thread.getAllStackTraces().keys.count {
                it.name == "paylist-journal-laglog" && it.isAlive
            }
        // Exercise the logger once so its thread exists.
        CaptureAsyncLog.offer("async-log-replacement-probe") { }
        awaitCondition("the single process-wide log thread is running") {
            lagLogThreads() == 1
        }
        repeat(5) { round ->
            // A fresh store per round with a slow journal:
            // this instance's saturation drops offer incident
            // records whose journal sync times out, emitting a
            // lag line through THIS instance's logger — the
            // per-instance hand-off the old design leaked a
            // thread on.
            val health = FakeCaptureHealthStore()
            health.journalWriteDelayMs = 3_000
            val instance = newCoordinator(healthStore = health)
            val latch = CountDownLatch(1)
            modeReaderLatch = latch
            try {
                val base = eventDao.count()
                instance.capture(
                    snapshot(postTime = POST_TIME + round * 100_000L),
                )
                awaitCondition("round $round: blocker staged") {
                    eventDao.count() == base + 1
                }
                for (i in 1..4) {
                    instance.capture(
                        snapshot(
                            postTime = POST_TIME + round * 100_000L +
                                i * 1_000L,
                        ),
                    )
                }
                awaitCondition("round $round: the instance emitted a lag line") {
                    instance.counters().healthJournalTimeouts > 0
                }
            } finally {
                modeReaderLatch = null
                latch.countDown()
                // Heal before close so this round's journal
                // drain settles inside the close instead of
                // holding the process-wide journal lock into
                // the next round (or the next test).
                health.journalWriteDelayMs = 0
                runCatching { instance.close() }
            }
            assertEquals(
                "round $round: still exactly one lag-log thread",
                1, lagLogThreads(),
            )
        }
    }

    @Test
    fun asyncLog_sinkAttribution_sameTextDifferentOwners_eachSinkGetsOwnCoalescedLine() =
        runBlocking {
            // Audit 7247869993 (A06 P2): coalescing used to be
            // keyed by TEXT alone — an identical line offered
            // by a second owner merged into the first owner's
            // entry and was delivered to the FIRST owner's
            // sink (attribution lost). The key is now (owner
            // identity, text): identical text from different
            // owners stays in separate entries and reaches its
            // own sink, while repeats from the SAME owner
            // still coalesce into one entry.
            assertTrue(
                "logger truly idle (delivery complete) before the test",
                CaptureAsyncLog.awaitIdleForTest(15_000),
            )
            val receivedA = java.util.Collections.synchronizedList(
                mutableListOf<String>(),
            )
            val receivedB = java.util.Collections.synchronizedList(
                mutableListOf<String>(),
            )
            val ownerA = Any()
            val ownerB = Any()
            val sinkA: (String) -> Unit = { receivedA.add(it) }
            val sinkB: (String) -> Unit = { receivedB.add(it) }
            // Park the worker in a blocking sink so the
            // offers below accumulate instead of racing drains.
            val release = CountDownLatch(1)
            val entered = CountDownLatch(1)
            try {
                assertTrue(
                    CaptureAsyncLog.offer(
                        Any(),
                        "async-log-attribution-blocker",
                        { _ ->
                            entered.countDown()
                            release.await(15, TimeUnit.SECONDS)
                        },
                    ),
                )
                assertTrue(
                    "worker parked in the blocking sink",
                    entered.await(15, TimeUnit.SECONDS),
                )
                repeat(3) {
                    assertTrue(
                        CaptureAsyncLog.offer(
                            ownerA, "async-log-shared-text", sinkA,
                        ),
                    )
                    assertTrue(
                        CaptureAsyncLog.offer(
                            ownerB, "async-log-shared-text", sinkB,
                        ),
                    )
                }
                assertEquals(
                    "identical text from two owners = two pending entries",
                    2, CaptureAsyncLog.pendingDistinctForTest(),
                )
                assertEquals(
                    "three offers per owner pending",
                    6, CaptureAsyncLog.pendingTotalForTest(),
                )
            } finally {
                release.countDown()
            }
            awaitCondition("each sink received its own coalesced line") {
                receivedA.size == 1 && receivedB.size == 1
            }
            assertTrue(
                "owner A's sink got A's line, coalesced ×3",
                receivedA[0].startsWith("async-log-shared-text") &&
                    receivedA[0].contains("×3"),
            )
            assertTrue(
                "owner B's sink got B's line, coalesced ×3",
                receivedB[0].startsWith("async-log-shared-text") &&
                    receivedB[0].contains("×3"),
            )
            // Hygiene: leave the shared backlog empty — the
            // bounded-backlog test counts pending lines
            // exactly and must not inherit residue. True idle
            // (audit 7250232206), not dequeue-only.
            assertTrue(
                "backlog fully delivered before the test ends",
                CaptureAsyncLog.awaitIdleForTest(15_000),
            )
            Unit
        }

    @Test
    fun asyncLog_deliveryFailure_throwingSink_countedExactly_workerSurvives() =
        runBlocking {
            // Audit 7247869993 (A06 P2): a sink exception used
            // to be swallowed silently by the worker, so the
            // admission-drop metric never showed DELIVERY
            // failures. Now the worker catches the throw,
            // reports the number of narrative lines lost
            // (coalesced repeats included) through the entry's
            // delivery-failure callback, and keeps delivering
            // the rest of the batch.
            assertTrue(
                "logger truly idle (delivery complete) before the test",
                CaptureAsyncLog.awaitIdleForTest(15_000),
            )
            val lostLines = AtomicLong(0)
            val failureCalls = AtomicInteger(0)
            val throwingOwner = Any()
            val throwingSink: (String) -> Unit = {
                throw RuntimeException("injected sink failure")
            }
            val received = java.util.Collections.synchronizedList(
                mutableListOf<String>(),
            )
            val goodOwner = Any()
            val release = CountDownLatch(1)
            val entered = CountDownLatch(1)
            try {
                assertTrue(
                    CaptureAsyncLog.offer(
                        Any(),
                        "async-log-delivery-blocker",
                        { _ ->
                            entered.countDown()
                            release.await(15, TimeUnit.SECONDS)
                        },
                    ),
                )
                assertTrue(
                    "worker parked in the blocking sink",
                    entered.await(15, TimeUnit.SECONDS),
                )
                repeat(3) {
                    assertTrue(
                        CaptureAsyncLog.offer(
                            throwingOwner,
                            "async-log-throwing-line",
                            throwingSink,
                        ) { lost ->
                            failureCalls.incrementAndGet()
                            lostLines.addAndGet(lost.toLong())
                        },
                    )
                }
                assertTrue(
                    CaptureAsyncLog.offer(
                        goodOwner,
                        "async-log-after-throw",
                        { line -> received.add(line) },
                    ),
                )
            } finally {
                release.countDown()
            }
            awaitCondition("the coalesced delivery failure was reported") {
                lostLines.get() == 3L
            }
            assertEquals(
                "one coalesced entry = one delivery attempt = one report",
                1, failureCalls.get(),
            )
            awaitCondition("worker survived and delivered the next entry") {
                received.any { it.startsWith("async-log-after-throw") }
            }
            assertTrue(
                "the worker thread is still alive after the throw",
                CaptureAsyncLog.workerAliveForTest(),
            )
            assertTrue(
                "backlog fully delivered before the test ends",
                CaptureAsyncLog.awaitIdleForTest(15_000),
            )
            Unit
        }

    @Test
    fun asyncLog_deliveryFailure_coordinatorCounter_independentOfIncidents() =
        runBlocking {
            // Audit 7247869993 (A06 P2), coordinator level:
            // the production logger's logLocal THROWS on every
            // lag line. Those lines were ADMITTED by the async
            // logger, so they must land in the separate
            // logDeliveryFailures counter — not in
            // droppedLogLines (admission), and never in any
            // incident or journal counter.
            val throwingLogger = object : CaptureLogSink {
                override fun logEvent(pkg: String, text: String) = Unit

                override fun logLocal(text: String) {
                    throw RuntimeException("injected log failure")
                }
            }
            val health = FakeCaptureHealthStore()
            health.journalWriteDelayMs = 3_000
            coordinator = newCoordinator(
                healthStore = health,
                loggerOverride = throwingLogger,
            )
            val latch = blockExecutorWith(POST_TIME)
            try {
                for (i in 1..200) {
                    coordinator.capture(
                        snapshot(postTime = POST_TIME + i * 1_000L),
                    )
                }
                awaitCondition("lag lines failed delivery and were counted") {
                    coordinator.counters().logDeliveryFailures > 0
                }
                assertTrue(
                    "the lag itself is still accounted as journal lag",
                    coordinator.counters().healthJournalTimeouts > 0,
                )
            } finally {
                latch.countDown()
                // Same hygiene as the stuck-logger test: heal
                // the store and let the journal catch up before
                // the test ends, so no slow drain holds the
                // process-wide journal lock into other tests.
                health.journalWriteDelayMs = 0
                runCatching { coordinator.close() }
                runCatching {
                    awaitCondition("journal caught up before the test ends") {
                        val j = JSONObject(health.journal ?: "{}")
                        val d = JSONObject(health.doc ?: "{}")
                        j.optLong("offered", 0L) - j.optLong("dropped", 0L) ==
                            d.optLong("applied_count", 0L)
                    }
                }
                // Hygiene: lag lines offered during close()
                // must be fully delivered (here: failed and
                // counted) before the test ends — the shared
                // backlog is counted exactly by other tests.
                // True idle (audit 7250232206), not dequeue.
                runCatching {
                    assertTrue(
                        "backlog fully delivered before the test ends",
                        CaptureAsyncLog.awaitIdleForTest(15_000),
                    )
                }
            }
            Unit
        }

    @Test
    fun asyncLog_threadStartFailure_offerReturnsFalse_recoversWhenFactoryRestored() =
        runBlocking {
            // Audit 7247869993 (A06 P2): worker creation/start
            // used to be able to throw out of offer(),
            // contradicting its never-throws contract. A
            // failed start is now caught inside the offer
            // lock: the offer is rolled back and reported as
            // an admission drop (offer returns false), no
            // half-live worker state remains, and the next
            // offer retries the start.
            assertTrue(
                "logger truly idle (delivery complete) before the test",
                CaptureAsyncLog.awaitIdleForTest(15_000),
            )
            fun lagLogThreads(): Int =
                Thread.getAllStackTraces().keys.count {
                    it.name == "paylist-journal-laglog" && it.isAlive
                }
            // Stop handshake (audit 7250232206): success is
            // returned ONLY once the previous worker thread
            // is confirmed dead — the old reset interrupted
            // and dropped the reference, then this test
            // POLLED thread enumeration to guess the rest.
            assertTrue(
                "stop handshake confirms the previous worker is dead",
                CaptureAsyncLog.stopWorkerForTest(15_000),
            )
            assertEquals(
                "previous worker thread is gone",
                0, lagLogThreads(),
            )
            val defaultFactory = CaptureAsyncLog.workerThreadFactory
            val startAttempts = AtomicInteger(0)
            CaptureAsyncLog.workerThreadFactory = {
                startAttempts.incrementAndGet()
                object : Thread() {
                    override fun start() {
                        throw RuntimeException("injected start failure")
                    }
                }
            }
            try {
                assertFalse(
                    "offer reports an admission drop instead of throwing",
                    CaptureAsyncLog.offer(
                        Any(), "async-log-start-failure", { },
                    ),
                )
                assertFalse(
                    CaptureAsyncLog.offer(
                        Any(), "async-log-start-failure-again", { },
                    ),
                )
                assertEquals(
                    "failed offers are rolled back, nothing stays pending",
                    0, CaptureAsyncLog.pendingTotalForTest(),
                )
                assertEquals(
                    "each failed offer retried the start once, under the lock",
                    2, startAttempts.get(),
                )
                assertFalse(
                    "no half-live worker after the failed starts",
                    CaptureAsyncLog.workerAliveForTest(),
                )
            } finally {
                CaptureAsyncLog.workerThreadFactory = defaultFactory
            }
            // With the factory restored, the next offer
            // starts the worker and the line is delivered.
            val delivered = CountDownLatch(1)
            assertTrue(
                CaptureAsyncLog.offer(
                    Any(),
                    "async-log-after-start-failure",
                    { delivered.countDown() },
                ),
            )
            assertTrue(
                "line delivered after the factory was restored",
                delivered.await(15, TimeUnit.SECONDS),
            )
            assertTrue(CaptureAsyncLog.workerAliveForTest())
            assertTrue(
                "backlog fully delivered before the test ends",
                CaptureAsyncLog.awaitIdleForTest(15_000),
            )
            Unit
        }

    @Test
    fun asyncLog_awaitIdle_waitsForInFlightDelivery_notJustDequeue() {
        // Audit 7250232206 (A06 P2, test reliability):
        // pendingTotal == 0 proves only that the worker
        // DEQUEUED the batch — delivery happens afterwards,
        // outside the lock. awaitIdleForTest must therefore
        // track the in-flight batch: it must NOT return
        // while the sink is still parked mid-write, and must
        // return once the write actually completes.
        assertTrue(
            "logger truly idle before the test",
            CaptureAsyncLog.awaitIdleForTest(15_000),
        )
        val entered = CountDownLatch(1)
        val release = CountDownLatch(1)
        val delivered = AtomicBoolean(false)
        val sink: (String) -> Unit = { _ ->
            entered.countDown()
            release.await(15, TimeUnit.SECONDS)
            delivered.set(true)
        }
        assertTrue(
            CaptureAsyncLog.offer(Any(), "async-log-inflight-line", sink),
        )
        assertTrue(
            "worker is parked inside the sink write",
            entered.await(15, TimeUnit.SECONDS),
        )
        assertEquals(
            "the batch is dequeued: nothing pending",
            0, CaptureAsyncLog.pendingTotalForTest(),
        )
        assertEquals(
            "but one batch is still in flight",
            1, CaptureAsyncLog.inFlightBatchesForTest(),
        )
        assertFalse(
            "idle wait must NOT return while delivery is in flight",
            CaptureAsyncLog.awaitIdleForTest(300),
        )
        assertFalse("the sink write has not completed", delivered.get())
        release.countDown()
        assertTrue(
            "idle once delivery actually completes",
            CaptureAsyncLog.awaitIdleForTest(15_000),
        )
        assertTrue(delivered.get())
        assertEquals(0, CaptureAsyncLog.inFlightBatchesForTest())
    }

    @Test
    fun asyncLog_stopHandshake_sinkSwallowsInterrupt_noFalseCleanReset() {
        // Audit 7250232206 (A06 P2, test reliability): the
        // old reset interrupted the worker and dropped its
        // reference WITHOUT joining — a sink that swallows
        // the interrupt left the old worker alive while the
        // reset reported clean. The handshake must instead
        // FAIL EXPLICITLY (return false) while the worker is
        // still alive, keep the reference so the stop can be
        // re-confirmed later, and only report success once
        // the thread is really dead.
        assertTrue(
            "logger truly idle before the test",
            CaptureAsyncLog.awaitIdleForTest(15_000),
        )
        val entered = CountDownLatch(1)
        val release = CountDownLatch(1)
        val swallowingSink: (String) -> Unit = { _ ->
            entered.countDown()
            // Swallows interrupts on purpose and keeps
            // waiting: only the release latch ends this
            // write, so neither interrupt nor patience with
            // a short bound can stop this worker.
            val deadline = System.currentTimeMillis() + 30_000L
            while (release.count > 0 &&
                System.currentTimeMillis() < deadline
            ) {
                try {
                    release.await(50, TimeUnit.MILLISECONDS)
                } catch (_: InterruptedException) {
                    // Swallowed on purpose (stuck sink).
                }
            }
        }
        assertTrue(
            CaptureAsyncLog.offer(
                Any(), "async-log-stop-line", swallowingSink,
            ),
        )
        assertTrue(
            "worker is parked inside the swallowing sink",
            entered.await(15, TimeUnit.SECONDS),
        )
        // Interrupt the worker exactly as the old reset did:
        // the sink swallows it and the worker stays alive.
        Thread.getAllStackTraces().keys
            .filter { it.name == "paylist-journal-laglog" && it.isAlive }
            .forEach { it.interrupt() }
        assertFalse(
            "stop must NOT report clean while the worker lives",
            CaptureAsyncLog.stopWorkerForTest(500),
        )
        assertTrue(
            "the worker reference was kept: worker still tracked alive",
            CaptureAsyncLog.workerAliveForTest(),
        )
        release.countDown()
        assertTrue(
            "once the sink returns, the stop confirms termination",
            CaptureAsyncLog.stopWorkerForTest(15_000),
        )
        assertFalse(
            "no worker remains after the confirmed stop",
            CaptureAsyncLog.workerAliveForTest(),
        )
        assertEquals(
            "no lag-log thread remains after the confirmed stop",
            0,
            Thread.getAllStackTraces().keys.count {
                it.name == "paylist-journal-laglog" && it.isAlive
            },
        )
        assertTrue(
            "logger idle after the confirmed stop",
            CaptureAsyncLog.awaitIdleForTest(15_000),
        )
    }

    @Test
    fun asyncLog_stopHandshake_confirmedStop_noStaleWritesIntoNextSink() =
        runBlocking {
            // Audit 7250232206 (A06 P2, test reliability):
            // after a CONFIRMED stop, no stale worker may
            // write into the next test's sink: the old worker
            // is dead, a fresh worker serves later offers, and
            // the old sink receives nothing further.
            assertTrue(
                "logger truly idle before the test",
                CaptureAsyncLog.awaitIdleForTest(15_000),
            )
            val receivedA = java.util.Collections.synchronizedList(
                mutableListOf<String>(),
            )
            val entered = CountDownLatch(1)
            val release = CountDownLatch(1)
            val sinkA: (String) -> Unit = { line ->
                receivedA.add(line)
                entered.countDown()
                release.await(15, TimeUnit.SECONDS)
            }
            assertTrue(
                CaptureAsyncLog.offer(Any(), "async-log-stop-a", sinkA),
            )
            assertTrue(
                "worker parked inside sink A",
                entered.await(15, TimeUnit.SECONDS),
            )
            release.countDown()
            assertTrue(
                "stop confirms the old worker is dead",
                CaptureAsyncLog.stopWorkerForTest(15_000),
            )
            val aCountAtStop = receivedA.size
            assertEquals("sink A got exactly its one line", 1, aCountAtStop)
            val receivedB = java.util.Collections.synchronizedList(
                mutableListOf<String>(),
            )
            assertTrue(
                CaptureAsyncLog.offer(
                    Any(), "async-log-next-sink",
                    { line -> receivedB.add(line) },
                ),
            )
            awaitCondition("the fresh worker delivered to sink B") {
                receivedB.any { it.startsWith("async-log-next-sink") }
            }
            assertEquals(
                "sink A received nothing after the confirmed stop",
                aCountAtStop, receivedA.size,
            )
            assertEquals(
                "exactly one (fresh) lag-log thread serves sink B",
                1,
                Thread.getAllStackTraces().keys.count {
                    it.name == "paylist-journal-laglog" && it.isAlive
                },
            )
            assertTrue(
                "backlog fully delivered before the test ends",
                CaptureAsyncLog.awaitIdleForTest(15_000),
            )
            Unit
        }

    @Test
    fun asyncLog_twoCoordinatorsOwnSinks_deliveryFailuresAttributedPerCoordinator() =
        runBlocking {
            // Audit 7250232206 (A06 P2): the sink contract,
            // locked at coordinator level. Production wires
            // ONE coordinator per process with its OWN
            // CaptureLogSink instance (PaylistApplication),
            // and the coordinator offers with that instance
            // as the attribution owner — sharing one sink
            // object between coordinators is not a supported
            // configuration. Here two coordinators with their
            // OWN throwing loggers emit IDENTICAL lag-line
            // texts against slow journals: under the old
            // text-only coalescing key those lines would have
            // merged into the FIRST coordinator's entry, only
            // its delivery-failure callback would have fired,
            // and the second coordinator's counter would have
            // stayed at zero. Both counters moving proves the
            // failures are attributed per coordinator.
            fun throwingLogger() = object : CaptureLogSink {
                override fun logEvent(pkg: String, text: String) = Unit

                override fun logLocal(text: String) {
                    throw RuntimeException("injected log failure")
                }
            }
            val healthA = FakeCaptureHealthStore()
            healthA.journalWriteDelayMs = 3_000
            val healthB = FakeCaptureHealthStore()
            healthB.journalWriteDelayMs = 3_000
            val coordA = newCoordinator(
                healthStore = healthA,
                loggerOverride = throwingLogger(),
            )
            val coordB = newCoordinator(
                healthStore = healthB,
                loggerOverride = throwingLogger(),
            )
            try {
                for (i in 1..120) {
                    coordA.capture(
                        snapshot(postTime = POST_TIME + i * 1_000L),
                    )
                    coordB.capture(
                        snapshot(
                            postTime = POST_TIME + 500_000L + i * 1_000L,
                        ),
                    )
                }
                awaitCondition(
                    "each coordinator counted its OWN delivery failures",
                    timeoutMs = 30_000,
                ) {
                    coordA.counters().logDeliveryFailures > 0 &&
                        coordB.counters().logDeliveryFailures > 0
                }
            } finally {
                healthA.journalWriteDelayMs = 0
                healthB.journalWriteDelayMs = 0
                runCatching { coordA.close() }
                runCatching { coordB.close() }
                // Hygiene: lines offered during close() must
                // be fully delivered (failed + counted) so no
                // residue reaches the exact-count tests.
                runCatching {
                    assertTrue(
                        "backlog fully delivered before the test ends",
                        CaptureAsyncLog.awaitIdleForTest(15_000),
                    )
                }
            }
            Unit
        }

    @Test
    fun closeAdmission_beginCloseBarrier_successorSeesMarkAndClaimTogether() =
        runBlocking {
            // Audit 7243232078 (A03 P2), the close-admission
            // verification: the predecessor's close is parked
            // INSIDE beginClose — closing mark set, claim not
            // yet sampled — with its writer stuck alive. A
            // successor constructed meanwhile cannot complete
            // a fence verdict at all (its verdict reads the
            // same registry lock the parked section holds), so
            // it cannot stage; a concurrent second close()
            // still returns at once at the one-shot CAS. Once
            // the close resumes and the writer exits, the
            // successor proceeds.
            val health = FakeCaptureHealthStore()
            coordinator = newCoordinator(healthStore = health)
            val latch = blockExecutorWith(POST_TIME)
            val writerLatch = CountDownLatch(1)
            val beginParked = CountDownLatch(1)
            val beginResume = CountDownLatch(1)
            val parkOnce = AtomicBoolean(true)
            CaptureOwnershipRegistry.beginCloseBarrierHook = {
                if (parkOnce.compareAndSet(true, false)) {
                    beginParked.countDown()
                    beginResume.await(15, TimeUnit.SECONDS)
                }
            }
            try {
                awaitCondition("blocker capture-log row written") {
                    store.captureLog.values.any {
                        it.outcome == CaptureOutcome.CAPTURED
                    }
                }
                for (i in 1..3) {
                    coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
                }
                captureLogDao.insertBlockLatch = writerLatch
                coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
                awaitCondition("writer stuck inside the overflow insert") {
                    captureLogDao.insertEntered.get() >= 1
                }
                val closeThread = Thread { coordinator.close() }
                closeThread.start()
                assertTrue(
                    "close parked inside beginClose",
                    beginParked.await(15, TimeUnit.SECONDS),
                )
                // Concurrent second close: a no-op at the CAS,
                // returns immediately even mid-handshake.
                val secondClose = Thread { coordinator.close() }
                secondClose.start()
                secondClose.join(5_000)
                assertFalse(
                    "concurrent close() returns at the CAS",
                    secondClose.isAlive,
                )
                // Successor constructed while the close is
                // parked inside its first registry section.
                val eventsBefore = eventDao.count()
                val successor = newCoordinator(healthStore = health)
                try {
                    successor.capture(snapshot(postTime = POST_TIME + 9_000L))
                    Thread.sleep(800)
                    assertEquals(
                        "successor cannot stage while the close is " +
                            "parked inside beginClose",
                        eventsBefore, eventDao.count(),
                    )
                    beginResume.countDown()
                    writerLatch.countDown()
                    closeThread.join(20_000)
                    assertFalse("close() returned", closeThread.isAlive)
                    awaitCondition(
                        "successor proceeds once the predecessor's " +
                            "threads exited",
                    ) {
                        eventDao.count() == eventsBefore + 1
                    }
                } finally {
                    runCatching { successor.close() }
                }
            } finally {
                CaptureOwnershipRegistry.beginCloseBarrierHook = null
                beginResume.countDown()
                captureLogDao.insertBlockLatch = null
                writerLatch.countDown()
                latch.countDown()
            }
        }

    @Test
    fun exitedHalves_retirement_retainedWhileCloseOrThreadsOutstanding_thenRetired() =
        runBlocking {
            // Audit 7243232078 (A03 P2): the registry's exit
            // records are retained exactly while they are
            // load-bearing — close() not yet returned, or a
            // pipeline thread not yet exited — and retired
            // once BOTH facts land, in either order. A stuck
            // writer keeps its record (and its claim) after
            // close() returns; its later exit retires both. A
            // clean close retires the record by the time
            // close() returns.
            val baselineRecords =
                CaptureOwnershipRegistry.trackedExitRecordsForTest()
            val baselinePending =
                CaptureOwnershipRegistry.pendingRetirementsForTest()
            // Order 1: close returns first, exit lands later.
            val health = FakeCaptureHealthStore()
            coordinator = newCoordinator(healthStore = health)
            val latch = blockExecutorWith(POST_TIME)
            val writerLatch = CountDownLatch(1)
            try {
                awaitCondition("blocker capture-log row written") {
                    store.captureLog.values.any {
                        it.outcome == CaptureOutcome.CAPTURED
                    }
                }
                for (i in 1..3) {
                    coordinator.capture(snapshot(postTime = POST_TIME + i * 1_000L))
                }
                captureLogDao.insertBlockLatch = writerLatch
                coordinator.capture(snapshot(postTime = POST_TIME + 4 * 1_000L))
                awaitCondition("writer stuck inside the overflow insert") {
                    captureLogDao.insertEntered.get() >= 1
                }
                coordinator.close()
                assertEquals(
                    "exit record retained while the writer is stuck",
                    baselineRecords + 1,
                    CaptureOwnershipRegistry.trackedExitRecordsForTest(),
                )
                assertEquals(
                    "retirement pending on the stuck half",
                    baselinePending + 1,
                    CaptureOwnershipRegistry.pendingRetirementsForTest(),
                )
                writerLatch.countDown()
                awaitCondition("record retired once the stuck half exited") {
                    CaptureOwnershipRegistry.trackedExitRecordsForTest() ==
                        baselineRecords &&
                        CaptureOwnershipRegistry.pendingRetirementsForTest() ==
                        baselinePending
                }
            } finally {
                captureLogDao.insertBlockLatch = null
                writerLatch.countDown()
                latch.countDown()
            }
            // Order 2: both halves exit inside the close.
            val clean = newCoordinator(healthStore = FakeCaptureHealthStore())
            clean.close()
            awaitCondition("clean close retires its record by return") {
                CaptureOwnershipRegistry.trackedExitRecordsForTest() ==
                    baselineRecords &&
                    CaptureOwnershipRegistry.pendingRetirementsForTest() ==
                    baselinePending
            }
        }

    @Test
    fun successorConstructedBeforeClose_claimBindsItsVerdictOnceLanded() =
        runBlocking {
            // Audit 7243232078 (A03 P2), pre-claim admission,
            // verified at the boundary the construction
            // contract states: a successor constructed BEFORE
            // the predecessor's close begins is a CONCURRENT
            // instance — it processes, and nothing retroactively
            // excludes work its threads already admitted. But
            // the moment the predecessor's close lands its
            // claim, that claim binds the earlier instance's
            // verdict and diagnostics (successorFenced), and it
            // clears when the predecessor's threads exit. (The
            // supported replacement order — predecessor close
            // initiated first, successor constructed second —
            // is what the other admission tests prove; see the
            // construction contract in
            // docs/stage-d-capture-health.md.)
            val health = FakeCaptureHealthStore()
            val early = newCoordinator(healthStore = health)
            try {
                val eventsBefore = eventDao.count()
                early.capture(snapshot(postTime = POST_TIME + 50_000L))
                awaitCondition("concurrent instance processes before any close") {
                    eventDao.count() == eventsBefore + 1
                }
                assertFalse(
                    "no claim stands before the predecessor closes",
                    early.degradedState().successorFenced,
                )
                // The predecessor (the field coordinator) now
                // closes with its writer stuck: the claim lands.
                coordinator = newCoordinator(healthStore = health)
                val latch = CountDownLatch(1)
                modeReaderLatch = latch
                val writerLatch = CountDownLatch(1)
                try {
                    val predBase = eventDao.count()
                    coordinator.capture(snapshot(postTime = POST_TIME))
                    awaitCondition("predecessor blocker staged (worker held)") {
                        eventDao.count() == predBase + 1
                    }
                    for (i in 1..3) {
                        coordinator.capture(
                            snapshot(postTime = POST_TIME + i * 1_000L),
                        )
                    }
                    captureLogDao.insertBlockLatch = writerLatch
                    coordinator.capture(
                        snapshot(postTime = POST_TIME + 4 * 1_000L),
                    )
                    awaitCondition("writer stuck inside the overflow insert") {
                        captureLogDao.insertEntered.get() >= 1
                    }
                    coordinator.close()
                    assertTrue(
                        "the landed claim binds the earlier instance's verdict",
                        early.degradedState().successorFenced,
                    )
                    writerLatch.countDown()
                    awaitCondition("claim clears when the threads exit") {
                        !early.degradedState().successorFenced
                    }
                } finally {
                    captureLogDao.insertBlockLatch = null
                    writerLatch.countDown()
                    latch.countDown()
                }
            } finally {
                runCatching { early.close() }
            }
        }

}
