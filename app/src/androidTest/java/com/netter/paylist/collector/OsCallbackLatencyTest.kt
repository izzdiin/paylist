package com.netter.paylist.collector

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.content.Context
import android.service.notification.StatusBarNotification
import androidx.room.Room
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.netter.paylist.PaylistApplication
import com.netter.paylist.Route
import com.netter.paylist.data.EventRepository
import com.netter.paylist.data.PaylistDatabase
import com.netter.paylist.migration.CutoverMode
import com.netter.paylist.migration.LegacyEnqueue
import kotlinx.coroutines.runBlocking
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import java.util.concurrent.CountDownLatch

/**
 * A07 Stage 3: callback latency on the OS-fed path, under healthy,
 * slow, and failing journal storage.
 *
 * Decomposition (stated plainly): Stage 2 proved the OS delivers
 * shade notifications into the application's coordinator. The
 * application's singleton coordinator cannot have its health store
 * substituted without a production seam, so — exactly like the JVM
 * latency tests in `CaptureOverflowTest` — this test builds a
 * coordinator through the constructor seam (fake health store,
 * barrier-held mode reader, executor capacity 3, real Room
 * repository over an in-memory database) and feeds it snapshots
 * normalized from REAL OS notifications: posted through
 * `NotificationManager`, harvested back from `activeNotifications`
 * as genuine `StatusBarNotification`s with OS-assigned identities.
 * The measured quantity is the same one the JVM round measured:
 * the synchronous `capture()` call the listener callback makes,
 * per call, while the queue overflows and each eviction pays the
 * bounded journal-offer sync (≤250 ms per sync, ≤500 ms per burst
 * by construction).
 *
 * Scenarios mirror the JVM set: (a) healthy store, (b) journal
 * writes take 3 s, (c) journal writes fail, (d) repeated bursts
 * under the slow journal (reduced scope: 4 bursts vs the JVM 12 —
 * each burst needs ten more real shade notifications). Rails are
 * the JVM rails; every sample set is printed as a LATENCY-MEASURE
 * line and mirrored to logcat (`A07-LAT`) for the CI artifact.
 *
 * This is emulator evidence (CI API 28), not a production device —
 * the same bound the JVM round stated for itself.
 */
@RunWith(AndroidJUnit4::class)
class OsCallbackLatencyTest {

    companion object {
        const val DEAD_URL = "http://127.0.0.1:9/notify-test.php"
        const val CHANNEL_ID = "a07-latency-test"
        const val TITLE = "Pembayaran berhasil"
        const val CAPACITY = 3
        const val MEASURED = 10
        const val AWAIT_TIMEOUT_MS = 30_000L
        const val POLL_MS = 100L
    }

    /** The JVM fake, transplanted: in-memory health store with
     * journal-only delay/failure injection. */
    private class FakeHealthStore : CaptureHealthStore {
        @Volatile var doc: String? = null
        @Volatile var lifecycle: String? = null
        @Volatile var journal: String? = null
        @Volatile var journalWriteDelayMs: Long = 0
        @Volatile var failJournalWrites: Boolean = false

        override fun readCaptureHealth(): String? = doc
        override fun writeCaptureHealth(json: String) {
            doc = json
        }

        override fun readCaptureLifecycle(): String? = lifecycle
        override fun writeCaptureLifecycle(json: String) {
            lifecycle = json
        }

        override fun readCaptureHealthJournal(): String? = journal
        override fun writeCaptureHealthJournal(json: String) {
            if (failJournalWrites) throw RuntimeException("injected journal failure")
            val delay = journalWriteDelayMs
            if (delay > 0) Thread.sleep(delay)
            journal = json
        }
    }

    private lateinit var app: PaylistApplication
    private lateinit var nm: NotificationManager
    private lateinit var db: PaylistDatabase
    private lateinit var testRoute: Route

    @Before
    fun setUp() {
        app = ApplicationProvider.getApplicationContext()
        nm = app.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        db = Room.inMemoryDatabaseBuilder(app, PaylistDatabase::class.java).build()
        testRoute = Route(
            id = "a07-os-latency",
            name = "A07 OS latency test",
            packages = listOf(app.packageName),
            url = DEAD_URL,
            keywords = Route.DEFAULT_KEYWORDS,
            enabled = true,
        )
        nm.createNotificationChannel(
            NotificationChannel(CHANNEL_ID, "A07 latency test", NotificationManager.IMPORTANCE_HIGH),
        )
    }

