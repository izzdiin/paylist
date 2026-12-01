package com.netter.paylist.migration

import com.netter.paylist.data.dao.RetryRejection

import android.content.Context
import androidx.room.Room
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.netter.paylist.FakeTransport
import com.netter.paylist.MapSecrets
import com.netter.paylist.ModeGate
import com.netter.paylist.Route
import com.netter.paylist.Sender
import com.netter.paylist.SenderLock
import com.netter.paylist.Store
import com.netter.paylist.ToggleSecrets
import com.netter.paylist.chainQkey
import com.netter.paylist.chainQueueItem
import com.netter.paylist.core.model.DeliveryState
import com.netter.paylist.data.PaylistDatabase
import com.netter.paylist.data.entity.CollectorStateEntity
import com.netter.paylist.data.entity.CollectorStateKeys
import com.netter.paylist.delivery.DeliveryProcessor
import com.netter.paylist.delivery.StoreRouteSource
import com.netter.paylist.data.entity.HopOutcome
import com.netter.paylist.delivery.TransportRequest
import com.netter.paylist.delivery.TransportResult
import com.netter.paylist.paymentPayload
import com.netter.paylist.privacy.CutoverPrivacyPreflight
import com.netter.paylist.privacy.GateBackedInspector
import com.netter.paylist.security.SecretProvider
import com.netter.paylist.security.SecretResult
import kotlinx.coroutines.runBlocking
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import java.util.concurrent.TimeUnit

/**
 * A07 Stage 5: missing-secret behaviour and post-commit re-drain,
 * proven on the COMBINED branch against the code as it actually
 * is. The two send paths treat a missing secret DIFFERENTLY, by
 * design, and this class pins both behaviours plus the operator
 * remedy each one implies:
 *
 * (a1) Legacy Sender path: a missing secret RETAINS the item at
 * its hop — no skip, no dequeue — with the operator-visible error
 * "secret belum diatur untuk rute ini; masukkan secret" on the
 * item and in the store's last-failure slot. Once the secret is
 * entered, the SAME retained item delivers (exactly one POST,
 * carrying the entered secret); nothing is re-captured.
 *
 * (a2) Room DeliveryProcessor path (§5.5 row 6): a missing secret
 * records a NO_POST hop outcome and advances; when every hop is
 * skipped the delivery parks BLOCKED with `all_routes_skipped`
 * ("a payment that reached no route must stay visible until an
 * operator fixes the routes"). Entering the secret does NOT
 * re-drive it on its own (BLOCKED is never claimed). The manual
 * retry then sends it — exactly one POST, no re-capture — since
 * the Stage 5 fix (owner mandate, 30 Nov 2026): `retryManual`
 * resets the hop checkpoint when the block reason is
 * `all_routes_skipped`. The finding this pins down first: before
 * the fix the retry resumed past the chain end and re-blocked
 * instantly, because the checkpoint was never reset and route
 * reactivation does not cover this error code.
 *
 * (a3) The fix is scoped: a delivery blocked for a DIFFERENT
 * reason (`secret_unavailable` — the secret exists but cannot be
 * read) keeps its hop checkpoint across a manual retry. Its
 * recorded BLOCKED_SECRET hop outcome is still in the history
 * after the successful retry; only an all-NO_POST pass (nothing
 * ever sent) earns a fresh chain evaluation.
 *
 * (a4) Mixed chain (corrective fix, review 6109536238): the
 * first hop POSTs and the server answers `logged`, so the chain
 * advances; the second hop has no secret and NO_POSTs; the chain
 * exhausts into the SAME `all_routes_skipped` block — but this
 * chain DID send. The manual retry must rewind ONLY the trailing
 * NO_POST: the LOGGED hop's record is preserved verbatim, its
 * route is never POSTed again, and the retried pass resumes at
 * the skipped hop, which then delivers. The first version of
 * the fix reset the whole checkpoint and would have re-POSTed
 * the logged route.
 *
 * (a5) The same mixed chain across a process restart: the
 * database is closed and reopened between the blocked pass and
 * the manual retry, proving the scoped rewind derives from the
 * durable record (outcomes + block reason), not from memory.
 *
 * (a6) Multiple trailing skips (hardening, review 6111224930):
 * a three-route chain whose first hop LOGGED and whose last two
 * hops NO_POST rewinds BOTH skips on retry — the resume point is
 * the first skipped hop, the posted hop is preserved and never
 * re-POSTed, and the chain completes at the second hop.
 *
 * (a7) Repeated retry: retrying without fixing the secret
 * re-blocks with the same shape ([LOGGED, NO_POST]); a second
 * retry rewinds the same single skip again — the rewind is
 * idempotent across re-blocks and the posted hop's count stays 1.
 *
 * (a8) Malformed history: a blocked all_routes_skipped row whose
 * stored history no longer validates against the immutable route
 * chain (unparseable outcomes JSON, outcome count != checkpoint
 * index, a route id that does not match the chain at its index,
 * a checkpoint short of the chain end) REJECTS the manual retry:
 * retryManual returns 0 and the row is byte-identical afterwards.
 *
 * (a9) An UNKNOWN outcome is a hard stop for the rewind: in a
 * hand-built [UNKNOWN, NO_POST] history (a shape the processor
 * itself never produces — it does not advance past UNKNOWN) only
 * the trailing NO_POST rewinds; the UNKNOWN record is preserved
 * verbatim.
 *
 * (b) Post-commit leftover: with the cutover fully committed to
 * WORKER_ONLY on an EMPTY queue, a clean item and a
 * privacy-quarantined item land in the legacy queue afterwards
 * (an old writer, an import — the queue is still writable). The
 * post-commit re-drain (the same call the app makes after commit)
 * imports the clean item exactly once and the worker delivers
 * it; the quarantined item's durable record is stamped
 * SOURCE_REDRAIN — the fresh-record case the earlier tests did
 * not pin (they covered re-drain RESOLVING drain-stamped records
 * and not overwriting them). A second re-drain imports nothing
 * and neither duplicates nor overwrites the record
 * (putIfAbsent); the main drain's phase marker is untouched.
 */
