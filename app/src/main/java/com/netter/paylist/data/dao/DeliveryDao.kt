package com.netter.paylist.data.dao

import androidx.room.Dao
import androidx.room.Insert
import androidx.room.OnConflictStrategy
import androidx.room.Query
import androidx.room.Transaction
import com.netter.paylist.Route
import com.netter.paylist.core.model.DeliveryState
import com.netter.paylist.data.entity.CollectorStateKeys
import com.netter.paylist.data.entity.DeliveryEntity
import com.netter.paylist.data.entity.HopOutcome
import org.json.JSONArray
import org.json.JSONObject
import java.util.UUID

/** One row of `countByState`: a delivery state and its row count. */
data class DeliveryStateCount(
    val state: DeliveryState,
    val count: Int,
)

/**
 * DAO for [DeliveryEntity] (design §4.2, §5): atomic claim/transition
 * and queue queries.
 *
 * Claim rules (file plan §C; design §5.1, §5.2, §8.3(4), C22(l)/(m)):
 * - The claim transaction reads the mode flag from `collector_state`
 *   in the same transaction and claims zero rows unless the mode is
 *   `WORKER_ONLY`.
 * - The claim joins the consent check: a delivery whose route stamp
 *   disagrees with the current `route_consents` (revoked route, or a
 *   consent epoch newer than the stamp) is not claimed. Routes with
 *   no consent record (legacy imports) pass — there is no revocation
 *   evidence for them. The config-epoch / URL re-check against the
 *   live route config is the Stage C worker's job (the route config
 *   lives in SharedPreferences, outside Room).
 * - The claim takes `PENDING` or due `RETRY_WAIT` rows, FIFO by
 *   `created_at_ms`, in one transaction (§5.2: no separate
 *   state-flip step).
 *
 * Lease rules (§5.1, C7): lease 5 min, no renewal. Each claim sets a
 * fresh `lease_owner` UUID per delivery and `lease_until_ms`. Every
 * worker state transition is conditional on the stored `lease_owner`
 * still matching the worker's token AND the lease being unexpired —
 * a single conditional UPDATE. A worker that finds its lease lost or
 * expired must discard its in-flight result and must not write any
 * state for that delivery.
 */
/**
 * Why a manual retry changed nothing (P2, review 7295100107).
 * Reason codes only — a rejection never carries history contents,
 * route URLs, or any other stored data, so callers may surface a
 * code to the operator or a log verbatim. Every rejection leaves
 * the delivery row exactly as stored, checkpoint included.
 */
enum class RetryRejection {
    /** No delivery with that id. */
    NOT_FOUND,

    /** The delivery is not BLOCKED, so there is nothing to retry. */
    NOT_BLOCKED,

    /** `route_ids_json` does not parse — the immutable chain is unreadable. */
    CHAIN_UNPARSEABLE,

    /** `hop_outcomes_json` fails strict parsing (blank/garbled/partial). */
    HISTORY_UNPARSEABLE,

    /** Outcome count differs from the checkpoint index. */
    HISTORY_LENGTH_MISMATCH,

    /** The checkpoint is not at the chain end this block reason claims. */
    CHECKPOINT_NOT_AT_CHAIN_END,

    /** An outcome's route id differs from the chain's id at that index. */
    HISTORY_ROUTE_MISMATCH,

    /** An outcome token the pipeline never writes (see HopOutcome.KNOWN_OUTCOME_TOKENS). */
    HISTORY_OUTCOME_UNKNOWN,

    /** Validation passed but the guarded row update applied to no row. */
    UPDATE_NOT_APPLIED,
}

/**
 * Outcome of [DeliveryDao.retryManual]: [updated] mirrors the row
 * count the guarded update reported (1 or 0); [rejection] is null
 * exactly when [updated] is 1.
 */
data class RetryManualResult(
    val updated: Int,
    val rejection: RetryRejection?,
)

@Dao
interface DeliveryDao {

