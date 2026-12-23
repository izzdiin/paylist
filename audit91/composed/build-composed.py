#!/usr/bin/env python3
"""Audit91 composed overlay: reserve-before-handoff + unknown
sesudah commit ekonomi. Basis = audit91-work/final (perbaikan CLI
poin 1) dioverlay di composed/final, TIDAK menimpa final saudara.
1. prepare handoff dipecah resolve (baca origin, nol tulis
   durabel) + create (insert log tujuan) sesudah reservasi origin
   durabel. Crash sebelum reservasi = nol artefak; crash sesudah
   reservasi sebelum insert = reservasi saja; retry tuple identik
   recoverable tepat sekali. Orphan pra-audit91 tetap BLOCK scan.
2. Crash SIGKILL staging-only (CLI+allow_fault_injection+env
   PAYLIST_AUDIT91_CRASH) di before_reservation /
   after_reservation_before_handoff.
3. Commit ekonomi qris_apply lewat authority_commit saat otoritas
   aktif: ack hilang = UNKNOWN applied=null.
Produksi tidak disentuh."""
import pathlib
import shutil
import sys

BASE = pathlib.Path(__file__).resolve().parent
A91 = BASE.parent / "final"
A89 = BASE.parent.parent / "audit89-work" / "final"
OUT = BASE / "final"


def patch(path, pairs):
    s = path.read_text()
    for old, new in pairs:
        if s.count(old) == 0 and new in s:
            print("sudah terpasang, lewati:", new[:60].replace(chr(10), ' '))
            continue
        if s.count(old) != 1:
            sys.exit(f"GAGAL {path}: count={s.count(old)} {old[:90]!r}")
        s = s.replace(old, new)
    path.write_text(s)
    print("patched", path.relative_to(BASE))


ra = OUT / "bayarQR/release_authority.php"
ra.parent.mkdir(parents=True, exist_ok=True)
(OUT / "paylist").mkdir(parents=True, exist_ok=True)
_basis = A91 / "bayarQR/release_authority.php"
if b"BLOCK_DIALECT_MISMATCH" not in _basis.read_bytes():
    # final/ saudara tertimpa bagian anchor; basis CLI+reserve
    # yang sudah terverifikasi ada di overlay composed ini.
    _basis = OUT / "bayarQR/release_authority.php"
    print("basis fallback overlay composed (final saudara tanpa CLI)")
