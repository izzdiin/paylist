package com.netter.paylist

import android.content.Context
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.netter.paylist.collector.ConsentStore
import com.netter.paylist.core.model.DeliveryState
import com.netter.paylist.data.entity.HopOutcome
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith

/**
 * Phase B of the B14 recorder-hold process-death test (audit
 * 7409631844): a FRESH process re-opens the same file-backed Room
 * database PhaseA was killed over, and asserts:
 *
 *  1. the FALLBACK_RECORDED_UNVERIFIED hold is still there —
 *     HELD_AWAITING_RECONCILIATION, outcome intact (the hold is
 *     durable Room state, not in-memory processor state);
 *  2. a fresh processor's due-work pass performs NO blind resend —
 *     the counting transport (which would ACK with recorded:true if
 *     called) records zero POSTs and the state is unchanged, so the
 *     held delivery waits for operator reconciliation exactly as
 *     designed.
 *
 * NEVER run under `connectedDebugAndroidTest`: excluded via
 * `notClass` in build.gradle.kts; run through
 * scripts/process_death_tests.sh only.
 */
@RunWith(AndroidJUnit4::class)
class RecorderHoldDeathPhaseB {

    private lateinit var ctx: Context

    @Before
    fun setUp() {
        ctx = ApplicationProvider.getApplicationContext()
        // No clearing: PhaseA's durable state is the input.
    }

    @After
    fun tearDown() {
        ProcessDeathHarness.clearAllDurableState(ctx)
    }

    /** Same freshness contract as ProcessDeathPhaseB. */
    private fun requireFreshProcess(scenario: String) {
        val recorded = ProcessDeathHarness.readMarkerIdentity(ctx, scenario)
        assertNotNull(
            "PhaseA must have reached the kill point for $scenario (run PhaseA first)",
            recorded,
        )
        val mine = ProcessDeathHarness.currentProcessIdentity()
        val sameProcess = mine.pid == recorded!!.pid &&
            (recorded.startTicks == -1L || mine.startTicks == -1L ||
                mine.startTicks == recorded.startTicks)
        assertFalse(
            "PhaseB runs in PhaseA's process (pid=${mine.pid}) — the kill " +
                "never happened for $scenario; refusing to assert recovery",
            sameProcess,
        )
    }

    @Test
    fun b14HoldSurvivesDeathNoBlindResend() = runBlocking {
        requireFreshProcess(RecorderHoldDeath.SCENARIO)
        val now = ProcessDeathHarness.NOW
        val deliveryId = ctx.getSharedPreferences("paylist", Context.MODE_PRIVATE)
            .getString(RecorderHoldDeath.DELIVERY_ID_KEY, null)
        assertNotNull("PhaseA must have recorded the delivery id", deliveryId)

        val db = ProcessDeathHarness.openTestDb(ctx)
        try {
            val held = db.deliveryDao().getById(deliveryId!!)!!
            assertEquals(
                "the unverified hold must survive process death",
                DeliveryState.HELD_AWAITING_RECONCILIATION, held.state,
            )
            assertTrue(
                HopOutcome.fromJsonArray(held.hopOutcomesJson)
                    .map { it.outcome }
                    .contains("FALLBACK_RECORDED_UNVERIFIED"),
            )

            // A fresh processor over the reopened database: the held
            // delivery is not claimable work, so due-work must not
            // POST anything for it — no blind resend of an answer
            // whose recording was never verified.
            val transport = RecorderHoldDeath.ScriptedTransport(
                """{"ok":true,"recorded":true,"direction":"in","match":{"status":"logged"}}""",
            )
            val consentStore = ConsentStore(db.collectorStateDao(), clock = { now })
            val processor = RecorderHoldDeath.newProcessor(db, transport, consentStore, now)
            processor.processDueWork()
            assertEquals("no blind resend after restart", 0, transport.posted)
            val after = db.deliveryDao().getById(deliveryId)!!
            assertEquals(
                DeliveryState.HELD_AWAITING_RECONCILIATION, after.state,
            )
        } finally {
            db.close()
        }
    }
}
