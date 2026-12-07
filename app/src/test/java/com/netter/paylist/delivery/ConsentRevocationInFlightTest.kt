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
import org.junit.Test
import java.util.UUID

/**
 * Consent revocation IN FLIGHT (audit 7309698701 item (e)): the
 * revocation lands AFTER the processor has claimed a delivery and
 * recorded its pre-send state, but BEFORE the transport opens the
 * socket — the last possible moment to stop the send.
 *
 * Raw bodies are protected by the §7.3A(e) admission fence: the
 * claim records `RawSnapshotStore.fence(routeId)` and the
 * SOCKET_OPEN checkpoint re-reads it as the final step before the
 * first byte. Production revocation raises the fence through
 * `RouteLifecycle`'s sweep (`dropRoute`, which bumps the fence);
 * these tests raise the same signal directly on the shared store
 * from inside the transport, at exactly the in-flight moment.
 *
 * The A′ fallback body is covered separately (second test): it
 * carries no snapshot, but since audit 7324097013 it DOES carry
 * the fence generation recorded at its §7.3B evaluation, so the
 * same checkpoint aborts a fallback dispatch when revocation
 * lands in flight. The point of no return is the checkpoint
 * read: a revocation landing after it cannot recall a dispatch
 * already being written (the B20 case-(b) residual) and takes
 * effect from the next claim onward.
 */
class ConsentRevocationInFlightTest {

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

        /** Runs inside [post] BEFORE the socket-open checkpoint. */
        var beforeCheckpoint: suspend () -> Unit = {}

        var script: (TransportRequest) -> TransportResult = {
            TransportResult.Http(
                200, emptyMap(),
                """{"ok":true,"match":{"status":"logged"}}"""
            )
        }

        override suspend fun post(
            request: TransportRequest,
            onSocketOpen: suspend () -> Boolean,
        ): TransportResult {
            beforeCheckpoint()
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
                // Production wiring: the B14 recorder gate stays
                // FALSE. The raw path under test does not consult it.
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

        suspend fun delivery(event: EventEntity): DeliveryEntity {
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
                rawEphemeral = true,
            )
            deliveryDao.insert(delivery)
            return delivery
        }

        suspend fun state(id: String): DeliveryEntity = deliveryDao.getById(id)!!
    }

    /**
     * Raw path: consent valid at claim, snapshot taken, fence
     * generation recorded — then the revocation signal lands while
     * the transport is about to open the socket. The checkpoint
     * must abort before the first byte: zero posts, the delivery
     * BLOCKED as `route_revoked`, the snapshot dropped unsent, and
     * later passes never resurrect the send.
     */
    @Test
    fun revocationInFlight_rawDispatch_abortsBeforeFirstByte() = runBlocking {
        val h = Harness()
        h.setup()
        val event = h.event("crf-raw|1")
        val delivery = h.delivery(event)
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
        // The revocation lands mid-flight, after the claim.
        h.transport.beforeCheckpoint = { h.snapshots.bumpFence("r1") }

        h.processor.processDueWork()
        var e = h.state(delivery.deliveryId)
        assertEquals(0, h.transport.posted.size)
        assertEquals(DeliveryState.BLOCKED, e.state)
        assertEquals("route_revoked", e.lastErrorCode)
        assertEquals("snapshot dropped unsent", 0, h.snapshots.size())

        // Terminal: a later pass changes nothing.
        h.now += 3600 * 1000L
        h.processor.processDueWork()
        e = h.state(delivery.deliveryId)
        assertEquals(0, h.transport.posted.size)
        assertEquals(DeliveryState.BLOCKED, e.state)
    }

    /**
     * Fallback path (audit 7324097013): the raw snapshot is lost,
     * the §7.3B evaluation authorises with consent valid, and the
     * revocation signal lands after that evaluation, inside the
     * same dispatch. The authorised fallback body carries the
     * fence generation recorded at evaluation time, so the
     * SOCKET_OPEN checkpoint aborts this dispatch exactly like a
     * raw one: zero posts, BLOCKED `route_revoked`, terminal.
     * Production revocation raises this same signal —
     * RouteLifecycle pairs ConsentStore.revoke with
     * RawSnapshotStore.dropRoute, which bumps the fence.
     */
    @Test
    fun revocationAfterFallbackEvaluation_abortsBeforeFirstByte() = runBlocking {
        val h = Harness()
        h.setup()
        val event = h.event("crf-fb|1")
        val delivery = h.delivery(event)
        // No snapshot seeded: raw lost, A′ fallback evaluation.
        // The revocation lands mid-flight, after the evaluation.
        h.transport.beforeCheckpoint = { h.snapshots.bumpFence("r1") }

        h.processor.processDueWork()
        var e = h.state(delivery.deliveryId)
        assertEquals(0, h.transport.posted.size)
        assertEquals(DeliveryState.BLOCKED, e.state)
        assertEquals("route_revoked", e.lastErrorCode)

        // Terminal: a later pass changes nothing.
        h.now += 3600 * 1000L
        h.processor.processDueWork()
        e = h.state(delivery.deliveryId)
        assertEquals(0, h.transport.posted.size)
        assertEquals(DeliveryState.BLOCKED, e.state)
    }
}
