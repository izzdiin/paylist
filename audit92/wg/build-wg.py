#!/usr/bin/env python3
"""Audit92 WG: port tri-state UNKNOWN commit ekonomi ke paylist_apply.php.

Basis: audit89 final paylist/paylist_apply.php (tree yang dipakai
audit91 composed; audit91/composed + audit88 parity tidak memuat
berkas ini) sha256 fdf90c6a...e98a4. Pola persis qris_apply
audit91-composed 2ba49937: commit ekonomi lewat
paylist_release_authority_commit bila otoritas aktif (sudah ada
audit86 di kedua cabang WG), ack hilang =
PaylistCommitUnknownException -> applied=null +
commit_status=UNKNOWN + authority_decision=UNKNOWN_COMMIT,
tanpa rollback/klaim nol kredit. Jalur non-otoritas tetap
$db->commit() biasa dan catch Throwable lama (applied=false).
Wrapper deadlock tidak pernah me-retry hasil UNKNOWN.
"""
import hashlib
import pathlib
import sys

HERE = pathlib.Path(__file__).resolve().parent
ORIG = HERE / "paylist_apply.orig.php"
OUT = HERE / "final" / "paylist" / "paylist_apply.php"
EXPECT_ORIG = "fdf90c6a01e27e727c34c3d66a890a3aa33441c923ead30a8e9e87dfa53e98a4"

src = ORIG.read_text()
got = hashlib.sha256(src.encode()).hexdigest()
assert got == EXPECT_ORIG, f"basis berubah: {got}"

def rep(old, new, n=1):
    global src
    c = src.count(old)
    assert c == n, f"jumlah penggantian {c} != {n} untuk: {old[:80]!r}"
    src = src.replace(old, new)

# 1. Wrapper: UNKNOWN tidak pernah masuk retry deadlock.
rep("""        $hasil = paylist_apply_payment_once($db, $logId, $operatorOverride);
        $note = (string)($hasil['note'] ?? '');""",
    """        $hasil = paylist_apply_payment_once($db, $logId, $operatorOverride);
        // Audit92: UNKNOWN commit ekonomi (applied=null) tidak
        // pernah di-retry sebagai deadlock/transaksi utuh —
        // ekonomi mungkin sudah commit; rekonsiliasi tuple
        // persis oleh otoritas/backup, bukan kredit kedua.
        if (array_key_exists('applied', $hasil) && $hasil['applied'] === null) {
            $hasil['attempts'] = $percobaan;
            return $hasil;
        }
        $note = (string)($hasil['note'] ?? '');""")

# 2. Cabang reguler: throw -> tri-state array (mirror qris_apply).
rep("""    } catch (Throwable $e) {
        // Audit87: ack commit/koneksi hilang = UNKNOWN, jangan
        // ditelan jadi applied=false/nol kredit.
        if ($e instanceof PaylistCommitUnknownException) throw $e;""",
    """    } catch (Throwable $e) {
        // Audit92 (port qris_apply audit91-composed): ack hilang
        // sesudah commit EKONOMI otoritas = UNKNOWN tri-state
        // applied=null, bukan throw yang bisa ditelan pemanggil
        // jadi applied=false/nol kredit, dan bukan rollback.
        // Kelas hanya ada bila otoritas dimuat; jalur web
        // non-otoritas tidak pernah melemparnya (commit biasa).
        if (class_exists('PaylistCommitUnknownException')
            && $e instanceof PaylistCommitUnknownException) {
            $out['applied'] = null;
            $out['commit_status'] = 'UNKNOWN';
            $out['authority_decision'] = 'UNKNOWN_COMMIT';
            $out['note'] = 'UNKNOWN commit ekonomi: ' . $e->getMessage();
            return $out;
        }""")

# 3. Cabang topup: pola yang sama.
rep("""    } catch (Throwable $e) {
        if ($e instanceof PaylistCommitUnknownException) throw $e;""",
    """    } catch (Throwable $e) {
        // Audit92: UNKNOWN commit ekonomi topup, pola cabang reguler.
        if (class_exists('PaylistCommitUnknownException')
            && $e instanceof PaylistCommitUnknownException) {
            $out['applied'] = null;
            $out['commit_status'] = 'UNKNOWN';
            $out['authority_decision'] = 'UNKNOWN_COMMIT';
            $out['note'] = 'UNKNOWN commit ekonomi: ' . $e->getMessage();
            return $out;
        }""")

OUT.parent.mkdir(parents=True, exist_ok=True)
OUT.write_text(src)
print("paylist_apply.php sha256=" + hashlib.sha256(src.encode()).hexdigest())
print("basis sha256=" + EXPECT_ORIG)