@RunWith(AndroidJUnit4::class)
class Stage5RecoveryPathsTest {

    companion object {
        const val NOW: Long = 1_795_000_000_000L
        const val BOOT: String = "boot-s5-a"
        const val TEST_DB_NAME: String = "paylist-stage5-test.db"
        val ROUTES: List<String> = listOf("route-1", "route-2")
    }

    private lateinit var ctx: Context
    private lateinit var db: PaylistDatabase
    private lateinit var store: Store

    @Before
    fun setUp() {
        ctx = ApplicationProvider.getApplicationContext()
        ctx.getSharedPreferences("paylist", Context.MODE_PRIVATE).edit().clear().commit()
        store = Store(ctx)
        store.saveRoutes(
            listOf(
                Route(
                    "route-1", "v2New", listOf("com.gojek.gopaymerchant"),
                    "https://example.invalid/notify-1", Route.DEFAULT_KEYWORDS, true,
                ),
                Route(
                    "route-2", "warganet", listOf("com.gojek.gopaymerchant"),
                    "https://example.invalid/notify-2", Route.DEFAULT_KEYWORDS, true,
                ),
            ),
        )
        ctx.deleteDatabase(TEST_DB_NAME)
        db = Room.databaseBuilder(ctx, PaylistDatabase::class.java, TEST_DB_NAME).build()
    }

    @After
    fun tearDown() {
        db.close()
        ctx.deleteDatabase(TEST_DB_NAME)
        ctx.getSharedPreferences("paylist", Context.MODE_PRIVATE).edit().clear().commit()
    }

    // ---- Harness (the R08 pattern, as in QuarantineReconciliationTest) ----

    private fun storeQueueSource(): LegacyQueueSnapshotSource =
        object : LegacyQueueSnapshotSource {
            override fun queueSnapshot(): List<JSONObject> = store.queueSnapshot()
            override fun saveQueueSync(items: List<JSONObject>): Boolean =
                store.saveQueueSync(items)
        }

    private fun newCoordinator(queueSource: LegacyQueueSnapshotSource): CutoverCoordinator {
        val migration = LegacyQueueMigration(
            db.eventDao(),
            db.deliveryDao(),
            db.attemptDao(),
            db.promotionReceiptDao(),
            db.transactionRunner(),
        )
        return CutoverCoordinator(
            db.collectorStateDao(),
            db.deliveryDao(),
            db.attemptDao(),
            db.transactionRunner(),
            migration,
            queueSource,
            SenderLock.lock,
            neverSentGatePassed = true,
        )
    }

    private suspend fun setBootId(bootId: String) {
        db.collectorStateDao().put(
            CollectorStateEntity(
                CollectorStateKeys.BOOT_ID,
                JSONObject().put("boot_id", bootId).put("boot_started_at_ms", NOW).toString(),
                NOW,
            ),
        )
    }

    private fun seedQueue(items: List<JSONObject>) {
        assertTrue("queue seed must commit", store.saveQueueSync(items))
    }

    private fun newWorkerProcessor(
        transport: FakeTransport,
        secrets: SecretProvider,
    ): DeliveryProcessor =
        DeliveryProcessor(
            deliveryDao = db.deliveryDao(),
            eventDao = db.eventDao(),
            attemptDao = db.attemptDao(),
            transactions = db.transactionRunner(),
            routes = StoreRouteSource(store),
            secrets = secrets,
            transport = transport,
        )

    private suspend fun <T> withSenderLock(block: suspend () -> T): T {
        val locked = try {
            SenderLock.lock.tryLock(5, TimeUnit.SECONDS)
        } catch (e: InterruptedException) {
            Thread.currentThread().interrupt()
            false
        }
        assertTrue("sender lock must be acquirable in tests", locked)
        try {
            return block()
        } finally {
            SenderLock.lock.unlock()
        }
    }

    private suspend fun requestDrainOrFail(coordinator: CutoverCoordinator) {
        val requested = coordinator.requestDrain(NOW)
        assertTrue("requestDrain must succeed: $requested", requested is CutoverCommit.Success)
    }

    private suspend fun preflightAndCommitDraining(coordinator: CutoverCoordinator) {
        withSenderLock {
            val preflight = CutoverPrivacyPreflight().run(storeQueueSource(), NOW)
            assertTrue("preflight must succeed: ${preflight.reason}", preflight.ok)
            val snapshot = store.queueSnapshot()
            val flushed = CutoverFlushGate.flushOrAbort(
                coordinator, storeQueueSource(), snapshot, NOW,
            )
            assertTrue(
                "flush gate must verify: ${(flushed as? FlushResult.Failed)?.reason}",
                flushed is FlushResult.Verified,
            )
            val committed = coordinator.commitDraining(NOW)
            assertTrue("commitDraining must succeed: $committed", committed is CutoverCommit.Success)
        }
    }

