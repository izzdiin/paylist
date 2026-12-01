package com.netter.paylist.parser

import com.netter.paylist.delivery.LegacyPayloadMapper
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Divergence guard (audit 7309698701 item (e)): the recorder
 * servers classify direction from the submitted text with their
 * OWN keyword lists. The lists below were extracted verbatim from
 * BOTH live `catat.php` copies on 2026-12-01 — deV2
 * `bayarQR/catat.php` (byte-identical to v2New production) and
 * warganet production `paylist/catat.php` — and the two copies are
 * IDENTICAL today. Both are SUPERSETS of the app vocabulary: each
 * carries four words the app deliberately does not use
 * (`pengeluaran`, `spent`, `pemasukan`, `received`).
 *
 * The guard pins three facts so divergence can never silently
 * corrupt reporting:
 *  1. The app lists equal the server lists minus exactly the four
 *     named server-only words (the common-subset contract, F19).
 *  2. Every §7.2 constructed text classifies IDENTICALLY under the
 *     server vocabulary and the app vocabulary — the fallback can
 *     only ever submit texts whose direction both sides agree on.
 *  3. The divergence itself is asserted, not assumed away: a raw
 *     text containing a server-only word classifies differently
 *     on the server than in the app, which is precisely why raw
 *     texts are never re-classified app-side against server
 *     outcomes and only constructed texts may be submitted.
 *
 * If either PHP list changes, re-extract, update the pinned lists
 * and this header's date, and re-run — a mismatch must fail loudly
 * here, never drift silently.
 */
class DirectionVocabularyGuardTest {

    companion object {
        /** Server OUT words — both live copies, verified 2026-12-01. */
        val SERVER_OUT: List<String> = listOf(
            "terdebit", "debit", "keluar", "pembayaran", "bayar",
            "tarik tunai", "belanja", "pembelian", "transfer ke", "kirim ke",
            "pengeluaran", "spent",
        )

        /** Server IN words — both live copies, verified 2026-12-01. */
        val SERVER_IN: List<String> = listOf(
            "masuk", "diterima", "kredit", "setoran",
            "top up", "topup", "refund", "pengembalian",
            "pemasukan", "received",
        )

        val SERVER_ONLY_OUT: Set<String> = setOf("pengeluaran", "spent")
        val SERVER_ONLY_IN: Set<String> = setOf("pemasukan", "received")

        /** The PHP scan: OUT first, then IN, substring on lowercase. */
        fun classifyWithServerVocabulary(text: String): Direction {
            val hay = text.lowercase()
            if (SERVER_OUT.any { hay.contains(it) }) return Direction.OUT
            if (SERVER_IN.any { hay.contains(it) }) return Direction.IN
            return Direction.UNKNOWN
        }
    }

    @Test
    fun appVocabulary_equalsServerVocabularyMinusNamedServerOnlyWords() {
        assertEquals(
            SERVER_OUT.toSet() - SERVER_ONLY_OUT,
            DirectionHeuristic.OUT_WORDS.toSet()
        )
        assertEquals(
            SERVER_IN.toSet() - SERVER_ONLY_IN,
            DirectionHeuristic.IN_WORDS.toSet()
        )
        // The server-only words are exactly the documented four.
        assertEquals(setOf("pengeluaran", "spent"), SERVER_ONLY_OUT)
        assertEquals(setOf("pemasukan", "received"), SERVER_ONLY_IN)
    }

    @Test
    fun constructedTexts_classifyIdenticallyUnderBothVocabularies() {
        for (direction in listOf(Direction.IN, Direction.OUT)) {
            val built = LegacyPayloadMapper.buildConstructedText(direction, 100800, null, null)
            assertFalse("constructed text must not need review: ${built.text}", built.needsReview)
            assertEquals(direction, DirectionHeuristic.classify(built.text))
            assertEquals(
                "server must agree on the constructed text: ${built.text}",
                direction, classifyWithServerVocabulary(built.text)
            )
        }
        // The no-cue (UNKNOWN) form agrees too: UNKNOWN on both sides.
        val noCue = LegacyPayloadMapper.buildConstructedText(Direction.UNKNOWN, 100800, null, null)
        assertEquals(Direction.UNKNOWN, DirectionHeuristic.classify(noCue.text))
        assertEquals(Direction.UNKNOWN, classifyWithServerVocabulary(noCue.text))
    }

    @Test
    fun constructedTexts_neverContainServerOnlyWords() {
        val serverOnly = SERVER_ONLY_OUT + SERVER_ONLY_IN
        for (direction in Direction.values()) {
            val built = LegacyPayloadMapper.buildConstructedText(direction, 100800, null, null)
            val hay = built.text.lowercase()
            for (word in serverOnly) {
                assertFalse(
                    "constructed text '${built.text}' must not contain server-only word '$word'",
                    hay.contains(word)
                )
            }
        }
    }

    @Test
    fun divergenceIsReal_serverOnlyWordsFlipServerClassificationOnly() {
        // A raw text whose only cue is an EFFECTIVE server-only
        // word: the server sees a direction the app cannot see.
        // Pinned so the risk stays explicit (raw texts are never
        // submitted by the fallback; the stored/raw path keeps the
        // original text and the server's own classification is
        // authoritative there — the app never overrides it with
        // its heuristic).
        assertEquals(Direction.OUT, classifyWithServerVocabulary("Pengeluaran Rp100.800"))
        assertEquals(Direction.UNKNOWN, DirectionHeuristic.classify("Pengeluaran Rp100.800"))
        assertEquals(Direction.OUT, classifyWithServerVocabulary("Spent Rp100.800"))
        assertEquals(Direction.UNKNOWN, DirectionHeuristic.classify("Spent Rp100.800"))
        assertEquals(Direction.IN, classifyWithServerVocabulary("Received Rp100.800"))
        assertEquals(Direction.UNKNOWN, DirectionHeuristic.classify("Received Rp100.800"))
        assertTrue(DirectionHeuristic.containsDirectionWord("Diterima Rp100.800"))
    }

    @Test
    fun pemasukanIsRedundant_masukSubstringPresentInBothLists() {
        // `pemasukan` sits in the server IN list only, yet it can
        // never change a classification: `masuk` — present in BOTH
        // lists — is a substring of it, and both scans are
        // substring scans. Of the four server-only words it is the
        // only redundant one; the effective divergences are
        // `pengeluaran`, `spent`, and `received` (pinned above).
        assertEquals(Direction.IN, classifyWithServerVocabulary("Pemasukan Rp100.800"))
        assertEquals(Direction.IN, DirectionHeuristic.classify("Pemasukan Rp100.800"))
    }
}
