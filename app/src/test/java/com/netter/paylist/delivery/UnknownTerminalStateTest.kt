package com.netter.paylist.delivery

import com.netter.paylist.FakeAttemptDao
import com.netter.paylist.FakeCollectorStateDao
import com.netter.paylist.FakeDeliveryDao
import com.netter.paylist.FakeEventDao
import com.netter.paylist.FakeStore
import com.netter.paylist.FakeTransactionRunner
import com.netter.paylist.Route
import com.netter.paylist.collector.ConsentStore
import com.netter.paylist.collector.RawSnapshotStore
import com.netter.paylist.core.model.DeliveryKind
import com.netter.paylist.core.model.DeliveryState
import com.netter.paylist.data.entity.CollectorStateEntity
import com.netter.paylist.data.entity.CollectorStateKeys
import com.netter.paylist.data.entity.DeliveryEntity
import com.netter.paylist.data.entity.EventEntity
import com.netter.paylist.data.entity.HopOutcome
import com.netter.paylist.security.SecretProvider
import com.netter.paylist.security.SecretResult
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import java.util.UUID

/**
 * P2 follow-up (audit 7301206809): a11 proved at the DAO level that
 * retryManual preserves an UNKNOWN hop outcome verbatim. This test
 * proves the SUBSEQUENT PROCESSOR behaviour the auditor asked for:
 * a delivery whose hop history ends in UNKNOWN_PENDING_RECONCILIATION
 * stays reconciliation-required under the real DeliveryProcessor —
 * it is never ACKED (no false DONE), the UNKNOWN record is never
 * overwritten, and any re-POST is either gate-held before the socket
 * (B path, raw lost) or bounded to the single designed re-POST whose
 * own indeterminate failure lands in HELD_AWAITING_RECONCILIATION
 * (non-B path). The §9 status query is not wired in Stage D, so no
 * authoritative reconciliation answer exists and the gates fail
 * closed.
 *
 * The transport is scripted to an indeterminate network error
 * ("read_timeout" — deliberately NOT one of the NO_POST codes, so
 * the request may have been sent and the hop is genuinely UNKNOWN).
 */
class UnknownTerminalStateTest {

    private class FakeRouteSource(var routesList: List<Route>) : RouteSource {
        override fun routes(): List<Route> = routesList
        override fun routeById(id: String): Route? = routesList.firstOrNull { it.id == id }
        override fun deviceLabel(): String = "Moto g57"
    }

    private class FakeSecrets(private val map: Map<String, SecretResult>) : SecretProvider {
        override fun secretFor(routeId: String): SecretResult =
            map[routeId] ?: SecretResult.Missing
    }

    private data class PostedRequest(val url: String, val body: String, val authSecret: String)

    private class FakeTransport : TransportClient {
        val posted = mutableListOf<PostedRequest>()
        var script: (TransportRequest) -> TransportResult = {
            TransportResult.NetworkError("read_timeout")
        }

        override suspend fun post(
            request: TransportRequest,
            onSocketOpen: suspend () -> Boolean,
        ): TransportResult {
            if (!onSocketOpen()) return TransportResult.CheckpointFailed
            posted += PostedRequest(request.url, request.body, request.authSecret)
            return script(request)
        }
    }

    private class Harness {
        val store = FakeStore()
        val eventDao = FakeEventDao(store)
        val deliveryDao = FakeDeliveryDao(store)
        val attemptDao = FakeAttemptDao(store)
        val collectorDao = FakeCollectorStateDao(store)
        val transactions = FakeTransactionRunner(store)
        val routes = FakeRouteSource(emptyList())
        var secretsMap: Map<String, SecretResult> = emptyMap()
        val transport = FakeTransport()
        var now = 1_794_960_000_000L // 2026-11-18T00:00:00Z
        val snapshots = RawSnapshotStore(clock = { now })
        val consentStore = ConsentStore(collectorDao, clock = { now })

        val processor: DeliveryProcessor
            get() = DeliveryProcessor(
                deliveryDao, eventDao, attemptDao, transactions,
                routes, FakeSecrets(secretsMap), transport,
                clock = { now }, random = { 0.5 },
                rawSnapshotStore = snapshots,
                consentStore = consentStore,
                recorderGatePassed = false,
            )