    private suspend fun drainAndCommitWorkerOnly(coordinator: CutoverCoordinator): DrainResult {
        val drained = coordinator.drain(GateBackedInspector, NOW)
        assertTrue("drain must succeed: ${drained.error}", drained.ok)
        val workerOnly = coordinator.commitWorkerOnly(NOW)
        assertTrue("commitWorkerOnly must succeed: $workerOnly", workerOnly is CutoverCommit.Success)
        assertEquals(CutoverMode.WORKER_ONLY, coordinator.getMode())
        return drained
    }

    private suspend fun redrainLeftoversOrFail(coordinator: CutoverCoordinator): DrainResult {
        return withSenderLock {
            val preflight = CutoverPrivacyPreflight().run(storeQueueSource(), NOW)
            assertTrue("redrain preflight must succeed: ${preflight.reason}", preflight.ok)
            val redrained = coordinator.redrainLeftovers(GateBackedInspector, NOW)
            assertTrue("redrain must succeed: ${redrained.error}", redrained.ok)
            redrained
        }
    }

    private fun dedupeKey(tag: String): String =
        paymentPayload(tag).optString("dedupe_key")

    private fun workerPostsForDedupe(dedupe: String, transport: FakeTransport): List<TransportRequest> =
        transport.requests.filter {
            try {
                JSONObject(it.body).optString("dedupe_key") == dedupe
            } catch (_: Exception) {
                false
            }
        }

    // ---- (a1) Legacy Sender path ----

    @Test
    fun missingSecret_legacySender_retainsThenDeliversAfterEntry() {
        val tag = "s5-legacy"
        seedQueue(listOf(chainQueueItem(paymentPayload(tag), listOf("route-1"))))
        val secrets = ToggleSecrets(SecretResult.Missing)
        val transport = FakeTransport()
        val sender = Sender(
            ctx,
            ModeGate.ALWAYS_LEGACY,
            secrets = secrets,
            transport = transport,
        )

        // No secret: the item is retained at its hop, nothing is
        // posted, and the failure is operator-visible.
        sender.flush()
        assertTrue("nothing may be posted without a secret", transport.requests.isEmpty())
        val queue = store.queueSnapshot()
        assertEquals("the item must be retained, not dropped", 1, queue.size)
        assertTrue(
            "the item carries the operator error (was: ${queue.single().optString("last_error")})",
            queue.single().optString("last_error").contains("secret belum diatur"),
        )
        assertTrue(
            "the store last-failure slot carries the operator error (was: ${store.lastFailure()})",
            store.lastFailure().contains("secret belum diatur"),
        )

        // The operator enters the secret: the SAME retained item
        // delivers — exactly one POST, carrying the entered secret.
        secrets.result = SecretResult.Present("s3cr3t")
        sender.flush()
        assertEquals("exactly one POST after the secret is entered", 1, transport.requests.size)
        assertEquals("s3cr3t", transport.requests.single().authSecret)
        assertTrue(
            "the queue must be empty after delivery",
            store.queueSnapshot().isEmpty(),
        )
    }

    // ---- (a2) Room DeliveryProcessor path ----

    @Test
    fun missingSecret_roomDelivery_blocksUntilOperatorRetry() = runBlocking {
        setBootId(BOOT)
        val tag = "s5-room"
        seedQueue(listOf(chainQueueItem(paymentPayload(tag), ROUTES)))
        val coordinator = newCoordinator(storeQueueSource())
        requestDrainOrFail(coordinator)
        preflightAndCommitDraining(coordinator)
        drainAndCommitWorkerOnly(coordinator)

        val qkey = chainQkey(tag, ROUTES)
        val imported = db.deliveryDao().getByLegacyQkey(qkey)
        assertNotNull("the cutover must import the item as a Room delivery", imported)
        assertEquals(1, db.eventDao().count())

        val secrets = ToggleSecrets(SecretResult.Missing)
        val transport = FakeTransport()
        val processor = newWorkerProcessor(transport, secrets)

        // Missing secret on every hop: NO_POST outcomes, nothing
        // sent, and the delivery parks BLOCKED — visible, not lost.
        processor.processDueWork()
        assertTrue("nothing may be posted without a secret", transport.requests.isEmpty())
        var delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(DeliveryState.BLOCKED, delivery.state)
        assertEquals("all_routes_skipped", delivery.lastErrorCode)
        assertTrue(
            "hop outcomes must record the NO_POST skips (was: ${delivery.hopOutcomesJson})",
            delivery.hopOutcomesJson.contains("NO_POST"),
        )

        // Entering the secret does NOT re-drive it on its own:
        // a BLOCKED delivery is never claimed.
        secrets.result = SecretResult.Present("s3cr3t")
        processor.processDueWork()
        delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(DeliveryState.BLOCKED, delivery.state)
        assertTrue("still nothing posted", transport.requests.isEmpty())

        // The operator retry (with the Stage 5 fix): the hop
        // checkpoint of an all-skipped delivery is reset, the
        // chain is re-evaluated from hop 0, the now-present secret
        // lets the SAME delivery post exactly once and ACK. No
        // re-capture: the event count never moved, and the fresh
        // pass leaves no NO_POST outcomes behind.
        assertEquals(1, db.deliveryDao().retryManual(delivery.deliveryId, NOW).updated)
        processor.processDueWork()
        delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(DeliveryState.ACKED, delivery.state)
        assertEquals(
            "exactly one POST for the payment across the whole scenario",
            1,
            workerPostsForDedupe(dedupeKey(tag), transport).size,
        )
        assertTrue(
            "the fresh pass must not retain the first pass's NO_POST outcomes " +
                "(was: ${delivery.hopOutcomesJson})",
            !delivery.hopOutcomesJson.contains("NO_POST"),
        )
        assertEquals("no re-capture: still exactly one event", 1, db.eventDao().count())
        Unit
    }

