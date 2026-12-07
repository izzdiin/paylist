# Capture health: the degraded state (Stage D)

Definition required by the PR #5 re-reviews of 27 and 28 Nov
2026 and implemented by `CaptureCoordinator.degradedState()` /
`CaptureDegradedState`. This document is the owner-facing half of
that definition: when the capture pipeline is degraded, what the
owner sees, and how it recovers.

## Two layers: volatile counters + persistent incidents

The 27 Nov definition was counters in memory — they died with
the process, so a pipeline could crash in a degraded state and
restart looking healthy. Since the 28 Nov re-review there are
two layers:

1. **Volatile counters** (this process only): the table in the
   next section.
2. **A persistent incident record**: every terminal capture
   failure also lands in a health document in the app's
   SharedPreferences (`capture_health_v1` in the `paylist`
   prefs), behind `CaptureHealthStore`. It survives process
   death and restarts, is surfaced at every startup in the local
   log (a "kesehatan capture TERDEGRADASI saat mulai" line plus
   the incident list), and is merged into `degradedState()` by
   any new coordinator over the same store — a fresh process
   with zeroed counters still reports the pipeline degraded
   until the incident recovers.

Incidents aggregate by (category, status, identity) — the
identity is empty for aggregate component incidents and an
**observation identity** for per-snapshot loss incidents:
`obs:` + HMAC-SHA-256 over package + post time + the SHA-256
of the snapshot's combined text, keyed from the SecretVault
(audit 7237720579, A05/A06 — the earlier unkeyed form let a
correct guess of a low-entropy text be verified offline
against the stored value; the keyed form cannot). The old
`<package>@<postTimeMs>` identity collided across distinct
notifications sharing a package and a millisecond, so an
unrelated record landing could falsely "recover" an earlier
loss; the observation identity discriminates exactly what the
dedupe key discriminates, stays stable across rescans of the
same notification (rescan idempotency is preserved), and
persists only hashes — no raw text, no OTP, no content.
Each carries a status:

| Status | Meaning |
|---|---|
| `OPEN` | The failure is current: the pipeline is degraded NOW. |
| `RECOVERED` | Proof at the granularity of the incident: for a component incident, the component demonstrably worked again (a later durable write landed); for an identity-keyed loss incident, THAT snapshot's evidence demonstrably landed (identity-level reconciliation). History, not degradation. |
| `UNRECOVERABLE` | An outcome that can never be retroactively confirmed (a task interrupted before staging; a capture unresolved at close). History, and never folded into "resolved". Also the result of an explicit operator disposition (`dismissIncident`) — an acknowledgement, never a recovery claim. |

| Category | Raised when | Recovers when |
|---|---|---|
| `OVERFLOW_SNAPSHOT_DROPPED` | A snapshot is dropped by queue saturation before staging (its metadata-only overflow row is the evidence). | Never auto-recovers; the rescan of a still-posted notification is the recovery path (see below). |
| `OVERFLOW_RECORD_LOST` | The durable overflow record itself is given up (writer queue full, writer terminated, or retries exhausted). Keyed to the lost snapshot's observation identity. | ONLY identity-level reconciliation: a durable overflow row for THAT SAME snapshot lands later (e.g. the snapshot is re-dropped by a later saturation after a rescan). A later insert for a DIFFERENT snapshot — even one sharing the package and the post millisecond — proves nothing about this one and never recovers it. Otherwise: operator disposition. Note this is **metadata recovery**: the landed row reconciles the evidence, never the payment (the dropped snapshot's payment is recovered only by an actual rescan capture, and the aggregate `OVERFLOW_SNAPSHOT_DROPPED` incident stays OPEN to say so). |
| `DB_PERMANENT_FAILURE` | An overflow insert exhausts its retry budget — the database is the failing component. Its own category, distinct from losing one record. Aggregate (component health — no identity). | A later overflow insert lands (component-level proof for a component-level incident). |
| `WRITER_TERMINAL_FAILURE` | The overflow writer loop itself caught a terminal failure for one record (e.g. an `Error` escaping the insert guard). The record is settled as lost and the loop continues. | Never auto-recovers. |
| `UNRESOLVED_AT_CLOSE` | A shutdown exhausted its bounded wait with a capture active (staging outcome unconfirmed at shutdown time). Keyed to the snapshot's identity. | ONLY when a staging sweep terminally resolves a staging row whose event carries THAT identity. A sweep with failed/held rows — or an empty sweep — proves nothing and recovers nothing. Otherwise: operator disposition. |
| `HEALTH_DOC_CORRUPT` | The stored health document did not parse. Its raw value was quarantined into the fresh document as evidence (see below), not discarded. | Never auto-recovers (the quarantine block stays in the document as the record). |
| `UNKNOWN_LOSS` | Startup reconciliation of the offer journal (see the durability contract) found incidents a previous process offered but never durably applied and never accounted as dropped — lost before the durable boundary. The count is exact; WHICH incidents they were is unknowable, and the incident's detail says so. | Never auto-recovers. It is the exposure of a loss, not a loss that can be undone; an operator disposition acknowledges it. |
| `LIFECYCLE_CORRUPT` | The stored lifecycle record (the successor fence) did not parse. The record is preserved untouched as evidence; ownership reads as unknown and successors wait fail-safe. | Never auto-recovers (only an operator can retire a corrupt lifecycle record). |
| `FENCE_ORPHAN_CLEARED` | A successor cleared a fence whose owner process was provably dead. Recorded as `RECOVERED` history after the clearing mutation lands. | n/a (it is the record of a recovery action). |
| `PRE_STAGE_INTERRUPTED` | The active task was interrupted BEFORE staging — pre-stage cancelled / unknown outcome, counted separately (`preStageInterruptedAtClose`), never as resolved. | Never: `UNRECOVERABLE` by definition. |

The **successor fence** lives in its OWN durable value — the
**lifecycle record** (`capture_lifecycle_v1` in a dedicated
prefs file), separate from the health document (audit
7235948077, A03). The separation is the point: the health
document can be corrupt, quarantined, or lost without any
effect on the exclusion, because fence evaluation reads ONLY
the lifecycle record. (Stores written before the separation
carry the fence inside the health document; the first
evaluation adopts it into the lifecycle record, which is then
the only authority.) When a coordinator's bounded close gives
up with its worker and/or overflow writer still alive, it
publishes the fence — with the liveness sample taken INSIDE
the store lock, in the same critical section as the write, so
a thread that exits during the publish cannot leave a stale
fence behind (the exit-clear serialises through the same
lock). The fence owner is the publishing PROCESS's identity
(PID + process start time), not a random coordinator UUID. A
replacement coordinator over the same store refuses to
process captures while the predecessor is alive — its threads
exiting clear their halves of the fence — and a fence is
cleared ONLY by proof: both halves cleared by the threads'
own exits, or the owner process provably dead (PID gone, or
PID reused with a different start time). **Age is never
proof** (the old 600 s legacy timeout is gone: a stuck thread
can outlive any bound), and **corruption is never proof**: an
unparseable lifecycle record is preserved untouched as
evidence, ownership reads as unknown, and the successor waits
fail-safe; a legacy fence without a process identity is
unknown ownership and likewise never cleared. When the fence
does prove stale, the successor clears it, records a
`FENCE_ORPHAN_CLEARED` incident, and proceeds — a fresh
process never stalls indefinitely on a PROVABLY dead
predecessor's fence, and never bypasses anything else. If the
store cannot be READ, the successor waits fail-safe: an
unverifiable fence is never treated as no fence. All
read-modify-writes serialise process-wide (a file lock in
production), not per coordinator instance. Since audit
7239229553 the durable fence is additionally backed by a
process-wide in-memory ownership claim
(`CaptureOwnershipRegistry`): claimed by a predecessor whose
bounded close gives up with threads alive, before any durable
write is attempted, and consulted by successors before the
durable records — so exclusion no longer depends on a fence
write succeeding (see the 7239229553 section below).
`degradedState().successorFenced` reports an active — or
unknown — fence as degradation.

## Durability contract of the health document itself

Tightened by the PR #5 audit of 28 Nov 2026:

- **Bounded nonblocking ingress.** No caller thread — above
  all not the listener (Binder) callback via `recordOverflow`
  — ever performs health-document I/O synchronously. Incidents
  are offered to a bounded queue (100); a dedicated
  health-writer thread performs the durable writes. An offer
  that cannot be queued is counted
  (`healthIncidentsDropped`), logged, and journaled as
  known-dropped (see the offer journal below). The offer
  journal's own sync is bounded too — since audit 7237720579
  it runs on a dedicated journal thread and the offering
  caller waits at most `JOURNAL_WRITE_BOUND_MS` (250 ms) per
  sync, at most twice per offer; since audit 7239229553 all
  offers joining one sync episode additionally share a single
  `JOURNAL_CALLBACK_BUDGET_MS` (500 ms) window, so a
  multi-record callback's total waiting is bounded per
  callback, not per record; and since audit 7242084700 that
  window is scoped to a contiguous burst of offers on one
  calling thread and measured on the monotonic clock, with
  the synchronous lag logging moved off the caller (see the
  A06 sections below).