    @After
    fun tearDown() {
        runCatching { nm.cancelAll() }
        runCatching { db.close() }
    }

    private fun newCoordinator(
        health: FakeHealthStore,
        barrier: CountDownLatch,
    ): CaptureCoordinator = CaptureCoordinator(
        repository = EventRepository(
            db.eventDao(), db.deliveryDao(), db.captureStagingDao(),
            db.classificationDao(), db.transactionRunner(),
        ),
        modeReader = {
            try {
                barrier.await()
            } catch (e: InterruptedException) {
                Thread.currentThread().interrupt()
            }
            CutoverMode.WORKER_ONLY
        },
        legacyEnqueue = LegacyEnqueue { _, _, _ -> true },
        routesProvider = { listOf(testRoute) },
        deviceIdProvider = { "a07-os-latency" },
        logger = object : CaptureLogSink {
            override fun logEvent(pkg: String, text: String) {}
            override fun logLocal(text: String) {}
        },
        // The capture-log DAO argument is intentionally omitted
        // (its default is null): LH-T08 allowlists the files that
        // may reference it, and these latency scenarios assert
        // counters + the offer journal, never capture-log rows.
        executorCapacity = CAPACITY,
        healthStore = health,
        observationKeyProvider = { ByteArray(32) { 7 } },
    )

    private fun textFor(amount: Long): String {
        val grouped = "%,d".format(amount).replace(',', '.')
        return "Pembayaran Rp$grouped berhasil"
    }

    /** Posts [count] real notifications and harvests the OS's own
     * SBN objects for them, in post order. */
    private fun postAndHarvest(count: Int, idBase: Int): List<StatusBarNotification> {
        for (i in 0 until count) {
            val amount = 100_000L + i * 137L
            val notification = Notification.Builder(app, CHANNEL_ID)
                .setContentTitle(TITLE)
                .setContentText(textFor(amount))
                .setSmallIcon(android.R.drawable.ic_dialog_info)
                .build()
            nm.notify(idBase + i, notification)
        }
        val ok = awaitCondition(AWAIT_TIMEOUT_MS) {
            nm.activeNotifications.count { it.id in idBase until idBase + count } == count
        }
        assertTrue("all $count posts must become active in the shade", ok)
        return nm.activeNotifications
            .filter { it.id in idBase until idBase + count }
            .sortedWith(compareBy({ it.postTime }, { it.id }))
    }

    private fun awaitCondition(timeoutMs: Long, check: () -> Boolean): Boolean {
        val deadline = System.currentTimeMillis() + timeoutMs
        while (System.currentTimeMillis() < deadline) {
            if (runCatching { check() }.getOrDefault(false)) return true
            Thread.sleep(POLL_MS)
        }
        return runCatching { check() }.getOrDefault(false)
    }

    private fun snap(sbn: StatusBarNotification) =
        NotificationNormalizer.from(sbn, System.currentTimeMillis())

    private fun reportLatency(label: String, samples: LongArray) {
        val total = samples.sum()
        val mean = if (samples.isEmpty()) 0.0 else total.toDouble() / samples.size
        val line = "LATENCY-MEASURE $label n=${samples.size} " +
            "maxMs=${samples.maxOrNull() ?: 0L} " +
            "meanMs=${String.format(java.util.Locale.US, "%.1f", mean)} " +
            "totalMs=$total perCallMs=${samples.joinToString(",")}"
        println(line)
        android.util.Log.i("A07-LAT", line)
    }