        suspend fun setup() {
            collectorDao.put(
                CollectorStateEntity(
                    CollectorStateKeys.CUTOVER_STATE,
                    """{"mode":"WORKER_ONLY"}""",
                    now
                )
            )
            collectorDao.put(
                CollectorStateEntity(
                    CollectorStateKeys.BOOT_ID,
                    """{"boot_id":"boot-1","boot_started_at_ms":$now}""",
                    now
                )
            )
            val r1 = Route(
                "r1", "Rute r1", listOf("com.gojek.gopay"),
                "https://r1.example.invalid/notify.php", listOf("gopay"), true
            )
            routes.routesList = listOf(r1)
            secretsMap = mapOf("r1" to SecretResult.Present("s1"))
            consentStore.grant("r1")
            // One grant, long validity: re-granting would bump the
            // consent epoch and the claim-time consent join would
            // (correctly) skip the delivery on later passes.
            consentStore.setRawOptIn("r1", true, now + 48 * 3600 * 1000L)
        }

        suspend fun stampFor(routeId: String, url: String): String {
            val epoch = consentStore.epoch(routeId)
            return JSONObject().apply {
                put(routeId, JSONObject().apply {
                    put("consent_epoch", epoch)
                    put("config_epoch", 0)
                    put("url_sha256", processor.sha256Hex(url))
                })
            }.toString()
        }

        suspend fun event(dedupeKey: String): EventEntity {
            val payload = JSONObject().apply {
                put("type", "payment")
                put("device", "Moto g57")
                put("pkg", "com.gojek.gopay")
                put("amount", 100800)
                put("title", "GoPay")
                put("text", "Kode [REDACTED]. Rp100.800 diterima di GoPay kamu")
                put("notif_time", "2026-11-18T00:00:00Z")
                put("dedupe_key", dedupeKey)
                put("direction", "in")
                put("redacted", true)
                put("raw_ephemeral", true)
            }
            val event = EventEntity(
                eventId = UUID.randomUUID().toString(),
                sourceType = "android_notification",
                sourceEventId = dedupeKey,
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
                dedupeKey = dedupeKey,
                contentSha256 = null,
                exportRef = UUID.randomUUID().toString(),
                sourceAccountKey = null,
            )
            eventDao.insert(event)
            return event
        }

        suspend fun delivery(event: EventEntity, rawEphemeral: Boolean): DeliveryEntity {
            val delivery = DeliveryEntity(
                deliveryId = UUID.randomUUID().toString(),
                eventId = event.eventId,
                kind = DeliveryKind.LEGACY_CHAIN,
                state = DeliveryState.PENDING,
                legacyQkey = null,
                routeIdsJson = JSONArray(listOf("r1")).toString(),
                nextRouteIndex = 0,
                attempts = 0,
                nextRetryAtMs = null,
                leaseOwner = null,
                leaseUntilMs = null,
                createdAtMs = now,
                updatedAtMs = now,
                routeStampsJson = stampFor("r1", "https://r1.example.invalid/notify.php"),
                rawEphemeral = rawEphemeral,
            )
            deliveryDao.insert(delivery)
            return delivery
        }

        suspend fun state(id: String): DeliveryEntity = deliveryDao.getById(id)!!

        fun outcomes(e: DeliveryEntity): List<String> =
            HopOutcome.fromJsonArray(e.hopOutcomesJson).map { it.outcome }
    }

