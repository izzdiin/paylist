<?php
// Alokasi kode unik warganet: kelas modulo total 059-199, GET_LOCK serialisasi.
// Audit54/Audit55: himpunan terpakai mencakup pemegang PENDING dan
// EXPIRED berkode (kandidat matcher) agar nominalnya tidak terbit ulang.
function warganet_alokasi_kode_unik($conn, $rowId, $amount) {
    $kodeUnik = null;
    $lockRes = $conn->query("SELECT GET_LOCK('paylist_kode_unik_warganet', 10) AS l");
    $lockRow = $lockRes ? $lockRes->fetch_assoc() : null;
    $gotLock = $lockRow && (int)$lockRow['l'] === 1;
    for ($attempt = 0; $gotLock && $attempt < 5 && $kodeUnik === null; $attempt++) {
        $usedRes = $conn->query("SELECT tagihan, kode_unik FROM payment WHERE status IN ('UNPAID','PENDING','EXPIRED') AND kode_unik IS NOT NULL");
        $used = []; $usedNominal = [];
        if ($usedRes) {
            while ($u = $usedRes->fetch_assoc()) { $used[(int)$u['kode_unik']] = true; $b=(int)ceil($u['tagihan']); $usedNominal[$b+(int)ceil($b*0.007)+(int)$u['kode_unik']] = true; }
        }
        $candidate = null;
        for ($c = 1; $c <= 999; $c++) {
            $modTotal = ((int)ceil($amount) + (int)ceil((int)ceil($amount) * 0.007) + $c) % 1000;
            if ($modTotal >= 59 && $modTotal <= 199 && !isset($used[$c]) && !isset($usedNominal[(int)ceil($amount)+(int)ceil((int)ceil($amount)*0.007)+$c])) { $candidate = $c; break; }
        }
        if ($candidate === null) { break; }
        $upd = $conn->prepare("UPDATE payment SET kode_unik = ? WHERE id = ? AND kode_unik IS NULL");
        $upd->bind_param('ii', $candidate, $rowId);
        $upd->execute(); $upd->close();
        $chk = $conn->prepare("SELECT kode_unik FROM payment WHERE id = ?");
        $chk->bind_param('i', $rowId); $chk->execute();
        $kr = $chk->get_result()->fetch_assoc(); $chk->close();
        if ($kr && $kr['kode_unik'] !== null) { $kodeUnik = (int)$kr['kode_unik']; }
    }
    if ($gotLock) { $conn->query("SELECT RELEASE_LOCK('paylist_kode_unik_warganet')"); }
    return $kodeUnik;
}
