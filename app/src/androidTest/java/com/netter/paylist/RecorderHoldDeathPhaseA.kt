package com.netter.paylist

import android.content.Context
import android.os.Process
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.netter.paylist.collector.ConsentStore
import com.netter.paylist.collector.RawSnapshotStore
import com.netter.paylist.core.model.DeliveryKind
import com.netter.paylist.core.model.DeliveryState
import com.netter.paylist.data.PaylistDatabase
import com.netter.paylist.data.entity.CollectorStateEntity
import com.netter.paylist.data.entity.CollectorStateKeys
import com.netter.paylist.data.entity.DeliveryEntity
import com.netter.paylist.data.entity.EventEntity
import com.netter.paylist.data.entity.HopOutcome
import com.netter.paylist.delivery.DeliveryProcessor
import com.netter.paylist.delivery.RouteSource
import com.netter.paylist.delivery.TransportClient
import com.netter.paylist.delivery.TransportRequest
import com.netter.paylist.delivery.TransportResult
import com.netter.paylist.security.SecretProvider
import com.netter.paylist.security.SecretResult
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import java.util.UUID

/**
 * Phase A of the B14 recorder-hold process-death test (audit
 * 7409631844): drive the REAL DeliveryProcessor over the REAL
 * file-backed Room database to the FALLBACK_RECORDED_UNVERIFIED
 * hold (the recorder answers 200 without a `recorded` field), prove
 * the hold is durable in Room, write the phase marker, then KILL
 * THIS PROCESS. The database is deliberately NOT closed: a real
 * crash does not close it either, and WAL recovery on the next open
 * is part of what PhaseB proves.
 *
 * The unit-level recreation test (RecorderFallbackIntegrationTest)
 * proves the hold survives a new processor instance over in-memory
 * fakes; this pair proves it survives actual process death over the
 * production database. PhaseB re-opens the same database file in a
 * fresh process and asserts the hold persists and is never blindly
 * resent.
 *
 * NEVER run under `connectedDebugAndroidTest`: excluded via
 * `notClass` in build.gradle.kts; run through
 * scripts/process_death_tests.sh only.
 */
@RunWith(AndroidJUnit4::class)
class RecorderHoldDeathPhaseA {

    private lateinit var ctx: Context

    @Before
    fun setUp() {
        ctx = ApplicationProvider.getApplicationContext()
        ProcessDeathHarness.clearAllDurableState(ctx)
    }

    @Test
    fun b14HoldBeforeKill() = runBlocking {
        val now = ProcessDeathHarness.NOW
        val db = ProcessDeathHarness.openTestDb(ctx)
        RecorderHoldDeath.seedCollectorState(db, now)
        val consentStore = ConsentStore(db.collectorStateDao(), clock = { now })
        consentStore.grant(RecorderHoldDeath.ROUTE_ID)
        consentStore.setRawOptIn(
            RecorderHoldDeath.ROUTE_ID, true, now + 48 * 3600 * 1000L,
        )
        val transport = RecorderHoldDeath.ScriptedTransport(
            """{"ok":true,"direction":"in","match":{"status":"logged"}}""",
        )
        val processor = RecorderHoldDeath.newProcessor(db, transport, consentStore, now)
        val delivery = RecorderHoldDeath.seedHeldCandidate(db, processor, consentStore, now)

        processor.processDueWork()

        val after = db.deliveryDao().getById(delivery.deliveryId)!!
        assertEquals(
            "the unverified recorder answer must hold for reconciliation",
            DeliveryState.HELD_AWAITING_RECONCILIATION, after.state,
        )
        assertTrue(
            "the hold outcome must be durable in the delivery row",
            HopOutcome.fromJsonArray(after.hopOutcomesJson)
                .map { it.outcome }
                .contains("FALLBACK_RECORDED_UNVERIFIED"),
        )
        assertEquals("exactly one fallback POST before the hold", 1, transport.posted)

        // The delivery id is PhaseB's only handle on the row; prefs
        // are durable and survive the kill.
        val ok = ctx.getSharedPreferences("paylist", Context.MODE_PRIVATE).edit()
            .putString(RecorderHoldDeath.DELIVERY_ID_KEY, delivery.deliveryId).commit()
        check(ok) { "delivery id write must commit" }

        ProcessDeathHarness.writeMarker(ctx, RecorderHoldDeath.SCENARIO)
        Process.killProcess(Process.myPid())
        fail("the process must have died")
    }
}

/** Shared wiring for the recorder-hold death pair. */
object RecorderHoldDeath {
    const val SCENARIO: String = "b14hold"
    const val ROUTE_ID: String = "r1"
    const val ROUTE_URL: String = "https://r1.example.invalid/catat.php"
    const val DELIVERY_ID_KEY: String = "b14hold_delivery_id"
    const val DEDUPE_KEY: String = "b14-death|1"

