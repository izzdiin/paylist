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
import org.junit.Assert.assertNull
import org.junit.Test
import java.util.UUID

/**
 * retryManual → processor, end to end (audit 7309698701 item (f)).
 *
 * The processor-level UNKNOWN proofs (UnknownTerminalStateTest)
 * never enter through the operator's manual retry, and the DAO's
 * transactional rewind is proven only at the DAO layer (JVM fake;
 * the real Room DAO by the instrumented Stage5RecoveryPathsTest
 * in CI). This test closes the chain in one flow: a BLOCKED
 * delivery is retried through `DeliveryDao.retryManual` — the
 * exact entry `RouteLifecycle` and the operator UI call — and the
 * rewound row is then driven by the real [DeliveryProcessor] to
 * its terminal state.
 *
 * Case 1 (the A07 corrective-fix shape): an `all_routes_skipped`
 * chain [LOGGED, NO_POST] must rewind ONLY the trailing NO_POST
 * hop; the processor then posts route r2 exactly once and never
 * re-posts the LOGGED r1 hop.
 *
 * Case 2: a BLOCKED delivery whose history carries an UNKNOWN hop
 * is reset by retryManual with its history untouched; the
 * processor's §7.3B gate holds it again — no post, UNKNOWN
 * preserved verbatim, never ACKED.
 */
class RetryManualProcessorE2ETest {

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
            TransportResult.Http(
                200, emptyMap(),
                """{"ok":true,"match":{"status":"logged"}}"""
            )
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
            val r2 = Route(
                "r2", "Rute r2", listOf("com.gojek.gopay"),
                "https://r2.example.invalid/notify.php", listOf("gopay"), true
            )
            routes.routesList = listOf(r1, r2)
            secretsMap = mapOf(
                "r1" to SecretResult.Present("s1"),
                "r2" to SecretResult.Present("s2"),
            )
            for (r in listOf("r1", "r2")) {
                consentStore.grant(r)
                consentStore.setRawOptIn(r, true, now + 48 * 3600 * 1000L)
            }
        }

        suspend fun stampsFor(vararg routeIds: String): String {
            val root = JSONObject()
            for (routeId in routeIds) {
                val url = routes.routeById(routeId)!!.url
                root.put(routeId, JSONObject().apply {
                    put("consent_epoch", consentStore.epoch(routeId))
                    put("config_epoch", 0)
                    put("url_sha256", processor.sha256Hex(url))
                })
            }
            return root.toString()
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

        suspend fun blockedDelivery(
            event: EventEntity,
            routeIds: List<String>,
            nextRouteIndex: Int,
            lastErrorCode: String,
            outcomes: List<HopOutcome>,
            rawEphemeral: Boolean,
        ): DeliveryEntity {
            val delivery = DeliveryEntity(
                deliveryId = UUID.randomUUID().toString(),
                eventId = event.eventId,
                kind = DeliveryKind.LEGACY_CHAIN,
                state = DeliveryState.BLOCKED,
                legacyQkey = null,
                routeIdsJson = JSONArray(routeIds).toString(),
                nextRouteIndex = nextRouteIndex,
                attempts = 1,
                nextRetryAtMs = null,
                leaseOwner = null,
                leaseUntilMs = null,
                createdAtMs = now,
                updatedAtMs = now,
                routeStampsJson = stampsFor(*routeIds.toTypedArray()),
                rawEphemeral = rawEphemeral,
                lastErrorCode = lastErrorCode,
                lastErrorSummary = "seeded blocked state for retryManual E2E",
                hopOutcomesJson = HopOutcome.toJsonArray(outcomes),
            )
            deliveryDao.insert(delivery)
            return delivery
        }

        suspend fun state(id: String): DeliveryEntity = deliveryDao.getById(id)!!

        fun outcomes(e: DeliveryEntity): List<String> =
            HopOutcome.fromJsonArray(e.hopOutcomesJson).map { it.outcome }
    }

    @Test
    fun retryManual_mixedChain_rewindsTrailingNoPost_processorCompletesWithoutRepostingLoggedHop() =
        runBlocking {
            val h = Harness()
            h.setup()
            val event = h.event("rm-mixed|1")
            val delivery = h.blockedDelivery(
                event,
                routeIds = listOf("r1", "r2"),
                nextRouteIndex = 2,
                lastErrorCode = "all_routes_skipped",
                outcomes = listOf(
                    HopOutcome("r1", "LOGGED", 200, "logged", null, h.now),
                    HopOutcome("r2", "NO_POST", null, null, null, h.now),
                ),
                rawEphemeral = false,
            )

            val retry = h.deliveryDao.retryManual(delivery.deliveryId, h.now)
            assertEquals(1, retry.updated)
            assertNull(retry.rejection)
            var e = h.state(delivery.deliveryId)
            assertEquals(DeliveryState.PENDING, e.state)
            assertEquals("only the trailing NO_POST hop is rewound", 1, e.nextRouteIndex)
            assertEquals(listOf("LOGGED"), h.outcomes(e))

            h.processor.processDueWork()
            e = h.state(delivery.deliveryId)
            assertEquals("exactly one new post", 1, h.transport.posted.size)
            assertEquals(
                "the post goes to the rewound route only",
                "https://r2.example.invalid/notify.php", h.transport.posted[0].url
            )
            assertEquals(DeliveryState.ACKED, e.state)
            assertEquals(listOf("LOGGED", "LOGGED"), h.outcomes(e))
        }

    @Test
    fun retryManual_unknownHistory_processorHoldsAgainWithoutPosting() = runBlocking {
        val h = Harness()
        h.setup()
        val event = h.event("rm-unknown|1")
        val delivery = h.blockedDelivery(
            event,
            routeIds = listOf("r1"),
            nextRouteIndex = 0,
            lastErrorCode = "consent_revoked",
            outcomes = listOf(
                HopOutcome("r1", "UNKNOWN_PENDING_RECONCILIATION", null, null, null, h.now),
            ),
            rawEphemeral = true,
        )
        // No snapshot seeded: the raw body is lost, so the retried
        // delivery must pass the §7.3B fallback gate, which holds
        // on the unreconciled UNKNOWN hop.

        val retry = h.deliveryDao.retryManual(delivery.deliveryId, h.now)
        assertEquals(1, retry.updated)
        assertNull(retry.rejection)
        var e = h.state(delivery.deliveryId)
        assertEquals(DeliveryState.PENDING, e.state)
        assertEquals(
            "history untouched by the plain reset",
            listOf("UNKNOWN_PENDING_RECONCILIATION"), h.outcomes(e)
        )

        h.processor.processDueWork()
        e = h.state(delivery.deliveryId)
        assertEquals(0, h.transport.posted.size)
        assertEquals(DeliveryState.RAW_UNAVAILABLE, e.state)
        assertNotEquals(DeliveryState.ACKED, e.state)
        assertEquals(listOf("UNKNOWN_PENDING_RECONCILIATION"), h.outcomes(e))
    }
}
