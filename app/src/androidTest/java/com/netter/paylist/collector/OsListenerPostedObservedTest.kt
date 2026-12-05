package com.netter.paylist.collector

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.service.notification.NotificationListenerService
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import com.netter.paylist.PaylistApplication
import com.netter.paylist.PaylistListenerService
import com.netter.paylist.data.entity.CollectorStateEntity
import com.netter.paylist.data.entity.CollectorStateKeys
import com.netter.paylist.migration.CutoverMode
import com.netter.paylist.security.SecretVault
import kotlinx.coroutines.runBlocking
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import java.io.FileInputStream

/**
 * A07 Stage 2: the REAL OS listener path — posted vs observed.
 *
 * Unlike [ListenerCaptureIntegrationTest] (which hand-builds a
 * `StatusBarNotification` and calls `onNotificationPosted` on a
 * manually attached instance), this test proves the operating
 * system's own delivery:
 *
 * 1. Notification-listener access for [PaylistListenerService] is
 *    granted through the shell (`cmd notification allow_listener`,
 *    falling back to the secure setting), and the test waits until
 *    the OS has actually bound the service — observed through the
 *    `lastRescan` side effect of `onListenerConnected`, never
 *    assumed.
 * 2. Payment notifications are posted through `NotificationManager`
 *    by this app (the simulated source package: a test route maps
 *    the app's own package, reusing the seeded GoPay route's
 *    parsing configuration, pointed at a dead loopback URL).
 * 3. The identities the OS assigned (package, postTime from
 *    `NotificationManager.activeNotifications`) are compared with
 *    what the capture pipeline durably observed in Room: the event
 *    row under the dedupe key derived from the OS-posted identity.
 * 4. A re-post of the same notification id and an explicit rescan
 *    broadcast are characterized exactly (A07 finding, CI run
 *    46273667941): on the real OS path an update re-post carries a
 *    NEW postTime, so the postTime-keyed dedupe mints a second
 *    event for the same payment (same amount, same text hash) —
 *    dedupe absorbs re-deliveries of an UNCHANGED notification
 *    (the rescan case), not OS updates. Double-settlement
 *    protection for the duplicate delivery lives at the billing
 *    server's amount/code matching, not at capture dedupe.
 *
 * Accounting is asserted, not printed-and-hoped: posted distinct =
 * 3, observed events = 3, deliveries = 3, duplicates absorbed = 0
 * new events. A summary table is written to the app log (`A07-OS`)
 * and the local store log for the CI artifact.
 *
 * EXECUTION NOTE: needs a device or emulator with a bindable
 * notification listener; runs in CI on the API 28 emulator. If the
 * OS never binds the service, the binding test fails closed with
 * that finding — it does not fall back to the manual path.
 */
@RunWith(AndroidJUnit4::class)
class OsListenerPostedObservedTest {

    companion object {
        const val GOPAY_PKG = "com.gojek.gopaymerchant"
        const val DEAD_URL = "http://127.0.0.1:9/notify-test.php"
        const val TEST_ROUTE_ID = "a07-os-listener"
        const val CHANNEL_ID = "a07-os-test"
        const val TITLE = "Pembayaran berhasil"
        const val GRANT_TIMEOUT_MS = 20_000L
        const val BIND_TIMEOUT_MS = 60_000L
        const val OBSERVE_TIMEOUT_MS = 30_000L
        const val SETTLE_WINDOW_MS = 5_000L
        const val POLL_MS = 250L

        /** Notification id -> amount. Texts embed the amount, so all
         * three dedupe keys differ even if postTimes collide. */
        val POSTS: List<Pair<Int, Long>> = listOf(
            4201 to 100_800L,
            4202 to 115_000L,
            4203 to 121_500L,
        )
    }

    private lateinit var app: PaylistApplication
    private lateinit var nm: NotificationManager
    private var gopayRouteId: String = ""

    @Before
    fun setUp() = runBlocking {
        app = ApplicationProvider.getApplicationContext()
        nm = app.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        runCatching { app.db.clearAllTables() }
            .onFailure {
                Thread.sleep(500)
                app.db.clearAllTables()
            }
        app.store.seedIfFirstRun()
        // Seeded GoPay route -> dead URL, consent + secret (parity
        // with ListenerCaptureIntegrationTest; nothing posts from
        // that package here).
        val gopay = app.store.routes().first { it.packages.contains(GOPAY_PKG) }
        app.store.upsertRoute(gopay.copy(url = DEAD_URL))
        app.consentStore.grant(gopay.id)
        gopayRouteId = gopay.id
        assertTrue(SecretVault(app).putSecret(gopay.id, "test-secret"))
        // The simulated source route: same parsing configuration as
        // the GoPay route, but its package is THIS app — the only
        // package a NotificationManager post can carry here.
        val testRoute = gopay.copy(
            id = TEST_ROUTE_ID,
            name = "A07 OS listener test",
            packages = listOf(app.packageName),
            url = DEAD_URL,
        )
        app.store.upsertRoute(testRoute)
        app.consentStore.grant(TEST_ROUTE_ID)
        assertTrue(SecretVault(app).putSecret(TEST_ROUTE_ID, "test-secret"))
        app.store.saveQueueSync(emptyList())
        setMode(CutoverMode.WORKER_ONLY)
        nm.createNotificationChannel(
            NotificationChannel(CHANNEL_ID, "A07 OS test", NotificationManager.IMPORTANCE_HIGH),
        )
    }