- **Durable acceptance boundary.** An incident is ACCEPTED
  (durable) only when its `writeCaptureHealth` call has
  RETURNED — production writes with `SharedPreferences`
  `commit()`, and a failed commit throws (counted in
  `healthStoreFailures`, surfaced in the degraded reasons),
  never a silent no-op. The previous `apply()` was not an
  acknowledgement: a SIGKILL could beat its disk flush.
  `close()` flushes the incident queue (bounded) before
  returning, so incidents a close itself records are durable
  by the time it returns.
- **Pre-durable loss is exposed, not silent (audit
  7235948077, A06).** An incident offered to the queue but not
  yet written when the process dies is still lost AS AN
  INCIDENT — that much is not claimed otherwise. What changed
  is that the loss no longer vanishes without a trace. Every
  incident RECORD offer advances the **offer journal** — two
  durable counters (`offered`, `dropped`) in their own prefs
  file — and every durable batch application advances the
  document's `applied_count` by the number of RECORD
  operations it carried. At the next start, before applying
  anything, the health writer reconciles: `offered − dropped
  − applied` is the exact count of incident records lost
  before the durable boundary, recorded as one aggregate
  `UNKNOWN_LOSS` incident (see the category table). Since
  audit 7239229553 the reconciliation is PER-INSTANCE: a gap
  is claimed only for an owner whose termination is
  established, and a still-live owner's pending offers are
  deferred rather than falsely reported (see that section
  below).
  Queue-saturation drops are journaled as known-dropped at
  the moment they happen, so they are never double-reported
  as unknown. What the gap counts is stated precisely in the
  A06 section below: incident RECORDS, never payments.
  The residual bound is the journal itself: if the journal
  value is lost or corrupt, the gap is undetectable — the
  journal is a single tiny `commit()`-written value precisely
  to make that window as small as the platform allows, and a
  failed journal write is counted as a store failure rather
  than swallowed.
- **No silent reset.** A store read that fails aborts the
  mutation (an unreadable document is never blindly
  overwritten). A stored health document that does not parse
  is quarantined: its raw text is carried into the fresh
  document in a `quarantine` block as evidence and a
  `HEALTH_DOC_CORRUPT` incident is recorded. The lifecycle
  record is treated more strictly still: a corrupt lifecycle
  record is never overwritten or quarantined into a fresh one
  — it stays byte-identical as evidence while successors wait
  (see the fence section above).
- **Unresolved losses are exposed independently.**
  `degradedState().unresolvedLosses` lists the identity-keyed
  loss/unknown incidents (OPEN `OVERFLOW_RECORD_LOST` and
  `UNRESOLVED_AT_CLOSE`, UNRECOVERABLE
  `PRE_STAGE_INTERRUPTED`) separately from component health: a
  database that starts accepting inserts again closes
  `DB_PERMANENT_FAILURE`, but every lost record stays listed
  until its own reconciliation or an operator disposition.

## When the pipeline is DEGRADED (volatile signals)

Any one of these is enough:

| Signal | Meaning |
|---|---|
| `droppedOverflow > 0` | Snapshots were dropped by queue saturation before durable staging. Each has a metadata-only `OVERFLOW_DROPPED` row — unless its record was itself lost (next row). |
| `overflowRecordDropped > 0` | The durable overflow record ultimately failed (writer queue full, writer already terminated, or the database kept failing across all retries). Evidence for those snapshots is counters + log lines only. |
| `unresolvedAtClose > 0` | A capture task was still active when a shutdown exhausted its bounded wait. Its staging transaction either committed or rolled back atomically; nobody verified which at shutdown time. |
| `preStageInterruptedAtClose > 0` | A capture task was interrupted before staging during shutdown: pre-stage cancelled / unknown outcome — its own category, NOT resolved. |
| `overflowWriterFailures > 0` | The overflow writer loop caught a terminal failure for a record and settled it as lost (the loop itself survived). |
| `overflowPending > 0` | Overflow records are still waiting to be persisted. Transient during a burst; a state that never returns to zero means the writer/database is stuck. |
| any `OPEN` persistent incident, or an active successor fence | See the persistent layer above — these survive restarts. |

Logging can never fail the pipeline: every log call on the
writer/worker paths goes through a best-effort wrapper, separated
from the durable-write attempts it describes (a throwing log
sink — the production Store persists its whole log on the
calling thread and can throw — must not kill the writer loop or
strand the outstanding accounting; the loop additionally has an
outer terminal cleanup that settles the record and records a
`WRITER_TERMINAL_FAILURE` incident).

## Privacy: pre-consent paths are metadata-only

No notification text is retained before consent attaches:

- `OVERFLOW_DROPPED` rows: package + post time only, no title.
- `NO_KEYWORD` rows (no route matched — the gate never ran) and
  `NO_AMOUNT` rows (gate ran, no amount): **no title text at
  all** since the 28 Nov re-review — not even a redacted snippet.
  A redacted title is still the owner's notification text
  retained without a consented capture. The persistent log lines
  for these paths are metadata-only too.

## What the owner sees

- **History** shows one `OVERFLOW_DROPPED` row per dropped
  snapshot: package + post time + outcome, no title text, no
  amount, no event link.
- **The local log** carries the loud overflow line (emitted by
  the overflow-writer thread), the unresolved-at-close and
  pre-stage-interrupted lines with package + post time, the
  writer's give-up lines, and — at every startup — the
  persistent degraded state and incident list when present.
- **Diagnostics** can read the full state via
  `CaptureCoordinator.degradedState()` / `counters()`.

## Recovery, in order

1. **Rescan while the notifications are still posted.** The
   listener re-reads the shade on reconnect (and on manual
   rescan) and re-captures; dedupe by `dedupe_key` makes the
   re-capture land exactly once. This is the ONLY recovery for a
   snapshot dropped before staging — and only while its
   notification is still posted and < 24 h old.
2. **Restart the listener / app.** The startup staging sweep
   re-promotes every committed staging row exactly once
   (idempotent by `dedupe_key` / `legacy_qkey`), which resolves
   the accepted-then-killed case. An unresolved-at-close
   incident closes only when the sweep terminally resolves the
   row carrying that snapshot's identity — if its transaction
   rolled back there is no row, the sweep proves nothing, and
   the incident stays OPEN until rescan (path 1) or an
   operator disposition (`CaptureCoordinator.dismissIncident`,
   which marks it UNRECOVERABLE — acknowledged, not recovered).
3. **If overflow records keep failing, fix the database first.**
   A persistently failing DB is the one component whose failure
   degrades the evidence itself to counters; check storage
   health before trusting any count.

## Process-death evidence (28 Nov)