    /** Insert; returns the row id, or -1 when a delivery with this `legacy_qkey` already exists. */
    @Insert(onConflict = OnConflictStrategy.IGNORE)
    suspend fun insert(delivery: DeliveryEntity): Long

    @Query("SELECT * FROM deliveries WHERE delivery_id = :id")
    suspend fun getById(id: String): DeliveryEntity?

    @Query("SELECT * FROM deliveries WHERE legacy_qkey = :qkey")
    suspend fun getByLegacyQkey(qkey: String): DeliveryEntity?

    @Query("SELECT * FROM deliveries WHERE event_id = :eventId")
    suspend fun getByEventId(eventId: String): List<DeliveryEntity>

    @Query("SELECT * FROM deliveries WHERE state = :state")
    suspend fun getByState(state: DeliveryState): List<DeliveryEntity>

    @Query("SELECT state, COUNT(*) AS count FROM deliveries GROUP BY state")
    suspend fun countByState(): List<DeliveryStateCount>

    @Query(
        "SELECT COUNT(*) FROM deliveries WHERE state IN ('PENDING', 'RETRY_WAIT') " +
            "AND (next_retry_at_ms IS NULL OR next_retry_at_ms <= :now)",
    )
    suspend fun countDue(now: Long): Int

    /** Deliveries created at/after [sinceMs] that were claimed or resolved (F12 commit check). */
    @Query(
        "SELECT * FROM deliveries WHERE created_at_ms >= :sinceMs " +
            "AND state IN ('IN_FLIGHT', 'ACKED', 'RETRY_WAIT')",
    )
    suspend fun getClaimedSince(sinceMs: Long): List<DeliveryEntity>

    @Query("SELECT * FROM deliveries WHERE state IN ('BLOCKED', 'RETRY_WAIT') ORDER BY updated_at_ms DESC LIMIT :limit")
    suspend fun getRecentProblematic(limit: Int): List<DeliveryEntity>

    /**
     * The §8.8 operator-reconciliation audit set (addendum 06
     * LH-T07): deliveries whose server outcome needs operator
     * attention — `last_apply_status` in {`skip`, `error`}, or
     * ACKED with no apply status recorded (null-after-ACK, never
     * assumed `'ok'`, §5.4).
     */
    @Query(
        "SELECT * FROM deliveries WHERE last_apply_status IN ('skip', 'error') " +
            "OR (state = 'ACKED' AND last_apply_status IS NULL) " +
            "ORDER BY updated_at_ms DESC",
    )
    suspend fun getAuditSet(): List<DeliveryEntity>

    /**
     * Delivery ids whose server outcome was ambiguous (C1 badge,
     * user decision 2026-11-23): `last_match_status = 'ambiguous'`.
     * The badge counts these minus operator acknowledgements
     * (`ambiguous_reviewed:<delivery_id>` collector docs).
     */
    @Query("SELECT delivery_id FROM deliveries WHERE last_match_status = 'ambiguous'")
    suspend fun getAmbiguousDeliveryIds(): List<String>

    // --- Claim (one transaction: mode gate + consent join + lease) ---

    @Query("SELECT value_json FROM collector_state WHERE key = :key")
    suspend fun readCollectorValue(key: String): String?

    @Query(
        "SELECT * FROM deliveries WHERE state IN ('PENDING', 'RETRY_WAIT') " +
            "AND (next_retry_at_ms IS NULL OR next_retry_at_ms <= :now) " +
            "ORDER BY created_at_ms ASC LIMIT :limit",
    )
    suspend fun selectDue(limit: Int, now: Long): List<DeliveryEntity>

    @Query(
        "UPDATE deliveries SET state = 'IN_FLIGHT', lease_owner = :leaseOwner, " +
            "lease_until_ms = :leaseUntilMs, attempts = attempts + 1, updated_at_ms = :now " +
            "WHERE delivery_id = :id AND state IN ('PENDING', 'RETRY_WAIT')",
    )
    suspend fun claimRow(id: String, leaseOwner: String, leaseUntilMs: Long, now: Long): Int