    // ---- (a3) The fix is scoped: other block reasons keep their checkpoint ----

    @Test
    fun unreadableSecret_roomDelivery_retryKeepsHopCheckpoint() = runBlocking {
        setBootId(BOOT)
        val tag = "s5-room-unreadable"
        seedQueue(listOf(chainQueueItem(paymentPayload(tag), ROUTES)))
        val coordinator = newCoordinator(storeQueueSource())
        requestDrainOrFail(coordinator)
        preflightAndCommitDraining(coordinator)
        drainAndCommitWorkerOnly(coordinator)

        val qkey = chainQkey(tag, ROUTES)
        val secrets = ToggleSecrets(SecretResult.Unavailable("keystore locked"))
        val transport = FakeTransport()
        val processor = newWorkerProcessor(transport, secrets)

        // Unreadable secret at the first hop: BLOCKED_SECRET, the
        // delivery blocks with secret_unavailable and the hop
        // index does NOT advance.
        processor.processDueWork()
        assertTrue(transport.requests.isEmpty())
        var delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(DeliveryState.BLOCKED, delivery.state)
        assertEquals("secret_unavailable", delivery.lastErrorCode)
        assertEquals(0, delivery.nextRouteIndex)
        assertTrue(delivery.hopOutcomesJson.contains("BLOCKED_SECRET"))

        // The vault recovers; the operator retries. The checkpoint
        // is NOT reset for this block reason: the BLOCKED_SECRET
        // outcome stays in the history, and the same hop then
        // posts and ACKs.
        secrets.result = SecretResult.Present("s3cr3t")
        assertEquals(1, db.deliveryDao().retryManual(delivery.deliveryId, NOW).updated)
        processor.processDueWork()
        delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(DeliveryState.ACKED, delivery.state)
        assertEquals(
            1,
            workerPostsForDedupe(dedupeKey(tag), transport).size,
        )
        assertTrue(
            "the BLOCKED_SECRET outcome must remain in the hop history " +
                "(was: ${delivery.hopOutcomesJson})",
            delivery.hopOutcomesJson.contains("BLOCKED_SECRET"),
        )
        assertEquals(1, db.eventDao().count())
        Unit
    }

    // ---- (a4) Mixed chain: LOGGED hop, then a NO_POST skip ----

    private fun loggedThenMatchedTransport(): FakeTransport =
        FakeTransport { req ->
            if (req.url.contains("notify-1")) {
                TransportResult.Http(
                    200, emptyMap(),
                    """{"match":{"status":"logged"}}""",
                )
            } else {
                FakeTransport.matchedResponse()
            }
        }

    private suspend fun seedMixedChainDelivery(tag: String): String {
        setBootId(BOOT)
        seedQueue(listOf(chainQueueItem(paymentPayload(tag), ROUTES)))
        val coordinator = newCoordinator(storeQueueSource())
        requestDrainOrFail(coordinator)
        preflightAndCommitDraining(coordinator)
        drainAndCommitWorkerOnly(coordinator)
        return chainQkey(tag, ROUTES)
    }

    @Test
    fun mixedChain_loggedThenMissingSecret_retryRewindsOnlyTheSkip() = runBlocking {
        val tag = "s5-mixed"
        val qkey = seedMixedChainDelivery(tag)
        val secrets = MapSecrets(
            mutableMapOf("route-1" to SecretResult.Present("s3cr3t")),
        )
        val transport = loggedThenMatchedTransport()
        val processor = newWorkerProcessor(transport, secrets)

        // Hop 1 POSTs and is LOGGED (chain advances); hop 2 has
        // no secret and NO_POSTs; the chain exhausts into
        // all_routes_skipped WITH a sent hop in its history.
        processor.processDueWork()
        var delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(DeliveryState.BLOCKED, delivery.state)
        assertEquals("all_routes_skipped", delivery.lastErrorCode)
        assertEquals(2, delivery.nextRouteIndex)
        val blockedOutcomes = HopOutcome.fromJsonArray(delivery.hopOutcomesJson)
        assertEquals(listOf("LOGGED", "NO_POST"), blockedOutcomes.map { it.outcome })
        assertEquals(
            "exactly one POST so far (the logged hop)",
            1,
            transport.requests.size,
        )
        val loggedAtMs = blockedOutcomes[0].attemptedAtMs

        // The operator enters route-2's secret and retries. The
        // rewind covers ONLY the trailing NO_POST: index back to
        // the skipped hop, the LOGGED record preserved verbatim.
        secrets.set("route-2", SecretResult.Present("s3cr3t"))
        assertEquals(1, db.deliveryDao().retryManual(delivery.deliveryId, NOW).updated)
        delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(DeliveryState.PENDING, delivery.state)
        assertEquals(1, delivery.nextRouteIndex)
        val rewound = HopOutcome.fromJsonArray(delivery.hopOutcomesJson)
        assertEquals(1, rewound.size)
        assertEquals("LOGGED", rewound[0].outcome)
        assertEquals("the posted hop's record is preserved verbatim", loggedAtMs, rewound[0].attemptedAtMs)

        // The retried pass resumes at hop 2: route-1 is NEVER
        // posted again, route-2 posts once and the delivery ACKs.
        processor.processDueWork()
        delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(DeliveryState.ACKED, delivery.state)
        assertEquals(2, transport.requests.size)
        assertEquals(
            "route-1 must not be re-POSTed",
            1,
            transport.requests.count { it.url.contains("notify-1") },
        )
        assertEquals(
            1,
            transport.requests.count { it.url.contains("notify-2") },
        )
        val finalOutcomes = HopOutcome.fromJsonArray(delivery.hopOutcomesJson)
        assertEquals(
            listOf("LOGGED", "MATCHED_SETTLED"),
            finalOutcomes.map { it.outcome },
        )
        assertEquals(loggedAtMs, finalOutcomes[0].attemptedAtMs)
        assertEquals(1, db.eventDao().count())
        Unit
    }