Actual process death for this pipeline is proven by the
two-phase oracle in `scripts/capture_death_tests.sh`
(`CaptureDeathPhaseA` / `CaptureDeathPhaseB`, modelled on the
Stage C oracle): PhaseA stages a capture durably from a real
shade notification, blocks its delivery, writes the marker, and
kills its own process; the runner fails closed unless the
process is independently observed gone and PhaseB runs in a
fresh process (PID + start time). PhaseB asserts exactly-once
sweep recovery, an actual shade rescan dedupe, and both
dismissed cases. Scenario **c07** (PR #5 audit 28 Nov) applies
the same contract to the health document: PhaseA drives an
overflow drop, crosses the durable acceptance boundary
(`flushHealthIncidents` — the incident's `commit()` write has
returned), verifies the incident from durable storage, and
kills itself; PhaseB requires the incident to still be in the
document in the fresh process. Scenario **c08** (audit
7235948077, A06) covers the pre-durable side: PhaseA drives
the same overflow drop with the health store's durable write
gated (the writer parks inside the write — the incident is
offered and journaled but never durable, no flush) and kills
itself; PhaseB requires the incident itself to be ABSENT from
the document (it is genuinely lost) and an `UNKNOWN_LOSS`
incident with count ≥ 1 to be present — the loss exposed, not
the incident survived. A negative control (marker without
kill) and a fake-adb preflight control run with it in CI.

Honest bounds: the kill is a **self-kill**
(`Process.killProcess`, SIGKILL to self) at the crash window —
not a host-side `force-stop` / `kill -9` — and it executes only
where an emulator exists (the CI `process-death-oracle` job).
The older `ProcessDeathHarnessTest` remains as an in-process
restart-boundary regression; it is not, and is no longer
presented as, kill evidence.

## Audit 7237720579 (28 Nov): tri-state liveness, keyed identities, journal bounds

Three residual findings from the independent audit of head
`45c4221`, and what changed:

- **A03 residual — death proof is tri-state, the lifecycle
  record is schema-validated, and a failed publish cannot
  vanish.** Process liveness is now `ALIVE / DEAD / UNKNOWN`.
  Only DEAD clears a successor fence, and DEAD requires
  positive evidence: `/proc/<pid>/stat` absent together with
  its `/proc/<pid>` directory, or a start-time mismatch (PID
  reuse). Every other read outcome — permission denial,
  transient I/O, a visibility restriction, an unparseable
  stat, an invalid identity, even an unreadable `/proc/self`
  — is UNKNOWN and retains the fence. The lifecycle record is
  validated against a SCHEMA (required fields, JSON types,
  and the consistency rule that known ownership carries a
  usable PID + start time), not merely parsed; a
  schema-invalid record takes the corrupt path (preserved
  byte-for-byte, successor waits). And a fence publish whose
  lifecycle write fails is retried, then falls back to the
  legacy in-document fence — the location successors already
  adopt from — with both channels' failure recorded as a
  `FENCE_PUBLISH_FAILED` incident plus a degraded reason, so
  a live predecessor is never silently unfenced. An
  in-document fence whose owner matches an INACTIVE lifecycle
  record is a retired leftover of adoption and is ignored;
  one from any other owner binds, and clears by the same
  proofs (thread-exit halves, or proven death via
  `FENCE_ORPHAN_CLEARED`).
- **A05/A06 — observation identities are KEYED.** The
  persisted observation identity is `obs:` + HMAC-SHA-256
  over package + post time + the SHA-256 of the combined
  text, keyed by a random 32-byte key held in the
  **SecretVault** (Keystore-encrypted; entry
  `capture-observation-key`) — never stored in the health
  document, the lifecycle record, the journal, or Room, i.e.
  never alongside the identities it derives. Discrimination
  is unchanged (distinct notifications sharing a package and
  a millisecond still differ; a rescan of the same
  notification is still idempotent), but the persisted value
  can no longer be verified against a guessed text: for a
  low-entropy pre-consent / pure-auth text (e.g. an OTP-only
  notification), an attacker who knows the package and post
  time cannot confirm a guess offline, because the unkeyed
  derivation of even the exact text does not match the stored
  keyed identity. No unkeyed hash of raw text is persisted on
  any loss path. If the vault cannot persist the key, a
  process-lifetime random key is used instead — identities
  stay keyed; they just do not survive that restart. The
  unkeyed derivation remains only inside bare coordinators
  (no health store wired), whose identities are never
  persisted at all.
- **A06 — journal latency is bounded, the gap's meaning is
  exact, and totals are exact across overlapping instances.**
  (a) *Latency:* journal writes run on a dedicated journal
  thread; an offering caller waits at most
  `JOURNAL_WRITE_BOUND_MS` = **250 ms** per sync and at most
  two syncs per offer (offered + dropped accounting), even
  when the store takes seconds or fails. A sync that exceeds
  the bound lands LATE (the journal thread keeps writing
  until the counters are durable); the lag is counted
  (`healthJournalTimeouts`) and surfaced in the degraded
  state. The declared residual window: an offer whose sync
  is still lagging when the process dies is not yet
  journaled, so that incident can escape the next start's
  gap. The window exists only while storage is slower than
  the bound (or failing) and the lag is itself visible
  in-process; on a healthy store the sync completes inside
  the wait and the window is zero. (b) *Meaning:* only
  incident RECORD operations are journaled as offered and
  counted as applied; recover operations are maintenance and
  move neither counter. `UNKNOWN_LOSS` therefore counts lost
  health-incident **records** — the persistent evidence —
  and says nothing about payments or captures: a lost
  incident record is not a lost payment. Clarification
  (review 6101454156): that sentence is a statement about
  what the journal COUNTS — the journal's contents are
  incident records, never payments or captures. It is NOT
  a proof about the offering callback's latency: the
  bounded wait (≤250 ms per sync, ≤500 ms per burst) is
  synchronous time on the listener thread, and whether it
  can contribute to upstream loss is an empirical
  question — measured, not asserted, in the 6101454156
  section below. (c) *Concurrency:*
  each journal write is a read-modify-write under a
  dedicated journal lock — deliberately NOT the
  health-document lock, so a health writer stuck inside a
  document commit cannot stall the journal (saturation drops
  are journaled at the moment they happen) — that adds only
  the writing instance's unsynced DELTA to the durable
  totals, so a predecessor and a successor whose health
  writers overlap sum exactly — each delta applied once,
  whatever the interleaving (the previous design wrote
  absolute per-instance snapshots, which could overwrite
  each other). This exactness is proven for overlapping
  instances over one store by
  `overlappingInstances_journalTotalsExact_noUnknownLoss`;
  no cross-instance claim beyond that construction is made.

## Audit 7239229553 (28 Nov): authoritative ownership, corroborated death proof, per-callback budget, per-instance reconciliation

The follow-up audit of head `5073dbd` kept A03 and A06 open
with harder acceptance criteria. What changed:

- **A03 — exclusion is now authoritative and independent of
  persistence.** The previous round's corner was real: when
  BOTH fence write channels failed (lifecycle record AND
  health document) while predecessor threads were still
  alive, the fence existed nowhere durable, and
  logging/degraded state — the only trace — is not exclusion.
  Now, at the moment a bounded close gives up with pipeline
  threads alive, the predecessor FIRST claims ownership in
  `CaptureOwnershipRegistry`: process memory, claimed before
  any durable write is attempted, released only when both
  pipeline threads have actually exited (their exit handlers
  release it, also in memory, so a store failure cannot
  strand the claim either). A successor consults the registry
  BEFORE the durable records: while a foreign claim stands it
  waits — it does not stage and does not write — whatever the
  records say, including a cleanly inactive or missing fence.
  The durable fence (lifecycle record, document fallback,
  schema validation, `FENCE_PUBLISH_FAILED` visibility) is
  unchanged and remains the cross-process evidence; the
  registry is the in-process authority. **Construction
  boundary, stated plainly:** the registry is authoritative
  within one process — which is exactly the shape of the
  failure it closes, because a predecessor whose threads
  still live is a predecessor in a living process, and its
  successor in that process sees the claim. A successor in a
  NEW process starts only after the old process died (the
  Android process model for this app), when the predecessor's
  threads are dead by construction; that transition still
  rests on the durable fence plus the tri-state death proof.
  Proven by
  `dualWriteFailure_livePredecessorClaim_successorCannotWorkUntilThreadsExit`:
  both channels failing, a live stuck writer, a successor
  that attempts a capture and cannot stage, then proceeds
  once the predecessor's threads exit.
- **A03 — /proc death proof is corroborated, not a single
  negative probe.** The audit rejected `File.exists()` false
  as positive proof of absence under restricted visibility.
  The liveness read now classifies failures by kind through
  `java.nio.file`: `NoSuchFileException` (the open's own
  ENOENT) is the only absence signal; every other failure
  (EACCES, I/O, a directory in place of the stat) is UNKNOWN.
  And a single ENOENT is still not enough: DEAD by absence
  requires corroboration — a listing of the proc root that
  SUCCEEDS and does not contain the pid, plus a second,
  independent stat read that also returns ENOENT. A pid whose
  directory is present but whose stat is missing is UNKNOWN
  (the subject is there; its stat is not — visibility, not
  death). Scope of the proof, stated plainly: the fence only
  ever asks about this app's OWN predecessor process (same
  UID); kernel hidepid filtering applies across UIDs, not
  within one UID, so for a same-UID subject a corroborated
  ENOENT is positive absence, and denials that do apply to a
  same-UID subject surface as non-ENOENT failures → UNKNOWN.
  Proven against a real fake directory tree (not an injected
  enum) by `processLiveness_fakeProcRoot_absenceMustBeCorroborated`
  and `processLiveness_fakeProcRoot_permissionDeniedIsUnknown`.
- **A06 — callback latency is bounded per callback, not per
  record.** The 250 ms per-sync bound still let one listener
  callback wait again for every record it offered (a burst of
  saturation drops = many records). All offers joining the
  same in-flight journal sync now share ONE budget window,
  `JOURNAL_CALLBACK_BUDGET_MS` = **500 ms**: once the window
  is spent, further offers return without waiting (the sync
  lands late; each skipped wait is counted as journal lag).
  Total caller waiting attributable to one sync episode is
  therefore ≤ 500 ms however many records the callback
  offers during it. Proven by
  `journalBudget_burstOfDrops_totalWaitBoundedPerEpisode`
  (ten dropping captures against a 3 s journal write complete
  in one window, lag counted, journal exact after healing).