    /**
     * Claims a bounded batch of due deliveries in one transaction.
     * Returns the claimed deliveries (with their lease owners set).
     * Returns an empty list when the mode is not `WORKER_ONLY`.
     *
     * @param leaseDurationMs lease length (design §5.1: 5 min, no renewal).
     */
    @Transaction
    suspend fun claimBatch(limit: Int, now: Long, leaseDurationMs: Long): List<DeliveryEntity> {
        val modeJson = readCollectorValue(CollectorStateKeys.CUTOVER_STATE)
        val mode = modeJson?.let { parseMode(it) }
        if (mode != "WORKER_ONLY") return emptyList()
        val consentsJson = readCollectorValue(CollectorStateKeys.ROUTE_CONSENTS)
        val candidates = selectDue(limit, now)
        val claimed = mutableListOf<DeliveryEntity>()
        for (candidate in candidates) {
            if (!consentCheckPasses(candidate.routeStampsJson, consentsJson)) continue
            val leaseOwner = UUID.randomUUID().toString()
            val leaseUntilMs = now + leaseDurationMs
            val rows = claimRow(candidate.deliveryId, leaseOwner, leaseUntilMs, now)
            if (rows == 1) {
                claimed.add(
                    candidate.copy(
                        state = DeliveryState.IN_FLIGHT,
                        leaseOwner = leaseOwner,
                        leaseUntilMs = leaseUntilMs,
                        attempts = candidate.attempts + 1,
                        updatedAtMs = now,
                    ),
                )
            }
        }
        return claimed
    }

    // --- Lease expiry reclaim (§5.1 qualification) ---

    @Query(
        "SELECT * FROM deliveries WHERE state = 'IN_FLIGHT' AND lease_until_ms <= :now " +
            "AND NOT EXISTS (SELECT 1 FROM delivery_attempts a " +
            "WHERE a.delivery_id = deliveries.delivery_id " +
            "AND a.state IN ('ATTEMPT_STARTED', 'SOCKET_OPENING', 'SOCKET_OPEN'))",
    )
    suspend fun selectExpiredLeases(now: Long): List<DeliveryEntity>

    @Query(
        "UPDATE deliveries SET state = 'PENDING', lease_owner = NULL, lease_until_ms = NULL, " +
            "updated_at_ms = :now WHERE delivery_id = :id AND state = 'IN_FLIGHT'",
    )
    suspend fun reclaimRow(id: String, now: Long): Int

    /**
     * Reclaims expired leases: `IN_FLIGHT` rows whose lease expired
     * AND which have no unresolved attempt marker return to `PENDING`
     * (§5.1: the `IN_FLIGHT` → `PENDING` line holds only when no
     * `ATTEMPT_STARTED` row for the delivery is unresolved; an
     * unresolved marker holds the delivery in
     * `UNKNOWN_PENDING_RECONCILIATION`).
     */
    @Transaction
    suspend fun reclaimExpiredLeases(now: Long): Int {
        var reclaimed = 0
        for (delivery in selectExpiredLeases(now)) {
            reclaimed += reclaimRow(delivery.deliveryId, now)
        }
        return reclaimed
    }

    // --- Lease-guarded worker transitions (§5.1) ---

    /** `IN_FLIGHT → ACKED`, only while the caller's lease is held and unexpired. */
    @Query(
        "UPDATE deliveries SET state = 'ACKED', acked_at_ms = :now, terminal_at_ms = :now, " +
            "last_match_status = :matchStatus, last_apply_status = :applyStatus, " +
            "updated_at_ms = :now WHERE delivery_id = :id AND state = 'IN_FLIGHT' " +
            "AND lease_owner = :leaseOwner AND lease_until_ms > :now",
    )
    suspend fun ackIfLeaseHeld(
        id: String,
        leaseOwner: String,
        now: Long,
        matchStatus: String?,
        applyStatus: String?,
    ): Int