shutil.copyfile(_basis, ra)
assert b"BLOCK_DIALECT_MISMATCH" in ra.read_bytes(), "basis CLI audit91 absen"
assert b"prepare_resolve" not in ra.read_bytes() or _basis == OUT / "bayarQR/release_authority.php"
patch(ra, [
    ("""    $legacy = (int)(getenv('PAYLIST_AUDIT86_INJECT_COMMIT_N') ?: 0);
    if ($legacy > 0) return ['ack_lost', $legacy];
    return [null, 0];
}
""",
     """    $legacy = (int)(getenv('PAYLIST_AUDIT86_INJECT_COMMIT_N') ?: 0);
    if ($legacy > 0) return ['ack_lost', $legacy];
    return [null, 0];
}

// Audit91-composed staging-only: crash proses sungguhan
// (SIGKILL, lock lepas oleh OS) di titik bernama, hanya CLI +
// allow_fault_injection=true + env PAYLIST_AUDIT91_CRASH.
// Default mati; production menolak allow_fault_injection.
function paylist_release_authority_crash_inject(array $cfg, $point) {
    if (php_sapi_name() !== 'cli' || empty($cfg['allow_fault_injection'])) return;
    if (trim((string)(getenv('PAYLIST_AUDIT91_CRASH') ?: '')) !== $point) return;
    if (function_exists('posix_kill') && function_exists('posix_getpid')) {
        posix_kill(posix_getpid(), 9);
    }
    exit(137);
}
"""),
    ("""        $origin = is_array($ctx['origin'] ?? null) ? $ctx['origin'] : null;
        if (isset($ctx['prepare']) && is_callable($ctx['prepare'])) {
            [$prepLogId, $prepOrigin, $prepErr] =
                ($ctx['prepare'])($cfg, $cur, $destination, $destConn);
            if ($prepErr !== null) {
                return paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE', $prepErr);
            }
            $logId = (int)$prepLogId;
            $ctx['log_id'] = $logId;
            if (is_array($prepOrigin)) $origin = $prepOrigin;
            if (is_array($GLOBALS['paylist_release_authority_tuple'])) {
                $GLOBALS['paylist_release_authority_tuple']['log_id'] = $logId;
            }
        }
        $log = null;
        if ($logId > 0) {
            $tbDest = paylist_release_authority_tables($cfg, $destination);
            $st = $destConn->prepare("SELECT id, amount, match_status, applied_at, dedupe_key, apply_note, payload_json FROM {$tbDest['log']} WHERE id = ?");
            $st->bind_param('i', $logId);
            $st->execute();
            $log = $st->get_result()->fetch_assoc();
            $st->close();
        }
""",
     """        $origin = is_array($ctx['origin'] ?? null) ? $ctx['origin'] : null;
        // Audit91-composed reserve-before-handoff: resolve hanya
        // membaca origin (nol tulis durabel); insert log tujuan
        // ditunda sampai reservasi origin durabel di journal.
        $deferredCreate = null;
        $resolvedAmount = null;
        if (isset($ctx['prepare_resolve']) && is_callable($ctx['prepare_resolve'])) {
            [$prepOrigin, $resolvedAmount, $prepErr, $deferredCreate] =
                ($ctx['prepare_resolve'])($cfg, $cur, $destination, $destConn);
            if ($prepErr !== null) {
                return paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE', $prepErr);
            }
            if (is_array($prepOrigin)) $origin = $prepOrigin;
            if (!is_callable($deferredCreate) || (int)$resolvedAmount <= 0) {
                return paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE',
                    'resolve handoff tidak lengkap — ditolak sebelum reservasi (audit91)');
            }
        } elseif (isset($ctx['prepare']) && is_callable($ctx['prepare'])) {
            [$prepLogId, $prepOrigin, $prepErr] =
                ($ctx['prepare'])($cfg, $cur, $destination, $destConn);
            if ($prepErr !== null) {
                return paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE', $prepErr);
            }
            $logId = (int)$prepLogId;
            $ctx['log_id'] = $logId;
            if (is_array($prepOrigin)) $origin = $prepOrigin;
            if (is_array($GLOBALS['paylist_release_authority_tuple'])) {
                $GLOBALS['paylist_release_authority_tuple']['log_id'] = $logId;
            }
        }
        $tbDest = paylist_release_authority_tables($cfg, $destination);
        $log = null;
        if ($logId > 0) {
            $st = $destConn->prepare("SELECT id, amount, match_status, applied_at, dedupe_key, apply_note, payload_json FROM {$tbDest['log']} WHERE id = ?");
            $st->bind_param('i', $logId);
            $st->execute();
            $log = $st->get_result()->fetch_assoc();
            $st->close();
        } elseif ($deferredCreate !== null) {
            $log = ['id' => 0, 'amount' => (int)$resolvedAmount,
                'match_status' => 'logged', 'applied_at' => null,
                'dedupe_key' => '', 'apply_note' => null,
                'payload_json' => null];
        }
"""),
    ("""        [$resOk, $resDecision, $resNote, $reservation] =
            paylist_release_origin_reserve($cfg, $origin, $tuple, $meta);
""",
     """        paylist_release_authority_crash_inject($cfg, 'before_reservation');
        [$resOk, $resDecision, $resNote, $reservation] =
            paylist_release_origin_reserve($cfg, $origin, $tuple, $meta);
"""),
    ("""        // Origin-pending ingress-visible sebelum settlement.
""",
     """        // Audit91-composed: reservasi durabel; baru sekarang log
        // handoff tujuan dibuat (idempoten per origin_hash).
        // Crash di sini recoverable retry tuple identik.
        if ($deferredCreate !== null) {
            paylist_release_authority_crash_inject(
                $cfg, 'after_reservation_before_handoff');
            [$createdLogId, $createErr] = ($deferredCreate)($destConn);
            if ($createErr !== null || (int)$createdLogId <= 0) {
                $out = paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE',
                    ($createErr ?? 'log handoff tujuan gagal dibuat')
                    . ' — reservasi durabel, retry tuple identik saja (audit91)');
                $out['origin_hash'] = $originHash;
                $out['destination_billing'] = $destination;
                return $out;
            }
            $logId = (int)$createdLogId;
            $ctx['log_id'] = $logId;
            if (is_array($GLOBALS['paylist_release_authority_tuple'])) {
                $GLOBALS['paylist_release_authority_tuple']['log_id'] = $logId;
            }
            $st = $destConn->prepare("SELECT id, amount, match_status, applied_at, dedupe_key, apply_note, payload_json FROM {$tbDest['log']} WHERE id = ?");
            $st->bind_param('i', $logId);
            $st->execute();
            $freshLog = $st->get_result()->fetch_assoc();
            $st->close();
            $freshHandoff = $freshLog
                ? paylist_release_authority_handoff_payload($freshLog['payload_json'] ?? '')
                : null;
            if (!$freshLog || (int)$freshLog['amount'] !== (int)$tuple['amount']
                || !$freshHandoff
                || (string)($freshHandoff['origin_hash'] ?? '') !== $originHash
                || (string)($freshHandoff['from_billing'] ?? '') !== $origin['billing']
                || (int)($freshHandoff['hold_log_id'] ?? 0) !== $origin['log_id']
                || (string)($freshHandoff['hold_dedupe_key'] ?? '') !== $origin['dedupe_key']) {
                $out = paylist_release_authority_fail($ctx, 'BLOCK_UNVERIFIABLE',
                    'log handoff tujuan sesudah reservasi tidak persis origin/tuple — BLOCK, retry tuple identik/rekonsiliasi operator (audit91)');
                $out['origin_hash'] = $originHash;
                $out['destination_billing'] = $destination;
                return $out;
            }
            $log = $freshLog;
        }
        // Origin-pending ingress-visible sebelum settlement.
"""),
    ("""    $prepare = function ($cfg, $executor, $destination, $destConn)
        use ($holdDedupe, $actor, $evidenceKey, $originBilling, &$localLogId, &$holdInfo) {
        $origin = trim((string)$originBilling) !== ''
            ? trim((string)$originBilling)
            : (string)$cfg['billings'][$destination]['other'];
        if (!isset($cfg['billings'][$origin]) || $origin === $destination) {
            return [0, null, 'origin_billing handoff wajib billing lain terdaftar — ditolak (audit87)'];
        }
""",
     """    // Audit91-composed: resolve baca origin saja; create insert
    // log tujuan dijalankan otoritas sesudah reservasi durabel.
    $prepareResolve = function ($cfg, $executor, $destination, $destConn)
        use ($holdDedupe, $actor, $evidenceKey, $originBilling, &$localLogId, &$holdInfo) {
        $origin = trim((string)$originBilling) !== ''
            ? trim((string)$originBilling)
            : (string)$cfg['billings'][$destination]['other'];
        if (!isset($cfg['billings'][$origin]) || $origin === $destination) {
            return [null, 0, 'origin_billing handoff wajib billing lain terdaftar — ditolak (audit87)', null];
        }
"""),
    ("""        [$originRo, $originSchema, $oerr] =
            paylist_release_authority_billing_conn($cfg, $origin, 'ro');
        if ($oerr !== null) return [0, null, $oerr];
""",
     """        [$originRo, $originSchema, $oerr] =
            paylist_release_authority_billing_conn($cfg, $origin, 'ro');
        if ($oerr !== null) return [null, 0, $oerr, null];
"""),
    ("""        if (!$hold || (int)($hold['amount'] ?? 0) <= 0) {
            return [0, null, 'hold origin tidak terbukti — handoff ditolak tanpa replay (audit87)'];
        }
""",
     """        if (!$hold || (int)($hold['amount'] ?? 0) <= 0) {
            return [null, 0, 'hold origin tidak terbukti — handoff ditolak tanpa replay (audit87)', null];
        }
"""),
    ("""            || $hold['matched_id_pelanggan'] !== null) {
            return [0, null, 'hold origin bukan route-hold/pending tak terikat belum diterapkan — handoff ditolak tanpa replay (audit87)'];
        }
""",
     """            || $hold['matched_id_pelanggan'] !== null) {
            return [null, 0, 'hold origin bukan route-hold/pending tak terikat belum diterapkan — handoff ditolak tanpa replay (audit87)', null];
        }
"""),
    ("""        if ($payload === false) return [0, null, 'payload handoff gagal diserialisasi — ditolak (audit87)'];
        $ins = $destConn->prepare(
""",
     """        if ($payload === false) return [null, 0, 'payload handoff gagal diserialisasi — ditolak (audit87)', null];
        $holdInfo = ['from_billing' => $origin, 'hold_log_id' => (int)$hold['id'],
            'origin_hash' => $originHash];
        $create = function ($destConn) use ($cfg, $destination, $hold, $origin,
                $holdDedupe, $originHash, $localDedupe, $payload, &$localLogId) {
        $ins = $destConn->prepare(
"""),
    ("""        if (!$ins->execute()) {
            $ins->close();
            return [0, null, 'baris rekonsiliasi handoff gagal dibuat — ditolak (audit87)'];
        }
""",
     """        if (!$ins->execute()) {
            $ins->close();
            return [0, 'baris rekonsiliasi handoff gagal dibuat — ditolak (audit87)'];
        }
"""),
    ("""        if (!$local || (int)$local['amount'] !== $amount) {
            return [0, null, 'baris rekonsiliasi handoff tidak persis origin — ditolak (audit87)'];
        }
""",
     """        if (!$local || (int)$local['amount'] !== $amount) {
            return [0, 'baris rekonsiliasi handoff tidak persis origin — ditolak (audit87)'];
        }
"""),
    ("""            || (string)($localPayload['hold_dedupe_key'] ?? '') !== $holdDedupe) {
            return [0, null, 'payload baris handoff lokal tidak persis origin — ditolak (audit87)'];
        }
        $localLogId = (int)$local['id'];
        $holdInfo = ['from_billing' => $origin, 'hold_log_id' => (int)$hold['id'],
            'origin_hash' => $originHash];
        return [$localLogId,
            ['billing' => $origin, 'log_id' => (int)$hold['id'], 'dedupe_key' => $holdDedupe],
            null];
    };
""",
     """            || (string)($localPayload['hold_dedupe_key'] ?? '') !== $holdDedupe) {
            return [0, 'payload baris handoff lokal tidak persis origin — ditolak (audit87)'];
        }
        $localLogId = (int)$local['id'];
        return [$localLogId, null];
        };
        return [['billing' => $origin, 'log_id' => (int)$hold['id'],
                 'dedupe_key' => $holdDedupe],
            (int)$hold['amount'], null, $create];
    };
"""),
    ("""        'action' => 'handoff-reconcile', 'prepare' => $prepare,
""",
     """        'action' => 'handoff-reconcile', 'prepare_resolve' => $prepareResolve,
"""),
])
# 4. Anchor owner aktor terdaftar: append anchor oleh backup
# (uid1001, rename atomik) tidak boleh membuat operator
# (uid1000) BLOCK ownership berikutnya. Owner sah = trusted
# owner ATAU uid aktor CLI terdaftar; mode 0660/gid authority/
# parent strict tetap wajib, web uid tetap ditolak.
patch(ra, [
    ("""    if (is_link($path) || !is_file($path)
        || !paylist_release_authority_parent_ok($path, $cfg['trusted_owner_uid'], $cfg['trusted_group_gid'], true)
        || !paylist_release_authority_file_ok($path, $cfg['trusted_owner_uid'], true, $cfg['trusted_group_gid'], true)) {
        return [null, 'anchor head journal ownership/mode/symlink/parent tidak aman — BLOCK (audit90)', false];
    }
""",
     """    $anchorStat = @stat($path);
    $anchorOwners = [(int)$cfg['trusted_owner_uid']];
    foreach ((array)($cfg['cli_actor_uids'] ?? []) as $uids) {
        foreach ((array)$uids as $u) $anchorOwners[] = (int)$u;
    }
    if (is_link($path) || !is_file($path) || $anchorStat === false
        || !paylist_release_authority_parent_ok($path, $cfg['trusted_owner_uid'], $cfg['trusted_group_gid'], true)
        || (($anchorStat['mode'] & 0007) !== 0)
        || (int)$anchorStat['gid'] !== (int)$cfg['trusted_group_gid']
        || ((($anchorStat['mode'] & 0070) & ~0060) !== 0)
        || !in_array((int)$anchorStat['uid'], $anchorOwners, true)) {
        return [null, 'anchor head journal ownership/mode/symlink/parent tidak aman — BLOCK (audit90)', false];
    }
"""),
])
shutil.copyfile(ra, OUT / "paylist/release_authority.php")
print("release_authority identik kedua tree")

