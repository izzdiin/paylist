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
import com.netter.paylist.export.ExportFilter
import com.netter.paylist.export.ReconciliationExport
import com.netter.paylist.migration.CutoverMode
import com.netter.paylist.security.SecretVault
import kotlinx.coroutines.runBlocking
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import java.io.FileInputStream

/**
 * A07 Stage 4: dismissed-before-stage, characterized against the
 * code as it actually is.
 *
 * There is NO `onNotificationRemoved` override anywhere in the
 * app (grep-verified across main and test sources). The capture
 * design's only recovery channel for a notification the pipeline
 * has not yet staged is the rescan of notifications STILL ACTIVE
 * in the shade (`rescanActive` on listener connect + the manual
 * ACTION_RESCAN broadcast). A notification removed from the shade
 * before its first observation is therefore outside every
 * automatic mechanism: no event, no incident, no UNKNOWN_LOSS —
 * the capture layer never learns it existed. This test proves
 * both halves of that statement on the real OS path:
 *
 * 1. Dismiss AFTER capture is harmless: the snapshot is taken
 *    synchronously at post time, so cancelling the shade entry
 *    afterwards changes nothing — the event and delivery stand,
 *    and a rescan mints no duplicate.
 * 2. Dismiss BEFORE first observation leaves no trace: with
 *    listener access revoked (service unbound — proven by the
 *    absent rescan side effect, not assumed), a payment is
 *    posted and cancelled; after access is restored and the
 *    listener rebinds and rescans the current shade, the
 *    dismissed payment has produced no event and no delivery,
 *    while a control payment posted before the revoke is still
 *    exactly one event (its rescan re-delivery absorbed by
 *    dedupe). The operator's view is then exercised for real:
 *    the §7.7A reconciliation export over the same database
 *    contains the control payment's row and NO row for the
 *    dismissed one — which is precisely the gap the operator
 *    procedure in the docs covers: a payment settled at the
 *    billing server with no export row is the signature of this
 *    case, and detection lives in that comparison, not in the
 *    capture layer.
 *
 * This is a characterization, not a fix: closing the gap (an
 * `onNotificationRemoved` handler, or any other mechanism) is a
 * separate mandate outside A07.
 */
@RunWith(AndroidJUnit4::class)
class OsDismissedBeforeStageTest {

    companion object {
        const val GOPAY_PKG = "com.gojek.gopaymerchant"
        const val DEAD_URL = "http://127.0.0.1:9/notify-test.php"
        const val TEST_ROUTE_ID = "a07-dismiss"
        const val CHANNEL_ID = "a07-dismiss-test"
        const val TITLE = "Pembayaran berhasil"
        const val GRANT_TIMEOUT_MS = 20_000L
        const val BIND_TIMEOUT_MS = 60_000L
        const val OBSERVE_TIMEOUT_MS = 30_000L
        const val SETTLE_WINDOW_MS = 5_000L
        const val UNBIND_PROBE_MS = 3_000L
        const val POLL_MS = 250L

        const val ID_DISMISS_AFTER = 5201
        const val AMOUNT_DISMISS_AFTER = 126_400L
        const val ID_DISMISS_BEFORE = 5202
        const val AMOUNT_DISMISS_BEFORE = 148_900L
        const val ID_CONTROL = 5203
        const val AMOUNT_CONTROL = 137_500L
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
        val gopay = app.store.routes().first { it.packages.contains(GOPAY_PKG) }
        app.store.upsertRoute(gopay.copy(url = DEAD_URL))
        app.consentStore.grant(gopay.id)
        gopayRouteId = gopay.id
        assertTrue(SecretVault(app).putSecret(gopay.id, "test-secret"))
        val testRoute = gopay.copy(
            id = TEST_ROUTE_ID,
            name = "A07 dismiss test",
            packages = listOf(app.packageName),
            url = DEAD_URL,
        )
        app.store.upsertRoute(testRoute)
        app.consentStore.grant(TEST_ROUTE_ID)
        assertTrue(SecretVault(app).putSecret(TEST_ROUTE_ID, "test-secret"))
        app.store.saveQueueSync(emptyList())
        setMode(CutoverMode.WORKER_ONLY)
        nm.createNotificationChannel(
            NotificationChannel(CHANNEL_ID, "A07 dismiss test", NotificationManager.IMPORTANCE_HIGH),
        )
    }