    /** `IN_FLIGHT → RETRY_WAIT`, only while the caller's lease is held and unexpired. */
    @Query(
        "UPDATE deliveries SET state = 'RETRY_WAIT', next_retry_at_ms = :nextRetryAtMs, " +
            "last_error_code = :errorCode, last_error_summary = :errorSummary, " +
            "next_route_index = :nextRouteIndex, hop_outcomes_json = :hopOutcomesJson, " +
            "updated_at_ms = :now WHERE delivery_id = :id AND state = 'IN_FLIGHT' " +
            "AND lease_owner = :leaseOwner AND lease_until_ms > :now",
    )
    suspend fun retryWaitIfLeaseHeld(
        id: String,
        leaseOwner: String,
        now: Long,
        nextRetryAtMs: Long,
        errorCode: String?,
        errorSummary: String?,
        nextRouteIndex: Int,
        hopOutcomesJson: String,
    ): Int

    /** `IN_FLIGHT → BLOCKED`, only while the caller's lease is held and unexpired. */
    @Query(
        "UPDATE deliveries SET state = 'BLOCKED', last_error_code = :errorCode, " +
            "last_error_summary = :errorSummary, updated_at_ms = :now " +
            "WHERE delivery_id = :id AND state = 'IN_FLIGHT' " +
            "AND lease_owner = :leaseOwner AND lease_until_ms > :now",
    )
    suspend fun blockIfLeaseHeld(
        id: String,
        leaseOwner: String,
        now: Long,
        errorCode: String?,
        errorSummary: String?,
    ): Int

    /**
     * `IN_FLIGHT →` a held state (`RAW_UNAVAILABLE` / `NEEDS_REVIEW`
     * / `BLOCKED`), only while the caller's lease is held and
     * unexpired (Stage D §7.3B: the FallbackGate hold). Sets the
     * `raw_lost` flag when the hold follows a lost raw snapshot.
     * The caller validates the transition against
     * `DeliveryStateMachine` before calling.
     */
    @Query(
        "UPDATE deliveries SET state = :to, last_error_code = :errorCode, " +
            "last_error_summary = :errorSummary, raw_lost = :rawLost, " +
            "next_route_index = :nextRouteIndex, hop_outcomes_json = :hopOutcomesJson, " +
            "updated_at_ms = :now WHERE delivery_id = :id AND state = 'IN_FLIGHT' " +
            "AND lease_owner = :leaseOwner AND lease_until_ms > :now",
    )
    suspend fun holdIfLeaseHeld(
        id: String,
        leaseOwner: String,
        now: Long,
        to: DeliveryState,
        errorCode: String?,
        errorSummary: String?,
        rawLost: Boolean,
        nextRouteIndex: Int,
        hopOutcomesJson: String,
    ): Int

    /**
     * Sets `raw_lost = 1` on a delivery whose raw snapshot was
     * lost but whose fallback dispatch was authorised (§7.3B),
     * only while the caller's lease is held and unexpired.
     */
    @Query(
        "UPDATE deliveries SET raw_lost = 1, updated_at_ms = :now " +
            "WHERE delivery_id = :id AND state = 'IN_FLIGHT' " +
            "AND lease_owner = :leaseOwner AND lease_until_ms > :now",
    )
    suspend fun markRawLostIfLeaseHeld(
        id: String,
        leaseOwner: String,
        now: Long,
    ): Int