    /**
     * One measured scenario: blocker occupies the worker (held in
     * the mode reader), the queue fills, then [measured] timed
     * capture() calls each evict one queued snapshot and pay the
     * journal-offer sync. The settle always runs — release, drain,
     * optional heal, close — with failures visible: a body failure
     * stays primary and settle failures are suppressed onto it; a
     * settle failure after a passing body fails the test.
     */
    private fun runScenario(
        label: String,
        health: FakeHealthStore,
        sbns: List<StatusBarNotification>,
        measured: Int,
        rails: (LongArray) -> Unit,
    ): LongArray {
        val barrier = CountDownLatch(1)
        val coordinator = newCoordinator(health, barrier)
        var samples = LongArray(0)
        var primary: Throwable? = null
        try {
            assertEquals(
                CaptureCoordinator.CaptureReceipt.QUEUED,
                coordinator.capture(snap(sbns[0])),
            )
            assertTrue(
                "blocker staged and worker held",
                awaitCondition(AWAIT_TIMEOUT_MS) {
                    runBlocking { db.eventDao().count() } == 1
                },
            )
            for (i in 1..CAPACITY) {
                assertEquals(
                    CaptureCoordinator.CaptureReceipt.QUEUED,
                    coordinator.capture(snap(sbns[i])),
                )
            }
            samples = LongArray(measured)
            for (i in 0 until measured) {
                val t0 = System.nanoTime()
                coordinator.capture(snap(sbns[1 + CAPACITY + i]))
                samples[i] = (System.nanoTime() - t0) / 1_000_000
            }
            reportLatency(label, samples)
            assertEquals(
                "every measured call evicted exactly one queued snapshot",
                measured.toLong(),
                coordinator.counters().droppedOverflow,
            )
            rails(samples)
        } catch (t: Throwable) {
            primary = t
        }
        // Settle (fail-visible), mirroring the JVM
        // healAndSettleLatency discipline: release, drain, heal
        // BOTH the delay and the failure BEFORE close (a still-slow
        // journal would otherwise need seconds per catch-up write
        // past close's bounded waits), close, then await the
        // durable documents and assert them as persistence
        // evidence — presence first, exact totals after.
        try {
            barrier.countDown()
            assertTrue(
                "worker drained the queued captures",
                awaitCondition(AWAIT_TIMEOUT_MS) {
                    runBlocking { db.eventDao().count() } == 1 + CAPACITY
                },
            )
            health.journalWriteDelayMs = 0
            health.failJournalWrites = false
            coordinator.close()
            assertTerminalJournal(health, measured.toLong())
        } catch (t: Throwable) {
            if (primary != null) {
                primary!!.addSuppressed(t)
            } else {
                primary = t
            }
        } finally {
            runCatching { coordinator.close() }
        }
        if (primary != null) throw primary!!
        return samples
    }

    /** Terminal journal + health-doc assertions (presence, then
     * exact totals: offered == [expectedOffered], dropped == 0,
     * applied_count == offered). */
    private fun assertTerminalJournal(health: FakeHealthStore, expectedOffered: Long) {
        assertTrue(
            "journal and health documents present at the terminal settle",
            awaitCondition(AWAIT_TIMEOUT_MS) {
                health.journal != null && health.doc != null
            },
        )
        assertTrue(
            "journal document present (absence must never default to zero)",
            health.journal != null,
        )
        assertTrue(
            "health document present (absence must never default to zero)",
            health.doc != null,
        )
        assertTrue(
            "journal caught up at the terminal settle " +
                "(journal=${health.journal}, doc=${health.doc})",
            awaitCondition(AWAIT_TIMEOUT_MS) {
                val j = JSONObject(health.journal ?: "{}")
                val d = JSONObject(health.doc ?: "{}")
                j.optLong("offered", -1L) == expectedOffered &&
                    j.optLong("offered", -1L) - j.optLong("dropped", -1L) ==
                    d.optLong("applied_count", -1L)
            },
        )
        val j = JSONObject(health.journal!!)
        val d = JSONObject(health.doc!!)
        assertEquals("journal offered is exactly the measured drops", expectedOffered, j.optLong("offered", -1L))
        assertEquals("no offered record was dropped in process", 0L, j.optLong("dropped", -1L))
        assertEquals("every offered record was durably applied", expectedOffered, d.optLong("applied_count", -1L))
    }

    @Test
    fun osLatency_healthyStore_measuredPerCall() {
        val sbns = postAndHarvest(1 + CAPACITY + MEASURED, 4300)
        runScenario("os-healthy", FakeHealthStore(), sbns, MEASURED) { samples ->
            assertTrue(
                "healthy per-call max < 500 ms (was ${samples.maxOrNull()} ms)",
                (samples.maxOrNull() ?: 0L) < 500L,
            )
            assertTrue(
                "healthy burst total < 1500 ms (was ${samples.sum()} ms)",
                samples.sum() < 1_500L,
            )
        }
    }

    @Test
    fun osLatency_slowJournal_singleBurst_measuredPerCall() {
        val health = FakeHealthStore()
        health.journalWriteDelayMs = 3_000
        val sbns = postAndHarvest(1 + CAPACITY + MEASURED, 4400)
        runScenario("os-slow-3s-single-burst", health, sbns, MEASURED) { samples ->
            assertTrue(
                "slow-journal per-call max < 1000 ms (was ${samples.maxOrNull()} ms)",
                (samples.maxOrNull() ?: 0L) < 1_000L,
            )
            assertTrue(
                "slow-journal burst total < 1500 ms (was ${samples.sum()} ms)",
                samples.sum() < 1_500L,
            )
        }
    }