    @After
    fun tearDown() {
        // Never leave listener access revoked for other classes.
        runCatching { grantAccessOnly() }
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

    private fun shell(command: String): String {
        val pfd = InstrumentationRegistry.getInstrumentation()
            .uiAutomation.executeShellCommand(command)
        val out = FileInputStream(pfd.fileDescriptor).use { it.readBytes() }
        pfd.close()
        return out.decodeToString().trim()
    }

    private fun listenerComponent() =
        ComponentName(app, PaylistListenerService::class.java)

    private fun accessGranted(): Boolean =
        nm.isNotificationListenerAccessGranted(listenerComponent())

    private fun grantAccessOnly() {
        if (accessGranted()) return
        runCatching {
            shell("cmd notification allow_listener ${listenerComponent().flattenToString()}")
        }
        if (!awaitCondition(GRANT_TIMEOUT_MS) { accessGranted() }) {
            runCatching {
                shell(
                    "settings put secure enabled_notification_listeners " +
                        listenerComponent().flattenToString(),
                )
            }
            awaitCondition(GRANT_TIMEOUT_MS) { accessGranted() }
        }
    }

    /** Grants access and waits for the OS bind, proven by the
     * onListenerConnected rescan side effect. */
    private fun grantAndAwaitBinding() {
        grantAccessOnly()
        if (!accessGranted()) {
            fail("A07 finding: notification listener access could not be granted on this device/emulator")
        }
        app.store.setLastRescan("")
        runCatching { NotificationListenerService.requestRebind(listenerComponent()) }
        if (!awaitCondition(BIND_TIMEOUT_MS) { app.store.lastRescan().isNotEmpty() }) {
            fail(
                "A07 finding: OS did not bind PaylistListenerService " +
                    "(no onListenerConnected rescan within ${BIND_TIMEOUT_MS}ms)",
            )
        }
    }

    /** Revokes listener access by rewriting the secure setting
     * without this app's component, then proves the service is
     * unbound: a rebind request produces NO rescan side effect. */
    private fun revokeAndProveUnbound() {
        val mine = listenerComponent().flattenToString()
        val current = runCatching {
            shell("settings get secure enabled_notification_listeners")
        }.getOrDefault("")
        val kept = current.split(':')
            .map { it.trim() }
            .filter { it.isNotEmpty() && it != "null" && it != mine }
        runCatching {
            shell("cmd notification disallow_listener $mine")
        }
        runCatching {
            shell(
                "settings put secure enabled_notification_listeners " +
                    kept.joinToString(":").ifEmpty { "null" },
            )
        }
        if (!awaitCondition(GRANT_TIMEOUT_MS) { !accessGranted() }) {
            fail("A07 finding: listener access could not be revoked on this device/emulator")
        }
        // Unbound proof, convergent: the OS unbinds asynchronously
        // after the setting flips, so a rebind request can still be
        // answered during the transition (the one-shot version of
        // this proof raced exactly that in CI run 46338426069, and
        // the only rescan writers are onListenerConnected and the
        // manual broadcast — no broadcast is sent here). Probe
        // until a full probe window passes with NO rescan side
        // effect; only then is unbound proven.
        val deadline = System.currentTimeMillis() + BIND_TIMEOUT_MS
        var proven = false
        while (System.currentTimeMillis() < deadline) {
            app.store.setLastRescan("")
            runCatching { NotificationListenerService.requestRebind(listenerComponent()) }
            Thread.sleep(UNBIND_PROBE_MS)
            if (app.store.lastRescan().isEmpty()) {
                proven = true
                break
            }
        }
        assertTrue(
            "service must be unbound while access is revoked " +
                "(a rescan side effect persisted across all probes)",
            proven,
        )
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

    private fun eventTable(): String = runBlocking {
        app.db.eventDao().listPaymentEvents(null, null)
            .joinToString(separator = "\n") { "event dedupe=${it.dedupeKey}" }
            .ifEmpty { "(no events)" }
    }

    private fun assertCountsStable(events: Int, phase: String) {
        val deadline = System.currentTimeMillis() + SETTLE_WINDOW_MS
        while (System.currentTimeMillis() < deadline) {
            val count = runBlocking { app.db.eventDao().count() }
            if (count != events) {
                fail(
                    "event count changed during settle ($phase): expected $events but was $count\n" +
                        eventTable(),
                )
            }
            Thread.sleep(POLL_MS)
        }
    }

    /** Posts one payment and awaits its durable event; returns the
     * OS-assigned identity it was observed under. */
    private fun postAndAwaitEvent(id: Int, amount: Long): Pair<Long, String> {
        postPayment(id, amount)
        val active = awaitCondition(OBSERVE_TIMEOUT_MS) {
            nm.activeNotifications.any { it.id == id }
        }
        assertTrue("post id=$id must become active in the shade", active)
        val sbn = nm.activeNotifications.first { it.id == id }
        val dedupe = expectedDedupe(sbn.packageName, sbn.postTime, amount)
        val found = awaitCondition(OBSERVE_TIMEOUT_MS) {
            runBlocking { app.db.eventDao().getByDedupeKey(dedupe) != null }
        }
        assertTrue("event row for posted id=$id dedupe=$dedupe\n${eventTable()}", found)
        return sbn.postTime to dedupe
    }

    @Test
    fun dismissAfterCapture_captureSurvives_rescanMintsNoDuplicate() = runBlocking {
        grantAndAwaitBinding()
        val (_, dedupe) = postAndAwaitEvent(ID_DISMISS_AFTER, AMOUNT_DISMISS_AFTER)
        assertEquals(1, app.db.eventDao().count())
        assertEquals(1, deliveryCount())

        // Dismiss it from the shade; the capture is already durable.
        nm.cancel(ID_DISMISS_AFTER)
        assertTrue(
            "shade entry must be gone after cancel",
            awaitCondition(OBSERVE_TIMEOUT_MS) {
                nm.activeNotifications.none { it.id == ID_DISMISS_AFTER }
            },
        )

        // A rescan over the current shade cannot resurrect or
        // duplicate it: the event and the delivery stand at one.
        app.sendBroadcast(Intent(PaylistListenerService.ACTION_RESCAN))
        assertCountsStable(1, "dismiss-after-capture + rescan")
        assertEquals(1, deliveryCount())
        assertTrue(
            "the captured event is still the same row",
            app.db.eventDao().getByDedupeKey(dedupe) != null,
        )
        val summary = "A07 Stage 4 dismiss-after-capture: posted id=$ID_DISMISS_AFTER " +
            "amount=$AMOUNT_DISMISS_AFTER captured, then dismissed; events=1 deliveries=1 " +
            "after rescan (snapshot at post time makes dismissal a non-event)"
        android.util.Log.i("A07-DISMISS", summary)
        app.store.logLocal(summary)
        Unit
    }

    @Test
    fun dismissBeforeObservation_leavesNoTrace_operatorExportShowsOnlyCaptured() = runBlocking {
        grantAndAwaitBinding()

        // Control payment: captured while the listener is bound.
        postAndAwaitEvent(ID_CONTROL, AMOUNT_CONTROL)
        assertEquals(1, app.db.eventDao().count())

        // Revoke access and prove the service is unbound.
        revokeAndProveUnbound()

        // Post the doomed payment while nothing can observe it,
        // then dismiss it before any observation is possible.
        postPayment(ID_DISMISS_BEFORE, AMOUNT_DISMISS_BEFORE)
        assertTrue(
            "the doomed post must be active in the shade (posting does not need the listener)",
            awaitCondition(OBSERVE_TIMEOUT_MS) {
                nm.activeNotifications.any { it.id == ID_DISMISS_BEFORE }
            },
        )
        nm.cancel(ID_DISMISS_BEFORE)
        assertTrue(
            "the doomed post must be dismissed before rebind",
            awaitCondition(OBSERVE_TIMEOUT_MS) {
                nm.activeNotifications.none { it.id == ID_DISMISS_BEFORE }
            },
        )

        // Restore access: the listener rebinds and rescans the
        // CURRENT shade (control still posted -> re-delivery must
        // be absorbed by dedupe; the dismissed one is simply not
        // there to be seen).
        grantAndAwaitBinding()
        assertCountsStable(1, "rebind + rescan after dismiss-before-observation")
        assertEquals(1, deliveryCount())
        val events = app.db.eventDao().listPaymentEvents(null, null)
        assertTrue(
            "no event may carry the dismissed amount $AMOUNT_DISMISS_BEFORE\n${eventTable()}",
            events.none {
                JSONObject(it.dataJson).optLong("amount") == AMOUNT_DISMISS_BEFORE
            },
        )

        // The operator's view, exercised for real: the §7.7A
        // reconciliation export over this database contains the
        // captured control payment and NO row for the dismissed
        // one. (The export is built from Room events only, so a
        // payment that never became an event is invisible to it —
        // that invisibility IS the characterized gap.)
        val frozen = app.reconciliationExport.build(ExportFilter(), includeIdentifiers = false)
        val amounts = frozen.rows.map { it.fields[3] }
        assertTrue(
            "export must contain the control payment row (amounts=$amounts)",
            amounts.contains(ReconciliationExport.formatAmount(AMOUNT_CONTROL, "IDR")),
        )
        assertTrue(
            "export must contain NO row for the dismissed payment (amounts=$amounts)",
            !amounts.contains(ReconciliationExport.formatAmount(AMOUNT_DISMISS_BEFORE, "IDR")),
        )

        val summary = "A07 Stage 4 dismiss-before-observation: control id=$ID_CONTROL " +
            "amount=$AMOUNT_CONTROL captured (events=1); payment id=$ID_DISMISS_BEFORE " +
            "amount=$AMOUNT_DISMISS_BEFORE posted while listener unbound and dismissed " +
            "before rebind -> events for it=0, export rows for it=0, no incident recorded. " +
            "Detection is operator-side only: a server-settled payment with no export row."
        android.util.Log.i("A07-DISMISS", summary)
        app.store.logLocal(summary)
        Unit
    }
}