    /**
     * `IN_FLIGHT → HELD_AWAITING_RECONCILIATION`, only while the
     * caller's lease is held and unexpired (§5.5 rows 4/8b/9/10:
     * unknown hop, reconciliation only). Persists the hop checkpoint
     * (next index + outcomes) with the hold, like `retryWait`.
     */
    @Query(
        "UPDATE deliveries SET state = 'HELD_AWAITING_RECONCILIATION', " +
            "last_error_code = :errorCode, last_error_summary = :errorSummary, " +
            "next_route_index = :nextRouteIndex, hop_outcomes_json = :hopOutcomesJson, " +
            "updated_at_ms = :now WHERE delivery_id = :id AND state = 'IN_FLIGHT' " +
            "AND lease_owner = :leaseOwner AND lease_until_ms > :now",
    )
    suspend fun holdForReconciliationIfLeaseHeld(
        id: String,
        leaseOwner: String,
        now: Long,
        errorCode: String?,
        errorSummary: String?,
        nextRouteIndex: Int,
        hopOutcomesJson: String,
    ): Int

    /**
     * Per-hop checkpoint (§5.5): persist `next_route_index` +
     * `hop_outcomes` after a POST returns, only while the caller's
     * lease is held and unexpired.
     */
    @Query(
        "UPDATE deliveries SET next_route_index = :nextRouteIndex, " +
            "hop_outcomes_json = :hopOutcomesJson, updated_at_ms = :now " +
            "WHERE delivery_id = :id AND state = 'IN_FLIGHT' " +
            "AND lease_owner = :leaseOwner AND lease_until_ms > :now",
    )
    suspend fun checkpointHopIfLeaseHeld(
        id: String,
        leaseOwner: String,
        now: Long,
        nextRouteIndex: Int,
        hopOutcomesJson: String,
    ): Int

    // --- Coordinator / operator transitions (no lease: not worker actions) ---

    /**
     * Coordinator-driven state change (holds, review states, operator
     * decisions). Refuses terminal deliveries: nothing leaves `ACKED`,
     * `EXPIRED`, or `DISCARDED`. The caller validates the transition
     * against `DeliveryStateMachine` before calling.
     */
    @Query(
        "UPDATE deliveries SET state = :to, updated_at_ms = :now WHERE delivery_id = :id " +
            "AND state NOT IN ('ACKED', 'EXPIRED', 'DISCARDED')",
    )
    suspend fun setStateIfNotTerminal(id: String, to: DeliveryState, now: Long): Int

    /** `RETRY_WAIT → EXPIRED` (heartbeat/test TTL only, C6; payment deliveries never expire). */
    @Query(
        "UPDATE deliveries SET state = 'EXPIRED', terminal_at_ms = :now, updated_at_ms = :now " +
            "WHERE delivery_id = :id AND state = 'RETRY_WAIT'",
    )
    suspend fun markExpired(id: String, now: Long): Int