    /**
     * B path: the first attempt posts raw and fails indeterminately
     * (UNKNOWN, RETRY_WAIT). The snapshot is consumed by that claim,
     * so the designed re-POST reaches the FallbackGate with an
     * UNKNOWN hop and no authoritative reconciliation answer: the
     * gate holds BEFORE any socket — no resend — and the delivery
     * lands in RAW_UNAVAILABLE, never ACKED, UNKNOWN preserved.
     */
    @Test
    fun unknown_bDelivery_repostGateHeld_noResend_notAcked() = runBlocking {
        val h = Harness()
        h.setup()
        val event = h.event("ut-b|1")
        val delivery = h.delivery(event, rawEphemeral = true)
        h.snapshots.put(
            RawSnapshotStore.RawSnapshot(
                dedupeKey = event.dedupeKey,
                routeId = "r1",
                consentEpoch = h.consentStore.epoch("r1"),
                title = "GoPay",
                text = "Kode OTP 482913. Rp100.800 diterima di GoPay kamu",
                capturedAtMs = h.now,
            )
        )

        h.processor.processDueWork()
        var e = h.state(delivery.deliveryId)
        assertEquals(1, h.transport.posted.size)
        assertEquals(DeliveryState.RETRY_WAIT, e.state)
        assertEquals(listOf("UNKNOWN_PENDING_RECONCILIATION"), h.outcomes(e))

        // Past the retry backoff; consent kept valid (operator's
        // opt-in still in force). The snapshot is gone (taken by the
        // first claim), so the re-POST must pass the FallbackGate.
        h.now += 25 * 3600 * 1000L
        h.processor.processDueWork()
        e = h.state(delivery.deliveryId)
        assertEquals(
            "gate must hold the re-POST before the socket (posts=${h.transport.posted.size})",
            1, h.transport.posted.size
        )
        assertEquals(DeliveryState.RAW_UNAVAILABLE, e.state)
        assertNotEquals(DeliveryState.ACKED, e.state)
        assertEquals(listOf("UNKNOWN_PENDING_RECONCILIATION"), h.outcomes(e))

        // Terminal: further passes change nothing.
        h.now += 24 * 3600 * 1000L
        h.processor.processDueWork()
        e = h.state(delivery.deliveryId)
        assertEquals(1, h.transport.posted.size)
        assertEquals(DeliveryState.RAW_UNAVAILABLE, e.state)
        assertEquals(listOf("UNKNOWN_PENDING_RECONCILIATION"), h.outcomes(e))
    }

    /**
     * Non-B path: the stored-payload delivery makes the one designed
     * re-POST (same dedupe_key — identity is stable). When that
     * re-POST also fails indeterminately, the processor holds for
     * reconciliation: HELD_AWAITING_RECONCILIATION, no further
     * resend on later passes, never ACKED, UNKNOWN records preserved
     * verbatim (one per attempt).
     */
    @Test
    fun unknown_nonBDelivery_repostFails_heldAwaitingReconciliation() = runBlocking {
        val h = Harness()
        h.setup()
        val event = h.event("ut-nb|1")
        val delivery = h.delivery(event, rawEphemeral = false)

        h.processor.processDueWork()
        var e = h.state(delivery.deliveryId)
        assertEquals(1, h.transport.posted.size)
        assertEquals(DeliveryState.RETRY_WAIT, e.state)
        assertEquals(listOf("UNKNOWN_PENDING_RECONCILIATION"), h.outcomes(e))

        h.now += 24 * 3600 * 1000L
        h.processor.processDueWork()
        e = h.state(delivery.deliveryId)
        assertEquals(2, h.transport.posted.size)
        // Identity stability across the re-POST: same dedupe_key.
        val k1 = JSONObject(h.transport.posted[0].body).getString("dedupe_key")
        val k2 = JSONObject(h.transport.posted[1].body).getString("dedupe_key")
        assertEquals(k1, k2)
        assertEquals(DeliveryState.HELD_AWAITING_RECONCILIATION, e.state)
        assertNotEquals(DeliveryState.ACKED, e.state)
        assertEquals(
            listOf("UNKNOWN_PENDING_RECONCILIATION", "UNKNOWN_PENDING_RECONCILIATION"),
            h.outcomes(e)
        )

        // Held rows are not due: later passes never resend.
        h.now += 24 * 3600 * 1000L
        h.processor.processDueWork()
        e = h.state(delivery.deliveryId)
        assertEquals(2, h.transport.posted.size)
        assertEquals(DeliveryState.HELD_AWAITING_RECONCILIATION, e.state)
        assertTrue(h.outcomes(e).all { it == "UNKNOWN_PENDING_RECONCILIATION" })
    }
}