    // ---- (a5) Mixed chain across a restart ----

    @Test
    fun mixedChain_restartAfterLogged_retryRewindsOnlyTheSkip() = runBlocking {
        val tag = "s5-mixed-restart"
        val qkey = seedMixedChainDelivery(tag)
        val secrets = MapSecrets(
            mutableMapOf("route-1" to SecretResult.Present("s3cr3t")),
        )
        val transport = loggedThenMatchedTransport()
        val processor = newWorkerProcessor(transport, secrets)
        processor.processDueWork()
        var delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(DeliveryState.BLOCKED, delivery.state)
        assertEquals("all_routes_skipped", delivery.lastErrorCode)
        val deliveryId = delivery.deliveryId
        val loggedAtMs =
            HopOutcome.fromJsonArray(delivery.hopOutcomesJson)[0].attemptedAtMs
        assertEquals(1, transport.requests.size)

        // Restart: close and reopen the database; every actor
        // below is rebuilt from the durable record alone.
        db.close()
        db = Room.databaseBuilder(ctx, PaylistDatabase::class.java, TEST_DB_NAME).build()
        val processor2 = newWorkerProcessor(transport, secrets)

        secrets.set("route-2", SecretResult.Present("s3cr3t"))
        assertEquals(1, db.deliveryDao().retryManual(deliveryId, NOW).updated)
        delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(1, delivery.nextRouteIndex)
        val rewound = HopOutcome.fromJsonArray(delivery.hopOutcomesJson)
        assertEquals(listOf("LOGGED"), rewound.map { it.outcome })
        assertEquals(loggedAtMs, rewound[0].attemptedAtMs)

        processor2.processDueWork()
        delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(DeliveryState.ACKED, delivery.state)
        assertEquals(2, transport.requests.size)
        assertEquals(
            "route-1 must not be re-POSTed after the restart either",
            1,
            transport.requests.count { it.url.contains("notify-1") },
        )
        assertEquals(1, db.eventDao().count())
        Unit
    }

    // ---- (a6) Multiple trailing skips after a posted hop ----

    private suspend fun seedChainDelivery(tag: String, routes: List<String>): String {
        setBootId(BOOT)
        seedQueue(listOf(chainQueueItem(paymentPayload(tag), routes)))
        val coordinator = newCoordinator(storeQueueSource())
        requestDrainOrFail(coordinator)
        preflightAndCommitDraining(coordinator)
        drainAndCommitWorkerOnly(coordinator)
        return chainQkey(tag, routes)
    }

    @Test
    fun multiSkip_loggedThenTwoMissingSecrets_retryRewindsBothSkips() = runBlocking {
        store.saveRoutes(
            listOf(
                Route(
                    "route-1", "v2New", listOf("com.gojek.gopaymerchant"),
                    "https://example.invalid/notify-1", Route.DEFAULT_KEYWORDS, true,
                ),
                Route(
                    "route-2", "warganet", listOf("com.gojek.gopaymerchant"),
                    "https://example.invalid/notify-2", Route.DEFAULT_KEYWORDS, true,
                ),
                Route(
                    "route-3", "ketiga", listOf("com.gojek.gopaymerchant"),
                    "https://example.invalid/notify-3", Route.DEFAULT_KEYWORDS, true,
                ),
            ),
        )
        val routes3 = listOf("route-1", "route-2", "route-3")
        val qkey = seedChainDelivery("s5-multiskip", routes3)
        val secrets = MapSecrets(
            mutableMapOf("route-1" to SecretResult.Present("s3cr3t")),
        )
        val transport = loggedThenMatchedTransport()
        val processor = newWorkerProcessor(transport, secrets)

        // Hop 1 LOGGED; hops 2 and 3 NO_POST (no secrets); the
        // chain exhausts with TWO trailing skips behind a sent hop.
        processor.processDueWork()
        var delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(DeliveryState.BLOCKED, delivery.state)
        assertEquals("all_routes_skipped", delivery.lastErrorCode)
        assertEquals(3, delivery.nextRouteIndex)
        assertEquals(
            listOf("LOGGED", "NO_POST", "NO_POST"),
            HopOutcome.fromJsonArray(delivery.hopOutcomesJson).map { it.outcome },
        )
        assertEquals(1, transport.requests.size)

        // The retry rewinds BOTH skips: resume at index 1 with
        // only the LOGGED record kept.
        secrets.set("route-2", SecretResult.Present("s3cr3t"))
        secrets.set("route-3", SecretResult.Present("s3cr3t"))
        assertEquals(1, db.deliveryDao().retryManual(delivery.deliveryId, NOW).updated)
        delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(1, delivery.nextRouteIndex)
        assertEquals(
            listOf("LOGGED"),
            HopOutcome.fromJsonArray(delivery.hopOutcomesJson).map { it.outcome },
        )

        // The retried pass completes at hop 2 (chain-terminal
        // MATCHED_SETTLED); hop 3 is never needed, hop 1 is never
        // re-POSTed.
        processor.processDueWork()
        delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(DeliveryState.ACKED, delivery.state)
        assertEquals(1, transport.requests.count { it.url.contains("notify-1") })
        assertEquals(1, transport.requests.count { it.url.contains("notify-2") })
        assertEquals(0, transport.requests.count { it.url.contains("notify-3") })
        assertEquals(
            listOf("LOGGED", "MATCHED_SETTLED"),
            HopOutcome.fromJsonArray(delivery.hopOutcomesJson).map { it.outcome },
        )
        assertEquals(1, db.eventDao().count())
        Unit
    }