    /**
     * `BLOCKED → PENDING` on explicit operator action: attempts reset
     * (design §5).
     *
     * A07 Stage 5 fix (owner mandate, 30 Nov 2026): when the block
     * reason is `all_routes_skipped`, the hop checkpoint is rewound
     * so the retried delivery re-checks the gate (e.g. the secret)
     * the operator had just fixed; without a rewind it resumed past
     * the chain end and re-blocked instantly.
     *
     * Corrective fix (independent review 6109536238, 30 Nov 2026):
     * the first version reset the checkpoint wholesale on the
     * assumption that an `all_routes_skipped` chain never POSTed.
     * That assumption is false: a `LOGGED` hop POSTs and advances
     * the chain, and the chain can still exhaust afterwards
     * ([LOGGED, NO_POST]) — a wholesale reset would erase the
     * posted hop's record and re-POST its route on retry. The
     * rewind therefore covers ONLY the trailing run of `NO_POST`
     * outcomes: those hops provably never sent, and they sit after
     * the last hop that may have sent. Everything earlier in the
     * history (LOGGED, unknown, any posted hop) is preserved
     * verbatim and is never re-evaluated; the retried pass resumes
     * at the first skipped hop. An all-NO_POST chain rewinds fully
     * (the original Stage 5 case). If no trailing NO_POST exists
     * (defensive — exhaustion normally ends on a skip), the
     * checkpoint is held exactly as stored rather than rewound
     * past a hop that may have sent. Every other block reason
     * keeps its checkpoint untouched.
     *
     * Hardening (review 6111224930): the rewind is computed ONLY
     * over a history that provably matches the delivery's
     * immutable route chain (`route_ids_json`, set at capture and
     * never rewritten): the outcomes JSON must parse strictly,
     * the outcome count must equal the checkpoint index, the
     * checkpoint must sit at the chain end (the exhaustion this
     * block reason claims), and every outcome's route id must
     * equal the chain's id at the same index. Any inconsistency
     * REJECTS the retry — 0, the row left exactly as stored —
     * rather than coercing a guessed checkpoint
     * (`coerceAtLeast(0)` is gone: the validated bounds make the
     * subtraction exact). An operator facing a rejected retry
     * still has the discard path; what they no longer get is a
     * silent rewrite of a history the code could not verify.
     *
     * P2 (review 7295100107): a rejection now NAMES its reason
     * ([RetryRejection]) instead of collapsing into a bare 0, so
     * the operator-facing caller can say what to fix; the reason
     * is a code, never history contents. The validated history
     * must additionally consist only of outcome tokens the
     * pipeline itself writes ([HopOutcome.KNOWN_OUTCOME_TOKENS]):
     * a foreign token — a bare "UNKNOWN", a lowercase variant, any
     * string no writer emits — rejects the retry untouched rather
     * than being carried by the rewind. The genuine unknown token
     * (UNKNOWN_PENDING_RECONCILIATION) is a known token and, not
     * being NO_POST, still stops the trailing rewind cold: it is
     * never rewound past, dropped, or reinterpreted.
     */
    @Transaction
    suspend fun retryManual(id: String, now: Long): RetryManualResult {
        val delivery = getById(id)
            ?: return RetryManualResult(0, RetryRejection.NOT_FOUND)
        if (delivery.state != DeliveryState.BLOCKED) {
            return RetryManualResult(0, RetryRejection.NOT_BLOCKED)
        }
        var nextRouteIndex = delivery.nextRouteIndex
        var hopOutcomesJson = delivery.hopOutcomesJson
        if (delivery.lastErrorCode == "all_routes_skipped") {
            val chain = parseRouteChain(delivery.routeIdsJson)
                ?: return RetryManualResult(0, RetryRejection.CHAIN_UNPARSEABLE)
            val outcomes =
                HopOutcome.fromJsonArrayStrict(delivery.hopOutcomesJson)
                    ?: return RetryManualResult(0, RetryRejection.HISTORY_UNPARSEABLE)
            if (outcomes.size != delivery.nextRouteIndex) {
                return RetryManualResult(0, RetryRejection.HISTORY_LENGTH_MISMATCH)
            }
            if (delivery.nextRouteIndex != chain.size) {
                return RetryManualResult(0, RetryRejection.CHECKPOINT_NOT_AT_CHAIN_END)
            }
            if (outcomes.indices.any { outcomes[it].routeId != chain[it] }) {
                return RetryManualResult(0, RetryRejection.HISTORY_ROUTE_MISMATCH)
            }
            if (outcomes.any { !HopOutcome.isKnownOutcome(it.outcome) }) {
                return RetryManualResult(0, RetryRejection.HISTORY_OUTCOME_UNKNOWN)
            }
            val trailingSkips =
                outcomes.asReversed().takeWhile { it.outcome == "NO_POST" }.size
            if (trailingSkips > 0) {
                nextRouteIndex = delivery.nextRouteIndex - trailingSkips
                hopOutcomesJson =
                    HopOutcome.toJsonArray(outcomes.dropLast(trailingSkips))
            }
        }
        val updated = retryManualRow(id, now, nextRouteIndex, hopOutcomesJson)
        return if (updated == 1) {
            RetryManualResult(1, null)
        } else {
            RetryManualResult(0, RetryRejection.UPDATE_NOT_APPLIED)
        }
    }