    @After
    fun tearDown() {
        runCatching { nm.cancelAll() }
        runCatching { app.store.deleteRoute(TEST_ROUTE_ID) }
        runCatching { SecretVault(app).deleteSecret(TEST_ROUTE_ID) }
        runCatching { SecretVault(app).deleteSecret(gopayRouteId) }
        runBlocking {
            runCatching { app.db.clearAllTables() }
            app.store.saveQueueSync(emptyList())
        }
    }

    private suspend fun setMode(mode: CutoverMode) {
        app.db.collectorStateDao().put(
            CollectorStateEntity(
                CollectorStateKeys.CUTOVER_STATE,
                JSONObject().apply { put("mode", mode.name) }.toString(),
                System.currentTimeMillis(),
            ),
        )
    }

    private fun shell(command: String) {
        val pfd = InstrumentationRegistry.getInstrumentation()
            .uiAutomation.executeShellCommand(command)
        // Drain + close so the command actually completes.
        FileInputStream(pfd.fileDescriptor).use { it.readBytes() }
        pfd.close()
    }

    private fun listenerComponent() =
        ComponentName(app, PaylistListenerService::class.java)

    private fun accessGranted(): Boolean =
        nm.isNotificationListenerAccessGranted(listenerComponent())

    /** Grants listener access and waits for the OS to bind the
     * service, proven by the onListenerConnected rescan side effect. */
    private fun grantAndAwaitBinding() {
        if (!accessGranted()) {
            runCatching {
                shell("cmd notification allow_listener ${listenerComponent().flattenToString()}")
            }
            if (!awaitCondition(GRANT_TIMEOUT_MS) { accessGranted() }) {
                // Fallback: write the secure setting directly.
                runCatching {
                    shell(
                        "settings put secure enabled_notification_listeners " +
                            listenerComponent().flattenToString(),
                    )
                }
                if (!awaitCondition(GRANT_TIMEOUT_MS) { accessGranted() }) {
                    fail("A07 finding: notification listener access could not be granted on this device/emulator")
                }
            }
        }
        // Force a fresh bind so the rescan side effect is attributable
        // to THIS test, then wait for it.
        app.store.setLastRescan("")
        runCatching { NotificationListenerService.requestRebind(listenerComponent()) }
        if (!awaitCondition(BIND_TIMEOUT_MS) { app.store.lastRescan().isNotEmpty() }) {
            fail(
                "A07 finding: OS did not bind PaylistListenerService " +
                    "(no onListenerConnected rescan within ${BIND_TIMEOUT_MS}ms)",
            )
        }
    }

    private fun awaitCondition(timeoutMs: Long, check: () -> Boolean): Boolean {
        val deadline = System.currentTimeMillis() + timeoutMs
        while (System.currentTimeMillis() < deadline) {
            if (runCatching { check() }.getOrDefault(false)) return true
            Thread.sleep(POLL_MS)
        }
        return runCatching { check() }.getOrDefault(false)
    }

    private fun textFor(amount: Long): String {
        val grouped = "%,d".format(amount).replace(',', '.')
        return "Pembayaran Rp$grouped berhasil"
    }

    private fun postPayment(id: Int, amount: Long) {
        val notification = Notification.Builder(app, CHANNEL_ID)
            .setContentTitle(TITLE)
            .setContentText(textFor(amount))
            .setSmallIcon(android.R.drawable.ic_dialog_info)
            .build()
        nm.notify(id, notification)
    }

    private fun expectedDedupe(pkg: String, postTime: Long, amount: Long): String =
        CaptureCoordinator.legacyDedupeKey(pkg, postTime, amount, "$TITLE ${textFor(amount)}")

    private suspend fun deliveryCount(): Int =
        app.db.deliveryDao().countByState().sumOf { it.count }

    /** Diagnostic dump of every durable event (dedupe keys embed
     * pkg|postTime|amount, so an unexpected row explains itself). */
    private fun eventTable(): String = runBlocking {
        app.db.eventDao().listPaymentEvents(null, null)
            .joinToString(separator = "\n") { "event dedupe=${it.dedupeKey}" }
            .ifEmpty { "(no events)" }
    }