    // ---- (a7) Repeated retry across a re-block ----

    @Test
    fun repeatedRetry_rewindIsIdempotentAcrossReblocks() = runBlocking {
        val qkey = seedMixedChainDelivery("s5-reretry")
        val secrets = MapSecrets(
            mutableMapOf("route-1" to SecretResult.Present("s3cr3t")),
        )
        val transport = loggedThenMatchedTransport()
        val processor = newWorkerProcessor(transport, secrets)

        processor.processDueWork()
        var delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals("all_routes_skipped", delivery.lastErrorCode)
        assertEquals(2, delivery.nextRouteIndex)

        // First retry WITHOUT the secret entered: the skip rewinds,
        // the pass NO_POSTs it again and re-blocks in the same
        // shape.
        assertEquals(1, db.deliveryDao().retryManual(delivery.deliveryId, NOW).updated)
        processor.processDueWork()
        delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(DeliveryState.BLOCKED, delivery.state)
        assertEquals("all_routes_skipped", delivery.lastErrorCode)
        assertEquals(2, delivery.nextRouteIndex)
        assertEquals(
            listOf("LOGGED", "NO_POST"),
            HopOutcome.fromJsonArray(delivery.hopOutcomesJson).map { it.outcome },
        )
        assertEquals(1, transport.requests.size)

        // Second retry, secret now entered: the same single skip
        // rewinds again and the delivery completes. Route-1 was
        // POSTed exactly once across all three passes.
        secrets.set("route-2", SecretResult.Present("s3cr3t"))
        assertEquals(1, db.deliveryDao().retryManual(delivery.deliveryId, NOW).updated)
        delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(1, delivery.nextRouteIndex)
        processor.processDueWork()
        delivery = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(DeliveryState.ACKED, delivery.state)
        assertEquals(1, transport.requests.count { it.url.contains("notify-1") })
        assertEquals(1, transport.requests.count { it.url.contains("notify-2") })
        assertEquals(1, db.eventDao().count())
        Unit
    }

    // ---- (a8) Malformed history: retry rejected, row untouched ----

    private fun rewriteDelivery(id: String, outcomesJson: String, nextRouteIndex: Int) {
        db.openHelper.writableDatabase.execSQL(
            "UPDATE deliveries SET hop_outcomes_json = ?, next_route_index = ? " +
                "WHERE delivery_id = ?",
            arrayOf(outcomesJson, nextRouteIndex.toString(), id),
        )
    }

    @Test
    fun malformedHistory_retryRejectedAndRowUntouched() = runBlocking {
        val qkey = seedMixedChainDelivery("s5-corrupt")
        val secrets = MapSecrets(
            mutableMapOf("route-1" to SecretResult.Present("s3cr3t")),
        )
        val processor = newWorkerProcessor(loggedThenMatchedTransport(), secrets)
        processor.processDueWork()
        val base = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals("all_routes_skipped", base.lastErrorCode)
        val good = HopOutcome.fromJsonArray(base.hopOutcomesJson)
        assertEquals(2, good.size)

        suspend fun assertRejected(
            label: String,
            outcomesJson: String,
            index: Int,
            expected: RetryRejection,
        ) {
            rewriteDelivery(base.deliveryId, outcomesJson, index)
            val before = db.deliveryDao().getById(base.deliveryId)!!
            val result = db.deliveryDao().retryManual(base.deliveryId, NOW)
            assertEquals("retry must be rejected ($label)", 0, result.updated)
            assertEquals("rejection reason ($label)", expected, result.rejection)
            assertEquals(
                "row must be untouched ($label)",
                before,
                db.deliveryDao().getById(base.deliveryId)!!,
            )
        }

        // Unparseable outcomes JSON (the lenient parser would
        // flatten this to an empty history and guess).
        assertRejected(
            "unparseable outcomes JSON", "[{broken", 2,
            RetryRejection.HISTORY_UNPARSEABLE,
        )
        // Outcome count no longer equals the checkpoint index.
        assertRejected(
            "outcome count != checkpoint index",
            HopOutcome.toJsonArray(good.take(1)),
            2,
            RetryRejection.HISTORY_LENGTH_MISMATCH,
        )
        // A route id that does not match the chain at its index.
        assertRejected(
            "route identity mismatch",
            HopOutcome.toJsonArray(listOf(good[0], good[1].copy(routeId = "route-X"))),
            2,
            RetryRejection.HISTORY_ROUTE_MISMATCH,
        )
        // Self-consistent prefix, but the checkpoint sits short of
        // the chain end — not the exhaustion this block claims.
        assertRejected(
            "checkpoint short of the chain end",
            HopOutcome.toJsonArray(good.take(1)),
            1,
            RetryRejection.CHECKPOINT_NOT_AT_CHAIN_END,
        )
        Unit
    }