    /** The row update behind [retryManual]; see its doc. */
    @Query(
        "UPDATE deliveries SET state = 'PENDING', attempts = 0, next_retry_at_ms = NULL, " +
            "lease_owner = NULL, lease_until_ms = NULL, last_error_code = NULL, " +
            "last_error_summary = NULL, next_route_index = :nextRouteIndex, " +
            "hop_outcomes_json = :hopOutcomesJson, updated_at_ms = :now " +
            "WHERE delivery_id = :id AND state = 'BLOCKED'",
    )
    suspend fun retryManualRow(
        id: String,
        now: Long,
        nextRouteIndex: Int,
        hopOutcomesJson: String,
    ): Int

    /**
     * `PENDING → BLOCKED` for the route-lifecycle sweep (D5, F16/F21):
     * revocation, route delete/disable, or config change blocks
     * pending deliveries outside the worker (no lease is held).
     * The caller validates the transition against
     * `DeliveryStateMachine` before calling.
     */
    @Query(
        "UPDATE deliveries SET state = 'BLOCKED', last_error_code = :errorCode, " +
            "last_error_summary = :errorSummary, updated_at_ms = :now " +
            "WHERE delivery_id = :id AND state = 'PENDING'",
    )
    suspend fun blockPending(id: String, errorCode: String, errorSummary: String, now: Long): Int

    /**
     * Re-stamps a delivery's route stamps (D5, F21 re-approval):
     * after re-grant or URL change, the operator's explicit
     * reactivation refreshes the stamp so the claim-time check
     * passes against current consent/config.
     */
    @Query(
        "UPDATE deliveries SET route_stamps_json = :routeStampsJson, updated_at_ms = :now " +
            "WHERE delivery_id = :id",
    )
    suspend fun updateRouteStamps(id: String, routeStampsJson: String, now: Long): Int

    /** Local-only deletion (Stage D UI). */
    @Query("DELETE FROM deliveries WHERE delivery_id = :id")
    suspend fun deleteById(id: String): Int

    companion object {
        /**
         * Parses the immutable route chain (`route_ids_json`); null
         * when unparseable. Mirrors DeliveryProcessor's parse
         * (which blocks `corrupt_route_ids` on null) so validation
         * reads the chain exactly as the runtime does.
         */
        internal fun parseRouteChain(routeIdsJson: String): List<String>? {
            return try {
                Route.jsonStrings(JSONArray(routeIdsJson))
            } catch (e: Exception) {
                null
            }
        }

        /** Parses the `mode` field out of a `cutover_state` JSON document. */
        internal fun parseMode(modeJson: String): String? {
            return try {
                JSONObject(modeJson).optString("mode").ifEmpty { null }
            } catch (e: Exception) {
                null
            }
        }

        /**
         * Consent join for the claim: every route stamp on the delivery
         * must agree with the current `route_consents` document. A
         * route with no consent record passes (no revocation evidence);
         * a revoked route (`granted=false`) or a consent epoch newer
         * than the stamp fails the delivery.
         */
        internal fun consentCheckPasses(routeStampsJson: String, consentsJson: String?): Boolean {
            val stamps = try {
                JSONObject(routeStampsJson)
            } catch (e: Exception) {
                return true // no stamps to check (e.g. legacy import)
            }
            if (stamps.length() == 0) return true
            val consents = try {
                consentsJson?.let { JSONObject(it).optJSONObject("routes") }
            } catch (e: Exception) {
                null
            } ?: return true // no consent records at all: nothing revoked
            val routeIds = stamps.keys()
            while (routeIds.hasNext()) {
                val routeId = routeIds.next()
                val stamp = stamps.optJSONObject(routeId) ?: continue
                val record = consents.optJSONObject(routeId) ?: continue
                if (!record.optBoolean("granted", true)) return false
                val currentEpoch = record.optLong("epoch", -1)
                if (currentEpoch >= 0 && currentEpoch != stamp.optLong("consent_epoch", -1)) {
                    return false
                }
            }
            return true
        }
    }
}