- **A06 — the residual durability/nonblocking tradeoff,
  stated for owner review.** An offer is undetectable at the
  next start only if the process dies after the offer but
  before EITHER durable channel lands — the journal sync, or
  the health writer's application of the queued operation
  (which stamps the document's applied counts in the same
  write as the incident itself). Both channels start at offer
  time and each is a single minimal `commit()`; on a healthy
  store the window is zero. Under failing storage the lagging
  state is surfaced in-process, but a kill inside that state
  can still lose the KNOWLEDGE of an offer. That is the
  tradeoff this design accepts — bounded, nonblocking ingress
  with a next-start-detectable gap, over an unbounded
  synchronous commit on the listener thread — and it is
  recorded here for the owner's explicit review. No zero-loss
  claim is made for that corner.
- **A06 — reconciliation is per-instance; a live predecessor
  is never counted as a loss.** The journal now attributes
  every offer/drop to the instance (and process) that made it
  (`instances` in the journal value), and the document
  attributes applications the same way (`applied_by`). A
  successor's startup reconciliation may claim an owner's gap
  as `UNKNOWN_LOSS` only once that owner's termination is
  ESTABLISHED: a same-process owner must have left
  `CaptureLiveInstances` (registered at construction,
  unregistered when its health writer terminates — the point
  after which it can never apply another record); a
  cross-process owner must be provably DEAD by the tri-state
  proof. While termination is not established the gap is
  DEFERRED untouched — the owner may still apply its pending
  records itself — and a later start claims it exactly once
  (`reconciled_by` is the durable claim marker; no false
  `UNKNOWN_LOSS`, no double counting). Journals written
  before attribution existed reconcile by the legacy global
  rule, the only reading their data supports. Proven by
  `reconcile_livePredecessorPending_noFalseUnknownLoss_claimedOnceAfterStop`:
  a live predecessor parked mid-write with records pending
  produces no `UNKNOWN_LOSS` at a successor's start nor after
  it applies them; a stopped predecessor's unapplied gap is
  then claimed exactly once with the exact count.
- **A05 — verification items noted (no design change).** The
  auditor accepted the keyed (HMAC) observation identity
  structurally and recorded key-loss/rotation and legacy
  identity migration as verification items. Stated here so
  the behaviour is explicit: if the SecretVault key is lost
  or rotated, identities persisted under the old key can no
  longer be re-derived, so identity-keyed incidents from
  before the rotation cannot be reconciled by a later rescan
  (they stay OPEN until an operator disposition); identities
  persisted by pre-keying builds (the unkeyed form) likewise
  never match a keyed re-derivation. The mechanism is
  unchanged this round by design.
  Proven by `keyRotation_redropUnderNewKeyDoesNotRecover_sameKeyControlDoes`
  (a landing under the rotated key recovers the component
  incident but leaves the pre-rotation identity incident OPEN;
  the same landing under the original key reconciles it) and
  `legacyUnkeyedIncident_keyedRedropDoesNotRecover_unkeyedControlDoes`
  (same shape for the pre-keying unkeyed form).

## Audit 7242084700 (28 Nov): atomic ownership handshake, monotonic burst budget, migration + late-update verification

The follow-up audit of head `81f990d` accepted the
corroborated /proc death proof and the direction of
per-instance reconciliation, and kept A03 and A06 open on
narrower points. What changed:

- **A03 — the ownership handshake is atomic; the permanent
  foreign claim race is closed.** The registry claim was
  inserted AFTER a separate `isAlive` sample, while the exit
  handlers released the claim independently — both handlers
  could finish between the sample and the insertion, leaving
  a claim no one would ever release and a successor stalled
  until a process restart. Now the liveness sample and the
  claim insertion are ONE critical section in
  `CaptureOwnershipRegistry.claimIfAlive`, serialised against
  `noteThreadExit`: an exit handler records its half's exit
  in the registry FIRST (before any store cleanup), under the
  same lock; a half already recorded as exited never counts
  as alive in the sample, and an exit that lands during the
  publish queues on the lock and completes the release
  immediately after the insertion. No interleaving produces a
  claim whose owners have both already exited, and none loses
  a release. Construction/close serialisation is tightened
  with it: the claim is first taken at the START of the
  one-shot `close()` sequence (and re-asserted by the publish
  for threads that outlive the bounded joins), so a successor
  constructed at any point during a predecessor's close is
  already excluded, and a concurrent second `close()` is a
  no-op by the existing CAS. Proven by
  `ownershipHandshake_exitBetweenSampleAndClaim_noOrphanClaim_successorProceeds`
  (a barrier hook parks the publish inside the handshake,
  after the sample and before the insertion, while the stuck
  writer exits into it; no orphan claim stands and the
  successor proceeds without a restart),
  `ownershipRegistry_handshakeVariants_noOrphanClaim` (exit
  before the sample inserts no claim; exit after the claim
  releases it on the second half), and
  `constructionDuringClose_successorWaits_concurrentCloseIsOneShot`.
  The construction boundary of the 7239229553 section is
  unchanged: the registry is authoritative within one
  process; cross-process exclusion still rests on the durable
  fence plus the tri-state death proof.
- **A06 — the latency budget is monotonic and scoped to a
  burst, and the logging is inside the accounting.** The
  7239229553 window had three defects: it was measured on the
  WALL clock (a rollback could stretch it), it was scoped per
  SYNC EPISODE (a callback spanning several episodes — each
  sync settling before the next offer — waited the budget
  once per episode), and the synchronous lag log lines sat
  OUTSIDE the wait (a slow logger extended the caller beyond
  the budget). Now: all budget arithmetic uses the monotonic
  clock (`System.nanoTime`); the window belongs to ONE
  CONTIGUOUS BURST OF OFFERS ON ONE CALLING THREAD — stated
  honestly as the accounting unit, because the coordinator
  cannot see listener-callback boundaries, and one callback's
  offers are exactly a contiguous same-thread burst (a burst
  ends after `JOURNAL_BURST_QUIET_MS` = 500 ms of quiet on
  that thread; episodes settling inside the burst do not
  reopen it); and every log line on the offer path (journal
  lag lines and the health-drop line) hands off to a dedicated
  daemon log thread, so no synchronous logging remains
  uncounted on that path. Total synchronous journal waiting
  per burst is ≤ `JOURNAL_CALLBACK_BUDGET_MS` (500 ms), plus
  at most one queue offer for the async log hand-off. Proven
  by `journalBudget_multiEpisodeBurstAndSlowLogger_totalWaitBounded`
  (twelve dropping captures against a 150 ms journal store —
  every sync settling between offers — with a logger that
  sleeps 300 ms per line: the burst completes inside one
  budget window, lag counted, journal exact after healing)
  and `journalBudget_monotonicDeadline_fakeClockJump_endsBurstWaits`
  (the monotonic source is driven deterministically: jumped
  past the deadline mid-burst, later offers return without
  waiting and are counted as lag).
- **A06 — legacy-to-attributed migration and late journal
  updates are verified, and the migration hole is fixed.**
  Verification found a real hole: a journal carrying BOTH
  pre-attribution totals AND per-instance entries (the first
  attributed instance synced its entry, then died before any
  start reconciled the legacy totals) took the per-instance
  path, which never saw the unattributed remainder — those
  offers would have vanished from accounting. The remainder
  now reconciles in the same mutation, decomposed exactly
  (global totals minus attributed sums; the document's
  `applied_count` minus every owner's `applied_by` — the two
  are stamped in the same write), and claim-once is the same
  mechanism as the legacy path (claiming advances
  `applied_count`). Late journal updates need no new
  mechanism and are now pinned by test: a claim records
  `reconciled_by` at the owner's then-current unaccounted
  total, so when a lagging sync grows the owner's journal
  entry after a reconciliation, the next start claims exactly
  the growth — never the whole gap twice, and the late delta
  is never lost. Proven by
  `reconcile_mixedJournal_legacyRemainderAndAttributed_claimedExactlyOnce`
  (seeded mixed journal: attributed gap 3 + legacy remainder
  gap 3 claimed as exactly 6, `applied_count` landing on
  `offered − dropped`, unrepeated at the next start) and
  `reconcile_lateJournalUpdate_claimedExactlyOnceOnNextStart`
  (claim 2, journal grows by 2, next start claims exactly 2
  more, a third start claims nothing).