    // ---- (a9) UNKNOWN outcome: hard stop, preserved verbatim ----

    @Test
    fun unknownOutcome_stopsTheTrailingRewind() = runBlocking {
        val qkey = seedMixedChainDelivery("s5-unknown")
        val secrets = MapSecrets(
            mutableMapOf("route-1" to SecretResult.Present("s3cr3t")),
        )
        val processor = newWorkerProcessor(loggedThenMatchedTransport(), secrets)
        processor.processDueWork()
        val base = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals("all_routes_skipped", base.lastErrorCode)

        // Hand-built history: the processor never advances past an
        // UNKNOWN hop, so this shape cannot arise from a live pass —
        // the DAO contract must still treat UNKNOWN as a hard stop
        // for the rewind and preserve its record verbatim.
        val unknown = HopOutcome(
            "route-1", "UNKNOWN_PENDING_RECONCILIATION", null, null, null, 111L,
        )
        val skip = HopOutcome("route-2", "NO_POST", null, null, null, 222L)
        rewriteDelivery(
            base.deliveryId,
            HopOutcome.toJsonArray(listOf(unknown, skip)),
            2,
        )

        assertEquals(1, db.deliveryDao().retryManual(base.deliveryId, NOW).updated)
        val after = db.deliveryDao().getById(base.deliveryId)!!
        assertEquals(DeliveryState.PENDING, after.state)
        assertEquals(1, after.nextRouteIndex)
        val outcomes = HopOutcome.fromJsonArray(after.hopOutcomesJson)
        assertEquals(1, outcomes.size)
        assertEquals(unknown, outcomes[0])
        Unit
    }

    // ---- (a10) Foreign outcome tokens: rejected by name (P2) ----

    @Test
    fun foreignOutcomeTokens_retryRejectedWithReason() = runBlocking {
        val qkey = seedMixedChainDelivery("s5-foreign")
        val secrets = MapSecrets(
            mutableMapOf("route-1" to SecretResult.Present("s3cr3t")),
        )
        val processor = newWorkerProcessor(loggedThenMatchedTransport(), secrets)
        processor.processDueWork()
        val base = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals("all_routes_skipped", base.lastErrorCode)
        val good = HopOutcome.fromJsonArray(base.hopOutcomesJson)
        assertEquals(2, good.size)

        suspend fun assertForeign(label: String, outcomes: List<HopOutcome>) {
            rewriteDelivery(base.deliveryId, HopOutcome.toJsonArray(outcomes), 2)
            val before = db.deliveryDao().getById(base.deliveryId)!!
            val result = db.deliveryDao().retryManual(base.deliveryId, NOW)
            assertEquals("retry must be rejected ($label)", 0, result.updated)
            assertEquals(
                "rejection reason ($label)",
                RetryRejection.HISTORY_OUTCOME_UNKNOWN,
                result.rejection,
            )
            assertEquals(
                "row must be untouched ($label)",
                before,
                db.deliveryDao().getById(base.deliveryId)!!,
            )
        }

        // A token no writer emits, in the trailing (skippable) slot.
        assertForeign(
            "garbage trailing token",
            listOf(good[0], good[1].copy(outcome = "BOGUS")),
        )
        // Lowercase variant of the genuine unknown token: tokens
        // are exact; this is foreign, not unknown-result.
        assertForeign(
            "lowercase unknown",
            listOf(good[0], good[1].copy(outcome = "unknown")),
        )
        // A bare UNKNOWN is likewise NOT the writer token (the real
        // one is UNKNOWN_PENDING_RECONCILIATION, covered in (a9)/(a11)).
        assertForeign(
            "bare UNKNOWN",
            listOf(good[0], good[1].copy(outcome = "UNKNOWN")),
        )
        // Foreign token ahead of a genuine trailing skip: validation
        // precedes the rewind, so the skip is not consumed either.
        assertForeign(
            "garbage leading token",
            listOf(good[0].copy(outcome = "BOGUS"), good[1]),
        )
        Unit
    }

    // ---- (a11) UNKNOWN as the last hop: checkpoint held (P2) ----