    private val ROUTE = Route(
        ROUTE_ID, "Rute r1", listOf("com.gojek.gopay"),
        ROUTE_URL, listOf("gopay"), true,
    )

    private object FixedRoutes : RouteSource {
        override fun routes(): List<Route> = listOf(ROUTE)
        override fun routeById(id: String): Route? =
            if (id == ROUTE_ID) ROUTE else null
        override fun deviceLabel(): String = "Moto g57"
    }

    private object FixedSecrets : SecretProvider {
        override fun secretFor(routeId: String): SecretResult =
            if (routeId == ROUTE_ID) SecretResult.Present("s1") else SecretResult.Missing
    }

    /** A transport that counts POSTs and always answers [body]. */
    class ScriptedTransport(private val body: String) : TransportClient {
        var posted: Int = 0
            private set

        override suspend fun post(
            request: TransportRequest,
            onSocketOpen: suspend () -> Boolean,
        ): TransportResult {
            if (!onSocketOpen()) return TransportResult.CheckpointFailed
            posted++
            return TransportResult.Http(200, emptyMap(), body)
        }
    }

    suspend fun seedCollectorState(db: PaylistDatabase, now: Long) {
        db.collectorStateDao().put(
            CollectorStateEntity(
                CollectorStateKeys.CUTOVER_STATE,
                """{"mode":"WORKER_ONLY"}""",
                now,
            ),
        )
        db.collectorStateDao().put(
            CollectorStateEntity(
                CollectorStateKeys.BOOT_ID,
                """{"boot_id":"boot-death-a","boot_started_at_ms":$now}""",
                now,
            ),
        )
    }

    fun newProcessor(
        db: PaylistDatabase,
        transport: TransportClient,
        consentStore: ConsentStore,
        now: Long,
    ): DeliveryProcessor = DeliveryProcessor(
        db.deliveryDao(), db.eventDao(), db.attemptDao(), db.transactionRunner(),
        FixedRoutes, FixedSecrets, transport,
        clock = { now }, random = { 0.5 },
        rawSnapshotStore = RawSnapshotStore(clock = { now }),
        consentStore = consentStore,
        recorderGatePassed = true,
    )

    private suspend fun stampFor(
        processor: DeliveryProcessor,
        consentStore: ConsentStore,
    ): String {
        val epoch = consentStore.epoch(ROUTE_ID)
        return JSONObject().apply {
            put(ROUTE_ID, JSONObject().apply {
                put("consent_epoch", epoch)
                put("config_epoch", 0)
                put("url_sha256", processor.sha256Hex(ROUTE_URL))
            })
        }.toString()
    }

    /** Insert the payment event + its PENDING legacy-chain delivery. */
    suspend fun seedHeldCandidate(
        db: PaylistDatabase,
        processor: DeliveryProcessor,
        consentStore: ConsentStore,
        now: Long,
    ): DeliveryEntity {
        val payload = JSONObject().apply {
            put("type", "payment")
            put("device", "Moto g57")
            put("pkg", "com.gojek.gopay")
            put("amount", 100800)
            put("title", "GoPay")
            put("text", "Kode [REDACTED]. Rp100.800 diterima di GoPay kamu")
            put("notif_time", "2026-11-18T00:00:00Z")
            put("dedupe_key", DEDUPE_KEY)
            put("direction", "in")
            put("redacted", true)
            put("raw_ephemeral", true)
        }
        val event = EventEntity(
            eventId = UUID.randomUUID().toString(),
            sourceType = "android_notification",
            sourceEventId = DEDUPE_KEY,
            deviceId = "Moto g57",
            eventType = "payment.notification",
            category = "payment",
            sourcePackage = "com.gojek.gopay",
            occurredAtMs = now,
            capturedAtMs = now,
            dataJson = """{"amount":100800,"currency":"IDR"}""",
            metadataJson = """{"parser_version":"payment-v1","privacy_mode":"structured"}""",
            legacyPayloadJson = payload.toString(),
            privacyMode = "structured",
            retentionUntilMs = null,
            dedupeKey = DEDUPE_KEY,
            contentSha256 = null,
            exportRef = UUID.randomUUID().toString(),
            sourceAccountKey = null,
        )
        db.eventDao().insert(event)
        val delivery = DeliveryEntity(
            deliveryId = UUID.randomUUID().toString(),
            eventId = event.eventId,
            kind = DeliveryKind.LEGACY_CHAIN,
            state = DeliveryState.PENDING,
            legacyQkey = null,
            routeIdsJson = JSONArray(listOf(ROUTE_ID)).toString(),
            nextRouteIndex = 0,
            attempts = 0,
            nextRetryAtMs = null,
            leaseOwner = null,
            leaseUntilMs = null,
            createdAtMs = now,
            updatedAtMs = now,
            routeStampsJson = stampFor(processor, consentStore),
            rawEphemeral = true,
        )
        db.deliveryDao().insert(delivery)
        return delivery
    }
}