qa = OUT / "bayarQR/qris_apply.php"
shutil.copyfile(A89 / "bayarQR/qris_apply.php", qa)
patch(qa, [
    ("""        c2_fence_check_commit();
        $db->commit();
        $res['applied'] = true;
    } catch (Throwable $e) {
        $db->rollback();
        $res['steps'][] = 'GAGAL transaksi, rollback: ' . $e->getMessage();
        return $res;
    }
""",
     """        c2_fence_check_commit();
        // Audit91-composed: commit EKONOMI lewat helper otoritas
        // bila otoritas aktif — ack hilang sesudah commit ekonomi
        // = UNKNOWN applied=null, bukan klaim rollback. Jalur web
        // otomatis tanpa otoritas tetap commit biasa.
        if (function_exists('paylist_release_authority_active')
            && paylist_release_authority_active()
            && function_exists('paylist_release_authority_commit')) {
            paylist_release_authority_commit($db);
        } else {
            $db->commit();
        }
        $res['applied'] = true;
    } catch (Throwable $e) {
        if (class_exists('PaylistCommitUnknownException')
            && $e instanceof PaylistCommitUnknownException) {
            $res['applied'] = null;
            $res['commit_status'] = 'UNKNOWN';
            $res['authority_decision'] = 'UNKNOWN_COMMIT';
            $res['note'] = 'UNKNOWN commit ekonomi: ' . $e->getMessage();
            $res['steps'][] = 'UNKNOWN commit ekonomi, ack hilang — rekonsiliasi tuple persis wajib';
            return $res;
        }
        $db->rollback();
        $res['steps'][] = 'GAGAL transaksi, rollback: ' . $e->getMessage();
        return $res;
    }
"""),
])
print("build-composed selesai")