    @Test
    fun unknownTokenAtChainEnd_checkpointHeldVerbatim() = runBlocking {
        val qkey = seedMixedChainDelivery("s5-unknown-end")
        val secrets = MapSecrets(
            mutableMapOf("route-1" to SecretResult.Present("s3cr3t")),
        )
        val processor = newWorkerProcessor(loggedThenMatchedTransport(), secrets)
        processor.processDueWork()
        val base = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals("all_routes_skipped", base.lastErrorCode)

        // [NO_POST, UNKNOWN_PENDING_RECONCILIATION]: the trailing
        // run of skips is empty — the unknown hop is last — so the
        // retry applies WITHOUT a rewind: checkpoint and history
        // are carried verbatim, and the retried pass resumes at
        // the chain end instead of stepping over the unknown hop.
        val skip = HopOutcome("route-1", "NO_POST", null, null, null, 111L)
        val unknown = HopOutcome(
            "route-2", "UNKNOWN_PENDING_RECONCILIATION", null, null, null, 222L,
        )
        rewriteDelivery(
            base.deliveryId,
            HopOutcome.toJsonArray(listOf(skip, unknown)),
            2,
        )

        val result = db.deliveryDao().retryManual(base.deliveryId, NOW)
        assertEquals(1, result.updated)
        assertEquals(null, result.rejection)
        val after = db.deliveryDao().getById(base.deliveryId)!!
        assertEquals(DeliveryState.PENDING, after.state)
        assertEquals(2, after.nextRouteIndex)
        assertEquals(
            listOf(skip, unknown),
            HopOutcome.fromJsonArray(after.hopOutcomesJson),
        )
        Unit
    }

    // ---- (a12) Rejection reasons without a history (P2) ----

    @Test
    fun rejectionReasons_notFoundAndNotBlocked() = runBlocking {
        val missing = db.deliveryDao().retryManual("no-such-delivery", NOW)
        assertEquals(0, missing.updated)
        assertEquals(RetryRejection.NOT_FOUND, missing.rejection)

        // A freshly seeded delivery is PENDING, not BLOCKED.
        val qkey = seedMixedChainDelivery("s5-notblocked")
        val pending = db.deliveryDao().getByLegacyQkey(qkey)!!
        assertEquals(DeliveryState.PENDING, pending.state)
        val res = db.deliveryDao().retryManual(pending.deliveryId, NOW)
        assertEquals(0, res.updated)
        assertEquals(RetryRejection.NOT_BLOCKED, res.rejection)
        assertEquals(pending, db.deliveryDao().getById(pending.deliveryId)!!)
        Unit
    }

    // ---- (b) Post-commit leftover re-drain ----

    @Test
    fun postCommitLeftover_redrainImportsOnce_andStampsRedrainQuarantine() = runBlocking {
        setBootId(BOOT)
        val coordinator = newCoordinator(storeQueueSource())

        // Full cutover on an EMPTY queue.
        requestDrainOrFail(coordinator)
        preflightAndCommitDraining(coordinator)
        drainAndCommitWorkerOnly(coordinator)
        val marker = coordinator.getPhaseMarker()
        assertNotNull(marker)
        assertEquals(0, marker!!.snapshotCount)
        assertEquals(0, marker.importedCount)
        assertEquals(0, marker.quarantinedCount)

        // AFTER the commit, two items land in the legacy queue: a
        // clean payment and a privacy-quarantined one.
        val cleanTag = "s5-late-clean"
        val ambTag = "s5-late-amb"
        seedQueue(
            listOf(
                chainQueueItem(paymentPayload(cleanTag), ROUTES),
                chainQueueItem(
                    paymentPayload(ambTag, "Pembayaran Rp100.800 diterima. 123456"),
                    ROUTES,
                ),
            ),
        )

        // The post-commit re-drain (the app's own post-commit call).
        val redrained = redrainLeftoversOrFail(coordinator)
        assertEquals(1, redrained.imported)
        assertEquals(1, redrained.quarantined)

        // The quarantined item's record is stamped by THIS run:
        // source = redrain, unresolved.
        val records = coordinator.getQuarantineRecords()
        assertEquals(1, records.size)
        assertEquals(QuarantineRecord.SOURCE_REDRAIN, records.single().source)
        assertEquals(null, records.single().resolution)
        assertEquals(dedupeKey(ambTag), records.single().dedupeKey)

        // The clean item is delivered by the worker exactly once;
        // the quarantined one stays in the queue, unposted.
        val transport = FakeTransport()
        val processor = newWorkerProcessor(
            transport,
            ToggleSecrets(SecretResult.Present("s3cr3t")),
        )
        processor.processDueWork()
        val delivery = db.deliveryDao().getByLegacyQkey(chainQkey(cleanTag, ROUTES))
        assertNotNull(delivery)
        assertEquals(DeliveryState.ACKED, delivery!!.state)
        assertEquals(
            1,
            workerPostsForDedupe(dedupeKey(cleanTag), transport).size,
        )
        assertTrue(
            "the quarantined item must never be posted",
            workerPostsForDedupe(dedupeKey(ambTag), transport).isEmpty(),
        )
        assertEquals(1, db.eventDao().count())

        // A second re-drain imports nothing again (exactly once),
        // and the record is neither duplicated nor overwritten.
        val second = redrainLeftoversOrFail(coordinator)
        assertEquals(0, second.imported)
        val recordsAfter = coordinator.getQuarantineRecords()
        assertEquals(1, recordsAfter.size)
        assertEquals(QuarantineRecord.SOURCE_REDRAIN, recordsAfter.single().source)
        assertEquals(null, recordsAfter.single().resolution)
        val reconciliation = coordinator.reconcileQuarantine()
        assertNotNull(reconciliation)
        assertTrue("marker and records must reconcile", reconciliation!!.ok)

        // The main drain's phase marker is untouched by re-drain.
        val markerAfter = coordinator.getPhaseMarker()
        assertNotNull(markerAfter)
        assertEquals(0, markerAfter!!.snapshotCount)
        assertEquals(0, markerAfter.importedCount)
        assertEquals(0, markerAfter.quarantinedCount)
        Unit
    }
}