- **A06 — the residual tradeoff is NOT approved and its
  construction is unchanged.** The auditor stated explicitly:
  the residual pre-durable loss tradeoff requires owner
  review and received no approval from the auditor. The owner
  has not approved it either — this round changed only code
  correctness (handshake, budget measurement, migration
  accounting). The tradeoff's construction is exactly as
  stated in the 7239229553 section: bounded, nonblocking
  ingress with a next-start-detectable gap, over an unbounded
  synchronous commit on the listener thread; a kill before the
  first durable write on even healthy storage can still lose
  the knowledge of an offer. It remains PENDING explicit owner
  review.

## Audit 7243232078 (29 Nov): bounded async logging, exit-record retirement, close admission + construction contract

The follow-up audit of head `ecea9df` accepted the atomic
handshake and the migration/late-update verification, and
opened a regression in the previous round's own fix plus a
retention point. What changed:

- **A06 regression — the async offer-path logger is now
  bounded, coalesced, and process-wide.** Moving the lag/drop
  log lines off the offering thread (7242084700) had been done
  with a per-instance `newSingleThreadExecutor`: an UNBOUNDED
  queue, one task per line, and no shutdown in production.
  Under sustained overflow with a slow or stuck logger, tasks
  accumulated without bound and pinned coordinator state
  across instance replacement — the bounded-overload behaviour
  the rest of the design defends, broken by its own logging.
  The executor is gone. Offer-path lines now hand off to
  `CaptureAsyncLog`: ONE daemon thread per PROCESS behind a
  bounded, coalescing backlog — at most 32 distinct lines and
  256 total lines pending; repeat offers of the same line
  coalesce into a count on the pending entry (drained with a
  "×N" suffix) instead of one task per occurrence; the worker
  swaps the whole backlog out before writing, so a stuck sink
  holds at most one swapped batch. `offer` never blocks and
  never throws; when the backlog is full it returns false and
  the CALLER counts the line in the new
  `CaptureCounters.droppedLogLines` — an explicit metric of
  lost NARRATIVE only, deliberately INDEPENDENT of incident
  accounting: it creates no incident, no journal entry, and no
  UNKNOWN_LOSS, because every event those lines narrate was
  already counted synchronously before the hand-off. The
  metric also surfaces as a degraded-state reason. Lifecycle
  cleanup is bounded by construction: there is no per-instance
  logging state to shut down — replacing a coordinator creates
  no thread and orphans no queue; the single process thread
  and its capped backlog die with the process. Proven by
  `asyncLog_boundedCoalesced_backlogFullDropsAreCallersCount`
  (object level: 2,000 offers of one line against a stuck
  sink — 256 accepted into ONE coalesced entry, the rest
  rejected immediately, drained as a single "×256" line; then
  100 distinct lines capped at 32 pending),
  `asyncLog_stuckLogger_coordinatorDropsCounted_offerPathStaysBounded`
  (coordinator level: a fully stuck production logger plus a
  3 s journal store over 600 dropping captures — the capture
  path never waits on the logger, `droppedLogLines` counts
  the excess, the backlog never exceeds its bound), and
  `asyncLog_repeatedCoordinatorReplacement_noThreadGrowth`
  (five coordinators constructed, exercised, and closed over
  gapped journals: exactly one lag-log thread throughout).
- **A03 P2 — `exitedHalves` retention is bounded, and the
  retirement is safe.** The registry's per-instance exit
  records were retained for the process's lifetime. An entry
  now retires once BOTH facts are established, in either
  order: the instance's `close()` sequence has fully returned
  (`markCloseReturned`, called as close()'s last step — after
  which no claim call site can run for the instance again,
  because the only call sites live inside close()) AND both
  pipeline halves have exited. Retiring any earlier would be
  unsafe: a claim sampled while a half's exit handler had run
  but its thread was still finishing cleanup could insert a
  claim no exit will ever release — the orphan claim this
  registry exists to prevent. Retention is therefore bounded
  by the instances whose close has not returned or whose
  threads have not exited (live or closing instances), never
  by history; a permanently stuck thread keeps its one small
  entry for exactly as long as it keeps its claim. Proven by
  `exitedHalves_retirement_retainedWhileCloseOrThreadsOutstanding_thenRetired`
  (close returns with the writer stuck: record retained,
  retirement pending; the writer's later exit retires both —
  and a clean close retires its record by the time it
  returns).
- **A03 P2 — close admission is verified, and the supported
  construction contract is stated.** The audit asked about
  the gap between close()'s one-shot CAS and its claim, and
  about a successor admitted before the claim. The CAS is
  instance-local and invisible to successors; the observable
  admission surface is the registry. close() now performs
  `CaptureOwnershipRegistry.beginClose` as its first registry
  action: the closing mark and the ownership claim are taken
  in ONE critical section, and a successor's verdict reads the
  same lock — so a verdict either runs before the close began
  in the registry, or observes mark and claim together; no
  interleaving shows a begun close without its exclusion.
  Proven by
  `closeAdmission_beginCloseBarrier_successorSeesMarkAndClaimTogether`
  (the close is parked inside `beginClose`, mark set and
  claim not yet sampled, writer stuck: a successor
  constructed meanwhile cannot complete a verdict and cannot
  stage; a concurrent second close() still returns at the
  CAS; once the close resumes and the writer exits, the
  successor proceeds).
  The supported construction contract, stated plainly:
  1. Production constructs exactly ONE coordinator per
     process (`PaylistApplication`'s lazy singleton). A
     successor in production is a new process after the old
     process died; cross-process exclusion rests on the
     durable fence plus the tri-state death proof, unchanged.
  2. In-process replacement is supported ONLY in this order:
     the predecessor's `close()` is initiated first (its
     first registry action atomically marks it closing and
     takes the claim), and the successor is constructed
     second. Both of the successor's pipeline threads poll
     the fence verdict before processing their first task.
  3. `close()` may only be called after the constructor has
     returned (the pipeline threads start during
     construction); concurrent `close()` calls are safe —
     exactly one runs the sequence, the others return at the
     CAS, and the claim handshake is idempotent.
  4. A successor constructed BEFORE the predecessor's close
     is initiated is a CONCURRENT instance, not a successor:
     it is not retroactively excluded, and work its threads
     already admitted may complete. (Concurrent instances are
     a supported configuration for health/journal accounting —
     cross-instance sums are exact — but a replacement flow
     must not rely on retroactive exclusion.) The claim, once
     landed, does bind the earlier instance's verdict and
     diagnostics from that moment on, and clears when the
     predecessor's threads exit — proven by
     `successorConstructedBeforeClose_claimBindsItsVerdictOnceLanded`.
  Outside this contract, no exclusion is claimed.
- **A06 — the residual tradeoff remains PENDING.** Not
  approved by the auditor, not approved by the owner, and its
  construction is unchanged by this round. Burst waiting
  remains a bounded-burst guarantee, not a hard callback-wide
  latency bound — stated as before.

## Audit 7247869993 (29 Nov): async-log P2 residuals — sink attribution, delivery failures, guarded worker start

The follow-up audit of head `5c0a97a` closed the P1 logging
regression structurally ("bounded shared backlog"), did not
mention the A03 P2 items at all (neither accepted nor
rejected — they stand as built), and left one P2 on the
async logger itself, in three parts. What changed:

- **Coalescing no longer loses sink attribution.** The
  backlog key was the line TEXT alone: an identical line
  offered by a second owner merged into the first owner's
  pending entry and was delivered to the FIRST owner's sink.
  The key is now (owner identity, text) — reference identity,
  not `equals` — and each entry keeps its first offer's sink:
  identical text from different owners stays in separate
  entries and is delivered to its own sink, while repeats
  from the same owner still coalesce. Production passes the
  coordinator's own log sink as the owner. Proven by
  `asyncLog_sinkAttribution_sameTextDifferentOwners_eachSinkGetsOwnCoalescedLine`
  (worker parked: three offers of one text from each of two
  owners = two pending entries, six total; on release each
  sink receives exactly its own "×3" line).
- **Delivery failures are a separate, explicit metric.**
  The worker used to swallow a sink's throw silently, so
  `droppedLogLines` never showed lines that were admitted
  but failed at write time. The two loss modes are now
  defined and counted separately, and neither is silent:
  ADMISSION drops (`offer` returned false — backlog full or
  worker start failed) remain the caller's
  `CaptureCounters.droppedLogLines`; DELIVERY failures (the
  sink threw when the worker wrote the line) are reported
  through the entry's delivery-failure callback with the
  number of narrative lines lost, coalesced repeats
  included, into the new
  `CaptureCounters.logDeliveryFailures`. The production
  hand-off no longer wraps the sink in `runCatching` — a
  throw must reach the worker to be counted. The throw still
  never kills the worker: the rest of the batch runs. Both
  metrics are narrative-loss only, independent of incident
  accounting (no incident, no journal entry, no
  UNKNOWN_LOSS), and both surface as degraded-state reasons.
  Proven by
  `asyncLog_deliveryFailure_throwingSink_countedExactly_workerSurvives`
  (a coalesced ×3 entry whose sink throws = exactly one
  report of 3 lost lines; the next entry is still delivered;
  the worker stays alive) and
  `asyncLog_deliveryFailure_coordinatorCounter_independentOfIncidents`
  (a production logger whose `logLocal` always throws, over
  a 3 s journal store: `logDeliveryFailures` grows while the
  journal-lag accounting itself stays intact).
