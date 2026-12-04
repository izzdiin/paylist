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
import com.netter.paylist.parser.DirectionVocabularyGuardTest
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
 * B14 integrated fallback tests (audit 7301206809): the A′ fallback
 * against a RECORDER route (`catat.php`), exercised through the real
 * DeliveryProcessor — consent validity, revocation/expiry, the
 * fail-closed production gate wiring, and lost-ACK behaviour. The
 * transport replies use the recorder's verified live response
 * shapes (b5/b12 staging evidence): a fresh payment answers
 * 200 {recorded:true, match:{status:logged}} and a duplicate
 * dedupe_key answers 200 {recorded:false, match:{status:logged}}.
 *
 * The gate flag is a constructor input: production wiring passes
 * false (proven by the gate-off test); the gate-on tests pass true
 * to exercise the machinery B14 would unlock — they do NOT change
 * the production default.
 */
class RecorderFallbackIntegrationTest {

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
                """{"ok":true,"recorded":true,"direction":"in","match":{"status":"logged"}}"""
            )
        }

        var beforePost: (() -> Unit)? = null

        override suspend fun post(
            request: TransportRequest,
            onSocketOpen: suspend () -> Boolean,
        ): TransportResult {
            beforePost?.invoke()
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
        var gate = true
        var routeUrl = "https://r1.example.invalid/catat.php"

        val processor: DeliveryProcessor
            get() = DeliveryProcessor(
                deliveryDao, eventDao, attemptDao, transactions,
                routes, FakeSecrets(secretsMap), transport,
                clock = { now }, random = { 0.5 },
                rawSnapshotStore = snapshots,
                consentStore = consentStore,
                recorderGatePassed = gate,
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
                routeUrl, listOf("gopay"), true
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

        suspend fun event(
            dedupeKey: String,
            direction: String?,
            title: String = "GoPay",
        ): EventEntity {
            val payload = JSONObject().apply {
                put("type", "payment")
                put("device", "Moto g57")
                put("pkg", "com.gojek.gopay")
                put("amount", 100800)
                put("title", title)
                put("text", "Kode [REDACTED]. Rp100.800 diterima di GoPay kamu")
                put("notif_time", "2026-11-18T00:00:00Z")
                put("dedupe_key", dedupeKey)
                if (direction != null) put("direction", direction)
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
                routeStampsJson = stampFor("r1", routeUrl),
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
     * Gate ON + consent valid + raw lost before the first attempt:
     * the A′ fallback dispatches the §7.2 constructed text (never
     * the stored redacted text, never raw), under the original
     * dedupe_key, and the recorder's fresh-payment answer ACKs it.
     */
    @Test
    fun fallback_consentValid_dispatchesConstructedTextOnly() = runBlocking {
        val h = Harness()
        h.setup()
        val event = h.event("b14-t1|1", "in")
        val delivery = h.delivery(event, rawEphemeral = true)
        // No snapshot seeded: the raw body is lost (restart).

        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertEquals(1, h.transport.posted.size)
        val body = JSONObject(h.transport.posted[0].body)
        assertEquals("Diterima Rp100.800", body.getString("text"))
        assertEquals("", body.getString("title"))
        assertEquals("b14-t1|1", body.getString("dedupe_key"))
        assertEquals("payment", body.getString("type"))
        assertEquals(DeliveryState.ACKED, e.state)
    }

    /**
     * Retained title (audit 7324097013 item 6): the stored
     * payload's title is banking-app free text — here carrying an
     * OUT cue ("Pembayaran") and a personal name. The A' body must
     * send an EMPTY title: catat.php classifies direction over
     * title + ' ' + text, so a retained title could flip this
     * incoming payment to OUT on the server and would leak the
     * name the A' path exists to keep off the wire.
     */
    @Test
    fun fallback_retainedTitle_sendsEmptyTitleSoServerCannotMisclassify() = runBlocking {
        val h = Harness()
        h.setup()
        val event = h.event("b14-t6|1", "in", title = "Pembayaran dari Budi Santoso")
        val delivery = h.delivery(event, rawEphemeral = true)

        h.processor.processDueWork()
        assertEquals(1, h.transport.posted.size)
        val body = JSONObject(h.transport.posted[0].body)
        assertEquals("", body.getString("title"))
        assertEquals("Diterima Rp100.800", body.getString("text"))
        // The server's own scan over the wire title + text now
        // agrees with the intended direction.
        val serverSees = DirectionVocabularyGuardTest.classifyWithServerVocabulary(
            body.getString("title") + " " + body.getString("text")
        )
        assertEquals(com.netter.paylist.parser.Direction.IN, serverSees)
    }

    /**
     * Production wiring (gate OFF): the same delivery is held
     * RAW_UNAVAILABLE and nothing is posted — the fail-closed
     * regression anchor for B14.
     */
    @Test
    fun fallback_gateOff_productionWiring_holdsWithoutPosting() = runBlocking {
        val h = Harness()
        h.gate = false
        h.setup()
        val event = h.event("b14-t3|1", "in")
        val delivery = h.delivery(event, rawEphemeral = true)

        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertEquals(0, h.transport.posted.size)
        assertEquals(DeliveryState.RAW_UNAVAILABLE, e.state)
        assertNotEquals(DeliveryState.ACKED, e.state)
    }

    /**
     * Consent expired at evaluation time: criterion 6 fails, the
     * delivery is BLOCKED and nothing is posted, even with the
     * gate on.
     */
    @Test
    fun fallback_consentExpired_blockedWithoutPosting() = runBlocking {
        val h = Harness()
        h.setup()
        val event = h.event("b14-t2|1", "in")
        val delivery = h.delivery(event, rawEphemeral = true)

        // Past the 48 h opt-in validity; no re-grant.
        h.now += 49 * 3600 * 1000L
        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertEquals(0, h.transport.posted.size)
        assertEquals(DeliveryState.BLOCKED, e.state)
    }

    /**
     * Direction not reliably stored: criterion 2 fails — the
     * fallback never infers direction — RAW_UNAVAILABLE, no post.
     */
    @Test
    fun fallback_directionUnknown_holdsWithoutPosting() = runBlocking {
        val h = Harness()
        h.setup()
        val event = h.event("b14-t5|1", null)
        val delivery = h.delivery(event, rawEphemeral = true)

        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertEquals(0, h.transport.posted.size)
        assertEquals(DeliveryState.RAW_UNAVAILABLE, e.state)
    }

    /**
     * Lost ACK on the A′ post itself: the hop is UNKNOWN; because a
     * prior UNKNOWN can never be reconciled without the §9 query,
     * the fallback is never re-dispatched — exactly one post, the
     * delivery holds RAW_UNAVAILABLE, never ACKED. The recorder's
     * own dedupe (recorded:false) is defence-in-depth behind this.
     */
    @Test
    fun fallback_lostAck_neverResent_holdsRawUnavailable() = runBlocking {
        val h = Harness()
        h.setup()
        h.transport.script = { TransportResult.NetworkError("read_timeout") }
        val event = h.event("b14-t4|1", "in")
        val delivery = h.delivery(event, rawEphemeral = true)

        h.processor.processDueWork()
        var e = h.state(delivery.deliveryId)
        assertEquals(1, h.transport.posted.size)
        assertEquals(DeliveryState.RETRY_WAIT, e.state)
        assertEquals(listOf("UNKNOWN_PENDING_RECONCILIATION"), h.outcomes(e))

        h.now += 25 * 3600 * 1000L
        h.processor.processDueWork()
        e = h.state(delivery.deliveryId)
        assertEquals(1, h.transport.posted.size)
        assertEquals(DeliveryState.RAW_UNAVAILABLE, e.state)
        assertNotEquals(DeliveryState.ACKED, e.state)
        assertEquals(listOf("UNKNOWN_PENDING_RECONCILIATION"), h.outcomes(e))
    }

    /**
     * B14 (live E2E owner-1647/1700): the A' fallback's FIRST
     * dispatch meets a dedupe_key the recorder already holds, so
     * the endpoint answers 200 {recorded:false, match:logged}.
     * That answer proves this submission was not recorded; the
     * classifier's LOGGED -> ACK must not retire a delivery whose
     * raw text is gone. It holds RAW_UNAVAILABLE for operator
     * reconciliation, like a gate hold.
     */
    @Test
    fun fallback_duplicateAnswer_recordedFalse_holdsRawUnavailable() = runBlocking {
        val h = Harness()
        h.setup()
        h.transport.script = {
            TransportResult.Http(
                200, emptyMap(),
                """{"ok":true,"recorded":false,"direction":"in","match":{"status":"logged"}}"""
            )
        }
        val event = h.event("b14-t9|1", "in")
        val delivery = h.delivery(event, rawEphemeral = true)

        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertEquals(1, h.transport.posted.size)
        assertEquals(DeliveryState.RAW_UNAVAILABLE, e.state)
        assertNotEquals(DeliveryState.ACKED, e.state)
        assertEquals(listOf("FALLBACK_UNRECORDED"), h.outcomes(e))
    }

    /**
     * P1 (audit 7377327191): a string "false" is not Boolean
     * evidence either way — not a duplicate proof, and not
     * positive recording proof. The fallback is held for
     * reconciliation, never ACK-retired.
     */
    @Test
    fun fallback_recordedStringFalse_heldForReconciliation() = runBlocking {
        val h = Harness()
        h.setup()
        h.transport.script = {
            TransportResult.Http(
                200, emptyMap(),
                """{"ok":true,"recorded":"false","direction":"in","match":{"status":"logged"}}"""
            )
        }
        val event = h.event("b14-t10|1", "in")
        val delivery = h.delivery(event, rawEphemeral = true)

        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertEquals(DeliveryState.HELD_AWAITING_RECONCILIATION, e.state)
        assertNotEquals(DeliveryState.ACKED, e.state)
        assertEquals(listOf("FALLBACK_RECORDED_UNVERIFIED"), h.outcomes(e))
    }

    /**
     * Missing `recorded` field: no positive recording evidence —
     * held for reconciliation (P1 audit 7377327191).
     */
    @Test
    fun fallback_recordedMissing_heldForReconciliation() = runBlocking {
        val h = Harness()
        h.setup()
        h.transport.script = {
            TransportResult.Http(
                200, emptyMap(),
                """{"ok":true,"direction":"in","match":{"status":"logged"}}"""
            )
        }
        val event = h.event("b14-t11|1", "in")
        val delivery = h.delivery(event, rawEphemeral = true)

        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertEquals(DeliveryState.HELD_AWAITING_RECONCILIATION, e.state)
        assertNotEquals(DeliveryState.ACKED, e.state)
        assertEquals(listOf("FALLBACK_RECORDED_UNVERIFIED"), h.outcomes(e))
    }

    /**
     * Malformed `recorded` value ("yes"): garbage is not
     * evidence — held for reconciliation (P1 audit 7377327191).
     */
    @Test
    fun fallback_recordedGarbageValue_heldForReconciliation() = runBlocking {
        val h = Harness()
        h.setup()
        h.transport.script = {
            TransportResult.Http(
                200, emptyMap(),
                """{"ok":true,"recorded":"yes","direction":"in","match":{"status":"logged"}}"""
            )
        }
        val event = h.event("b14-t12|1", "in")
        val delivery = h.delivery(event, rawEphemeral = true)

        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertEquals(DeliveryState.HELD_AWAITING_RECONCILIATION, e.state)
        assertNotEquals(DeliveryState.ACKED, e.state)
        assertEquals(listOf("FALLBACK_RECORDED_UNVERIFIED"), h.outcomes(e))
    }

    /**
     * Positive control (P1 audit 7377327191): explicit Boolean
     * recorded:true lets the classifier's success contract run —
     * LOGGED -> ACK retires the fallback.
     */
    @Test
    fun fallback_recordedTrue_ackedByClassifier() = runBlocking {
        val h = Harness()
        h.setup()
        h.transport.script = {
            TransportResult.Http(
                200, emptyMap(),
                """{"ok":true,"recorded":true,"direction":"in","match":{"status":"logged"}}"""
            )
        }
        val event = h.event("b14-t14|1", "in")
        val delivery = h.delivery(event, rawEphemeral = true)

        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertEquals(DeliveryState.ACKED, e.state)
        assertTrue(h.outcomes(e).none { it.startsWith("FALLBACK") })
    }

    /**
     * Unparseable body: no contract at all — UNVERIFIED, held
     * for reconciliation (P1 audit 7377327191).
     */
    @Test
    fun fallback_malformedBody_heldForReconciliation() = runBlocking {
        val h = Harness()
        h.setup()
        h.transport.script = {
            TransportResult.Http(200, emptyMap(), "bukan json")
        }
        val event = h.event("b14-t15|1", "in")
        val delivery = h.delivery(event, rawEphemeral = true)

        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertEquals(DeliveryState.HELD_AWAITING_RECONCILIATION, e.state)
        assertNotEquals(DeliveryState.ACKED, e.state)
        assertEquals(listOf("FALLBACK_RECORDED_UNVERIFIED"), h.outcomes(e))
    }

    /**
     * Recorder-only scope: a stored (non-fallback) first POST
     * answered recorded:false is NOT intercepted — the
     * classifier's LOGGED -> ACK retires it. The intercept is
     * scoped to fallback bodies, whose raw text is gone.
     */
    @Test
    fun storedFirstPost_recordedFalse_ackedNotIntercepted() = runBlocking {
        val h = Harness()
        h.setup()
        h.transport.script = {
            TransportResult.Http(
                200, emptyMap(),
                """{"ok":true,"recorded":false,"direction":"in","match":{"status":"logged"}}"""
            )
        }
        val event = h.event("b14-t13|1", "in")
        val delivery = h.delivery(event, rawEphemeral = false)

        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertEquals(1, h.transport.posted.size)
        assertEquals(DeliveryState.ACKED, e.state)
        assertTrue(h.outcomes(e).none { it == "FALLBACK_UNRECORDED" })
    }

    /**
     * Stored-payload (non-B) recorder delivery whose first post
     * loses its ACK: the designed re-POST reuses the same
     * dedupe_key, and the recorder's real duplicate answer
     * (200, recorded:false) is classified LOGGED — but per §5.5
     * rows 8–10 only matched+apply=ok settles a re-POST, and the
     * recorder has no such vocabulary, so the delivery holds for
     * reconciliation by design. The endpoint's dedupe (exactly one
     * row, b5/b12) is what makes the re-POST safe while held.
     */
    @Test
    fun storedDelivery_duplicateAnswer_recordedFalse_holdsForReconciliation() = runBlocking {
        val h = Harness()
        h.setup()
        var calls = 0
        h.transport.script = {
            calls++
            if (calls == 1) TransportResult.NetworkError("read_timeout")
            else TransportResult.Http(
                200, emptyMap(),
                """{"ok":true,"recorded":false,"direction":"in","match":{"status":"logged"}}"""
            )
        }
        val event = h.event("b14-t6|1", "in")
        val delivery = h.delivery(event, rawEphemeral = false)

        h.processor.processDueWork()
        var e = h.state(delivery.deliveryId)
        assertEquals(1, h.transport.posted.size)
        assertEquals(DeliveryState.RETRY_WAIT, e.state)

        h.now += 24 * 3600 * 1000L
        h.processor.processDueWork()
        e = h.state(delivery.deliveryId)
        assertEquals(2, h.transport.posted.size)
        val k1 = JSONObject(h.transport.posted[0].body).getString("dedupe_key")
        val k2 = JSONObject(h.transport.posted[1].body).getString("dedupe_key")
        assertEquals(k1, k2)
        assertEquals(DeliveryState.HELD_AWAITING_RECONCILIATION, e.state)
        assertNotEquals(DeliveryState.ACKED, e.state)
        // Rows 8-10: on a re-POST anything short of matched+apply=ok
        // "stays unknown" - the logged classification does not
        // rewrite the hop outcome.
        assertEquals(
            listOf("UNKNOWN_PENDING_RECONCILIATION", "UNKNOWN_PENDING_RECONCILIATION"),
            h.outcomes(e)
        )
    }

    /**
     * JSON null `recorded` (audit 7382124103): null bukan Boolean
     * — UNVERIFIED, ditahan rekonsiliasi.
     */
    @Test
    fun fallback_recordedNull_heldForReconciliation() = runBlocking {
        val h = Harness()
        h.setup()
        h.transport.script = {
            TransportResult.Http(
                200, emptyMap(),
                """{"ok":true,"recorded":null,"direction":"in","match":{"status":"logged"}}"""
            )
        }
        val event = h.event("b14-t16|1", "in")
        val delivery = h.delivery(event, rawEphemeral = true)

        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertEquals(DeliveryState.HELD_AWAITING_RECONCILIATION, e.state)
        assertNotEquals(DeliveryState.ACKED, e.state)
        assertEquals(listOf("FALLBACK_RECORDED_UNVERIFIED"), h.outcomes(e))
    }

    /**
     * Numeric `recorded` (audit 7382124103): angka bukan Boolean
     * — UNVERIFIED, ditahan rekonsiliasi.
     */
    @Test
    fun fallback_recordedNumber_heldForReconciliation() = runBlocking {
        val h = Harness()
        h.setup()
        h.transport.script = {
            TransportResult.Http(
                200, emptyMap(),
                """{"ok":true,"recorded":1,"direction":"in","match":{"status":"logged"}}"""
            )
        }
        val event = h.event("b14-t17|1", "in")
        val delivery = h.delivery(event, rawEphemeral = true)

        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertEquals(DeliveryState.HELD_AWAITING_RECONCILIATION, e.state)
        assertNotEquals(DeliveryState.ACKED, e.state)
        assertEquals(listOf("FALLBACK_RECORDED_UNVERIFIED"), h.outcomes(e))
    }

    /**
     * recorded:true dengan kontrak sukses yang kontradiktif
     * (audit 7382124103): verdict RECORDED menyerahkan keputusan
     * ke classifier — dan classifier tidak boleh me-ACK kontrak
     * yang rusak (ok:false). Tidak ada outcome UNVERIFIED: field
     * recorded-nya sendiri sah.
     */
    @Test
    fun fallback_recordedTrue_contradictoryContract_notAcked() = runBlocking {
        val h = Harness()
        h.setup()
        h.transport.script = {
            TransportResult.Http(
                200, emptyMap(),
                """{"ok":false,"recorded":true,"direction":"in","match":{"status":"logged"}}"""
            )
        }
        val event = h.event("b14-t18|1", "in")
        val delivery = h.delivery(event, rawEphemeral = true)

        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertEquals(1, h.transport.posted.size)
        assertNotEquals(DeliveryState.ACKED, e.state)
        assertEquals(DeliveryState.HELD_AWAITING_RECONCILIATION, e.state)
        assertEquals(listOf("FALLBACK_RECORDED_UNVERIFIED"), h.outcomes(e))
    }

    /**
     * Hold UNVERIFIED awet (audit 7382124103): sesudah ditahan,
     * larian prosesor berikutnya (instans baru di atas DAO yang
     * sama — simulasi restart) dan waktu yang jauh berlalu tidak
     * mengubah apa pun: tetap ditahan, tidak ada kiriman kedua.
     */
    @Test
    fun fallback_unverifiedHold_durableAcrossRestartAndRetry() = runBlocking {
        val h = Harness()
        h.setup()
        h.transport.script = {
            TransportResult.Http(
                200, emptyMap(),
                """{"ok":true,"direction":"in","match":{"status":"logged"}}"""
            )
        }
        val event = h.event("b14-t19|1", "in")
        val delivery = h.delivery(event, rawEphemeral = true)

        h.processor.processDueWork()
        var e = h.state(delivery.deliveryId)
        assertEquals(DeliveryState.HELD_AWAITING_RECONCILIATION, e.state)

        h.now += 72 * 3600 * 1000L
        h.processor.processDueWork()
        e = h.state(delivery.deliveryId)
        assertEquals(1, h.transport.posted.size)
        assertEquals(DeliveryState.HELD_AWAITING_RECONCILIATION, e.state)
        assertEquals(listOf("FALLBACK_RECORDED_UNVERIFIED"), h.outcomes(e))
    }

    /**
     * Repost (audit 7382124103): kiriman RAW pertama kehilangan
     * ACK (UNKNOWN); pada percobaan ulang, gerbang fallback
     * menolak membangun body repost di atas UNKNOWN yang belum
     * terekonsiliasi — jadi intersepsi verdict tidak pernah
     * terjangkau oleh repost: tidak ada kiriman kedua, tidak ada
     * outcome FALLBACK_*, berakhir RAW_UNAVAILABLE.
     */
    @Test
    fun fallbackRepost_afterRawUnknown_neverRedispatched() = runBlocking {
        val h = Harness()
        h.setup()
        h.snapshots.put(
            RawSnapshotStore.RawSnapshot(
                dedupeKey = "b14-t20|1",
                routeId = "r1",
                consentEpoch = h.consentStore.epoch("r1"),
                title = "GoPay",
                text = "Kode [REDACTED]. Rp100.800 diterima di GoPay kamu",
                capturedAtMs = h.now,
            ),
        )
        h.transport.script = { TransportResult.NetworkError("read_timeout") }
        val event = h.event("b14-t20|1", "in")
        val delivery = h.delivery(event, rawEphemeral = true)

        h.processor.processDueWork()
        var e = h.state(delivery.deliveryId)
        assertEquals(1, h.transport.posted.size)
        assertEquals(DeliveryState.RETRY_WAIT, e.state)

        h.now += 25 * 3600 * 1000L
        h.processor.processDueWork()
        e = h.state(delivery.deliveryId)
        assertEquals(1, h.transport.posted.size)
        assertEquals(DeliveryState.RAW_UNAVAILABLE, e.state)
        assertNotEquals(DeliveryState.ACKED, e.state)
        assertEquals(listOf("UNKNOWN_PENDING_RECONCILIATION"), h.outcomes(e))
    }

    /**
     * Lingkup recorder verdict (audit 7382124103): body
     * fallback sah lahir juga di rute NOTIFY — FallbackGate
     * kriteria 4 hanya menggerbang rute RECORDER. Semantik
     * `recorded` hanya milik recorder, jadi jawaban berbentuk
     * recorder (recorded:false) di rute NOTIFY TIDAK dicegat
     * verdict: classifier memutuskan lewat kontraknya sendiri
     * (LOGGED -> ACK), tanpa outcome FALLBACK_*.
     */
    @Test
    fun notifyFallback_recordedFalse_notIntercepted_classifierDecides() = runBlocking {
        val h = Harness()
        h.routeUrl = "https://r1.example.invalid/notify.php"
        h.setup()
        h.transport.script = {
            TransportResult.Http(
                200, emptyMap(),
                """{"ok":true,"recorded":false,"direction":"in","match":{"status":"logged"}}"""
            )
        }
        val event = h.event("b14-t21|1", "in")
        val delivery = h.delivery(event, rawEphemeral = true)

        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertEquals(1, h.transport.posted.size)
        assertEquals(DeliveryState.ACKED, e.state)
        assertTrue(h.outcomes(e).none { it.startsWith("FALLBACK") })
    }

    /**
     * Pagar consent pada jalur verdict (audit 7382124103):
     * pencabutan yang mendarat sesudah evaluasi fallback tetapi
     * sebelum byte pertama (dropRoute menaikkan fence) menggagalkan
     * checkpoint — jawaban recorded:false tidak pernah diminta,
     * nol kiriman, BLOCKED.
     */
    @Test
    fun fallback_revocationBeforeFirstByte_recordedAnswerNeverRequested() = runBlocking {
        val h = Harness()
        h.setup()
        h.transport.beforePost = { h.snapshots.dropRoute("r1") }
        h.transport.script = {
            TransportResult.Http(
                200, emptyMap(),
                """{"ok":true,"recorded":false,"direction":"in","match":{"status":"logged"}}"""
            )
        }
        val event = h.event("b14-t22|1", "in")
        val delivery = h.delivery(event, rawEphemeral = true)

        h.processor.processDueWork()
        val e = h.state(delivery.deliveryId)
        assertEquals(0, h.transport.posted.size)
        assertEquals(DeliveryState.BLOCKED, e.state)
        assertNotEquals(DeliveryState.ACKED, e.state)
    }
}