    /** Asserts the counts stay at [events] for a full settle window;
     * on mismatch the failure carries the full event table. */
    private fun assertCountsStable(events: Int, phase: String) {
        val deadline = System.currentTimeMillis() + SETTLE_WINDOW_MS
        while (System.currentTimeMillis() < deadline) {
            val count = runBlocking { app.db.eventDao().count() }
            if (count != events) {
                fail(
                    "new event appeared during settle ($phase): expected $events but was $count\n" +
                        eventTable(),
                )
            }
            Thread.sleep(POLL_MS)
        }
    }

    @Test
    fun osPostedNotifications_observedInRoom_postedEqualsObserved() = runBlocking {
        grantAndAwaitBinding()

        // --- Post three distinct payments through the OS. ---
        for ((id, amount) in POSTS) postPayment(id, amount)

        // --- Read back the identities the OS assigned. Posting is
        // async in system_server: poll until all three are active
        // (an immediate read raced in CI run 46319187018 and saw 2). ---
        val allPosted = awaitCondition(OBSERVE_TIMEOUT_MS) {
            nm.activeNotifications.count { sbn -> POSTS.any { it.first == sbn.id } } == POSTS.size
        }
        assertTrue(
            "all three posts must become active in the shade; active ids=" +
                nm.activeNotifications.map { it.id }.toString(),
            allPosted,
        )
        val posted = nm.activeNotifications.filter { sbn -> POSTS.any { it.first == sbn.id } }
        val observed = mutableListOf<String>()
        for ((id, amount) in POSTS) {
            val sbn = posted.first { it.id == id }
            assertEquals(app.packageName, sbn.packageName)
            val dedupe = expectedDedupe(sbn.packageName, sbn.postTime, amount)
            val found = awaitCondition(OBSERVE_TIMEOUT_MS) {
                runBlocking { app.db.eventDao().getByDedupeKey(dedupe) != null }
            }
            assertTrue("event row for posted id=$id dedupe=$dedupe", found)
            val event = app.db.eventDao().getByDedupeKey(dedupe)
            assertNotNull(event)
            assertEquals(amount, JSONObject(event!!.dataJson).optLong("amount"))
            observed += "id=$id pkg=${sbn.packageName} postTime=${sbn.postTime} " +
                "amount=$amount dedupe=$dedupe -> OBSERVED"
        }

        // --- Posted == observed, exactly. ---
        assertEquals(POSTS.size, app.db.eventDao().count())
        assertEquals(POSTS.size, deliveryCount())
        assertEquals(0, app.db.captureStagingDao().count())
        assertEquals(0, app.store.queueSnapshot().size)

        // --- A re-post (update) of the same id: characterize it. ---
        val originalPostTime = posted.first { it.id == POSTS[0].first }.postTime
        postPayment(POSTS[0].first, POSTS[0].second)
        Thread.sleep(1_000)
        val repostPostTime = nm.activeNotifications
            .firstOrNull { it.id == POSTS[0].first }?.postTime
        android.util.Log.i(
            "A07-OS",
            "repost id=${POSTS[0].first}: postTime before=$originalPostTime after=$repostPostTime",
        )
        // The pipeline consequence must follow the dedupe-key rule
        // exactly: a new postTime mints a second event for the same
        // payment; a preserved postTime is absorbed. (On the CI API
        // 28 emulator the OS assigns a new postTime — run
        // 46273667941 evidence in the class doc.)
        val expectedEvents: Int
        if (repostPostTime != null && repostPostTime != originalPostTime) {
            val dupDedupe = expectedDedupe(app.packageName, repostPostTime, POSTS[0].second)
            val foundDup = awaitCondition(OBSERVE_TIMEOUT_MS) {
                runBlocking { app.db.eventDao().getByDedupeKey(dupDedupe) != null }
            }
            assertTrue("update with new postTime must mint its keyed event", foundDup)
            expectedEvents = POSTS.size + 1
        } else {
            expectedEvents = POSTS.size
        }
        assertCountsStable(expectedEvents, "repost")
        assertEquals(expectedEvents, deliveryCount())

        // --- A rescan re-delivers the UNCHANGED active set; every
        // key already exists, so dedupe absorbs all of it. ---
        app.sendBroadcast(Intent(PaylistListenerService.ACTION_RESCAN))
        assertCountsStable(expectedEvents, "rescan")
        assertEquals(expectedEvents, deliveryCount())

        val summary = buildString {
            appendLine("A07 Stage 2 posted vs observed (OS listener, WORKER_ONLY)")
            appendLine("listener bound by OS: yes (onListenerConnected rescan observed)")
            observed.forEach { appendLine(it) }
            appendLine(
                "posted distinct=${POSTS.size} observed events=${app.db.eventDao().count()} " +
                    "deliveries=${deliveryCount()} (includes the characterized update event)",
            )
        }
        android.util.Log.i("A07-OS", summary)
        app.store.logLocal(summary.replace('\n', ' '))
        Unit
    }
}