    @Test
    fun osLatency_failingJournal_measuredPerCall() {
        val health = FakeHealthStore()
        health.failJournalWrites = true
        val sbns = postAndHarvest(1 + CAPACITY + MEASURED, 4500)
        runScenario("os-failing-journal", health, sbns, MEASURED) { samples ->
            assertTrue(
                "failing-journal per-call max < 1000 ms (was ${samples.maxOrNull()} ms)",
                (samples.maxOrNull() ?: 0L) < 1_000L,
            )
            assertTrue(
                "failing-journal burst total < 1500 ms (was ${samples.sum()} ms)",
                samples.sum() < 1_500L,
            )
        }
        // The scenario's terminal journal assertion is the proof
        // for this scenario: during the burst every journal write
        // failed, and after the settle's heal the close-time
        // re-sync still landed all ten offers (offered == 10,
        // applied_count == 10 in the durable documents).
        assertTrue(
            "journal doc present after heal + close",
            health.journal != null,
        )
    }

    @Test
    fun osLatency_slowJournal_repeatedBursts_noAccumulation() {
        val bursts = 4
        val health = FakeHealthStore()
        health.journalWriteDelayMs = 3_000
        val total = 1 + CAPACITY + bursts * MEASURED
        val sbns = postAndHarvest(total, 4600)
        val barrier = CountDownLatch(1)
        val coordinator = newCoordinator(health, barrier)
        var primary: Throwable? = null
        try {
            assertEquals(
                CaptureCoordinator.CaptureReceipt.QUEUED,
                coordinator.capture(snap(sbns[0])),
            )
            assertTrue(
                "blocker staged and worker held",
                awaitCondition(AWAIT_TIMEOUT_MS) {
                    runBlocking { db.eventDao().count() } == 1
                },
            )
            for (i in 1..CAPACITY) {
                assertEquals(
                    CaptureCoordinator.CaptureReceipt.QUEUED,
                    coordinator.capture(snap(sbns[i])),
                )
            }
            val perBurstTotals = LongArray(bursts)
            var next = 1 + CAPACITY
            for (b in 0 until bursts) {
                val samples = LongArray(MEASURED)
                for (i in 0 until MEASURED) {
                    val t0 = System.nanoTime()
                    coordinator.capture(snap(sbns[next + i]))
                    samples[i] = (System.nanoTime() - t0) / 1_000_000
                }
                next += MEASURED
                perBurstTotals[b] = samples.sum()
                reportLatency("os-slow-3s-burst-${b + 1}", samples)
                assertTrue(
                    "burst ${b + 1} total < 1500 ms (was ${perBurstTotals[b]} ms)",
                    perBurstTotals[b] < 1_500L,
                )
                if (b < bursts - 1) Thread.sleep(700)
            }
            assertEquals(
                "every measured call across bursts evicted exactly one",
                (bursts * MEASURED).toLong(),
                coordinator.counters().droppedOverflow,
            )
            val firstHalfMean = perBurstTotals.slice(0 until bursts / 2).average()
            val secondHalfMean = perBurstTotals.slice(bursts / 2 until bursts).average()
            android.util.Log.i(
                "A07-LAT",
                "LATENCY-MEASURE os-slow-3s-burst-totals perBurstTotalMs=" +
                    perBurstTotals.joinToString(",") +
                    " firstHalfMean=$firstHalfMean secondHalfMean=$secondHalfMean",
            )
            assertTrue(
                "no accumulation: second-half mean ($secondHalfMean ms) " +
                    "within first-half mean ($firstHalfMean ms) + 500 ms",
                secondHalfMean < firstHalfMean + 500.0,
            )
        } catch (t: Throwable) {
            primary = t
        }
        try {
            barrier.countDown()
            assertTrue(
                "worker drained the queued captures",
                awaitCondition(AWAIT_TIMEOUT_MS) {
                    runBlocking { db.eventDao().count() } == 1 + CAPACITY
                },
            )
            health.journalWriteDelayMs = 0
            health.failJournalWrites = false
            coordinator.close()
            assertTerminalJournal(health, (bursts * MEASURED).toLong())
        } catch (t: Throwable) {
            if (primary != null) primary!!.addSuppressed(t) else primary = t
        } finally {
            runCatching { coordinator.close() }
        }
        if (primary != null) throw primary!!
    }
}