- **Worker start can no longer throw out of `offer()`.**
  Creation/start happened inside the offer lock unguarded,
  contradicting the never-throws claim. Start is now guarded:
  a failure is caught, the worker reference is left null
  (never half-started), the offer is rolled back out of the
  backlog and reported as an admission drop, and the next
  offer retries — attempts are serialised by the same lock,
  so at most one start is ever in flight. The never-throws
  claim is thereby true of every path `offer` controls
  (lock, map mutation, guarded start) and is stated as
  exactly that, no wider. Proven by
  `asyncLog_threadStartFailure_offerReturnsFalse_recoversWhenFactoryRestored`
  (injected start failure: two offers return false, nothing
  stays pending, exactly two start attempts; factory
  restored: the next offer starts the worker and the line
  is delivered).
- **Unchanged by this round:** everything the earlier
  audits accepted (atomic claim/exit handshake, `beginClose`,
  bounded `exitedHalves` retirement, the construction
  contract, /proc death proof, A05 keyed identity,
  per-instance reconciliation, mixed-journal migration and
  late updates), the A06 residual tradeoff (still PENDING
  owner review, not approved by anyone, construction
  unchanged), and the narrative log's non-durability — the
  audit explicitly does not require narrative logs to be
  durable.

## Audit 7250232206 (29 Nov): async-log test reliability — true idle, stop handshake, sink contract

The follow-up audit of head `4293a83` VERIFIED all three
7247869993 residuals (attribution, admission/delivery
separation, guarded worker start — for distinct sink owners
and tested paths) and independently verified the CI artifact
contents. Its one new P2 was about TEST reliability, not
production semantics: `pendingTotal == 0` proves only that a
batch was dequeued, not that delivery completed; and the
test reset interrupted the worker and dropped its reference
without joining, so a sink that swallows interrupts left the
old worker alive and undetected. What changed — test seams
and minimal in-flight bookkeeping only; the bounded/
coalesced semantics, the metric definitions, and every
production path are unchanged:

- **In-flight batches are tracked; idle means idle.** The
  worker increments an in-flight counter when it swaps a
  batch out of the backlog and decrements it when the
  batch's last entry has been delivered or has failed.
  `awaitIdleForTest(timeoutMs)` waits for backlog empty AND
  no batch in flight — delivery actually complete — and
  returns false on timeout instead of letting the caller
  proceed on a dequeue-only signal (the timeout is reported,
  never swallowed). The async-log tests' start/end hygiene
  waits now use it. Proven by
  `asyncLog_awaitIdle_waitsForInFlightDelivery_notJustDequeue`
  (worker parked mid-write: pending == 0, one batch in
  flight, the idle wait refuses to return; after the sink
  is released it returns and the write has completed).
