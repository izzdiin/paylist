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
import com.netter.paylist.security.SecretProvider
import com.netter.paylist.security.SecretResult
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assume.assumeTrue
import org.junit.Test
import java.util.UUID

/**
 * B14 live-endpoint E2E (audit 7309698701 item (e)): the app's own
 * [DeliveryProcessor] + the REAL [HttpTransportClient] against the
 * REAL staging `catat.php` — no fake transport, no PHP harness.
 * The A′ fallback dispatches the §7.2 constructed text under the
 * original dedupe_key; the staging recorder answers with its live
 * semantics and the delivery ACKs. A second delivery carrying the
 * SAME dedupe_key must be answered `recorded:false` by the server
 * and held by the processor — the recorder never stores it twice
 * (the run script asserts the server-side row count stays 1).
 *
 * Opt-in: skipped unless both environment variables are set, so CI
 * (which cannot reach staging) stays green and silent.
 *   PAYLIST_E2E_CATAT_URL    e.g. http://127.0.0.1:14600/bayarQR/catat.php
 *                            (an SSH local-forward to the staging host)
 *   PAYLIST_E2E_CATAT_SECRET the dedicated STAGING catat secret
 *   PAYLIST_E2E_RUN_ID       run discriminator for the dedupe_key
 *                            (default "1"); use a fresh value per
 *                            full run so the first test is fresh.
 *
 * The gate flag is a constructor input set true HERE ONLY, to
 * exercise the machinery B14 would unlock; production wiring
 * still passes false (proven by RecorderFallbackIntegrationTest).
 */
class RecorderLiveEndpointE2ETest {

    private class FakeRouteSource(var routesList: List<Route>) : RouteSource {
        override fun routes(): List<Route> = routesList
        override fun routeById(id: String): Route? = routesList.firstOrNull { it.id == id }
        override fun deviceLabel(): String = "Moto g57"
    }

    private class FakeSecrets(private val map: Map<String, SecretResult>) : SecretProvider {
        override fun secretFor(routeId: String): SecretResult =
            map[routeId] ?: SecretResult.Missing
    }

    private class Harness(keySuffix: String = "") {
        val store = FakeStore()
        val eventDao = FakeEventDao(store)
        val deliveryDao = FakeDeliveryDao(store)
        val attemptDao = FakeAttemptDao(store)
        val collectorDao = FakeCollectorStateDao(store)
        val transactions = FakeTransactionRunner(store)
        val routes = FakeRouteSource(emptyList())
        var secretsMap: Map<String, SecretResult> = emptyMap()
        val transport = HttpTransportClient()
        var now = System.currentTimeMillis()
        val snapshots = RawSnapshotStore(clock = { now })
        val consentStore = ConsentStore(collectorDao, clock = { now })
        val url: String = System.getenv("PAYLIST_E2E_CATAT_URL")!!
        val runId: String = System.getenv("PAYLIST_E2E_RUN_ID") ?: "1"
        val dedupeKey: String = "b14-e2e|$runId$keySuffix"

        val processor: DeliveryProcessor
            get() = DeliveryProcessor(
                deliveryDao, eventDao, attemptDao, transactions,
                routes, FakeSecrets(secretsMap), transport,
                clock = { now }, random = { 0.5 },
                rawSnapshotStore = snapshots,
                consentStore = consentStore,
                recorderGatePassed = true,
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
                    """{"boot_id":"boot-e2e","boot_started_at_ms":$now}""",
                    now
                )
            )
            val r1 = Route(
                "r1", "Rute catat staging", listOf("com.gojek.gopay"),
                url, listOf("gopay"), true
            )
            routes.routesList = listOf(r1)
            secretsMap = mapOf(
                "r1" to SecretResult.Present(System.getenv("PAYLIST_E2E_CATAT_SECRET")!!)
            )
            consentStore.grant("r1")
            consentStore.setRawOptIn("r1", true, now + 48 * 3600 * 1000L)
        }

        suspend fun stampFor(routeId: String): String {
            val epoch = consentStore.epoch(routeId)
            return JSONObject().apply {
                put(routeId, JSONObject().apply {
                    put("consent_epoch", epoch)
                    put("config_epoch", 0)
                    put("url_sha256", processor.sha256Hex(url))
                })
            }.toString()
        }

        suspend fun event(): EventEntity {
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
                routeStampsJson = stampFor("r1"),
                rawEphemeral = true,
            )
            deliveryDao.insert(delivery)
            return delivery
        }

        suspend fun state(id: String): DeliveryEntity = deliveryDao.getById(id)!!
    }

    private fun assumeEnv() {
        assumeTrue(
            "PAYLIST_E2E_CATAT_URL tidak diset — lewati E2E endpoint nyata",
            !System.getenv("PAYLIST_E2E_CATAT_URL").isNullOrBlank()
        )
        assumeTrue(
            "PAYLIST_E2E_CATAT_SECRET tidak diset — lewati E2E endpoint nyata",
            !System.getenv("PAYLIST_E2E_CATAT_SECRET").isNullOrBlank()
        )
    }

    /**
     * Fresh dedupe_key: the real staging recorder stores the
     * constructed text and the processor ACKs on its live
     * {recorded:true, match:{status:logged}} answer.
     * Self-contained: this test owns the "-fresh" key suffix, so it
     * does not share server state with the duplicate test and the
     * pair passes in any execution order.
     */
    @Test
    fun liveEndpoint_freshFallback_recordedAndAcked() = runBlocking {
        assumeEnv()
        val h = Harness("-fresh")
        h.setup()
        val delivery = h.delivery(h.event())
        // No snapshot seeded: raw lost, A′ fallback dispatch.
        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertEquals(DeliveryState.ACKED, e.state)
    }

    /**
     * Same dedupe_key, new delivery: the server answers
     * {recorded:false} and the processor holds the delivery for
     * reconciliation instead of ACKing a phantom success — the
     * recorder's idempotency, proven end to end.
     * Self-contained: a first harness (its own store) records this
     * test's "-dup" key on the server, asserted ACKED; a second
     * harness then submits a new delivery under the same key. The
     * two harnesses are separate because the event store itself
     * dedupes by key — a duplicate delivery is by definition a new
     * arrival, not a second row in the same store. Before this fix
     * the test silently depended on the fresh test running first —
     * on the owner-1633 run JUnit executed this test first and the
     * pair swapped roles.
     */
    @Test
    fun liveEndpoint_duplicateDedupeKey_heldNotAcked() = runBlocking {
        assumeEnv()
        val h1 = Harness("-dup")
        h1.setup()
        val first = h1.delivery(h1.event())
        h1.processor.processDueWork()
        assertEquals(DeliveryState.ACKED, h1.state(first.deliveryId).state)
        val h = Harness("-dup")
        h.setup()
        val delivery = h.delivery(h.event())
        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertNotEquals(DeliveryState.ACKED, e.state)
        assertEquals(DeliveryState.RAW_UNAVAILABLE, e.state)
    }
}