- **Stop is a handshake, not an interrupt-and-forget.**
  `stopWorkerForTest(timeoutMs)` sets a stop request under
  the lock, signals the worker, then JOINS it outside the
  lock. It returns true only once the thread is confirmed
  dead; only then are the worker reference cleared and the
  pending backlog discarded (reset semantics — no stale
  writer, and no stranded line a later worker could deliver
  into a later test's sink). On timeout it returns false and
  leaves the worker reference AND the stop request in place:
  the caller fails explicitly, and the worker still exits at
  its next loop boundary once its sink returns, after which
  a repeated call can confirm the stop. A stale stop request
  dies with its worker — starting a fresh worker clears it.
  `resetWorkerForTest` is gone. Proven by
  `asyncLog_stopHandshake_sinkSwallowsInterrupt_noFalseCleanReset`
  (interrupt swallowed by a stuck sink: the stop reports
  false and the worker stays tracked-alive; after release a
  second stop confirms termination and no lag-log thread
  remains) and
  `asyncLog_stopHandshake_confirmedStop_noStaleWritesIntoNextSink`
  (after a confirmed stop the old sink receives nothing
  further and exactly one fresh worker serves the next
  sink). The thread-start-failure test now stops through
  the handshake instead of polling thread enumeration.
- **The sink contract is documented and locked.**
  Production constructs exactly one coordinator per process
  (PaylistApplication's lazy singleton) with a fresh
  `CaptureLogSink` instance of its own, and the coordinator
  offers with that instance as the attribution owner. The
  supported contract is one sink instance per coordinator;
  sharing one sink object between two coordinators is NOT a
  supported configuration (by reference-identity ownership
  they would be a single owner, and delivery failures would
  report through the first entry's callback). No production
  path shares a sink. Locked by
  `asyncLog_twoCoordinatorsOwnSinks_deliveryFailuresAttributedPerCoordinator`
  (two coordinators, each with its own throwing logger,
  emitting identical lag-line texts over slow journals: BOTH
  coordinators' `logDeliveryFailures` counters move — under
  text-only coalescing the second would have stayed zero).
- **Unchanged by this round:** the verified async-log
  mechanisms themselves (bounded backlog, (owner, text)
  coalescing, admission/delivery metrics, guarded start),
  everything earlier audits accepted, and the A06 residual
  tradeoff (still PENDING owner review, not approved by
  anyone, construction unchanged). The audit noted the
  A03/A05 residual tracker as "not closed by this patch";
  it stated no new acceptance criteria for them, and this
  round does not touch them.

## Review 6101454156 (29 Nov): A06 tradeoff accepted by the owner; listener latency measured

The re-review of head `b66ea41` closed the async-log
test-reliability P2 at source scope and recorded the
owner's decision on the A06 residual tradeoff (comment
7250867229: ACCEPTED as constructed) as an acceptance of
the diagnostic-record residual only — not an authorization
for capture loss or launch. It left one measurement
demand: the "never payments or captures" wording describes
the journal's contents, not a proof that waiting up to
500 ms on a callback cannot cause upstream loss; measure
the actual listener latency under slow/failing storage
and repeated burst episodes. The clarification itself is
recorded in the A06 *Meaning* paragraph above. The
measurement:

**What was measured.** Caller-thread latency of
`capture()` calls that drop (saturation evictions), timed
per call on the monotonic clock — the exact path that
offers an incident record and waits, bounded, on the
journal sync, i.e. what a NotificationListenerService
callback thread feels. Four scenarios against the fake
health store, in `CaptureOverflowTest` (`listenerLatency_*`
tests, which print their per-call samples as
`LATENCY-MEASURE` lines in the test output): (a) a healthy
store; (b) journal writes taking 3 s, one burst of ten
dropping captures; (c) journal writes failing (throwing);
(d) twelve bursts of ten under the 3 s store, bursts
separated by 700 ms of caller quiet (a fresh budget window
per burst), plus (e) one isolated dropping capture after
the last burst. The figures below are from the local clean
build's test run on the development box.

**Construction bounds, for comparison:** ≤250 ms per sync
wait; ≤2 syncs per offer; ≤500 ms of waiting per burst.

| Scenario | Calls | Per-call max | Per-call mean | Total |
| --- | --- | --- | --- | --- |
| (a) Healthy store | 10 | 2 ms | 0.5 ms | 5 ms |
| (b) Slow journal (3 s/write), single burst | 10 | 251 ms | 50.0 ms | 500 ms |
| (c) Failing journal writes | 10 | 2 ms | 0.2 ms | 2 ms |
| (d) Slow journal, 12 bursts of 10 | 120 | 467 ms | ≈50 ms | 499–506 ms per burst |
| (e) Isolated call after the bursts | 1 | 251 ms | — | 251 ms |

**Reading.** On a healthy store the sync settles inside
its wait and the caller's cost is the pipeline's own
(~1 ms per call). Under a 3 s store the burst's ~500 ms
of waiting is paid by its first one or two calls — ~250 ms
per bounded sync (in the measured run one call paid
467 ms where both of its two syncs waited; every other
waiting call paid ≈250 ms) — and the remaining calls
return immediately; the burst total lands on the budget
(≈500 ms), not on ten per-record waits.
Failing writes fail fast on the journal thread: the
caller's wait ends with the failure, not the timeout, so
failing storage holds the caller even less than slow
storage. Across twelve episodes the per-burst totals do
not drift upward (no accumulation), and the isolated call
after them pays exactly one per-sync bound — no leftover
wait is carried between episodes. One honesty note: in
scenario (d) 120 of the 121 measured calls dropped; one
was admitted through a queue slot freed when the test
harness's own 10 s mode-read timeout released the blocked
worker mid-test — an admitted call waits nothing, so the
totals remain upper-bound evidence.

**Evidence bound, stated plainly.** These are JVM unit
tests with a fake store on a development box: they measure
the coordinator's caller path and its budget arithmetic,
not an Android device's NotificationListenerService under
the OS (Binder scheduling, real flash I/O and process
lifecycle are outside this evidence). No device-side
latency claim is made.

**Unchanged by this round:** the A06 construction itself
(budget, journal thread, reconciliation) — measurement
and documentation only, per the owner's accepted
tradeoff; the A03/A05 residual tracker (noted by the
review, not touched); B14 and the capture flag remain
false; the three owner proposals remain PENDING and
unbuilt.

## Review 6101863656 (29 Nov): latency evidence accepted at coordinator-path scope; the measurement's own test reliability fixed

The focused audit of head `e6a1d4c` accepted the reported
JVM measurements as coordinator-path evidence only — no
production latency or zero-loss inference — and left the
owner's A06 diagnostic-record tradeoff unchanged. It
raised one P2 against the measurement tests themselves,
plus a tracker instruction. All addressed here; no
production code changed in this round.

**P2 (1) — swallowed cleanup.** `healAndSettleLatency`
wrapped close(), the journal catch-up wait and the
async-log idle assertion in `runCatching` without
checking results, so a failed cleanup or a failed settle
assertion passed silently and could contaminate a later
test. The latency tests now run through
`runLatencyScenario`: the scenario body's failure stays
primary, a settle failure is attached to it as
suppressed, and a settle failure after a passing body
fails the test. Nothing in the settle is wrapped
anymore.

**P2 (2) — terminal outcomes asserted, not merely
awaited.** The settle now asserts the terminal state
explicitly: the journal closes exactly
(offered − dropped == applied_count, with the actual
numbers in the failure message), `overflowRecordDropped`
is zero, the async-log backlog is truly idle, and a
successor start against the same store claims no
UNKNOWN_LOSS.

**P2 (3) — explicit barrier replaces the 10 s
auto-release.** The repeated-bursts scenario outlived
the fake mode read's own 10 s latch timeout, which
released the blocked worker mid-test and admitted 1 of
the 121 measured calls (recorded in the previous
section's honesty note). The latency tests now hold the
worker on an explicit barrier (`modeReadBarrier` in the
test harness): the mode read waits with NO timeout
until the test counts the latch down, or an interrupt
(close / simulated death) breaks it. Every measured
call's outcome is deterministic: scenario (d) asserts
the exact drop count (121) and the exact dropped
identities (the overflow rows' postTimes are exactly
indices 1..121); scenarios (a)–(c) assert their exact
dropped identities (indices 1..10) the same way. No
harness timeout is involved anywhere in the latency
suite.

**Fresh measurement (local clean build, this round).**
Same scenarios, barrier held; all 121 measured calls
dropped.

| Scenario | Calls | Per-call max | Per-call mean | Total |
| --- | --- | --- | --- | --- |
| (a) Healthy store | 10 | 5 ms | 1.1 ms | 11 ms |
| (b) Slow journal (3 s/write), single burst | 10 | 251 ms | 50.1 ms | 501 ms |
| (c) Failing journal writes | 10 | 1 ms | 0.1 ms | 1 ms |
| (d) Slow journal, 12 bursts of 10 | 120 | 295 ms | ≈50 ms | 499–507 ms per burst |
| (e) Isolated call after the bursts | 1 | 250 ms | — | 250 ms |

The reading is unchanged from the previous round: the
burst pays one budget window (≈500 ms) across its first
calls, failing storage holds the caller least, nothing
accumulates across episodes, and the isolated call pays
one per-sync bound. The small differences from the
previous table are run-to-run jitter on the shared box
plus the removal of the admitted-call artifact; no
reading changes.

**Measurement rails, stated plainly.** The 1 500
ms-class rails in these tests are measurement rails:
they catch gross violations of the budget arithmetic
with stated slack. They are NOT enforcement of the
500 ms burst budget — enforcement is the construction
itself (the 250 ms per-sync bound and the shared
per-burst budget in the offer path), exercised exactly
by the `journalBudget_*` tests.

**Flake tracker — still unresolved.** The
`lostRecordRecovery` full-suite timing flake (seen once
in the latency round's first full run and once in the
audit8 round, green on class rerun and on a full clean
rerun each time) and the A03-area
`constructionDuringClose` timing flake remain
UNRESOLVED tracker items. They are not dismissed on
rerun: closure requires deterministic entrypoint
barriers on those paths and repeated clean full-suite
runs. This round's barrier work covers only the latency
tests' mode read — a different path — and claims no
closure there. This round's local gate: class run
77/77, and the full clean build green on the first
attempt (568 unit tests, 0 failures/errors/skipped —
the baseline count, as this round adds no tests, it
hardens four).

**Unchanged by this round:** the A06 construction and
the owner's accepted tradeoff; the A03/A05 residual
tracker beyond the flake note above; B14 and the
capture flag remain false; the three owner proposals
remain PENDING and unbuilt.

## Review 6102587353 (29 Nov): minor follow-up — terminal journal assertions are persistence evidence

The re-review of `d761a9b` accepted the audit9 latency
test-reliability fixes at source scope and left one
minor follow-up (explicitly not a release blocker): the
latency settle's terminal journal equality read ABSENT
documents as zero (`JSONObject(health.journal ?: "{}")`),
so 0 = 0 could pass with nothing persisted at all. The
settle now, in `CaptureOverflowTest`:

- asserts both durable documents (offer journal and
  health document) are PRESENT before any number is
  read — every latency scenario offers records, so
  absence is a failure, never a defaulted zero;
- asserts the journal's offered total EXACTLY per
  scenario (10 / 10 / 10 / 121 — the measured dropping
  calls, each offering exactly one record), the
  journal's dropped exactly 0, and `applied_count`
  exactly equal to offered. Exactness is made
  deterministic by draining the queue before close:
  the released worker first processes the blocker and
  the still-queued snapshots, so close() strands no
  capture and adds no close-time records of its own
  (the previous shape raced the drain and landed at
  offered = measured + 2–3, varying run to run);
- proves the successor's flush from durable evidence
  rather than its return: `flushHealthIncidents`
  returns Unit and is silent on timeout, so the settle
  polls for the `reconciled_by` stamp the successor's
  startup reconciliation lands in the document, then
  asserts the stamp and `applied_by` are present, no
  UNKNOWN_LOSS was claimed, and `applied_count` did
  not move.

Test-only change: no production code, no measurement
rail, and no existing assertion was weakened; the
`lostRecordRecovery` / A03 flakes remain UNRESOLVED
per the tracker above.

Further follow-up (1 Dec, review 6102950769): the
successor-flush proof above rested on the stamp's
PRESENCE, which is not a fresh-startup proof — a stamp
left by an earlier start satisfies it equally. The
settle now asserts the stamp ABSENT before the
successor is created (absent-before / present-after;
absence holds by construction in these scenarios, and
a change that breaks that fails loudly instead of
silently degrading the proof) and asserts the stamp
claims NOTHING after the flush. Separately, the
settle — which owns `coordinator.close()` — now runs
even when the pre-close drain wait fails, so a drain
failure can no longer leak the coordinator into the
next test; the drain failure stays the primary error
and the settle's failures attach as suppressed.
Test-only again: no production code, no rail, no
assertion weakened.

## A07 (29–30 Nov): combined branch — OS-path evidence, dismissed-before-stage, missing-secret paths, post-commit re-drain

PR #7 (`a07/combined-pr4-pr5`) merges PR #4's Stage C
queue-safety branch into PR #5's Stage D collector-security
head (merge commit `c76f3f1`; seven both-touched files, one
hidden semantic conflict in `CutoverCoordinator.kt` resolved
to PR #4's marker/checksum quarantine basis with PR #5's
superset record/store ported — PR #5's `reconcileQuarantine()`
shape was dead API, zero callers). All evidence below is from
the CI API 28 emulator; the production phone was never used.
`CAPTURE_TO_ROOM_READY` and the recorder gate stay false.

**Stage 2 — the OS listener is real, and OS updates defeat
postTime dedupe.** `OsListenerPostedObservedTest` proves the
binding by its side effect (the `onListenerConnected` rescan),
posts payments through `NotificationManager`, and matches the
captured events to the shade identities. Three posts →
three events. Characterization: an OS update/re-post of the
same notification carries a NEW `postTime`, so the
postTime-keyed dedupe mints a second event + delivery for the
same payment (same amount, same text hash; posted distinct 3,
observed 4). Unchanged re-deliveries (rescan) are absorbed.
Double-settlement protection for such duplicates lives at
the billing server's amount/unique-code matching, not at
capture dedupe.

**Stage 3 — OS callback latency matches the JVM
construction.** `OsCallbackLatencyTest` feeds the coordinator
(real Room repository, JVM constructor seam) snapshots
normalized from real OS notifications: healthy storage max
3 ms/call (burst total 11 ms); a 3 s journal write is bounded
to ≤253 ms/call and ≤500 ms per burst by the shared budget;
a failing journal ≤251 ms/call; four repeated slow bursts
show no accumulation (500/499/499/499 ms). Decomposition is
stated in the test: the application singleton exposes no
coordinator seam, so Stage 2 proves OS delivery into the
singleton and Stage 3 measures the coordinator path the
singleton also uses.

**Stage 4 — dismissed-before-stage, characterized; owner
accepted.** No `onNotificationRemoved` exists anywhere.
Dismiss AFTER capture is a non-event (the snapshot is taken
synchronously at post; events/deliveries stay 1 after a
rescan). Dismiss BEFORE first observation — posted while the
listener is unbound, cancelled before it rebinds — leaves no
trace: no event, no delivery, no incident, no `UNKNOWN_LOSS`
(that accounting covers only losses the process itself
observed), and no §7.7A export row (the export is built from
Room events only). Detection is operator-side, and the
comparison source matters (corrected per independent review
6109536238): the billing server's notify log is fed BY
Paylist, so it cannot reveal a payment that is absent from
both systems. Reconcile the INDEPENDENT merchant/bank
transaction history (e.g. the GoPay Merchant history, the
bank statement) against BOTH the billing records and the
capture export, using a stable receipt reference where one
is available; a payment present in the merchant history
with no counterpart in either system is the signature, and
it is handled by server-side manual matching. Do not wait
for a settled-only mismatch — an unmatched payment settles
nowhere. Owner decision (30 Nov): the characterization +
procedure close Stage 4; no fix mandate — an
`onNotificationRemoved` recorder only fires while bound
and cannot close a window that exists while unbound. Reopen
trigger: the first real reconciliation hit under this
procedure.

**Stage 5 — missing secret, two paths; one defect found
and fixed under owner mandate.** Legacy Sender: a missing
secret retains the item at its hop with the operator-visible
error on the item and in the last-failure slot; after entry,
the same item posts exactly once. Room processor (§5.5
row 6): NO_POST hops, then BLOCKED `all_routes_skipped`.
Found: such a delivery could never be re-driven —
`retryManual` did not reset the hop checkpoint, route
reactivation does not cover this error code, and nothing
reset the hop index, contradicting the processor's own
"until an operator fixes the routes" contract. Fixed
(`f0cd304`): `retryManual` resets the hop checkpoint,
scoped to `all_routes_skipped`; every other block reason
keeps its checkpoint (pinned by a `secret_unavailable`
test whose BLOCKED_SECRET outcome survives its successful
retry). The blanket form of that reset was then found
unsafe by independent review 6109536238 and corrected the
same day — see the follow-up paragraph at the end of this
section. Post-commit re-drain also proven on this branch: an
item landing in the legacy queue after the WORKER_ONLY
commit imports exactly once via the post-commit re-drain,
a fresh quarantine record from that run is stamped
`SOURCE_REDRAIN`, a second re-drain imports nothing and
overwrites nothing, and the main drain's phase marker is
untouched.

**Stage 6 — cutover evidence on the combined head.** The
PR #4 cutover suites (`CutoverEndToEndTest`,
`CaptureDuringCutoverTest`, `QuarantineReconciliationTest`,
`ConcurrencyFenceTest`) run in the combined branch's
instrumented suite, and both process-death oracle families
run in CI on the final code head (`f0cd304`): run
46368157797 — unit 611/611, instrumented 80/80, oracle
ALL PASSED, process-death tests + negative control green.
What this closes: A07's
demand for integrated evidence on ONE branch. What it does
not change: B14 stays fail-closed, the A03 timing flakes
(`constructionDuringClose`, `lostRecordRecovery`) remain
UNRESOLVED per the tracker, and nothing here authorizes
merge, pilot, or activation.

**Corrective follow-up (30 Nov, review 6109536238).** The
review accepted the six-stage evidence as substantial
progress (not release sign-off) and raised one P1 against
the Stage 5 fix itself: an `all_routes_skipped` chain is
NOT necessarily all-NO_POST — a `LOGGED` hop POSTs and
advances the chain, which can still exhaust afterwards
([LOGGED, NO_POST]), so the blanket checkpoint reset
would have erased a posted hop's record and re-POSTed its
route on retry. `retryManual` is now transactional and
rewinds ONLY the trailing run of `NO_POST` outcomes:
posted/unknown history is preserved verbatim, the retried
pass resumes at the first skipped hop, and an all-NO_POST
chain still rewinds fully. Pinned by two deterministic
real-DAO tests in `Stage5RecoveryPathsTest`: a mixed
LOGGED+NO_POST chain (route-1 POSTed exactly once across
the retry; the LOGGED record's timestamp survives; the
delivery ACKs via hop 2) and the same chain across a
database close/reopen (the rewind derives from the durable
record alone). The same review's Stage 4 procedure
correction (independent merchant/bank history as the
reconciliation source) is folded into the Stage 4
paragraph above.

**UNKNOWN terminal state (1 Dec, audit 7301206809 P2).** The
P2 retryManual package proved at the DAO level that an
UNKNOWN hop outcome survives a retry verbatim (test a11).
`UnknownTerminalStateTest` now proves the subsequent
processor behaviour end to end, with the transport scripted
to an indeterminate network error: on the B path the first
attempt records UNKNOWN and RETRY_WAITs; the designed
re-POST then reaches the FallbackGate with an UNKNOWN hop
and no authoritative reconciliation answer (the Stage D §9
query is unwired), so the gate holds BEFORE the socket —
no resend — and the delivery lands in RAW_UNAVAILABLE,
never ACKED, UNKNOWN preserved across further passes. On
the non-B path the single designed re-POST (same
dedupe_key) is made, and its own indeterminate failure
holds the delivery in HELD_AWAITING_RECONCILIATION; later
passes never resend. A delivery whose hop is UNKNOWN
therefore always ends in a reconciliation-required state,
never a false DONE.

**B14 integrated fallback evidence (1 Dec, audit 7301206809).**
`RecorderFallbackIntegrationTest` exercises the A' fallback against
a recorder route through the real processor: with the gate enabled
(test wiring only) and consent valid, a raw-lost B delivery
dispatches the section 7.2 constructed text (`Diterima Rp100.800`)
under the original dedupe_key and ACKs on the recorder's
fresh-payment answer; with production wiring (gate false) the same
delivery holds RAW_UNAVAILABLE with zero posts; consent expired
holds BLOCKED; unknown direction holds RAW_UNAVAILABLE; a lost ACK
on the A' post is never resent (UNKNOWN preserved, RAW_UNAVAILABLE).
A stored-payload recorder delivery that loses its ACK re-POSTs
under the same dedupe_key, and the recorder's duplicate answer
(recorded:false, logged) still holds it for reconciliation per
section 5.5 rows 8-10 - only matched+apply=ok settles a re-POST,
and the recorder has no such vocabulary. Endpoint parity against
the live staging recorder (harness b12, 12/12): the three
constructed forms record exactly the intended directions; the
server classifies title+text with OUT first, so a carried-over
title can dominate the constructed text; and the server's word
lists are a superset of the app's replicated lists (extra OUT:
pengeluaran, spent; extra IN: pemasukan, received) - the
constructed forms are immune because they contain no list words
beyond their template cue, but the divergence is recorded here.
The recorder gate flag remains false in production wiring.

## What is NOT claimed

No zero-loss claim is made, anywhere. Accounting is not payment
recovery: a snapshot dropped before staging whose notification
was dismissed or expired before a rescan is unrecoverable, and
its overflow row (or, in the worst case, a counter) is the only
evidence it ever existed. The degraded state exists so that this
loss is always *visible and quantified*, never silent.

Two sharper forms of the same honesty, from audit 7235948077:

- **Metadata recovery is not payment recovery.** An
  `OVERFLOW_RECORD_LOST` incident closing means the dropped
  snapshot's evidence row landed — the payment itself is still
  uncaptured until a rescan actually captures it, and the
  aggregate `OVERFLOW_SNAPSHOT_DROPPED` incident stays OPEN to
  keep that distinction visible.
- **Pre-durable incidents are lost; only their count
  survives.** `UNKNOWN_LOSS` proves THAT incidents were lost
  before the durable boundary and exactly how many — never
  which ones. If the offer journal itself is lost, even the
  count is gone; that residual window is documented above, not
  hidden.
